=== BLT Documents ===
Contributors: sfxcom
Tags: documents, downloads, versioning, cloudflare, r2
Requires at least: 6.0
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.2.1
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Secure, versioned document delivery for governance boards. Files stay in your own private Cloudflare R2 bucket.

== Description ==

BLT Documents publishes the controlling documents of a governance board
(bylaws, rules and regulations, minutes, policies, deeds). Documents are kept in
folders. Each document has a share link that always serves its current version,
and an admin can replace the file at any time. Earlier versions are kept.

* **Share links.** Every document has a stable link, such as /doc/bylaws/, that
  always serves the current version. A link to a specific version, such as
  /doc/bylaws/v/3/, is available to the visitors allowed to open it. The link
  base can be changed in the settings.
* **Permission locks.** Set access per folder and per document: inherit, public,
  logged-in users, or specific roles. A document uses its own lock, or else the
  nearest folder's, or else is public. Drafts are visible to managers only.
  Trashed documents are never served.
* **Previous versions.** Choose for each document whether earlier versions are
  restricted to the history role, or open to anyone who can open the document.
  The site default applies to documents set to default.
* **Display options.** Show documents with the shortcode as a table, a list,
  cards or a folder tree, and show a single document as a button, a link, a card
  or a table row. Folders can be nested. Links are real HTML links and work
  without JavaScript.
* **Private storage.** Files are stored in your own private Cloudflare R2 bucket
  with no public access. You enter the bucket and its API token in the plugin's
  settings. The browser talks only to WordPress.
* **Noindex.** Document responses send `noindex, nofollow` and the share-link
  paths are disallowed in robots.txt where the site has one (see the FAQ for
  multisite).
* **Migration.** A WP-CLI command creates folders from WP File Download
  categories. It imports files only when a `blt_documents_wpfd_files` filter
  supplies the list.

= Roles =

* **Manage documents** (`blt_manage_documents`): upload, replace and organize
  documents and folders, set permission locks, and change settings.
  Administrators by default.
* **View document history** (`blt_view_document_history`): open earlier versions
  of documents whose previous-versions setting is restricted. Administrators and
  the **Board Member** role.
* Everyone else sees the documents their permission lock allows, and the
  current version of each one.

= Architecture =

WordPress plugin + your Cloudflare R2 bucket. The plugin signs each request to
R2 with the bucket's API token. Instead, a site can connect through the optional
BLT Documents Worker, whose source and setup runbook are in the GitHub
repository, not in the plugin zip:
https://github.com/S-FX-com/BLT-Documents/blob/main/worker/DEPLOY.md

= External service =

The plugin sends uploaded documents to Cloudflare R2 (at
`<account-id>.r2.cloudflarestorage.com`, using your account) and fetches them
from there, or from the Worker address you enter. Nothing is stored or fetched
until you configure one. See https://www.cloudflare.com/terms/ and
https://www.cloudflare.com/privacypolicy/

== Installation ==

1. Install and activate the plugin.
2. In the Cloudflare dashboard, open R2 and create a bucket for this site. Leave
   public access off.
3. In R2, under API tokens, create an **Account API token** with **Object Read &
   Write**, applied to that bucket only. A User token stops working when that
   person leaves the account.
4. In **BLT Documents → Settings**, enter the Account ID, Bucket name, Access Key
   ID and Secret Access Key, save, and click **Test Connection**.
5. Create a folder, add documents, and copy a document's share link, or place
   `[blt_documents folder="..."]` or `[blt_document slug="..."]` on a page.

If someone else runs a BLT Documents Worker for you, choose **A BLT Documents
Worker** in Settings and enter the Worker URL and secret they give you.

== Frequently Asked Questions ==

= Where are the files stored? =

In a private Cloudflare R2 bucket with no public access. The plugin does not
expose a file URL. Documents are served through WordPress share links, which
apply the permission locks on every request.

= Do I need to deploy a Cloudflare Worker? =

No. Create a bucket and its API token and enter them in Settings. The token can
read, replace and delete objects in its bucket, so give each site its own bucket
and scope the token to it.

= Can I move to another bucket? =

Copy the objects to the new bucket with their names unchanged, then change the
settings. Sites already on a Worker can switch to direct access to the same
bucket without copying anything.

= Can search engines index the documents? =

