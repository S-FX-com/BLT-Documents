/**
 * Request authentication for the BLT Documents Worker.
 *
 * Pure, runtime-agnostic Web Crypto — unit-tested under Node (`node --test`)
 * and identical in the Workers runtime. This mirrors the PHP signer
 * (BLT_Documents_Signer::sign): lowercase-hex HMAC-SHA256 over "{ts}.{message}".
 */

const encoder = new TextEncoder();

/** Lowercase hex of a byte buffer. */
function toHex(buf: ArrayBuffer): string {
	return [...new Uint8Array(buf)].map((b) => b.toString(16).padStart(2, '0')).join('');
}

/** SHA-256 hex of a string. */
export async function sha256Hex(value: string): Promise<string> {
	return toHex(await crypto.subtle.digest('SHA-256', encoder.encode(value)));
}

/** Lowercase-hex HMAC-SHA256 of `message` keyed by `secret`. */
export async function hmacHex(secret: string, message: string): Promise<string> {
	const key = await crypto.subtle.importKey(
		'raw',
		encoder.encode(String(secret)),
		{ name: 'HMAC', hash: 'SHA-256' },
		false,
		['sign']
	);
	return toHex(await crypto.subtle.sign('HMAC', key, encoder.encode(String(message))));
}

/** Constant-time comparison of two equal-length hex strings. */
export function timingSafeEqualHex(a: string, b: string): boolean {
	a = String(a);
	b = String(b);
	if (a.length !== b.length) {
		return false;
	}
	let diff = 0;
	for (let i = 0; i < a.length; i++) {
		diff |= a.charCodeAt(i) ^ b.charCodeAt(i);
	}
	return diff === 0;
}

/** Whether a timestamp is within the allowed skew of now (replay guard). */
export function isFresh(ts: number, now: number, maxSkew = 300): boolean {
	ts = Number(ts);
	now = Number(now);
	if (!Number.isFinite(ts) || !Number.isFinite(now)) {
		return false;
	}
	return Math.abs(now - ts) <= maxSkew;
}

/**
 * Verify the signature the plugin computed over "{ts}.{message}".
 *
 * @param secret    Shared Worker secret (HMAC key).
 * @param ts        Presented X-BLT-Timestamp.
 * @param message   Signed message (the base64url control string).
 * @param signature Presented X-BLT-Signature.
 */
export async function verifySignature(
	secret: string,
	ts: string | number,
	message: string,
	signature: string
): Promise<boolean> {
	const expected = await hmacHex(secret, `${String(ts)}.${String(message)}`);
	return timingSafeEqualHex(expected, signature);
}

/** The parsed operation descriptor carried in X-BLT-Control. */
export interface Control {
	op: string;
	key?: string;
	sha256?: string;
	content_type?: string;
	site?: string;
}

/**
 * Decode a base64url control string into a Control object.
 *
 * @param b64url URL-safe base64 (no padding) control payload.
 * @returns Parsed control, or null when malformed.
 */
export function decodeControl(b64url: string): Control | null {
	try {
		let b64 = String(b64url).replace(/-/g, '+').replace(/_/g, '/');
		while (b64.length % 4 !== 0) {
			b64 += '=';
		}
		const json = atob(b64);
		const parsed = JSON.parse(json) as Control;
		if (!parsed || typeof parsed.op !== 'string') {
			return null;
		}
		return parsed;
	} catch {
		return null;
	}
}

/**
 * Validate an R2 object key: printable, no traversal, no leading slash.
 *
 * @param key Candidate key.
 */
export function isSafeKey(key: unknown): key is string {
	return (
		typeof key === 'string' &&
		key.length > 0 &&
		key.length <= 1024 &&
		/^[A-Za-z0-9][A-Za-z0-9/_.-]*$/.test(key) &&
		!key.includes('..') &&
		!key.startsWith('/')
	);
}

/*
 * Tenant isolation.
 *
 * One Worker + one bucket can serve many sites. Each site is given its own
 * secret derived from the master WORKER_SECRET, and may only touch keys under
 * its own "{site}/" prefix.
 */

/** Domain-separation prefix for site-secret derivation. Changing it rotates every site. */
export const SITE_SECRET_CONTEXT = 'blt-documents:site:';

/**
 * Derive a site's secret: lowercase-hex HMAC-SHA256(master, context + site).
 *
 * `epoch` lets one site be re-keyed without touching the others: epoch 1 (the
 * default) signs "context + site"; any later epoch signs "context + site:epoch".
 * A site id can never contain ":", so the two forms cannot collide.
 *
 * scripts/site-secret.mjs is the operator-side twin; both are pinned to the
 * same known vectors in the tests.
 */
export async function deriveSiteSecret(master: string, site: string, epoch = 1): Promise<string> {
	return hmacHex(master, SITE_SECRET_CONTEXT + site + (epoch > 1 ? `:${epoch}` : ''));
}

/**
 * Parse the SITE_KEY_EPOCHS var: "site:epoch" pairs separated by commas,
 * semicolons or whitespace, e.g. "acme:2, oldclient:0". Epoch 0 disables a
 * site outright; a site that is not listed is at epoch 1.
 *
 * FAILS CLOSED: this var is how a leaked secret is revoked, so an entry that
 * cannot be read must never silently fall back to "epoch 1, still valid".
 * Anything unparseable throws, and the caller refuses every request until the
 * config is fixed. Whitespace around the colon is tolerated. If a site is
 * listed more than once, 0 (disabled) wins, otherwise the highest epoch wins.
 */
export function parseSiteEpochs(raw: unknown): Map<string, number> {
	const epochs = new Map<string, number>();
	if (raw === undefined || raw === null || raw === '') {
		return epochs;
	}
	if (typeof raw !== 'string') {
		throw new Error('SITE_KEY_EPOCHS must be a string of "site:epoch" pairs.');
	}
	const entries = raw
		.replace(/\s*:\s*/g, ':')
		.split(/[\s,;]+/)
		.filter((entry) => entry !== '');
	for (const entry of entries) {
		const match = /^([a-z0-9][a-z0-9_-]{0,63}):(\d{1,6})$/.exec(entry);
		if (!match) {
			throw new Error(`SITE_KEY_EPOCHS has an entry that is not "site:epoch": ${JSON.stringify(entry.slice(0, 80))}`);
		}
		const site = match[1];
		const epoch = Number(match[2]);
		const seen = epochs.get(site);
		if (seen === undefined) {
			epochs.set(site, epoch);
		} else if (seen !== 0) {
			epochs.set(site, epoch === 0 ? 0 : Math.max(seen, epoch));
		}
	}
	return epochs;
}

/** Whether a site id is safe to use as a single key path segment. */
export function isValidSite(site: unknown): site is string {
	return typeof site === 'string' && /^[a-z0-9][a-z0-9_-]{0,63}$/.test(site);
}

/**
 * Whether a key lies inside a site's own prefix.
 *
 * The site must be valid, the key must start with "{site}/" (case-sensitive),
 * and every segment after the prefix must be a real name (no empty, "." or ".."
 * segments). Call isSafeKey() first for the character-set rules.
 */
export function keyBelongsToSite(key: string, site: unknown): boolean {
	if (!isValidSite(site) || !key.startsWith(`${site}/`)) {
		return false;
	}
	return key
		.slice(site.length + 1)
		.split('/')
		.every((segment) => segment !== '' && segment !== '.' && segment !== '..');
}
