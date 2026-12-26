# AGENTS.md — BLT Documents

Operational checklist for changes to this repository. Read `CLAUDE.md` first for
the full architecture and conventions; this file lists the invariants and the
pre-commit steps.

## Ground rules

- Match the BLT family house style exactly (no namespace, `BLT_Documents_*`
  classes, `class-blt-documents-<thing>.php` files, ABSPATH guard,
  `@package Blt_Documents`). Do not introduce jQuery, a JS framework, a Worker
  router library, or ACSS/utility-class CSS dependencies.
- The plugin has **zero runtime Composer dependencies**. `composer.json` is
  dev-tooling only. `plugin-update-checker` is vendored in `includes/lib/`.
- PHP 7.4 is the floor. CI lints on 7.4, 8.1 and 8.3.
- Secrets are encrypted at rest and never logged. The Worker secret a site
  stores is that site's **derived** secret; the Worker's master secret must
  never be placed in a site.
- Do not edit `includes/blt-family/**`, `includes/lib/**`,
  `assets/css/blt-design-system.css` or `DESIGN.md`. They are shared or
  vendored and must stay byte-identical across BLT plugins.

## The signing contract is load-bearing

`includes/class-blt-documents-signer.php` (PHP) and `worker/src/auth.ts` (TS)
must agree byte-for-byte. If you touch the canonical signed string
(`"{ts}.{control_b64}"`), the control shape, the header names, or `MAX_SKEW`
(300), update **both sides and both test suites** (`tests/test-signer.php`,
`worker/test/auth.test.ts`). The per-site derivation is shared the same way
between `worker/src/auth.ts` and `worker/scripts/site-secret.mjs`
(`worker/test/handlers.test.ts` checks the known vector against both).

## Security invariants (do not regress)

- **Files have no public URL.** Only WordPress reads R2: with the site's own R2 token
  (SigV4), or through the Worker with the site's derived secret. The R2 key, the Worker URL
  and the signature never reach the browser, and no response carries them.
- **One delivery path.** Every byte is streamed by `BLT_Documents_Delivery::send()`
  after `BLT_Documents_Delivery::resolve()` has decided access. The share-link
  front controller, the legacy REST route and any future route must go through
  these two methods. Do not call `BLT_Documents_Storage::get_object_to_file()`
  from anywhere else.
- **Permission locks apply to every path.** A document's effective level
  (its own, else the nearest ancestor folder's, else public) is checked in
  `resolve()` for the share link and the REST route alike. Shortcode listings
  must run rows through `BLT_Documents_Access::filter_viewable()` (or call
  `user_can_view()`) before rendering them; `locked="hide"` is the default.
- **Managers pass a lock; nobody else does by default.** Drafts are served only
  to `blt_manage_documents`; a visitor gets the same `404` as for a document that
  does not exist. Trashed documents are never served.
- **Fail closed.** A broken or looping folder chain, or an unrecognized stored
  level, resolves to managers only. Never fall back to public when a lookup fails.
- **History needs its own rule.** A version other than the current one needs
  `blt_view_document_history` (a `restricted` document, the default), or the
  document's previous-versions setting must be `viewers`, which opens prior
  versions to anyone who may view the document. Requests for versions the visitor
  may not open get the same refusal whether or not the version exists.
- **Share links are stable but not indexable.** `/{base}/{slug}/` and
  `/{base}/{slug}/v/{n}/` name a document, not a file, and stay the same when
  the file is replaced or retitled. Changing the base or a file's slug breaks old
  links (no redirect), and a released slug can be reused by another document. Every response sends `X-Robots-Tag: noindex, nofollow`,
  `Cache-Control: private, no-store` and `Referrer-Policy: no-referrer`.
  `robots.txt` disallows `/{base}/` and `/wp-json/blt-documents/v1/` (only the
  main site has one on a subdirectory multisite).
- **R2 objects are write-once.** Both storage modes put with `If-None-Match: *`.
  An identical retry succeeds; a different body at an existing key is refused
  (the Worker returns `409`). In direct mode this is the plugin's discipline
  only: the site's R2 token could overwrite or delete. New versions get new keys
  (`v{n}-{sha12}.{ext}`). The plugin never overwrites an object. Direct
  bucket access (dashboard, S3 tokens) is outside this guarantee.
- **Integrity is checked on write.** Every put carries the file's SHA-256 (the
  Worker requires it; direct mode signs it as the payload hash) and R2 rejects
  bytes that do not match it.
- **No shipped storage.** The plugin has no default account, bucket, Worker URL
  or key. Each site configures its own.
- **The R2 endpoint host is built only from validated values** (32-hex account
  ID, listed jurisdiction). Do not let free text into it: the site's keys sign
  requests sent there.
- **Nothing is destroyed through the admin flow.** "Remove" trashes the file
  record, and version rows and R2 objects are kept. A file row is hard-deleted
  only to roll back a first upload that failed. A folder row can be deleted when
  it has no subfolders. The opt-in uninstall purge drops the tables and never
  touches R2.
- **Storage errors stay private.** Visitors get a generic `502`. Only managers
  see the underlying message.

## Before committing

- `vendor/bin/phpcs` — must pass the WordPress-Extra ruleset with 0 errors and 0
  warnings for any file you touched (`composer phpcs` runs the same).
- `vendor/bin/phpunit` — PHP pure-logic tests (`composer test` runs the same).
- `php -l` on every changed PHP file.
- `cd worker && npm run typecheck && npm test` — Worker types, auth vectors and
  handler tests.
- Keep the version string identical in the header and `BLT_DOCUMENTS_VERSION`.
  Do not bump it by hand; CI does. `Stable tag:` in `readme.txt` is CI-owned too.
- Schema changes: bump `BLT_Documents_Schema::DB_VERSION`, update `dbDelta`
  definitions, and make sure the upgrade path runs from the previous version.

## Branch / release

- Develop on the designated feature branch; never push to `main` directly.
- Releases are CI-only. Every push to `main` runs the checks and, if there are new
  commits since the last tag, bumps the version and publishes the release.
- `#minor` / `#major` in a commit message sets the bump level; otherwise the
  bump is a patch. The bump covers every commit since the last release tag.