Document contents are kept out of search indexes by `noindex, nofollow` headers
and by robots.txt. A share link published elsewhere may still be listed as a bare
URL, including the document's link name. On a multisite network with
subdirectories only the main site has a robots.txt, so other sites rely on the
headers alone. A public document's share link can be opened by anyone who has
it, so do not treat a link as secret.

= Are old versions ever deleted? =

The plugin never deletes stored versions. Replacing a file adds a new version and
keeps the old one. Removing a document moves it to the trash, which keeps its
versions.

= Can I change the share-link address? =

Yes. Set the link base in the settings. The address must not be reserved by
WordPress (such as one starting with "wp-", or "feed" or "page"). The previous
base is kept when the new one is rejected.

Changing the base, or a document's link name, stops the previously shared links
from working; there is no redirect. Choose both before sharing links.

= Why does a document say "Document managers only"? =

The lock that applies to it (its own or a folder's) is "Specific roles" with no
role selected; or the document was restored from the trash after its folder was
deleted; or it refers to a folder that no longer exists, to a folder chain that
loops, or to a stored value the plugin does not recognize. Only managers can then
open it. Choose at least one role or another access level on the document or
folder that sets the lock. For a missing folder, you can also move the document
to a folder that exists.

== Changelog ==

= 1.3.0 =

* Each site can connect its own Cloudflare R2 bucket in Settings, with no Worker
  to deploy. New installs start this way. Sites already using a Worker stay on
  it.

= 1.2.1 =

* Multisite: the "Logged-in users" lock now admits only accounts of that site,
  not every account on the network.
* Share links: the edit screen no longer copies a wrong address for Greek and
  some Cyrillic link names.
* Share links: refuses a base that category addresses already use, and keeps a
  page's feed, embed, numbered and private subpage addresses working.
* Settings say why a share-link word was refused.
* Updates are only offered when a release carries the plugin zip.
* Upload screens show the real server limit on multisite.
* Upgrading a Worker from 1.1 now ends by replacing the old shared secret. See
  worker/DEPLOY.md.

= 1.2.0 =
* Static share links: /{base}/{slug}/ always serves the current version and
  /{base}/{slug}/v/{n}/ serves a specific one to the visitors allowed to open it.
  Plain permalinks use ?blt_doc=slug and &blt_v=n. The link base is configurable.
* Permission locks per folder and per document: inherit, public, logged-in users,
  or specific roles. Drafts are manager-only and trashed documents are not served.
* Previous versions per document (default, restricted, viewers) with a site
  default setting.
* Display: [blt_documents] views table, list, cards and tree; [blt_document]
  views button, link, card and row. Lists can hide or show documents the viewer
  may not open.
* Nested folders. Renaming a folder no longer changes its slug.
* Database schema 1.1.0 with an automatic upgrade. Slugs are backfilled, and a
  document that pointed at a deleted folder is moved to the top level.
* New settings: link base, inline PDF display, and the default for previous
  versions.
* Uploads are streamed from disk. Storage keys include a fragment of the file's
  SHA-256 (v{n}-{sha12}.{ext}).
* Fixed a fatal error on front-end and REST downloads in 1.1.0, which called an
  admin-only WordPress function.
* Worker: each site signs with its own derived secret and can reach only its own
  storage prefix. Sites can be re-keyed or disabled one at a time. Objects are
  write-once, uploads must carry a SHA-256, and the health check verifies the
  bucket binding. The request-signing format is unchanged, but upgrading needs
  operator action: see Upgrade Notice.
* Development: CI checks on pull requests, and the release workflow builds and
  verifies the zip and includes a translation template.

= 1.1.0 =
* Adopted the shared BLT family layer: the BLT brand in the admin menu and update
  screens, a once-a-day update check, the shared settings store, and the BLT
  admin design system.

= 1.0.1 =
* Version bump only. No functional changes from 1.0.0.

= 1.0.0 =
* Initial release: folders, files, version history, private R2 delivery via an
  HMAC-gated Cloudflare Worker, shortcode front-end, Board Member role, and a
  WP File Download migration command.

== Upgrade Notice ==

= 1.2.0 =
Do not deploy the new Worker as committed: it refuses the master secret that 1.1
sites use (HTTP 401). First deploy with REQUIRE_SITE_KEYS="false", give each site
its own secret, then set "true", then rotate the master. See "Upgrading from 1.1":
https://github.com/S-FX-com/BLT-Documents#upgrading-from-11
