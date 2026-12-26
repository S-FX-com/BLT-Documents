# BLT Documents — Architecture & Conventions

Guidance for working in this repository. BLT Documents is part of the S-FX.com
"BLT" WordPress plugin family and follows its house conventions (see
BLT-Secure, BLT-Popups, Blt-Image-Optimizer).

## What this plugin does

Secure, versioned document delivery for governance boards. A board publishes
the current version of its controlling documents; when a document changes, an
admin uploads a new file and the document's share link serves the new version
from then on. Old files are retained and stay reachable only where the access
rules allow.

Files have no public URL. Only WordPress reaches R2 objects (directly or through
the Worker), and the browser never sees an R2 key, a bucket address or a signed
URL. A share link names a
document, not a file. It is stable by design, is only as open as the
document's permission lock, and is served with `noindex, nofollow` headers and
disallowed in robots.txt. On a multisite network with subdirectories only the
main site's `robots.txt` exists, so other sites rely on the headers alone.

## Architecture (three planes)

```
Browser  ->  WordPress share link  /{base}/{slug}/[v/{n}/]      (front controller, parse_request)
             Shortcode <a href>     (same share link)
             Legacy REST route      /wp-json/blt-documents/v1/download   (admin history screens)
                    |
                    |  BLT_Documents_Delivery: status, permission lock, version rules
                    v
             BLT_Documents_Storage  --- storage mode "r2" (default) --->  BLT_Documents_R2_Client
                    |                                                        |  S3 API, SigV4
                    |  storage mode "worker"                                 v
                    v                                                the site's own R2 bucket
             BLT_Documents_Worker_Client  --HMAC-signed-->  Cloudflare Worker  -->  R2 bucket

             <-- every download is streamed back through WordPress (readfile of a temp file)
```

- **Control plane** — this WordPress plugin. Owns the data model, roles, the
  permission locks, the share links, the admin UI and the storage settings.
- **Storage plane** — a private Cloudflare R2 bucket with no public binding,
  **owned by whoever runs the site**. The plugin ships with no account, bucket,
  address or key filled in; never add such a default. Every version is an
  immutable object keyed
  `{site-id}/{folder-slug}/{file-slug}/v{n}-{sha12}.{ext}` (see
  `BLT_Documents_Storage::object_key()`). Each version row stores its key, and
  the key is never recomputed. Keys written before the hash fragment was added
  (`v{n}.{ext}`) remain valid. Both storage modes use the same keys, so a site
  can switch between them on one bucket.
- **Direct mode (`r2`)** — the site holds an R2 API token (Account ID, bucket,
  Access Key ID, Secret Access Key, optional jurisdiction). Requests are signed
  with SigV4 (`BLT_Documents_S3_Signer`). Writes send `If-None-Match: *`, so a
  stored version is never replaced; a retry of the same bytes succeeds by
  comparing `x-amz-meta-sha256`. The token itself could overwrite or delete, so
  this guarantee is the plugin's, not the storage's. The account ID and
  jurisdiction build the endpoint host and are strictly validated. The
  `blt_documents_r2_endpoint` filter exists for testing against an emulator.
  Connection test: write `{site}/.health`, read it back.
- **Worker mode (`worker`)** — `worker/` (TypeScript Cloudflare Worker)
  independently verifies an HMAC signature, freshness and the site prefix before
  touching R2, and cannot be made to overwrite or delete.
- `BLT_Documents_Settings::storage_mode()`: the stored `storage` value, else
  `worker` for a site that already has a Worker URL, else `r2`.
- A working connection is never swapped for a broken one: `save()` keeps the
  old mode while the new one has missing values, and the settings handler
  switches back if the new one fails its connection test. Keep both.

The browser only ever talks to WordPress. Downloads are **proxied and streamed
through WordPress**, never redirected, so no signed URL or version number can
leak. The share link front controller is the main path. The REST route still
exists for the admin history links and enforces the same rules, because both go
through `BLT_Documents_Delivery`.

## The plugin ↔ Worker signing contract

The wire format is unchanged from the BLT-Secure fleet signer. Every request the
plugin makes to the Worker carries:

