# BLT Documents Worker — Production deployment

The Worker is the enforcement + delivery plane. It gates a **private** R2
bucket: objects have no public URL, and every read or write needs a fresh,
HMAC-signed request from the BLT Documents WordPress plugin.

**The Worker is optional.** A site can connect to its own R2 bucket directly in
the plugin's Settings, with nothing to deploy (see the repository README). Use a
Worker when the bucket's owner should not hand R2 keys to the sites.

## Choose a setup

| | Multi-tenant (several sites, one Worker) | Single-tenant (one site) |
|---|---|---|
| Value in the plugin's **Worker Secret** | that site's **derived** secret | the master `WORKER_SECRET` (a derived secret also works) |
| `REQUIRE_SITE_KEYS` in `wrangler.toml` | `"true"` (the committed value) | `"false"` if the site uses the master |

The committed `wrangler.toml` is the multi-tenant S-FX deployment. **Never put
the master secret into a site of a shared Worker**: the master can sign for any
site.

A site secret can only read, and add new objects, under `{site-id}/`. It cannot
overwrite or delete anything, and cannot reach another site's prefix.

    site secret = lowercase-hex HMAC-SHA256( key = WORKER_SECRET,
                                             message = "blt-documents:site:" + site-id )

## Prerequisites

- A Cloudflare account with R2 enabled.
- Node.js and `wrangler` (installed by `npm install`), authenticated with `npx wrangler login`.
- The zone named in `wrangler.toml` (`s-fx.com`) with a **proxied** DNS record for
  the route hostname (`docs.s-fx.com`). A route does not create the record.
  `workers_dev` is off, so there is no `*.workers.dev` fallback URL.

## First deployment

```sh
cd worker
npm install

# 1. Create the bucket. Leave it private (see "Bucket must stay private").
npx wrangler r2 bucket create blt-documents

# 2. Generate the master secret. Store it in your password manager: it is needed
#    again for every new site, and Cloudflare will not show it to you again.
openssl rand -hex 32
npx wrangler secret put WORKER_SECRET     # paste it at the prompt

# 3. Check the route and REQUIRE_SITE_KEYS in wrangler.toml, then:
npm run typecheck && npm test
npm run deploy
```

## Add a site

1. In the site's WordPress, open **BLT Documents → Settings** and copy the
   **Site ID**. If it is not generated yet, save the settings once.
2. Mint its secret. The master is read from `WORKER_SECRET` or stdin, never from
   the command line:

   ```sh
   npm run --silent site-secret -- <site-id>      # prompts for the master, input hidden
   ```

   To keep the master out of shell history, do not write it inline as
   `WORKER_SECRET=... npm run ...`.
3. In the plugin settings, set **Worker URL** to `https://docs.s-fx.com` (base
   URL, no path) and **Worker Secret** to the printed value. Save, then click
   **Test Connection**.

A Site ID must match `^[a-z0-9][a-z0-9_-]{0,63}$`. It is also the storage
prefix and the input to the site's secret, so **changing it** needs a new secret
and makes previously uploaded files unreachable (they stay under the old prefix).

Cloning a site (staging copies) copies its Site ID, so both copies reach the
same documents.

## Upgrading a Worker that served plugin 1.1

Plugin 1.1 had every site store the master `WORKER_SECRET`. The committed
`wrangler.toml` sets `REQUIRE_SITE_KEYS = "true"`, which refuses the master, so
deploying it unchanged would give every such site HTTP 401 on all downloads and
uploads. Steps 1 to 4 move every site over without an outage. Step 5 is
required too, and has one.

1. Collect the **Site ID** of each site (**BLT Documents → Settings**).
2. Set `REQUIRE_SITE_KEYS = "false"` and `npm run deploy`. The Worker now
   accepts both the master and per-site secrets.
3. Update the plugin on each site, then issue its secret (see *Add a site*),
   save it and click **Test Connection**.
4. Once every site holds its own secret, set `REQUIRE_SITE_KEYS = "true"` and
   deploy again. Click **Test Connection** on each site to confirm.
5. **Rotate the master** (see *Secret rotation*) and give every site a secret
   derived from the new one. Every 1.1 site stored the old master, and anyone
   who still has it, from a backup or a staging clone for instance, can derive
   any site's secret until it is changed.

If a short maintenance window is acceptable, you can instead set the new master
with `REQUIRE_SITE_KEYS = "true"` straight away and paste each new secret once.

Existing objects are unaffected: keys written by 1.1 already start with the
site's ID, so the prefix check passes for them.

## Upload size limit

Cloudflare rejects a request body over the limit with `413` before the Worker
runs. The limit follows the Cloudflare plan of the **zone** serving the route,
not the Workers plan:

