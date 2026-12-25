/**
 * BLT Documents — Cloudflare Worker (enforcement + delivery plane).
 *
 * Self-hosted on the S-FX Cloudflare account. One Worker serves all client
 * sites; a private R2 bucket holds every document version as an immutable
 * object. Nothing in R2 has a public URL — the only way in is a short-TTL,
 * HMAC-signed request from the BLT Documents WordPress plugin.
 *
 * Each site signs with its own secret, derived from the master WORKER_SECRET,
 * and can only reach keys under its own "{site}/" prefix. A single site can be
 * re-keyed or disabled through SITE_KEY_EPOCHS without touching the others.
 *
 * Endpoints (all POST, all signed):
 *   /v1/health  — connectivity, credential and bucket-binding check.
 *   /v1/get     — stream an object back to WordPress (which proxies to the browser).
 *   /v1/put     — store a new object (integrity-checked, never overwrites).
 */

import {
	Control,
	decodeControl,
	deriveSiteSecret,
	isFresh,
	isSafeKey,
	isValidSite,
	keyBelongsToSite,
	parseSiteEpochs,
	timingSafeEqualHex,
	verifySignature,
} from './auth';

export interface Env {
	/** Private R2 bucket holding the documents. Bound in wrangler.toml. */
	BUCKET: R2Bucket;
	/** Master HMAC secret. Set via `wrangler secret put WORKER_SECRET`. */
	WORKER_SECRET: string;
	/** "true" refuses requests signed with the master secret itself (plaintext [vars]). */
	REQUIRE_SITE_KEYS?: string;
	/**
	 * Per-site key epochs, "site:epoch" pairs (plaintext [vars]). Raising a site's
	 * epoch retires its current secret without re-keying any other site; epoch 0
	 * disables the site. Unlisted sites are at epoch 1.
	 */
	SITE_KEY_EPOCHS?: string;
	/** Optional freshness window override (seconds, plaintext [vars]). Default 300. */
	MAX_SKEW?: string;
}

/** Cap on any signed control payload we will read from a header. */
const MAX_CONTROL = 4096;

/** JSON response helper. */
function json(data: object, status = 200): Response {
	return new Response(JSON.stringify(data), {
		status,
		headers: { 'Content-Type': 'application/json' },
	});
}

/** JSON error helper. */
function jsonError(message: string, status: number): Response {
	return json({ error: message }, status);
}

/** Which credential authenticated a request. */
type AuthMode = 'site' | 'shared';

interface AuthOk {
	control: Control;
	site: string;
	mode: AuthMode;
}
interface AuthFail {
	response: Response;
}

/**
 * Authenticate a signed request and return the parsed control.
 *
 * Order: presence -> size -> freshness -> control decode -> Bearer + signature
 * -> op binding -> site. The control is decoded before verification only to
 * learn which site secret to derive; nothing in it is trusted until the
 * signature over it has been checked. Both the site secret and the master
 * secret are always evaluated, so timing does not reveal which one matched.
 */