- `Authorization: Bearer <site secret>`
- `X-BLT-Timestamp: <unix seconds>`
- `X-BLT-Control: <base64url JSON>` — `{op, key, sha256, content_type, site}`
- `X-BLT-Signature: <lowercase-hex HMAC-SHA256 of "{ts}.{control_b64}">`

`op` and `key` live inside the signed string, so a captured request cannot be
replayed against a different object or operation. The plugin always sends
`site`, and every key begins with `{site}/`. The Worker refuses a key outside
the caller's prefix.

**Per-site secrets.** The value a site stores as its Worker Secret is normally a
secret derived from the Worker's master secret and that site's Site ID
(`npm run site-secret -- <site-id>` in `worker/`), not the master itself. The
Worker derives the same value and compares it in constant time. Two Worker
settings control this:

- `REQUIRE_SITE_KEYS` — when `true`, a request signed with the master secret is
  refused. The committed `wrangler.toml` sets it.
- `SITE_KEY_EPOCHS` — `site:epoch` pairs. Raising one site's epoch retires its
  secret without touching any other site. Epoch `0` disables the site.

Uploads are memory-safe. The signature covers the file's SHA-256, not its
bytes, and R2 verifies the streamed content against that hash on `put`. The
Worker requires a SHA-256 on every put, and a put to an existing key returns
`409` unless the stored hash already matches (an identical retry succeeds).
Freshness window is ±300s (`MAX_SKEW`), identical on both ends.

- PHP signer: `includes/class-blt-documents-signer.php`
- PHP client: `includes/class-blt-documents-worker-client.php`
- TS verifier and derivation: `worker/src/auth.ts` (known-vector tests in
  `worker/test/auth.test.ts`; request-level tests in
  `worker/test/handlers.test.ts`)
- PHP known-vector tests: `tests/test-signer.php`

If you change the canonical string, the control shape, the header names or
`MAX_SKEW` on one side, change the other and update both test suites. They
exist to keep the two planes byte-identical. The per-site derivation has the
same requirement between `worker/src/auth.ts` and `worker/scripts/site-secret.mjs`.

## Conventions (match the family exactly)

- **No namespace.** Classes are `BLT_Documents_<Thing>` in files
  `includes/class-blt-documents-<thing>.php` (admin classes in `admin/`).
- **ABSPATH guard** `if ( ! defined( 'ABSPATH' ) ) { exit; }` at the top of
  every PHP file; `@package Blt_Documents` docblock.
- **PHP 7.4 floor.** No `match`, enums, named arguments, constructor promotion,
  union types, or `str_contains`/`str_starts_with`. CI lints on 7.4, 8.1 and 8.3.
- **Constants** `BLT_DOCUMENTS_VERSION|FILE|DIR|URL|BASENAME|REST_NS`. The
  version literal lives in the header **and** the constant. CI keeps them in
  sync; never hand-edit only one.
- **Autoloader** — computed prefix autoloader in `blt-documents.php` (probes
  `includes/` then `admin/`). Add a class by creating its file; no manifest.
- **Options** — one array option `blt_documents_settings` (+ scalar
  `blt_documents_db_version`, the per-site setup marker `blt_documents_setup`
  and the import map `blt_documents_wpfd_map`). Never `register_setting`; settings are
  hand-sanitized in `BLT_Documents_Settings::save()`. A missing `worker_url`,
  `max_upload_mb` or an unusable `link_base` keeps the stored value.
- **Custom tables** — `{prefix}blt_documents_folders|files|versions`, created via
  `dbDelta` in `BLT_Documents_Schema` and gated on the stored schema version
  (`1.1.0`). `maybe_upgrade` re-runs on `init`, so file-copy updates still
  migrate. An advisory lock serializes upgrades, and slugs are backfilled.
- **Direct queries** — interpolate only the table name; bind every value via
  `$wpdb->prepare` with `%d/%s`; whitelist any dynamic `ORDER BY`; annotate with
  the `phpcs:ignore WordPress.DB.*` comments.
- **Slugs** — a folder's slug is unique among its siblings. A file's slug is
  unique across the current slugs of all rows, trashed ones included. There is no
  slug history: changing a file's slug breaks its old link (no redirect) and
  releases the old slug, which another document can then take. Changing a title
  does not change a file's slug, and renaming a folder does not change its slug.
