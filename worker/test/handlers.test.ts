/**
 * Request-handler tests against an in-memory R2. Run with: npm test
 */
import { test } from 'node:test';
import assert from 'node:assert/strict';
import { execFileSync, spawnSync } from 'node:child_process';
import { createHash, createHmac } from 'node:crypto';
import { fileURLToPath } from 'node:url';

import worker, { type Env } from '../src/index';
import { deriveSiteSecret, isValidSite, keyBelongsToSite, parseSiteEpochs } from '../src/auth';
import { deriveSiteSecret as scriptDerive, isValidSite as scriptValidSite } from '../scripts/site-secret.mjs';
import { FakeR2 } from './fake-r2';

const MASTER = 'master-test-secret';
/** openssl: printf 'blt-documents:site:acme123' | openssl dgst -sha256 -hmac master-test-secret */
const ACME_SECRET = '8fbc4132bdc61a664b7eac7f145fe3c1c8c70fbbe13460083dd8f389aa1ba066';

/** openssl: printf 'blt-documents:site:acme123:2' | openssl dgst -sha256 -hmac master-test-secret */
const ACME_SECRET_EPOCH_2 = 'e864859dfdf545e2b12b012de1777bcf46c39c5fe538ad60085fe11d1596cb82';

const SITE = 'acme123';
const KEY = `${SITE}/governing/bylaws/v1.pdf`;
const BODY = 'the bylaws';
const SHA = createHash('sha256').update(BODY).digest('hex');
const SCRIPT = fileURLToPath(new URL('../scripts/site-secret.mjs', import.meta.url));

const siteSecret = (site: string) => createHmac('sha256', MASTER).update(`blt-documents:site:${site}`).digest('hex');

function setup(extra: Partial<Env> = {}) {
	const bucket = new FakeR2();
	const env = { BUCKET: bucket as unknown as R2Bucket, WORKER_SECRET: MASTER, ...extra };
	return { bucket, env };
}

interface Opts {
	path?: string;
	method?: string;
	control?: Record<string, unknown>;
	/** Raw X-BLT-Control value, replacing the encoded `control`. */
	controlB64?: string;
	secret?: string;
	/** Bearer token when it should differ from the signing secret. */
	token?: string;
	ts?: number;
	signature?: string;
	body?: string;
	omit?: string;
}

async function send(env: Env, opts: Opts = {}) {
	const path = opts.path ?? '/v1/get';
	const method = opts.method ?? 'POST';
	const control = opts.control ?? { op: path.split('/').pop(), key: KEY, site: SITE };
	// Non-ASCII is \u-escaped, as PHP's wp_json_encode sends it.
	const ascii = JSON.stringify(control).replace(/[\u0080-\uffff]/g, (c) => `\\u${c.charCodeAt(0).toString(16).padStart(4, '0')}`);
	const b64 = opts.controlB64 ?? Buffer.from(ascii).toString('base64url');
	const ts = String(opts.ts ?? Math.floor(Date.now() / 1000));
	const secret = opts.secret ?? siteSecret(SITE);
	const headers = new Headers({
		Authorization: `Bearer ${opts.token ?? secret}`,
		'X-BLT-Timestamp': ts,
		'X-BLT-Control': b64,
		'X-BLT-Signature': opts.signature ?? createHmac('sha256', secret).update(`${ts}.${b64}`).digest('hex'),
	});
	if (opts.omit) {
		headers.delete(opts.omit);
	}
	const response = await worker.fetch(
		new Request(`https://docs.example.test${path}`, {
			method,
			headers,
			body: method === 'POST' ? (opts.body ?? '') : undefined,
		}),
		env
	);
	const text = await response.text();
	let data: Record<string, unknown> = {};
	try {
		data = JSON.parse(text);
	} catch {
		// A document body, not JSON.
	}
	return { status: response.status, headers: response.headers, text, data };
}

const put = (env: Env, opts: Opts = {}) =>
	send(env, {
		path: '/v1/put',
		body: BODY,
		control: { op: 'put', key: KEY, sha256: SHA, content_type: 'application/pdf', site: SITE },
		...opts,
	});

/* Site secrets */

test('site secret derivation matches the known vector in Worker and script', async () => {
	assert.equal(await deriveSiteSecret(MASTER, SITE), ACME_SECRET);
	assert.equal(scriptDerive(MASTER, SITE), ACME_SECRET);
});