| Zone plan  | Maximum request body |
|------------|----------------------|
| Free       | 100 MB |
| Pro        | 100 MB |
| Business   | 200 MB |
| Enterprise | Up to 5 GB (set on the zone's Network page) |

Source: [Workers limits](https://developers.cloudflare.com/workers/platform/limits/#request-and-response-limits),
checked 2026-12-24. Recheck it before relying on a number.

Each site's **max upload MB** setting must not exceed this. Leave some headroom
(for example 95 on a 100 MB zone). WordPress and PHP impose their own limits and
timeouts as well.

## Bucket must stay private

In the dashboard, under the bucket's **Settings**, confirm all of these:

- no **custom domain** connected;
- the **r2.dev** public development URL is **disabled**;
- no other Worker binds the bucket.

Any of these would serve documents without the Worker's checks. S3 API tokens
with write access to the bucket can overwrite and delete objects, so do not
create them unless needed.

## Secret rotation

There is one master and no overlap period: the old secret stops working the
moment the new one is set.

**Blast radius: rotating the master invalidates every site secret at once.**
Downloads and uploads fail on each site until its new secret is saved.

1. Generate the new master. List every Site ID in advance, with its entry in
   `SITE_KEY_EPOCHS` if it has one.
2. Mint all new site secrets before changing anything, giving the epoch of each
   listed site: `npm run --silent site-secret -- <site-id> <epoch>`. Without it,
   a re-keyed site gets a secret the Worker refuses. Sites at `0` stay disabled
   and need none.
3. `npx wrangler secret put WORKER_SECRET`.
4. Paste each new secret into its site and click **Test Connection**.

Stored files are unaffected; secrets do not encrypt them.

### Re-keying or disabling one site

A leaked **site** secret exposes only that site's documents, and lets the holder
add objects under its prefix. To retire it without touching any other site, raise
that site's key epoch:

1. In `wrangler.toml`, add or raise the site's entry in `SITE_KEY_EPOCHS`, e.g.
   `SITE_KEY_EPOCHS = "acme123:2"` (unlisted sites are at epoch 1).
2. `npm run deploy`. The old secret stops working immediately.
3. Mint the replacement with `npm run site-secret -- acme123 2` and paste it into
   that site's **Worker Secret** field, then **Test Connection**.

After either change, click **Test Connection** on that site with its OLD secret
still saved and confirm it is now refused — that is the proof the revocation
took effect. A `SITE_KEY_EPOCHS` value the Worker cannot parse makes it refuse
every request from every site (HTTP 500, "Server misconfigured") rather than
guess, so a typo is loud, not silent.

Set a site's epoch to `0` to shut it out entirely (an offboarded client, or a
site you believe is compromised and have not yet cleaned). Epoch 0 refuses every
credential for that site, including the master.

**Never remove or lower a `SITE_KEY_EPOCHS` entry while the same master is in
use.** An unlisted site is at epoch 1, so doing either makes a retired secret
valid again. To shut a site out, add `site:0` next to its existing entry (`0`
wins over other entries for the same site). To let it back in, replace both
with one number higher than any it has used (at least `2`), and mint its secret
with that number.

A leaked **master** exposes every site: rotate it as above.

## Behaviour

All endpoints are `POST` and signed.

| Path | Purpose |
|---|---|
| `/v1/health` | Credentials and bucket binding. Returns `{ok, worker, auth: "site"\|"shared", site}`. |
| `/v1/get` | Stream an object back to WordPress. |
| `/v1/put` | Store a new object. `sha256` is required and verified by R2. |

Every request carries:

- `Authorization: Bearer <secret>`
- `X-BLT-Timestamp: <unix seconds>`
- `X-BLT-Control: <base64url JSON>` — `{op,key,sha256,content_type,site}`
- `X-BLT-Signature: <hex HMAC-SHA256 of "{ts}.{control_b64}">`

| Status | Meaning |
|---|---|
| 400 | Malformed or oversized control, unsafe key, missing `sha256`, empty body. |
| 401 | Missing, stale or wrong credentials; `op` does not match the endpoint; master secret used while site keys are required. |
| 403 | Invalid Site ID, or key outside `{site}/`. |
| 404 | No such object or path. |
| 405 | Not a POST. |
| 409 | The key already holds different content. Versions are immutable. |
| 422 | Uploaded bytes do not match the signed SHA-256. |
| 500 / 503 | Server or storage fault. Details are in the logs only. |

Re-sending an identical upload returns `200` with `"existing": true`.

Replay protection is the ±300s freshness window plus HTTPS (no nonce cache). A
replayed `put` cannot change an existing object. Keep `MAX_SKEW` (default 300)
identical on both ends, and keep server clocks synced.

## Post-deploy verification

- [ ] `curl -i https://docs.s-fx.com/v1/health` returns `405` (route is live).
- [ ] `curl -i -X POST https://docs.s-fx.com/v1/health` returns `401`.
- [ ] Each site's **Test Connection** succeeds.
- [ ] Multi-tenant: a site configured with the **master** secret fails Test
      Connection (then put its own secret back).
- [ ] Upload a document, then download it and compare the file.
- [ ] Upload a file close to the site's **max upload MB** setting.
- [ ] Publish a second version; the current download serves it, and the first is
      still available to an authorized user.
- [ ] Bucket settings show no custom domain and r2.dev disabled.
- [ ] `npm run tail` shows requests and no unexpected errors.

Health proves that the bound bucket answers. It cannot tell you that the binding
names the *intended* bucket, so check `bucket_name` in `wrangler.toml`.

## Tests

```sh
npm test            # auth vectors + request handlers against an in-memory R2
npm run typecheck
npm run dev         # local Worker with a simulated bucket
```

For `npm run dev`, put `WORKER_SECRET=<test value>` in `worker/.dev.vars`. Do not
commit that file or use the production secret in it.

Prior versions are never deleted by the plugin; object lifecycle is managed in
Cloudflare if ever needed.
