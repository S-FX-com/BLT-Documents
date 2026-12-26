# BLT Documents

Secure, versioned document delivery for governance boards.

Documents are organized in folders. Each document has a share link that always
serves its current version, and its earlier versions are kept. Each site keeps
its files in **its own private Cloudflare R2 bucket**.
Permission locks decide who may open a document, at the folder or document
level. No file has a public URL. Share links send `noindex` headers, which keeps
document contents out of search indexes, and are disallowed in robots.txt (on a
multisite network with subdirectories only the main site has one). A link
published elsewhere can still be listed as a bare URL.

- **Control plane:** this WordPress plugin (PHP). It checks every request and
  streams files through WordPress.
- **Storage plane:** a private Cloudflare R2 bucket that the site owner creates.
- **Optional:** [`worker/`](worker/), a TypeScript Cloudflare Worker that can
  sit between the two. See [Connecting through a Worker](#connecting-through-a-worker).

## Quick start

1. **Create a bucket.** In the Cloudflare dashboard open **R2** and create a
   bucket for the site. Leave public access off: no custom domain, no r2.dev
   address.
2. **Create its API token.** In **R2**, under API tokens, choose **Manage** and
   create an **Account API token** with **Object Read & Write**, applied to that
   bucket only. (A User token stops working when that person leaves the account.)
3. **Connect the site.** In **BLT Documents → Settings**, keep **Your own R2
   bucket** and enter the **Account ID**, **Bucket name**, **Access Key ID** and
   **Secret Access Key**. Save, then click **Test Connection**.
   **Max upload size (MB)** defaults to 50 and accepts up to 500; PHP's own
   upload limits apply too.
4. **Add documents.** Create folders, upload documents, and set their permission
   locks.
5. **Share.** Copy a document's share link, or place a shortcode on a page:

   ```
   [blt_documents folder="governing-documents" view="table"]
   [blt_document slug="bylaws" view="button" label="Download the bylaws"]
   ```

Share links look like `/doc/bylaws/` (current version) and `/doc/bylaws/v/3/`
(version 3, for viewers who may open it). The base `doc` can be changed in the
settings. With plain permalinks the links are `/?blt_doc=bylaws` and
`/?blt_doc=bylaws&blt_v=3`; robots.txt disallows that form too, where the site has a
robots.txt of its own.

Changing the base, or a document's link name, stops the previously shared links
from working; there is no redirect. Choose both before sharing links.

## What the bucket token can do

The token saved on a site can read, replace and delete every object in the
buckets it is scoped to. The plugin never deletes and never replaces a stored
version, but someone who takes over the site or obtains its keys could. So:

- give every site **its own bucket**, and scope its token to that bucket only;
- if a token may have leaked, delete it in Cloudflare and create a new one.

The secret is encrypted in the database with a key derived from the site's
WordPress salts. After changing the salts, or moving the database to a site
with other salts, enter it again.

## Connecting through a Worker

Choose **A BLT Documents Worker** in Settings when someone else holds the bucket
and should not hand out R2 keys. A site's Worker secret can only read and add
files under that site's own prefix; it cannot replace or delete anything.

1. **Deploy the Worker.** Follow [`worker/DEPLOY.md`](worker/DEPLOY.md): create
   the private R2 bucket and set the master `WORKER_SECRET`.
2. **Mint a secret for each site.** Copy the site's **Site ID** from
   **BLT Documents → Settings**, then in `worker/` run:

   ```sh
   npm run --silent site-secret -- <site-id>
   ```

   The master secret is read from a prompt or stdin, never from the command line.
3. **Configure the site** with the Worker URL (base URL, no path) and the derived
   secret, then click **Test Connection**. Uploads must stay below the
   request-body cap of the Cloudflare zone serving the Worker: 100 MB on Free and
   Pro, 200 MB on Business, higher on Enterprise (see
   [Upload size limit](worker/DEPLOY.md#upload-size-limit)).

A site already set up with a Worker stays on it. To move it to direct R2, create
a token for **the same bucket** and switch in Settings; no file has to move.
Moving to a different bucket means copying the objects there first, with their
names unchanged.

## Upgrading from 1.1

In 1.1 every site stored the master `WORKER_SECRET`. The committed
`worker/wrangler.toml` now sets `REQUIRE_SITE_KEYS = "true"`, so deploying it as
it stands makes every such site fail all downloads and uploads with HTTP 401
until it has its own secret. Upgrade in this order:

1. List the **Site ID** of every site that uses the Worker (**BLT Documents →
   Settings**).
2. In `worker/wrangler.toml`, set `REQUIRE_SITE_KEYS = "false"`, then run
   `npm install` and `npm run deploy` in `worker/`. Both the master secret and
   derived secrets are accepted.
3. Update the plugin on each site.
4. For each site, run `npm run --silent site-secret -- <site-id>`, paste the
   result into **Worker Secret**, save, and click **Test Connection**.
5. When every site has its own secret, set `REQUIRE_SITE_KEYS = "true"` and run
   `npm run deploy` again. Any site still holding the master now gets 401. Click
   **Test Connection** on each site to confirm.

6. Rotate `WORKER_SECRET` and give every site a secret derived from the new
   one. Every 1.1 site stored the old master, which can derive any site's
   secret until it is changed. See "Secret rotation" in
   [`worker/DEPLOY.md`](worker/DEPLOY.md); it has no overlap period.

A single-site deployment that keeps using the master leaves
`REQUIRE_SITE_KEYS = "false"`.

## Shortcodes

| Shortcode | Attribute | Values | Default |
|-----------|-----------|--------|---------|
| `[blt_documents]` | `folder` | Folder slug, `parent/child` path, or id | All documents |
| | `view` | `table`, `list`, `cards`, `tree` | `table` |
| | `type` | A file type label, e.g. `Minutes` | All types |
| | `subfolders` | `no`, `yes` (`tree` always includes them) | `no` |
| | `orderby` | `updated_at`, `title`, `sort_order`, `file_type` | `updated_at` |
| | `order` | `ASC`, `DESC` | `DESC` |
| | `limit` | A number, at most 500 (larger values are cut to 500) | `50`; `500` for `tree` |
| | `versions` | `auto`, `show`, `hide` | `auto` |
| | `locked` | `hide`, `show` | `hide` |
| | `search` | `no`, `yes` | `no` |
| `[blt_document]` | `id` or `slug` | A document id, or its slug | None (required) |
| | `view` | `button`, `link`, `card`, `row` | `button` |
| | `label` | Link text | Set by the view |
| | `versions` | `auto`, `show`, `hide` | `auto` |

- Every download link is a real `<a>` element to the document's share link. It
  works without JavaScript.
- `locked="hide"` (the default) leaves out documents the viewer may not open.
  `locked="show"` lists them with a lock indicator, a login link for logged-out
  visitors, or a plain "restricted" label for logged-in ones.
- `versions="auto"` shows a "Previous versions" list only to viewers who may
  open prior versions, and only when there are some. `view="link"` shows the
  list only with `versions="show"`. `show` never bypasses the history
  permission.

## Access model

Each folder and each document has a permission lock. A document uses its own
lock if it sets one; otherwise it uses the nearest folder that sets one;
otherwise it is public.

| Lock | Who may open the current version |
|------|----------------------------------|
| Inherit from folder | Whatever the nearest folder above sets, or public if none does |
| Public | Anyone, including logged-out visitors |
| Logged-in users | Any logged-in user of this site (on multisite: its members and super admins) |
| Specific roles | Logged-in users who hold one of the chosen roles |

These always apply on top of the lock:

- Document managers (`blt_manage_documents`) pass every lock and can open
  drafts. Earlier versions of a restricted document still need
  `blt_view_document_history` (administrators hold both).
- Drafts are visible to managers only.
- Trashed documents are not served to anyone.

Earlier versions of a document follow the document's **previous versions**
setting:

| Setting | Who may open earlier versions |
|---------|-------------------------------|
| Default | Uses the site setting, which is `restricted` unless changed |
| Restricted | Users with `blt_view_document_history` |
| Viewers | Anyone who may open the document |

### Roles

| Capability | Default holders | Allows |
|------------|-----------------|--------|
| `blt_manage_documents` | Administrators | Manage folders, documents, versions and settings |
| `blt_view_document_history` | Administrators, **Board Member** | Open earlier versions when the setting is restricted |

The **Board Member** role is created on activation. It is read-only on the site
and can open earlier versions.

## Development

```sh
composer install
vendor/bin/phpcs        # WordPress-Extra ruleset
vendor/bin/phpunit      # PHP pure-logic tests (signer, crypto, access, delivery, ...)
php -l path/to/file.php

cd worker
npm ci
npm run typecheck
npm test                # auth known-vector and request-handler tests
```

See [`CLAUDE.md`](CLAUDE.md) for architecture and house conventions, and
[`AGENTS.md`](AGENTS.md) for the security invariants and the pre-commit checklist.

## Release process

Every push to `main` runs the PHP and Worker checks, then bumps the version from
the commits since the last release (`#minor` or `#major` in a commit message
raises the level, and otherwise it is a patch). It then builds and verifies the
distribution zip, pushes the version commit and tag together, and publishes a
GitHub Release with the zip, which installed sites update from.

## Migrating from WP File Download

```sh
wp blt-documents migrate-wpfd --dry-run
wp blt-documents migrate-wpfd
```

The command creates a folder for each WPFD category (without nesting; an
existing folder with the same slug is reused). **On its own it imports no
files**, because WPFD's file storage differs between versions. Files are imported
only when a `blt_documents_wpfd_files` filter supplies them, for example from a
small site-specific plugin:

```php
add_filter( 'blt_documents_wpfd_files', function ( $files ) {
	$files[] = array(
		'title'     => 'Bylaws',
		'filename'  => 'bylaws.pdf',
		'path'      => '/absolute/path/to/bylaws.pdf',
		'category'  => 12,      // WPFD category (term) id.
		'file_type' => 'Bylaws',
		'password'  => false,   // True if WPFD protected it with a password.
		'expires'   => false,   // True if it had an expiry date.
	);
	return $files;
} );
```

Each supplied file is imported as version 1. Check the document count in the
command's output before retiring WPFD.

WPFD access restrictions are **not** imported. New folders have no permission
lock, and imported files are published and inherit from their folder, so they are
**public** unless a lock applies. Set folder locks first (run the command once to
create the folders, lock them, then supply the files), or lock them immediately
afterwards. Files flagged `password` or `expires` are imported as drafts and
reported, because those features are not supported.

Running the command again skips entries that were already imported. Give an entry
an `id` in the filter to keep that match stable if its title or path changes.

## License

GPL-2.0-or-later.