async function authenticate(request: Request, env: Env, expectedOp: string): Promise<AuthOk | AuthFail> {
	const auth = request.headers.get('Authorization') || '';
	const token = auth.startsWith('Bearer ') ? auth.slice(7).trim() : '';
	const ts = request.headers.get('X-BLT-Timestamp') || '';
	const controlB64 = request.headers.get('X-BLT-Control') || '';
	const sig = request.headers.get('X-BLT-Signature') || '';

	if (!token || !ts || !controlB64 || !sig) {
		return { response: jsonError('Missing credentials.', 401) };
	}

	if (controlB64.length > MAX_CONTROL) {
		return { response: jsonError('Control payload too large.', 400) };
	}

	const maxSkew = Number(env.MAX_SKEW) > 0 ? Number(env.MAX_SKEW) : 300;
	if (!isFresh(Number(ts), Math.floor(Date.now() / 1000), maxSkew)) {
		return { response: jsonError('Stale request.', 401) };
	}

	const control = decodeControl(controlB64);
	if (!control) {
		return { response: jsonError('Malformed control.', 400) };
	}

	const master = env.WORKER_SECRET;
	if (!master) {
		console.error('WORKER_SECRET is not set.');
		return { response: jsonError('Server misconfigured.', 500) };
	}

	const site = typeof control.site === 'string' ? control.site : '';
	let epoch: number;
	try {
		epoch = parseSiteEpochs(env.SITE_KEY_EPOCHS).get(site) ?? 1;
	} catch (err) {
		// A revocation list we cannot read must not be treated as "nobody is
		// revoked": refuse everything until the operator fixes the var.
		console.error('Refusing all requests:', err instanceof Error ? err.message : err);
		return { response: jsonError('Server misconfigured.', 500) };
	}
	const siteSecret = await deriveSiteSecret(master, site, epoch);

	const siteToken = timingSafeEqualHex(token, siteSecret);
	const sharedToken = timingSafeEqualHex(token, master);
	const siteSig = await verifySignature(siteSecret, ts, controlB64, sig);
	const sharedSig = await verifySignature(master, ts, controlB64, sig);

	// Bearer and signature must both belong to the same secret.
	const bySite = siteToken && siteSig;
	const byShared = sharedToken && sharedSig;

	if (!bySite && !byShared) {
		return { response: jsonError(siteToken || sharedToken ? 'Bad signature.' : 'Unauthorized.', 401) };
	}

	const requireSiteKeys = String(env.REQUIRE_SITE_KEYS ?? '').trim().toLowerCase() === 'true';
	if (!bySite && requireSiteKeys) {
		return { response: jsonError('This Worker requires a per-site secret.', 401) };
	}

	if (control.op !== expectedOp) {
		return { response: jsonError('Operation mismatch.', 401) };
	}

	if (!isValidSite(site)) {
		return { response: jsonError('Invalid site id.', 403) };
	}

	// Checked only after the caller proved it holds a valid credential, so an
	// outsider cannot probe which sites exist or are disabled. Epoch 0 shuts a
	// site out whichever secret it presents, including the master.
	if (epoch === 0) {
		return { response: jsonError('This site has been disabled.', 403) };
	}

	return { control, site, mode: bySite ? 'site' : 'shared' };
}

/** Validate the key of a get/put against both the charset rules and the site prefix. */
function checkKey(key: unknown, site: string): { key: string } | AuthFail {
	if (!isSafeKey(key)) {
		return { response: jsonError('Invalid key.', 400) };
	}
	if (!keyBelongsToSite(key, site)) {
		return { response: jsonError('Key is outside this site.', 403) };
	}
	return { key };
}

/** GET an object from R2 and stream it back to the caller (WordPress). */
async function handleGet(request: Request, env: Env): Promise<Response> {
	const auth = await authenticate(request, env, 'get');
	if ('response' in auth) {
		return auth.response;
	}

	const checked = checkKey(auth.control.key, auth.site);
	if ('response' in checked) {
		return checked.response;
	}

	const object = await env.BUCKET.get(checked.key);
	if (!object) {
		return jsonError('Not found.', 404);
	}

	const headers = new Headers();
	object.writeHttpMetadata(headers);
	headers.set('ETag', object.httpEtag);
	headers.set('X-Robots-Tag', 'noindex, nofollow');
	headers.set('Cache-Control', 'private, no-store');
	headers.set('X-Blt-Documents', 'r2');

	return new Response(object.body, { status: 200, headers });
}

/** Lowercase hex of the SHA-256 R2 recorded for an object, or '' if it has none. */
function storedSha256(object: R2Object): string {
	const digest = object.checksums.sha256;
	return digest ? [...new Uint8Array(digest)].map((b) => b.toString(16).padStart(2, '0')).join('') : '';
}

/**
 * Answer a put whose key is already taken: success for an identical retry,
 * 409 otherwise. The request body is drained and discarded.
 */