test('Worker and script agree on which site ids are valid', () => {
	for (const site of ['a', 'acme123', '0_-', 'a'.repeat(64)]) {
		assert.equal(isValidSite(site), true, site);
		assert.equal(scriptValidSite(site), true, site);
	}
	for (const site of ['', 'a'.repeat(65), 'A', '-a', '_a', 'a/b', 'a.b', '..', 'a\n', 'acmé', 'a b', undefined]) {
		assert.equal(isValidSite(site), false, String(site));
		assert.equal(scriptValidSite(site), false, String(site));
	}
});

test('script reads the master from env or stdin and prints only the derived secret', () => {
	const fromEnv = execFileSync(process.execPath, [SCRIPT, SITE], { env: { WORKER_SECRET: MASTER }, encoding: 'utf8' });
	assert.equal(fromEnv, `${ACME_SECRET}\n`);
	const fromStdin = execFileSync(process.execPath, [SCRIPT, SITE], { env: {}, input: `${MASTER}\n`, encoding: 'utf8' });
	assert.equal(fromStdin, `${ACME_SECRET}\n`);
});

test('script refuses a secret on argv, a bad site and a missing secret without echoing', () => {
	for (const args of [[SITE, MASTER], ['Bad/Site'], []]) {
		const run = spawnSync(process.execPath, [SCRIPT, ...args], { env: { WORKER_SECRET: MASTER }, encoding: 'utf8' });
		assert.equal(run.status, 1);
		assert.equal(run.stdout, '');
		assert.ok(!run.stderr.includes(MASTER) && !run.stderr.includes('Bad/Site'));
	}
	const none = spawnSync(process.execPath, [SCRIPT, SITE], { env: {}, input: '', encoding: 'utf8' });
	assert.equal(none.status, 1);
	assert.equal(none.stdout, '');
});

/* Credentials */

test('every missing credential header is a 401', async () => {
	const { env } = setup();
	for (const omit of ['Authorization', 'X-BLT-Timestamp', 'X-BLT-Control', 'X-BLT-Signature']) {
		const res = await send(env, { omit });
		assert.equal(res.status, 401, omit);
		assert.equal(res.data.error, 'Missing credentials.');
	}
});

test('stale and non-numeric timestamps are refused', async () => {
	const { env } = setup();
	const now = Math.floor(Date.now() / 1000);
	for (const ts of [now - 301, now + 302, Number.NaN]) {
		const res = await send(env, { ts });
		assert.equal(res.status, 401);
		assert.equal(res.data.error, 'Stale request.');
	}
});

test('bad bearer, bad signature, and mixed credentials are refused', async () => {
	const { env, bucket } = setup();
	bucket.seed(KEY, BODY);
	assert.equal((await send(env, { secret: 'wrong' })).data.error, 'Unauthorized.');
	assert.equal((await send(env, { token: 'wrong' })).status, 401);
	assert.equal((await send(env, { signature: '0'.repeat(64) })).data.error, 'Bad signature.');
	// Bearer from one secret, signature from the other.
	assert.equal((await send(env, { secret: MASTER, token: siteSecret(SITE) })).status, 401);
	assert.equal((await send(env, { secret: siteSecret(SITE), token: MASTER })).status, 401);
});

test('a signed request for one op cannot be sent to another endpoint', async () => {
	const { env, bucket } = setup();
	const res = await send(env, { path: '/v1/put', control: { op: 'get', key: KEY, sha256: SHA, site: SITE }, body: BODY });
	assert.equal(res.status, 401);
	assert.equal(res.data.error, 'Operation mismatch.');
	assert.equal(bucket.objects.size, 0);
});

test('malformed and oversized controls are 400', async () => {
	const { env } = setup();
	for (const controlB64 of ['!!!', Buffer.from('null').toString('base64url'), Buffer.from('{"op":1}').toString('base64url')]) {
		assert.equal((await send(env, { controlB64 })).status, 400);
	}
	const big = await send(env, { controlB64: 'A'.repeat(4097) });
	assert.equal(big.status, 400);
	assert.equal(big.data.error, 'Control payload too large.');
});

test('an unset WORKER_SECRET is a generic 500', async (t) => {
	t.mock.method(console, 'error', () => {});
	const { env } = setup({ WORKER_SECRET: '' });
	const res = await send(env);
	assert.equal(res.status, 500);
	assert.equal(res.data.error, 'Server misconfigured.');
});

test('site secret and master both work by default; health reports which', async () => {
	const { env } = setup();
	const control = { op: 'health', site: SITE };
	const bySite = await send(env, { path: '/v1/health', control });
	assert.deepEqual(bySite.data, { ok: true, worker: 'blt-documents', auth: 'site', site: SITE });
	const byMaster = await send(env, { path: '/v1/health', control, secret: MASTER });
	assert.deepEqual(byMaster.data, { ok: true, worker: 'blt-documents', auth: 'shared', site: SITE });
});

