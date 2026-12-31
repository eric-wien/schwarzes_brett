# Schwarzes Brett for Nextcloud

Schwarzes Brett is a shared notice board for Nextcloud. Authenticated users can
post notes for everyone on the server, including:

- a required title and an optional description;
- multiple categories;
- event dates, an all-day flag, and a location;
- a separate board display period (see below);
- an external HTTP(S) link and label;
- one JPEG, PNG, GIF, or WebP image up to 5 MB.

Notes are ordered by their last change, falling back to their creation time, so
an edited note returns to the top. Editing a note also resets its creation date,
which keeps the date it shows in step with its position.

The app also registers a Nextcloud Dashboard widget. It shows the five newest
notes with up to three lines of their description plus their link, and links to
the complete board. When Nextcloud Talk is available to the current user,
author names on the board, in note details, and in the widget link to Talk. A
link for another author opens a direct conversation with them.

The interface follows Nextcloud's design tokens, so the default, light, dark, and
both high-contrast themes are covered, and it is responsive from narrow phones up
to wide desktops. English and German (`de`, `de_DE`) are shipped.

## Tabs

The board has three tabs. **Drafts & scheduled** and **Archive** are hidden while
they are empty, so a board without dated notes shows a single tab.

| tab | holds |
| --- | --- |
| Board | published notes inside their display period |
| Drafts & scheduled | drafts, and notes whose start date still lies ahead |
| Archive | manually archived notes and notes whose end date has passed |

A note saved with **Save as draft** stays out of the board, the archive and the
Dashboard widget until it is published. Under **Show on board**, **Publish from**
and **Archive at** control the display period; both are optional and independent.
**Event dates & location** describe the event and never affect visibility:

| start | end | where the note is |
| --- | --- | --- |
| unset | unset | on the board forever |
| reached | unset or future | on the board |
| in the future | any | drafts & scheduled, until the start date is reached |
| any | in the past | archive |

Nothing is deleted when a note leaves the board. Event dates appear on cards and
in note details; scheduling dates stay in the editor. Existing display periods
are migrated to the scheduling fields on upgrade. A note can also be moved to
the archive immediately with **Archive note**. **Restore note** returns an archived note; for an ended note it also
removes the expired end bound. Saving edits to an archived note restores it
automatically. Cards outside the board carry a badge naming their state.

Notes open in a read-only detail view, from the card title or the card body, so a
clamped description can be read without opening the editor. A Dashboard widget
item links to `#note-<id>`, which the app resolves by opening that note directly.

## Permissions

Every authenticated user can read published notes and create notes. Drafts and
notes scheduled for future publication, including their images, are private to
their author and administrators. This also excludes non-author moderators. A
published note can only be changed or deleted by its author or a Nextcloud
administrator. Administrators have full access to every note so they can
moderate or remove content. Images are private app data and are only served
through an authenticated app route.

Authors can archive and restore their own notes. Configured moderators and
administrators can archive or restore any note visible to them; these
permissions are enforced by the API as well as by the interface.

An administrator can enable approval under **Administration settings →
Additional settings → Schwarzes Brett** and choose moderating users. While the
workflow is enabled, new and edited notes stay out of the board and Dashboard
until a moderator or administrator approves them. Pending submissions are
visible only to their author, configured moderators, and administrators;
future-scheduled submissions stay private until their publication time is reached.
Disabling approval approves waiting submissions without bypassing their schedule.

## Requirements

- Nextcloud 32, 33, or 34
- PHP 8.2 or newer
- PHP `fileinfo` extension (part of a standard Nextcloud installation)

There are no runtime Composer packages and no frontend build dependencies.
The committed JavaScript and CSS files are the assets served by Nextcloud.

The 1.0.0 release has been integration-tested with the official Apache images
for Nextcloud 33.0.7 (PHP 8.4) and Nextcloud 34.0.2 (PHP 8.5), using SQLite.
The 1.1.0 interface work was verified against Nextcloud 33.0.7 in the default,
light, dark, and high-contrast themes, and at viewport widths from 320 px up.

## Install from a checkout

Clone or copy this directory to:

```text
<nextcloud>/custom_apps/schwarzes_brett
```

The directory name must stay `schwarzes_brett`, then enable the app:

```sh
sudo -u www-data php occ app:enable schwarzes_brett
```

Nextcloud applies the database migration automatically. Open **Schwarzes Brett**
from the app navigation. The widget can be enabled and positioned from the
Dashboard's customize view.

## Development

The backend follows the standard Nextcloud AppFramework structure:

```text
appinfo/           metadata and routes
lib/Controller/    page, note, and image HTTP endpoints
lib/Db/            note entity and mapper
lib/Service/       validation, permissions, and image storage
lib/Dashboard/     dashboard widget (item API v1 plus custom rendering)
lib/Migration/     portable database schema
templates/         server-rendered application shell
js/ and css/       dependency-free frontend (main + dashboard bundles)
l10n/              translation bundles
```