- **Secrets** — the Worker secret and the R2 Secret Access Key are encrypted at rest
  (`BLT_Documents_Crypto`: libsodium → OpenSSL AES-GCM → tagged base64
  fallback; the key is derived from the WordPress auth salts and never stored).
  A blank submitted secret preserves the stored value.
- **Admin** — singleton `BLT_Documents_Admin`, menu at position 81, capability
  `blt_manage_documents`, assets enqueued only on the plugin's own screens,
  vanilla JS (no jQuery), PRG form handling on `admin_init`, camelCase localized
  global `bltDocuments`.
- **Front end** — share links are served by `BLT_Documents_Links` on
  `parse_request`, not by a theme template. The `[blt_documents]` and
  `[blt_document]` shortcodes return escaped strings, concatenated without
  newlines so `wpautop` cannot inject markup (`BLT_Documents_Render_Views`; no
  output buffering). They register their CSS/JS and enqueue it only when rendered, and use
  self-contained `.blt-doc-*` CSS (no ACSS or utility-class dependency). Every
  download link is a real `<a>` to the share link, so it works without JS.
- **Escaping** — `esc_html`/`esc_attr`/`esc_url` at output; `esc_url_raw` for
  storage; `wp_kses_post` for pre-built markup.
- **i18n** — text domain `blt-documents`; every user string wrapped.
- **Shared family kit** — `includes/blt-family/**`, `assets/css/blt-design-system.css`
  and `DESIGN.md` are byte-identical across BLT plugins. Do not edit them here.
- **Updates** — GitHub releases via the vendored plugin-update-checker
  (`includes/lib/`), restricted to the CI-built zip asset.

## Roles & capabilities

Capabilities (`BLT_Documents_Roles`):

- `blt_manage_documents` — manage folders, files, versions and settings.
  Administrators by default.
- `blt_view_document_history` — see and open prior (non-current) versions where
  a document's history setting is `restricted`. Administrators and the
  **Board Member** role.
- The **Board Member** role is read-only on the site (`read` plus
  `blt_view_document_history`). It is created on activation.

Access to documents is a separate model (`BLT_Documents_Access`).

**Permission locks.** On multisite, "logged in" means a member of the site (or a
manager, which includes super admins), not any account on the network. Each folder and each document has an access level:
`inherit` (the default for documents and sub-folders), `public`, `logged_in`, or
`roles` (with a list of role slugs). A document's effective level is its own
level if it is not `inherit`, otherwise the nearest ancestor folder that sets
one, otherwise `public`.

- Managers (`blt_manage_documents`) always pass a lock.
- A **draft** is visible to managers only. A visitor gets the same `404` as for
  a document that does not exist.
- A **trashed** document is never served, to anyone.
- If a folder chain is broken (it points at a missing folder or loops), the
  level resolves to managers only. The access code fails closed on purpose.
- A row whose stored level is not recognized is also treated as managers only.

**Previous versions.** Each document has a history setting: `default`, which
uses the site setting `history_access_default`, `restricted`, or `viewers`.

- `restricted` — the viewer needs `blt_view_document_history`.
- `viewers` — anyone who may view the document may also open its prior versions.

The current version is served to any visitor the lock allows. A request for a
version other than the current one needs the history rule above. Requests for
versions the visitor may not open get the same refusal whether or not the
version exists.

**Refusals.** `404` for missing, trashed, or draft-to-a-non-manager. `401` for
a logged-out visitor who would need to log in (the static link redirects to
`wp_login_url()`). `403` for a logged-in visitor who may not open the item.
Storage failures return `502`, and only managers see the underlying message.

Every response that carries a file sends `X-Robots-Tag: noindex, nofollow`,
`Cache-Control: private, no-store`, `X-Content-Type-Options: nosniff` and
`Referrer-Policy: no-referrer`. Inline PDFs (opt-in via `pdf_inline`) are sent
with `Content-Security-Policy: frame-ancestors 'self'`.

## Repository layout