test('REQUIRE_SITE_KEYS refuses the master on every endpoint but keeps site keys working', async () => {
	for (const flag of ['true', 'TRUE', true as unknown as string]) {
		const { env, bucket } = setup({ REQUIRE_SITE_KEYS: flag });
		for (const op of ['health', 'get', 'put']) {
			const res = await send(env, {
				path: `/v1/${op}`,
				secret: MASTER,
				control: { op, key: KEY, sha256: SHA, site: SITE },
				body: BODY,
			});
			assert.equal(res.status, 401, op);
		}
		assert.equal(bucket.objects.size, 0);
		assert.equal((await put(env)).status, 200);
		assert.equal((await send(env)).status, 200);
	}
});

/* Per-site key epochs */

test('epoch derivation matches the known vector in Worker and script; epoch 1 is the plain form', async () => {
	assert.equal(await deriveSiteSecret(MASTER, SITE, 2), ACME_SECRET_EPOCH_2);
	assert.equal(scriptDerive(MASTER, SITE, 2), ACME_SECRET_EPOCH_2);
	assert.equal(await deriveSiteSecret(MASTER, SITE, 1), ACME_SECRET);
	assert.equal(scriptDerive(MASTER, SITE, 1), ACME_SECRET);
	const fromScript = execFileSync(process.execPath, [SCRIPT, SITE, '2'], { env: { WORKER_SECRET: MASTER }, encoding: 'utf8' });
	assert.equal(fromScript, `${ACME_SECRET_EPOCH_2}\n`);
});

test('parseSiteEpochs reads pairs, tolerates spacing and separators, and resolves duplicates safely', () => {
	assert.deepEqual([...parseSiteEpochs(' acme123:2, other-site : 0\n third:3;fourth:1 ,')], [
		['acme123', 2],
		['other-site', 0],
		['third', 3],
		['fourth', 1],
	]);
	assert.equal(parseSiteEpochs(undefined).size, 0);
	assert.equal(parseSiteEpochs('').size, 0);
	assert.equal(parseSiteEpochs('  ,  ').size, 0);
	// Disabled always wins; otherwise the highest epoch wins, in either order.
	assert.equal(parseSiteEpochs('a:0 a:1').get('a'), 0);
	assert.equal(parseSiteEpochs('a:3 a:0 a:5').get('a'), 0);
	assert.equal(parseSiteEpochs('a:2 a:5 a:3').get('a'), 5);
});

test('an unreadable SITE_KEY_EPOCHS fails closed instead of silently un-revoking a site', async (t) => {
	t.mock.method(console, 'error', () => {});
	for (const bad of ['acme123=0', 'Acme123:0', 'acme123:20261224', 'acme123:-1', 'acme123:1.5', 'acme123', ':3', 'acme123:0 junk', { acme123: 0 }]) {
		assert.throws(() => parseSiteEpochs(bad), undefined, JSON.stringify(bad));
		const { env, bucket } = setup({ SITE_KEY_EPOCHS: bad as unknown as string });
		for (const secret of [ACME_SECRET, MASTER]) {
			for (const op of ['health', 'get', 'put']) {
				const res = await send(env, { path: `/v1/${op}`, secret, control: { op, key: KEY, sha256: SHA, site: SITE }, body: BODY });
				assert.equal(res.status, 500, `${JSON.stringify(bad)} ${op}`);
				assert.deepEqual(res.data, { error: 'Server misconfigured.' });
			}
		}
		assert.equal(bucket.objects.size, 0);
	}
});

test('spacing and separator variants of a kill entry all disable the site', async () => {
	for (const value of [`${SITE}: 0`, `${SITE} :0`, `${SITE}:0;x:2`, `${SITE}:0 ${SITE}:1`, `${SITE}:1, ${SITE}:0`]) {
		const { env } = setup({ SITE_KEY_EPOCHS: value, REQUIRE_SITE_KEYS: 'true' });
		const res = await send(env, { path: '/v1/health', control: { op: 'health', site: SITE }, secret: ACME_SECRET });
		assert.equal(res.status, 403, value);
	}
});

test('raising a site epoch retires its old secret and leaves other sites alone', async () => {
	const { env } = setup({ SITE_KEY_EPOCHS: `${SITE}:2`, REQUIRE_SITE_KEYS: 'true' });
	const health = { op: 'health', site: SITE };
	assert.equal((await send(env, { path: '/v1/health', control: health, secret: ACME_SECRET })).status, 401);
	assert.equal((await send(env, { path: '/v1/health', control: health, secret: ACME_SECRET_EPOCH_2 })).status, 200);
	const other = { op: 'health', site: 'othersite' };
	assert.equal((await send(env, { path: '/v1/health', control: other, secret: siteSecret('othersite') })).status, 200);
});