The Dashboard widget deliberately implements only version 1 of the widget item
API. The Dashboard front-end takes over rendering for widgets that announce
version 2, which allows a title and one subtitle line per item - not enough for
the clamped description and the link. Version 1 keeps the items available to the
mobile and desktop clients while `js/dashboard.js` renders the web view.

Translations live in `l10n/<locale>.json` (server) and `l10n/<locale>.js`
(browser); both files must list the same keys. Plural keys use Nextcloud's
`_singular_::_plural_` form.

Run the dependency-free frontend scheduling tests with
`node --test tests/scheduling.cjs`.

Useful checks inside a Nextcloud installation:

```sh
find custom_apps/schwarzes_brett -name '*.php' -print0 | xargs -0 -n1 php -l
php occ app:list
```

Nextcloud 34 no longer ships the former `app:check-code` command. The
`tests/integration.sh` script exercises create, validation, update, list,
archive, restore, and delete behavior against a running instance:

```sh
SB_BASE_URL=http://127.0.0.1:8080 \
SB_USER=admin \
SB_PASSWORD=secret \
./tests/integration.sh
```

To also exercise draft isolation between ordinary users, provide a different
non-admin second account. The test then verifies listing, update, delete, and
image access as the non-author:

```sh
SB_BASE_URL=http://127.0.0.1:8080 \
SB_USER=author \
SB_PASSWORD=secret \
SB_OTHER_USER=another-user \
SB_OTHER_PASSWORD=other-secret \
./tests/integration.sh
```

`tests/moderation.sh` exercises the administrator, author, and configured
moderator roles, including settings authorization, draft takedown, pending
visibility, approval, manual archiving, reapproval after edits, and disabling
the workflow:

```sh
SB_BASE_URL=http://127.0.0.1:8080 \
SB_ADMIN_USER=admin \
SB_ADMIN_PASSWORD=admin-secret \
SB_AUTHOR_USER=author \
SB_AUTHOR_PASSWORD=author-secret \
SB_MODERATOR_USER=moderator \
SB_MODERATOR_PASSWORD=moderator-secret \
./tests/moderation.sh
```

With the same three account variables, run `bash tests/scheduled-privacy.sh` to
check scheduling privacy for ordinary users and moderators, including images,
mutations, approved/archived notes, and visibility after publication time.
These scripts temporarily change moderation settings; use a test instance.

For a production release, package the directory without development-only files
such as `.git`, and keep the built `js/` and `css/` assets in the archive.
`make appstore` creates the correctly structured archive. Maintainer setup and
release steps are documented in [docs/PUBLISHING.md](docs/PUBLISHING.md).

## Data model and limits

Notes are server-wide rather than personal. The database stores note metadata;
uploaded images are stored in the app's private `appdata` directory.
Descriptions are capped at 10,000 characters and notes can have up to 12
categories of 40 characters each.

External URLs are restricted to HTTP and HTTPS. SVG uploads are intentionally
not accepted because active SVG content is difficult to serve safely.

Starting with 1.8.0, `GET /api/notes` returns up to 100 visible notes. Pass
`?offset=<nextOffset>` until `nextOffset` is null. The board does this automatically.
For `POST /api/notes/{id}/approve`, send the reviewed note's integer `revision`.
A missing or stale revision returns 409; reload and review before approving again.
Changing or removing an image also requires renewed approval. Passing
`?limit=n` returns only the `n` newest approved board notes instead; the
Dashboard widget uses `?limit=5`.

### Upgrade and retention

Back up the database and app data before upgrading. Existing notes and images
are retained. For manual deployments, enable maintenance mode before replacing
files, run `occ upgrade`, then reload the web PHP workers on every node **before**
disabling maintenance mode. Otherwise OPcache may temporarily run old PHP code
against the new `revision` column and return HTTP 500. Restarting only CLI PHP
does not clear the web server's cache.

**Deleting a Nextcloud account while the app is enabled permanently
removes all its notes, including published notices, images and moderator rights.**
This is not a retroactive purge of accounts deleted before installation.

New images require PHP GD support for the selected format. The app decodes and
re-encodes a single frame, strips metadata, and limits dimensions to 8192 per
side and 16 megapixels total. Both input and output must fit in 5 MiB. Animation
is not preserved. Existing images are not re-encoded.

Each author can own 1,000 notes and 100 images by default (at most 500 MiB
of image payload). Drafts and archives count. Above-limit content remains
accessible; remove items or raise the limits to add more. Set nonnegative
integer limits with `occ`, for example:

```sh
php occ config:app:set schwarzes_brett max_notes_per_user --value=1000
php occ config:app:set schwarzes_brett max_images_per_user --value=100
```

Per-user request limits per minute are 30 creations, 60 edits and 20 uploads.

## License

AGPL-3.0-or-later. See [LICENSE](LICENSE).