async function existingResult(request: Request, object: R2Object, key: string, sha256: string): Promise<Response> {
	if (request.body && !request.bodyUsed) {
		await request.body.pipeTo(new WritableStream());
	}
	if (storedSha256(object) === sha256) {
		return json({ ok: true, key, existing: true });
	}
	return jsonError('An object already exists at this key; versions are immutable.', 409);
}

/**
 * PUT (store) a new object into R2, verifying its SHA-256.
 *
 * Immutability: the write carries `onlyIf: If-None-Match: *`, so R2 itself
 * refuses it (put() resolves to null) when the key exists. That condition is
 * part of the write, not a separate read, so two concurrent puts cannot both
 * succeed. The head() beforehand is only a shortcut that avoids streaming the
 * body into a write that is bound to fail. This guarantee covers writes made
 * through this Worker: anyone with direct bucket access (dashboard, S3 API
 * token) can still overwrite or delete.
 */
async function handlePut(request: Request, env: Env): Promise<Response> {
	const auth = await authenticate(request, env, 'put');
	if ('response' in auth) {
		return auth.response;
	}

	const checked = checkKey(auth.control.key, auth.site);
	if ('response' in checked) {
		return checked.response;
	}
	const { key } = checked;

	const { sha256, content_type: contentType } = auth.control;
	if (typeof sha256 !== 'string' || !/^[a-f0-9]{64}$/.test(sha256)) {
		return jsonError('A SHA-256 of the file is required.', 400);
	}

	if (!request.body) {
		return jsonError('Empty body.', 400);
	}

	const existing = await env.BUCKET.head(key);
	if (existing) {
		return existingResult(request, existing, key, sha256);
	}

	const options: R2PutOptions = {
		sha256,
		onlyIf: new Headers({ 'If-None-Match': '*' }),
	};
	if (typeof contentType === 'string' && contentType) {
		options.httpMetadata = { contentType };
	}

	let stored: R2Object | null;
	try {
		stored = await env.BUCKET.put(key, request.body, options);
	} catch (err) {
		// 10037 = R2 BadDigest: the bytes did not match the signed SHA-256.
		if (err instanceof Error && err.message.includes('(10037)')) {
			return jsonError('Upload failed the SHA-256 integrity check.', 422);
		}
		throw err;
	}

	if (!stored) {
		// Lost a race: another request created the key after our head().
		const winner = await env.BUCKET.head(key);
		if (!winner) {
			throw new Error(`Conditional put refused but no object found at ${key}`);
		}
		return existingResult(request, winner, key, sha256);
	}

	return json({ ok: true, key });
}

/** Health check — verifies credentials and that the bucket binding answers. */
async function handleHealth(request: Request, env: Env): Promise<Response> {
	const auth = await authenticate(request, env, 'health');
	if ('response' in auth) {
		return auth.response;
	}

	try {
		// Looks only inside the caller's own prefix; the result is ignored.
		await env.BUCKET.head(`${auth.site}/.health`);
	} catch (err) {
		console.error('Health check could not reach R2:', err);
		return jsonError('Storage is unavailable. Check the Worker\'s R2 bucket binding.', 503);
	}

	return json({ ok: true, worker: 'blt-documents', auth: auth.mode, site: auth.site });
}

export default {
	async fetch(request: Request, env: Env): Promise<Response> {
		try {
			const url = new URL(request.url);

			if (request.method !== 'POST') {
				return jsonError('Method not allowed.', 405);
			}

			if (url.pathname.endsWith('/v1/health')) {
				return await handleHealth(request, env);
			}
			if (url.pathname.endsWith('/v1/get')) {
				return await handleGet(request, env);
			}
			if (url.pathname.endsWith('/v1/put')) {
				return await handlePut(request, env);
			}

			return jsonError('Not found.', 404);
		} catch (err) {
			console.error('Unhandled error:', err);
			return jsonError('Internal server error.', 500);
		}
	},
};