test('epoch 0 disables a site for every credential, including the master', async () => {
	const { env, bucket } = setup({ SITE_KEY_EPOCHS: `${SITE}:0` });
	for (const secret of [ACME_SECRET, MASTER, await deriveSiteSecret(MASTER, SITE, 0)]) {
		for (const op of ['health', 'get', 'put']) {
			const res = await send(env, { path: `/v1/${op}`, secret, control: { op, key: KEY, sha256: SHA, site: SITE }, body: BODY });
			assert.ok(res.status === 401 || res.status === 403, `${op} -> ${res.status}`);
		}
	}
	assert.equal(bucket.objects.size, 0);
	const other = { op: 'health', site: 'othersite' };
	assert.equal((await send(env, { path: '/v1/health', control: other, secret: siteSecret('othersite') })).status, 200);
});

/* Tenant isolation */

test('a site A secret cannot read or write site B objects', async () => {
	const { env, bucket } = setup();
	const other = 'other999/governing/bylaws/v1.pdf';
	bucket.seed(other, 'secret minutes');

	// Honest site field, foreign key.
	assert.equal((await send(env, { control: { op: 'get', key: other, site: SITE } })).status, 403);
	// Claiming to be site B while holding site A's secret.
	assert.equal((await send(env, { control: { op: 'get', key: other, site: 'other999' } })).status, 401);
	// Writes too.
	const write = await put(env, { control: { op: 'put', key: 'other999/x.pdf', sha256: SHA, site: SITE } });
	assert.equal(write.status, 403);
	assert.equal(bucket.objects.size, 1);
});

test('prefix bypass attempts are all refused', async () => {
	const { env, bucket } = setup();
	bucket.seed('other999/a.pdf', 'x');
	bucket.seed('acme123x/a.pdf', 'x');
	bucket.seed('acme/123/a.pdf', 'x');

	// [ site, key, expected status ]
	const cases: Array<[unknown, unknown, number]> = [
		['', 'other999/a.pdf', 403],
		['', '/other999/a.pdf', 403],
		[SITE, '/other999/a.pdf', 400],
		[undefined, 'other999/a.pdf', 403],
		[null, 'other999/a.pdf', 403],
		[['acme123'], KEY, 403],
		['acme/123', 'acme/123/a.pdf', 403],
		['acme123/', 'acme123//a.pdf', 403],
		['.', './a.pdf', 403],
		['..', '../other999/a.pdf', 403],
		['ACME123', 'ACME123/a.pdf', 403],
		['acme123\n', KEY, 403],
		['acmé', 'acmé/a.pdf', 403],
		[SITE, SITE, 403],
		[SITE, `${SITE}/`, 403],
		[SITE, `${SITE}x/a.pdf`, 403],
		[SITE, `ACME123/a.pdf`, 403],
		[SITE, `${SITE}//a.pdf`, 403],
		[SITE, `${SITE}/./a.pdf`, 403],
		[SITE, `${SITE}/a/`, 403],
		[SITE, `${SITE}/../other999/a.pdf`, 400],
		[SITE, `${SITE}/..`, 400],
		[SITE, `${SITE}/%2e%2e/other999/a.pdf`, 400],
		[SITE, `${SITE}\\..\\other999`, 400],
		[SITE, `${SITE}/é.pdf`, 400],
		[SITE, `ａcme123/a.pdf`, 400],
		[SITE, `${SITE}/a\u0000.pdf`, 400],
		[SITE, '', 400],
		[SITE, undefined, 400],
		[SITE, [KEY], 400],
	];

	for (const [site, key, status] of cases) {
		// Signed with the matching derived secret AND with the master: neither may get through.
		for (const secret of [siteSecret(typeof site === 'string' ? site : ''), MASTER]) {
			for (const op of ['get', 'put']) {
				const res = await send(env, {
					path: `/v1/${op}`,
					secret,
					control: { op, key, site, sha256: SHA },
					body: BODY,
				});
				assert.equal(res.status, status, `${op} site=${JSON.stringify(site)} key=${JSON.stringify(key)}`);
			}
		}
	}
	assert.equal(bucket.objects.size, 3);
});

test('a duplicated site field cannot split derivation from enforcement', async () => {
	const { env } = setup();
	const raw = `{"op":"get","key":"other999/a.pdf","site":"other999","site":"${SITE}"}`;
	const res = await send(env, { controlB64: Buffer.from(raw).toString('base64url') });
	assert.equal(res.status, 403);
});