```
blt-documents.php                      Main file: header, constants, PUC, autoloader, boot
includes/                              Control-plane classes
  class-blt-documents-access.php       Permission locks and history rules (pure decide())
  class-blt-documents-links.php        Share-link URLs, rewrite rules, front controller
  class-blt-documents-delivery.php     Single path from a request to a file's bytes
  class-blt-documents-files.php        Files repository (slugs, status, current version)
  class-blt-documents-folders.php      Folders repository (nested tree, paths, access)
  class-blt-documents-versions.php     Version rows
  class-blt-documents-uploader.php     Upload validation and version storage
  class-blt-documents-storage.php      Picks R2 or Worker; keys, streaming, temp files
  class-blt-documents-r2-client.php    Direct R2 calls (put/get/health)
  class-blt-documents-s3-signer.php    AWS SigV4 (pure; botocore vector in tests)
  class-blt-documents-worker-client.php  Signed Worker calls (put/get, health)
  class-blt-documents-signer.php       HMAC request signer
  class-blt-documents-schema.php       Tables, schema upgrade, slug backfill
  class-blt-documents-settings.php     Single settings option
  class-blt-documents-crypto.php       At-rest encryption of the storage secrets
  class-blt-documents-rest.php         Legacy download route and robots.txt rules
  class-blt-documents-render.php       Shortcodes and front-end assets
  class-blt-documents-render-views.php   Front-end markup
  class-blt-documents-roles.php        Capabilities and the Board Member role
  class-blt-documents-migrator.php     WP File Download import (WP-CLI)
  class-blt-documents-activator.php    Activation and deactivation
  blt-family/                          Shared BLT family kit (do not edit here)
  lib/                                 Vendored plugin-update-checker (ships in the zip)
admin/                                 Admin controller, views and admin assets
assets/                                Front-end CSS/JS, family CSS and images
languages/                             Translation files; the .pot is generated into the zip, not committed
worker/                                TypeScript Cloudflare Worker (R2 + HMAC), NOT in the plugin zip
  src/index.ts, src/auth.ts            Endpoints; signing, derivation and key checks
  test/                                Known-vector auth tests and request-level tests
  scripts/site-secret.mjs              Derives a site's secret
  DEPLOY.md                            Deployment runbook
tests/                                 PHPUnit (no-WordPress bootstrap + pure-logic tests)
.github/workflows/ci.yml               Checks on pull requests and branches
.github/workflows/release.yml          Checks, version bump, zip and GitHub Release on main
.github/scripts/build-zip.sh           Builds and verifies the distribution zip
.github/scripts/bump-version.php       Semver bump from commit markers
tasks/todo.md                          Phase record and follow-ups
```

## Packaging

- The distributed zip is a single top-level `blt-documents/` folder with
  `blt-documents.php` at its root. `build-zip.sh` takes the file set from
  `.distignore`, which excludes `/worker`, `/tests`, `/tasks`, `/vendor`, the
  Composer files and the Markdown docs. `readme.txt` ships. The vendored PUC
  under `includes/lib/` **must** ship.
- If WP-CLI is on the PATH, `build-zip.sh` generates `languages/blt-documents.pot`
  into the build tree. The release job installs WP-CLI.
- The zip is verified before anything is released: the main file, the PUC and
  the family bootstrap must be present, nothing may sit outside the
  `blt-documents/` folder, and no dev directory or `composer.lock` may leak in.
- Version bump + release is CI-only (`.github/workflows/release.yml`). Commit
  messages containing `#minor` or `#major` set the bump level; otherwise the bump
  is a patch. Do not hand-edit the version in the header, the constant or the
  `Stable tag:` line in `readme.txt`.

## Testing

- PHP: `vendor/bin/phpunit` (`composer test` runs the same suite). The suite
  is pure-logic and needs no WordPress: `tests/bootstrap.php` shims the small
  surface used.
- Lint: `vendor/bin/phpcs` (`composer phpcs`) with the WordPress-Extra ruleset in
  `phpcs.xml.dist`. Also `php -l <file>` on each changed PHP file.
- Worker: `cd worker && npm run typecheck && npm test`. `npm test` runs the
  known-vector auth tests and the request-level handler tests against an
  in-memory R2 fake.

## Non-goals

These are out of scope and should stay out unless a real need appears:

- per-file passwords and password-protected downloads;
- expiration dates on documents or links;
- hit counters or download statistics in the plugin;
- tags or multiple categories per document;
- a built-in previewer. PDFs can optionally open inline in the browser
  (`pdf_inline`), but there is no in-page viewer.

Single-use or expiring download tokens and a download audit log are not
non-goals; they are listed as follow-ups in `tasks/todo.md`.
