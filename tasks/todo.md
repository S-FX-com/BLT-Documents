# BLT Documents — Build Plan & Status

Phased plan for the build. Phases 1–6 made up v1.0 and v1.1. Phase 7 is the
production feature set released as 1.2.0. This file is the working record and
the backlog for follow-ups.

## Phase 1 — Foundation ✅
- [x] Main plugin file: header, constants, computed autoloader, PUC wiring.
- [x] Activation/deactivation; roles + Board Member; capabilities.
- [x] Custom tables (`folders`, `files`, `versions`) via `dbDelta` with a
      schema-version gate and idempotent `maybe_upgrade`.
- [x] Settings (single option), crypto (AEAD at-rest secret), HMAC signer.

## Phase 2 — Admin ✅
- [x] Menu and documents screen with folders and file list.
- [x] Add / Edit / Replace (versioning) / soft-delete flows (PRG + nonces).
- [x] Version history view (capability-gated, scoped downloads).
- [x] Settings screen + Test Connection (AJAX).
- [x] Copy-to-clipboard shortcode generator.

## Phase 3 — Worker + R2 ✅
- [x] TypeScript Worker: `/v1/health`, `/v1/get`, `/v1/put`.
- [x] HMAC + freshness + control-op binding; safe-key validation.
- [x] R2 streaming download; integrity-checked upload (`sha256`).
- [x] `wrangler.toml`, package/tsconfig, known-vector tests, `DEPLOY.md`.

## Phase 4 — Front end ✅
- [x] `[blt_documents]` shortcode with a responsive table.
- [x] Self-contained `.blt-doc-*` CSS; progressive-enhancement JS.
- [x] Download route for the current version (the REST route stays for admin history links; share links became the main path in Phase 7).

## Phase 5 — Migration ✅
- [x] `wp blt-documents migrate-wpfd [--dry-run]` importer.
- [x] WPFD categories → folders; password and expiry files imported as drafts and reported.

## Phase 6 — Packaging ✅
- [x] `phpcs.xml.dist`, `phpunit.xml.dist`, `composer.json`.
- [x] `.distignore` (excludes `/worker`), `readme.txt`, `uninstall.php` (opt-in).
- [x] Release workflow + `bump-version.php`.
- [x] PHP + Worker test suites.

## Phase 7 — Production feature set (1.2.0) ✅
- [x] Static share links: `/{base}/{slug}/` (current version) and
      `/{base}/{slug}/v/{n}/` (specific version), with `?blt_doc=` / `&blt_v=`
      on plain permalinks. Served on `parse_request`. Link base is a setting.
- [x] Permission locks per folder and per document (inherit / public /
      logged-in / specific roles), resolved file → folder chain → public.
      Managers always pass; drafts are manager-only; trashed is never served.
      Broken or looping folder chains fail closed.
- [x] Previous versions per document (default / restricted / viewers) with a
      site default.
- [x] Display: `[blt_documents]` views table, list, cards, tree; `[blt_document]`
      views button, link, card, row.
- [x] Nested folders; renaming a folder keeps its slug.
- [x] Schema 1.1.0 with automatic upgrade and slug backfill.
- [x] Settings: `link_base`, `pdf_inline`, `history_access_default`.
- [x] R2 keys `v{n}-{sha12}.{ext}`; uploads streamed from disk.
- [x] Fixed the 1.1.0 front-end download fatal (`wp_tempnam()` is admin-only).
- [x] Worker: per-site derived secrets, `{site}/` prefix isolation,
      `REQUIRE_SITE_KEYS`, `SITE_KEY_EPOCHS`, write-once objects (409 on
      overwrite), SHA-256 required on put, health check reads the bucket.
      Request-signing wire format unchanged.
- [x] CI: `ci.yml` on pull requests and branches (PHP 7.4/8.1/8.3 lint and
      PHPUnit, phpcs, Worker typecheck and tests, zip build). `release.yml` on
      every push to `main`: checks, version bump from commits since the last
      tag, zip build and verification with a generated `.pot`, atomic push of
      commit and tag, GitHub Release.
- [x] Documentation: `CLAUDE.md`, `AGENTS.md`, `README.md`, `readme.txt`.

## Follow-ups / v2 candidates
- [ ] Optional single-use download tokens (KV nonce store) for stricter replay
      protection beyond the ±300s window.
- [ ] Gutenberg block and Bricks element wrappers for the `[blt_documents]` and
      `[blt_document]` shortcodes.
- [ ] Download audit log, built on the `blt_documents_download` action that
      `BLT_Documents_Delivery::send()` fires before streaming.
- [ ] Folder reordering UI (drag-and-drop `sort_order`).
- [ ] Bulk actions in the file list.
- [ ] Revisit v1 non-goals only if a real need appears (passwords, expiry,
      counters, tags, preview).

## Closed since v1.1
- [x] Multi-tenant Worker auth. Implemented as per-site derived HMAC secrets
      with `SITE_KEY_EPOCHS` and `REQUIRE_SITE_KEYS`. No D1 hash lookup.
- [x] `.pot` generation in CI. Done by `.github/scripts/build-zip.sh` when WP-CLI
      is on the PATH, which the release job provides.