test('keyBelongsToSite accepts nested keys in its own prefix', () => {
	assert.equal(keyBelongsToSite(KEY, SITE), true);
	assert.equal(keyBelongsToSite(`${SITE}/v1`, SITE), true);
});

/* Objects */

test('put then get round-trips bytes and content type', async () => {
	const { env } = setup();
	const stored = await put(env);
	assert.deepEqual(stored.data, { ok: true, key: KEY });
	const res = await send(env);
	assert.equal(res.status, 200);
	assert.equal(res.text, BODY);
	assert.equal(res.headers.get('Content-Type'), 'application/pdf');
	assert.equal(res.headers.get('Cache-Control'), 'private, no-store');
	assert.equal(res.headers.get('X-Robots-Tag'), 'noindex, nofollow');
});

test('an existing object is never overwritten', async () => {
	const { env, bucket } = setup();
	await put(env);
	const other = 'tampered';
	const res = await put(env, {
		control: { op: 'put', key: KEY, sha256: createHash('sha256').update(other).digest('hex'), site: SITE },
		body: other,
	});
	assert.equal(res.status, 409);
	assert.equal(bucket.text(KEY), BODY);
});

test('an identical retry succeeds without rewriting', async () => {
	const { env, bucket } = setup();
	await put(env);
	const before = bucket.objects.get(KEY);
	const res = await put(env);
	assert.equal(res.status, 200);
	assert.equal(res.data.existing, true);
	assert.equal(bucket.objects.get(KEY), before);
});

test('an existing object with no recorded SHA-256 is not treated as identical', async () => {
	const { env, bucket } = setup();
	bucket.seed(KEY, BODY, false);
	assert.equal((await put(env)).status, 409);
});

test('losing a race: different content is 409, identical content succeeds', async () => {
	const lost = setup();
	lost.bucket.beforeCommit = () => lost.bucket.seed(KEY, 'the other upload');
	assert.equal((await put(lost.env)).status, 409);
	assert.equal(lost.bucket.text(KEY), 'the other upload');

	const same = setup();
	same.bucket.beforeCommit = () => same.bucket.seed(KEY, BODY);
	const res = await put(same.env);
	assert.equal(res.status, 200);
	assert.equal(res.data.existing, true);
});

test('put requires a well-formed sha256', async () => {
	const { env, bucket } = setup();
	for (const sha256 of [undefined, '', 'abc', SHA.toUpperCase(), `${SHA}0`, [SHA]]) {
		const res = await put(env, { control: { op: 'put', key: KEY, sha256, site: SITE } });
		assert.equal(res.status, 400, String(sha256));
	}
	assert.equal(bucket.objects.size, 0);
});

test('bytes that do not match the signed sha256 are 422 and not stored', async () => {
	const { env, bucket } = setup();
	const res = await put(env, { body: 'corrupted in transit' });
	assert.equal(res.status, 422);
	assert.equal(bucket.objects.size, 0);
});

test('get of a missing object is 404', async () => {
	const { env } = setup();
	assert.equal((await send(env)).status, 404);
});

/* Routing, health, errors */

test('non-POST is 405 and an unknown path is 404', async () => {
	const { env } = setup();
	for (const method of ['GET', 'PUT', 'DELETE', 'HEAD']) {
		assert.equal((await send(env, { method })).status, 405, method);
	}
	assert.equal((await send(env, { path: '/v1/delete' })).status, 404);
});

test('health reports an unusable bucket without leaking the cause', async (t) => {
	const logged = t.mock.method(console, 'error', () => {});
	const control = { op: 'health', site: SITE };

	const broken = setup();
	broken.bucket.failWith = new Error('internal detail xyz');
	const res = await send(broken.env, { path: '/v1/health', control });
	assert.equal(res.status, 503);
	assert.ok(!res.text.includes('xyz'));

	const unbound = setup({ BUCKET: undefined as unknown as R2Bucket });
	assert.equal((await send(unbound.env, { path: '/v1/health', control })).status, 503);
	assert.equal(logged.mock.callCount(), 2);
});

test('5xx responses are generic and the detail is logged', async (t) => {
	const logged = t.mock.method(console, 'error', () => {});
	const { env, bucket } = setup();
	bucket.failWith = new Error('internal detail xyz');
	for (const res of [await send(env), await put(env)]) {
		assert.equal(res.status, 500);
		assert.deepEqual(res.data, { error: 'Internal server error.' });
	}
	assert.equal(logged.mock.callCount(), 2);
});
