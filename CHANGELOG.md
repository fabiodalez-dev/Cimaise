# Changelog

All notable changes to Cimaise are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

The release workflow extracts the `## [VERSION]` section below into the GitHub
release notes, so keep one section per released tag.

## [Unreleased]

## [1.5.2] - 2026-12-18
A maintenance release from a full review of the app, the album pages and the bundled plugins: 75 defects fixed, none of them a new feature. The ones that damaged content or data come first. Update soon if you edit EXIF data, use MySQL or MariaDB, or run the web installer on a public host.

### Security
- Dependencies with known advisories are updated: Slim 4.16.1, Twig 3.31.1, phpdotenv 5.8.1, nanoid and TinyMCE 8.12.0. `composer audit` and `npm audit` report nothing (#174).
- A missing SQLite file no longer reopens the web installer to anyone: with a filled `.env` the site answers 503 and the installer stays closed. Two installations can no longer run at the same time.
- The login limit holds under parallel requests.
- The gallery search no longer injects the searched text as HTML, and the `safe_html` filter really filters.
- The password and age-check pages, `/galleries/filter` and pages that set a session cookie are no longer publicly cacheable. `/feed.xml` is no longer marked immutable for 30 days.
- Maintenance mode and the demo lock can no longer be bypassed with repeated slashes in the address.

### Fixed
- **Text.** Accents and non-Latin characters survive saving (`perché` became `perchÃ©`), texts already damaged that way are repaired, and tags the editor offers, such as strikethrough and tables, are kept. Text inside a tag that is not allowed is kept without the tag instead of being deleted. Custom CSS containing `<` is no longer cut short, and the contact email can be emptied.
- **Capture dates.** The date was written back into the original file as a Unix timestamp. It is now written as an EXIF date, and the migration repairs the dates already stored that way.
- **EXIF.** Removed GPS and other EXIF data are really removed from the file, also in extended XMP; when that is not possible the editor says so. EXIF in Latin-1 no longer blocks the upload on MySQL.
- **Uploads.** `ColorSpace 65535` no longer makes the upload fail on MySQL. Wide-gamut photos are converted to sRGB instead of looking washed out. Uploading the same file again keeps the edited original. New photos keep their order and the publication date.
- **Photos added from the library** get their own variants and follow their own album, not the album they came from.
- **Albums.** Titles without Latin letters get a working address, numeric custom fields keep their values, and a SEO field that is too long no longer loses the other changes on MySQL.
- **Home.** The first photos come from all the albums, not from the first one only.
- **Custom page addresses** for licence, privacy, cookie and galleries pages work, as the About page already did.
- **Public site.** The Magazine lightbox opens the photo that was tapped, on every screen size. Gallery cards are links and can be reached from the keyboard, "clear filters" works, category and tag pages are paginated, search suggestions and touch menus no longer close too early, and the lightbox labels are translated.
- **Admin.** Scripts keep working when moving between pages, a refused photo order and failed uploads are reported, and the album form marks the options a published layout replaces.
- **Analytics.** The settings page can be saved and tracking can be switched off. The retention period is applied automatically once it has been saved, and "never" no longer deletes everything. Time on page is correct after a reload, IPv6 visitors are grouped, and statistics work for sites in a subfolder.
- **Updater.** An interrupted update runs its migrations the next time instead of skipping them for good. The SQLite backup keeps indexes and triggers, a failed copy stops the update, and the updates page opens when GitHub cannot be reached.
- **Installers.** The CLI installer never drops tables that were already there and respects the chosen SQLite path. A MySQL server that changes address is followed.
- **MariaDB and MySQL.** The page cache, the metadata extensions and the CLI installer no longer use syntax that only MySQL 8.0.19+ accepts. Search in media and collections no longer fails.
- **SQLite.** Transactions take the write lock when they begin, which fixes "database is locked" when several requests write at once.
- **Docker.** Publishing an older version again no longer moves `latest` back.

### Plugins
- Hooks that the documentation lists are now called, among them `footer_content`, `settings_tabs`, `album_updated`, `image_uploaded` and `image_download`.
- Uninstalling a plugin runs its uninstall routine and removes its data, and the confirmation says so. Updating a plugin keeps the files in its `uploads/` folder.
- **Custom Templates Pro.** Uploaded templates serve their CSS and JavaScript on installations made from the zip, uploaded home templates can be selected, and every template in a zip is validated.
- **Analytics Pro.** Old data is cleaned up, and downloads and searches respect the main analytics switch.

### Upgrade notes
- The update runs one database migration. It repairs capture dates stored as timestamps, widens eleven EXIF columns on MySQL and adds a column to the page-view table.
- **Statistics are not deleted by the update.** Earlier versions never applied the retention period. On an updated site automatic deletion starts only after you open Analytics > Settings, choose the period and save. New installations apply it from the start.
- The first visit to the album list in the admin repairs album texts and page texts damaged by the accent bug. The texts as they were are kept in `storage/backups/rich-text-before-1.5.2.json`. Text in non-Latin scripts is repaired only when the whole text is damaged the same way; otherwise save it again.
- Photos uploaded before this release keep their old colours until you run "rebuild variants".
- Uninstalling Custom Templates Pro or Analytics Pro now deletes the uploaded templates or the collected data. Deactivate the plugin instead if you want to keep them.
- This update is still installed by the updater of your current version. The new protections for backups and interrupted updates apply from the next update.
- The `hello-cimaise` footer message is off by default.
- Database hosts in `169.254.x.x` are refused.

## [1.5.1] - 2026-12-14
The second part of optional visual album layouts (#158), contributed by @MiranoVerhoef: the admin side can now save, publish and preview a layout (#161). The editor itself arrives in a following release; until then nothing changes for existing albums.

### Added
- **Visual album layouts: save endpoint.** `POST /admin/albums/{id}/layout` saves a draft, publishes it or switches the album back to its gallery. It checks the CSRF token and the admin session, drops photos that are no longer in the album, and returns the exact layout it stored. An invalid layout gets a 422 and a save from an outdated editor tab a 409, with messages in English, Italian and French (#161, thanks @MiranoVerhoef).
- **Visual album layouts: admin preview.** `GET /admin/albums/{id}/layout/preview` renders the draft on the real album page, also for albums that are not published yet, password-protected or NSFW. It is admin-only, never stored by any cache, not indexable, and can be framed only by the site itself. Photos load as authenticated variants, never as the original file (#161).
- The preview shows the page as visitors get it, without the admin bar or the cookie banner, also while "View as visitor" is on. Analytics never count it as a visit.

### Upgrade notes
- No database migration and no settings to change.

## [1.5.0] - 2026-11-24
The first part of optional visual album layouts (#158), contributed by @MiranoVerhoef: albums can now store a layout of photo, photo-grid and text blocks and the public album page renders it (#159, #160). The admin editor to build layouts arrives in a following release; until then nothing changes for existing albums, which keep their gallery template.

### Added
- **Visual album layouts: storage.** A new `album_layouts` table keeps one private draft and one published layout per album, with a revision counter so two editor tabs cannot overwrite each other, plus `updated_at` and `published_at`. Layouts only reference photos: a deleted photo is dropped from the layout instead of breaking it, and a damaged stored layout is treated as absent (#159, thanks @MiranoVerhoef).
- **Visual album layouts: public page.** A published layout replaces the gallery with its blocks: full-width or narrower photos, grids whose rows keep each photo's proportions, plain-text blocks, and an optional grid with the photos not placed in any block (columns and spacing configurable). The lightbox and the image structured data follow the layout order, the first photo loads eagerly, and `sizes` follows each block's width (#160, thanks @MiranoVerhoef).
- The album edit page says when a published layout replaces the gallery and page templates.

### Changed
- Albums without a layout render exactly as before. Password-protected and NSFW albums keep their gates; GPS coordinates stay masked on cached pages because only the layout definition is cached, never photo rows.
- Publishing a layout or switching an album back to its gallery refreshes the album's cached pages right away; drafts never reach the public cache.

### Upgrade notes
- The `migrate_1.5.0_*` migration creates `album_layouts`. The in-app updater applies it during the update, and the Docker image applies it at container start, as for previous migrations. Fresh installs get the table from the schema and the bundled SQLite template.

## [1.4.31] - 2026-11-17
Closes the hardening notes left open after the 1.4.30 audit (#148, #149), makes Docker installs update through the image (#152), and brings a batch of contributions from @MiranoVerhoef: a green admin header, a soft fade between public pages, a dedicated Site Logo page, responsive logos, albums hidden from the homepage, a compact header search and a one-click rebuild of existing image variants (#150–#157).

### Security
- **Plugin signatures fail closed.** A configured signing key that cannot be read no longer switches the check off. Unsigned plugin uploads are accepted only when no key is configured and `PLUGIN_ALLOW_UNSIGNED=1` is set. `PLUGIN_SIGNING_PUBKEY` is also read from `.env`.
- **Updater.** Downgrades are refused, also when another update finished while this one waited for the lock. `UPDATER_API_BASE` must use https (http only for loopback test servers). Backup names in delete and download must be a single plain path segment.
- **Restore points you can trust.** Database dumps are owner-only (`storage/backups` 0700, dumps 0600), a short or failed write fails the backup instead of recording a truncated dump, failed attempts are cleaned up, and only the five newest complete backups are kept.
- **Throttles that count.** Public GETs such as `/media/protected`, `/galleries`, `/galleries/filter`, the home gallery API, album images, EXIF and the typography CSS now count every request, with limits sized for normal browsing.
- **X-Forwarded-Proto** is trusted only from `TRUSTED_PROXIES` peers, and the Docker vhost no longer turns it into `HTTPS=on` for any client.
- **Redirects** go through one helper that strips control characters and backslashes, which blocks `/\evil.example`-style open redirects.
- **Placeholder secret.** The `.env.example` value of `SESSION_SECRET` counts as no secret for the NSFW consent HMAC, SecretBox and the analytics IP salt; a stored salt that is unusable is healed once, and the salt is derived from the secret instead of storing the secret itself.
- **Side uploads** (logo, favicon source, category and about images) are re-encoded without EXIF, GPS, XMP or IPTC, keep their colour profile, and images over 40 MP are rejected before decoding. Two concurrent favicon uploads can no longer delete each other's file.
- **`fix-permissions.php`** no longer accepts the token in the URL (it ends up in logs and history): open the page and enter it in the form, or send `Authorization: Bearer`. It also leaves `storage/backups` owner-only.
- **Smaller fixes:** `display_errors = Off` in the shipped `php.ini`; the background LQIP log lives in `storage/logs`, owner-only; translation codes that would overwrite an admin file are rejected; an unused plugin route registration without auth was removed; `.gitignore` covers `.env.*` variants, SQLite side files, updater backups and signing keys.

### Added
- **Site Logo page.** Logo, dark-mode logo, favicons and the logo width now live on their own page under Appearance (`/admin/branding`); old `/admin/settings#site-branding` bookmarks lead there (#157, thanks @MiranoVerhoef).
- **Responsive site logos.** Uploaded logos get resized WebP variants and a `srcset`, so a 1200 px logo is served at the size the header actually shows; a logo too large to decode within the PHP memory limit keeps working, just without variants (#156, thanks @MiranoVerhoef).
- **Hide an album from the homepage.** A per-album switch keeps an album out of the home grids while it stays in the galleries, its category and at its own link (#154, thanks @MiranoVerhoef).
- **Rebuild existing image variants.** Settings → Image processing can regenerate every variant with the saved settings, not just the missing ones. Only one library-wide run can go at a time: a second request is refused with a message, and the running job's log is left intact (#155, thanks @MiranoVerhoef).

### Changed
- **Docker installs update through the image.** In the official image, Admin → Updates explains how to pull the new tag and recreate the container, and the in-app updater is disabled (also over the API). ZIP installs, including ZIPs running in other containers, keep the in-app updater; the page footer no longer says "Up to date" when a newer image exists (#152, thanks @MiranoVerhoef).
- **Admin header** uses the same dark green as the sidebar, in both themes, with the dark-mode logo when one is set; the user menu is now readable in the dark theme, a dark-only logo is shown, and the logo fits next to the menu button on narrow phones (#151, thanks @MiranoVerhoef).
- **Header search stays in the header.** The search icon opens an inline field in the header row instead of a full-width panel, in both themes; the toggle is announced as "Close" while the field is open (#153, thanks @MiranoVerhoef).
- **Public pages fade into each other** in browsers with cross-document View Transitions; reduced-motion users get no fade (#150, thanks @MiranoVerhoef).

### Fixed
- An admin change could be undone by a home rebuild that was already running, which stored the old home page after the cache was cleared. Clearing the home now waits for that rebuild.
- Admins see password-protected albums on the home again; visitors still don't.
- The image-generation messages in Settings showed raw translation keys.

### Upgrade notes
- No database change.
- **Docker behind a TLS proxy:** set `TRUSTED_PROXIES` (see `docker-compose.yml`), otherwise the app no longer sees the connection as https.
- **Docker:** update with `docker compose pull && docker compose up -d`; the Updates page no longer offers the in-app update there.
- **`fix-permissions.php`:** a bookmarked `?token=` URL now shows the form instead of running.

## [1.4.30] - 2026-11-13
A security release: every finding of a full audit of 1.4.29 is fixed, and from now on the built-in updater only installs packages signed with the project's key (#146).

### Security
- **Template packages could run server code** (Custom Templates Pro). Uploaded templates are now parsed, and `find`, `sort`, `map`, `filter`, `reduce`, `has some` and `has every` are accepted only with an arrow function, so a package can no longer call PHP functions such as `system()`.
- **Signed updates.** The updater verifies an Ed25519 signature on `cimaise-vX.Y.Z.zip` before it extracts anything; the signature covers the version and the archive's sha256. A missing or invalid signature stops the update. Signatures for plugins, migration patches and update packages are kept apart, so one can never be used as another. The release pipeline signs on an isolated runner without third-party code.
- **Shell injection in Admin → Commands.** Console commands now run without a shell, with a strict check on option names.
- **Password-protected albums:** the galleries search no longer matches their text for visitors who have not unlocked them, and the HTML cache can no longer serve them.
- **Login and album-unlock throttles** can no longer be bypassed with encoded paths. `TRUSTED_PROXIES` accepts CIDR ranges, and the client IP is taken from the rightmost untrusted `X-Forwarded-For` hop.
- **Admin sessions are revoked** when an account is deactivated, demoted or changes password, including remember-me tokens; a password change made during a login can no longer be overtaken by that login's remember-me cookie.
- **GPS coordinates** follow the "expose GPS" setting on album pages and in the image APIs; changing the setting clears the page cache.
- **Installer:** with `.env` missing, an existing SQLite site is never reinstalled or wiped.
- **Media files** are never served directly by the PHP routers, whatever the case or dot segments of the path.
- **Smaller fixes:** uninstalled plugins stay uninstalled; draft-only categories and tags no longer appear in the galleries filters; the analytics CSV export neutralises spreadsheet formulas; blur generation starts at most one background job per image every five minutes; query strings can no longer change routing; the service worker no longer caches private pages, and logout clears the site data.

### Upgrade notes
- No database change.
- **Every admin has to log in again once** after the update: sessions are now bound to the account's password.
- **Signed plugin ZIPs must be signed again** with `php bin/console plugin:sign plugin.zip`: the signing key changed and the old signature format is no longer accepted.
- The update from 1.4.29 to 1.4.30 still runs the 1.4.29 updater (checksum only). Signature checks apply to every update after this one.
- If you run several instances behind a proxy, check `TRUSTED_PROXIES`: CIDR ranges now work, and `CF-Connecting-IP` is no longer trusted on its own.
- Docker: `docker compose pull && docker compose up -d`. Back up the `storage` volume too (see `DOCKER.md`).

## [1.4.29] - 2026-10-31
A speed release: lighter pages, fewer sessions, and faster answers for first-time visitors, crawlers and every image (#144).

### Changed
- **Lighter pages.** The layout's script (about 110 KB, inlined in every page) is now a separate file the browser downloads once and keeps until the next release. Locally the home page went from 508 KB to 382 KB of HTML, 18 KB instead of 37.5 KB compressed.
- **Visitors without cookies no longer get a session.** A session is now kept only when the page needs it (a form, the login, the password or NSFW gates). First visits and crawlers no longer create a session file and a cookie on every page.
- **Rendered pages are cached for visitors without cookies.** The finished HTML of the home, the galleries and album pages is stored and reused until the content, the settings or the texts change, with a fresh security nonce for every response. Local response times for these visitors went from 53/46 ms to 34/30 ms (home/album).
- **Images skip most of the application.** `/media` requests go through a minimal pipeline with the same headers, access checks and revalidation: about 24 ms instead of 32 ms locally.
- **No double compression under Apache.** When `mod_brotli` or `mod_deflate` is loaded, Apache compresses the pages and PHP no longer does it a second time.
- Routes, translations and header tags are cached; the fallback album cover is found with a single query.

### Fixed
- Pages no longer send `Link` preload headers for stylesheets and scripts they never use (one of them made the browser download the typography stylesheet twice).

### Development
- The end-to-end suite passes in a full parallel run: specs that change site-wide settings, and the login-throttling check, run after the others, one at a time; several waits that failed only under load are fixed (#145).

### Upgrade notes
- No database change. The new cache lives in `storage/cache/html` and is emptied by "Clear cache".
- The updater keeps your `public/.htaccess`, so on Apache with **PHP-FPM** the new compression hint does not arrive by itself: copy the two `SetEnv CIMAISE_SERVER_COMPRESSION 1` lines from the release's `public/.htaccess`, or add `COMPRESSION_DISABLE=1` to `.env` if Apache (or a proxy in front of it) already compresses. Nothing breaks without it: PHP keeps compressing, as before. The Docker image and `mod_php` setups detect it automatically.
- Docker: `docker compose pull && docker compose up -d`.

## [1.4.28] - 2026-10-27
This release brings in the improvements @MiranoVerhoef built in his fork while moving his portfolio to Cimaise (#142). Thanks, Mirano!

### Added
- **Admin:** grouped navigation, keyboard navigation in the gallery, collapsible media filters, and media library filters by album, format and generation state.
- **Image details:** the original's size and download, the state of every generated version, generation progress across admin pages, and a notice for visitors when sharper versions of the photos they are looking at become available.
- **Albums and homepage:** per-album storage totals, albums without a category, independent hero text controls and a per-album photo limit on the Classic homepage.
- **Branding:** separate light and dark logos, an editable About link and permalink, and local font uploads.

### Changed
- **Uploads keep the original file.** The in-browser compression (JPEG re-encode at 85%, 4000 px cap, large PNGs converted to JPEG) is gone, so originals and their metadata reach the server intact. Only a file the server would reject (over the 40 MP limit or the PHP upload size) is downscaled in the browser so that it can still be uploaded.
- **Failing image jobs stop retrying.** A job that fails 10 times in a row is parked (`storage/image-jobs/{id}.failed`) instead of being retried every hour forever, and the admin shows it as failed; uploading or regenerating the image starts it again. A job for an image another process is generating is postponed, not counted as a failure.
- **Visitors' pages watch for sharper image versions** only while images are still being generated, and for at most 10 minutes.
- Settings writes are batched, album storage totals are cached, and admin polling adapts to upload activity.

### Fixed
- Interrupted image jobs resume safely, and SQLite lock contention between Apache, PHP-FPM and CLI generation is retried instead of failing.
- Changed content is revalidated, affected page caches are purged, and maintenance pages are never served from a cache.
- Album previews are preserved when an album is deleted; Analytics Pro no longer appears twice in the navigation.
- Updater backups of SQLite databases keep binary and text values intact on PHP 8.5.
- Prerelease upgrades apply their schema migrations.
- `images:generate` regenerates everything again when called without options; GD-only hosts produce variants from WebP and GIF originals again.
- Platform analytics: a user agent such as "Studios/2.1" is no longer counted as iOS.

### Upgrade notes
- No database change.
- Docker: `docker compose pull && docker compose up -d`.
- If you relied on the browser shrinking large uploads to save bandwidth or disk space, originals are now stored at full size.

## [1.4.27] - 2026-10-22
### Security
- **The Docker image runs PHP 8.5.12.** PHP 8.5.12, 8.4.27, 8.3.36 and 8.2.35, released on 2026-10-21, fix two critical remote code execution vulnerabilities in the PHP engine itself (CVE-2026-109618 and CVE-2026-109619, CVSS 9.2). The Apache `mod_php` setup the image uses is the most exposed one. The `1.4.26` image was already rebuilt on PHP 8.5.12 on 2026-10-21; this release ships it under a new version so every install picks it up. Image builds now always fetch the current PHP base image, so a rebuild after a PHP security release can never reuse an older one from the build cache.

### Fixed
- **Docker: one-off commands print only their own output.** `docker run fabiodalez/cimaise php -v` or `docker compose run cimaise php bin/console …` showed the installer banner and "starting Apache…" although Apache was never started, mixed with the command's output. The banner and the image worker are now reserved for the web server; other commands still get the storage tree, the `.env` link and the pending migrations, and the container's own messages go to stderr and name only the program, never its arguments, so the command's output can be piped or redirected to a file.

### Upgrade notes
- No database change.
- Docker: `docker compose pull && docker compose up -d` (or pull the new tag) to get PHP 8.5.12.
- Outside Docker, Cimaise uses the PHP of your server, which this release cannot update: make sure it runs PHP 8.5.12, 8.4.27, 8.3.36 or 8.2.35 or later, and ask your hosting provider if it does not. PHP 8.1 and older no longer receive security fixes, and PHP 8.2 reaches end of life on 2026-12-31.

## [1.4.26] - 2026-10-13
### Added
- **Uploads are processed from a durable queue.** The responsive variants, the LQIP placeholder and the blurred preview of an uploaded image are generated from a queue stored on disk, so a restart or a killed process no longer loses them, and a failed image is retried with an increasing delay. On PHP-FPM the queue is processed after the upload response, as before. The Docker image, which could not do that, now runs a small worker next to Apache that starts PHP only while jobs are queued: until now its variants were only produced when a visitor first requested each one. Other setups can add `php bin/console images:work` to cron. Based on the queue @MiranoVerhoef built in his fork.
- **"Generate variants in background" is honoured.** The setting was saved but never read. Switched off, an upload now generates everything before it answers.
- **Maintenance page: the admin login link can be hidden** (Settings → Maintenance).

### Fixed
- **Phones and tablets are no longer counted as desktops in Analytics.** Android was reported as Linux and iPhone/iPad as macOS. Thanks to @MiranoVerhoef.
- **The logo on the maintenance page.** An uploaded logo was requested from a doubled `/media/` path and never appeared. The maintenance page is also sent as non-cacheable, so it cannot outlive the maintenance. Thanks to @MiranoVerhoef.
- **Compression status under Settings → Performance** reported Brotli and gzip as missing when Apache itself provides them (`mod_brotli`, `mod_deflate`). Thanks to @MiranoVerhoef.
- **Analytics Pro follows the admin language.** Its dashboard labels were fixed Italian strings. Thanks to @MiranoVerhoef.
- **Original downloads on older installs.** Originals stored under the legacy `media/originals` location could not be downloaded. Downloads are also never served from the offline cache, so a permission change applies at once. Thanks to @MiranoVerhoef.
- **Pages rendered with the previous release's templates.** After files were replaced without the updater (manual upload, restored backup), templates compiled by the older version kept being used. Compiled templates are now kept per release and the older ones removed.
- **Settings: the maintenance options survive a save while the plugin is off.** With the maintenance plugin inactive, saving any other setting blanked the maintenance title and message and switched its options off.

### Upgrade notes
- No database change.
- Docker: nothing to do; the worker starts with the container. Set `CIMAISE_IMAGE_WORKER=0` to disable it.
- PHP-FPM: nothing to do.
- Apache `mod_php` or CGI outside Docker: variants keep being generated on first request as before; to have them ready right after an upload, add `* * * * * cd /path/to/cimaise && php bin/console images:work --quiet-mode` to cron.

## [1.4.25] - 2026-10-13
### Fixed
- **Docker: upgrading the image now upgrades the database.** Pulling a newer image kept the old database without applying its migrations, so on an install upgraded from 1.4.23 the new "Show equipment" switch could not be saved. Pending migrations now run at container start, before Apache accepts requests, using the SQL shipped in the new image. A failed migration stops the start with the error in the container log; restarting the same image does nothing; going back to an image with the same schema is allowed, and only a real schema downgrade is refused.
- **Browsers no longer keep an outdated page under a new validator.** When a page was being rebuilt while another visitor requested it, the old content could be sent with the new page's ETag and then be confirmed as current. Outdated copies are now sent as non-cacheable, and a validator is never attached to content it does not describe.
- **The galleries listing follows album changes immediately.** On sites with password-protected or NSFW albums, or with a non-default galleries template, the listing kept showing the previous state for about a day after an album was added, renamed or removed.

## [1.4.24] - 2026-10-13
### Added
- **French.** The public site and the admin are available in French, selectable in the installer and under Settings. Thanks to @hypsug0 for the complete language packs.
- **Classic homepage without the hero.** A "Show hero section" option under Pages → Home lets a portfolio start directly with the gallery. It is on by default, so existing sites look the same. Thanks to @MiranoVerhoef.
- **Per-album "Show equipment".** The cameras, lenses, film, developers and labs block can be hidden on a single album while the metadata stays stored. The block itself is easier to read with several cameras and lenses or long model names, in the Classic, Hero and Magazine album pages. Thanks to @MiranoVerhoef.

### Fixed
- **Album edits reach visitors immediately.** After editing an album, a category or a tag, logged-out visitors kept seeing the old page for about a day (administrators did not, because they bypass the page cache). The page is now rebuilt on the next visit.
- **Browsers can revalidate pages again.** Behind an Apache that compresses responses, the home, galleries and album pages never answered "304 Not Modified", so returning visitors downloaded them in full every time. Album pages also took their validator from the wrong cache entry, which could leave a returning visitor on the old layout after a settings change.
- **The Hero album page follows the dark theme.** Its panel stayed white in the dark theme, with unreadable category, tag and date pills and album text.
- **The admin sidebar is fully translated.** The subtitles under each menu entry were fixed Italian strings whatever the admin language. Thanks to @MiranoVerhoef.
- The "Skip to content" link is translated in every language pack.

### Changed
- **Album pages are cached on their first visit instead of being pre-built.** `php bin/console cache:warm` still pre-builds the home and galleries pages; `--albums` is accepted for compatibility and reports that there is nothing to pre-build. The Cache page in the admin clears album entries rather than reporting a regeneration.
- **Docker: compiled templates are discarded at container start**, so an image upgrade can never keep serving the previous version's templates from the storage volume.
- A cache warm-up that was meant to run after admin login, and never did, is removed.

### Upgrade notes
- This release adds one column, `albums.show_equipment` (default: shown). The updater applies it automatically on SQLite and MySQL.

## [1.4.23] - 2026-10-12
### Security
- **The installer stays locked when the database is unreachable.** With the install marker missing, a MySQL server that was down (or dropped mid-check) made the installer reachable again; it now answers 503 "installer locked" and keeps the reinstall path only for a reachable but genuinely incomplete database.
- **Public rate limits actually limit.** The contact form, on-site search, the NSFW consent endpoints and the analytics beacon were throttled only on recognised failures, so their limits never triggered. Every request now counts on those routes, each route has its own counter, buckets follow the matched route (base path and slugs cannot reset them) and the check-and-record step is atomic.
- **Error pages carry the security headers and are never cached.** 404/405/500 responses now get CSP, X-Frame-Options, nosniff, Referrer-Policy and HSTS plus `no-store`; 4xx/5xx responses can no longer be marked publicly cacheable, including on asset-looking paths.
- **The service worker no longer keeps private photos.** Responses marked `private`, `no-cache` or `no-store` (unlocked password/NSFW media) are not cached, and copies cached by older versions are evicted on read.
- **Plugin archives with symlink or traversal entries are rejected** before extraction, including archives created on macOS.
- **Developer files are blocked on root-DocumentRoot installs** (`scripts/`, `resources/`, `docs/`, `tests/`, `docker-compose.yml`, `php.ini`, tool configs).

### Fixed
- **New albums are indexable again.** Albums created from the admin were saved as `noindex,nofollow` and left out of the sitemap. New albums now default to indexable. Albums created before this release keep their stored value: review them under each album's SEO settings if they should appear in search engines.
- **Settings toggles can be switched off.** "Disable right click", the cookie-banner/analytics consent gate and image structured data ignored an explicit OFF; every JSON-LD block now follows the structured-data setting.
- **The SEO settings page no longer turns everything off on fresh installs** (seeded toggles were shown unchecked and saved as OFF on the first save).
- **Saving settings or social sharing refreshes the public pages** instead of leaving them cached for up to 24 hours.
- **An unlocked password/NSFW album is never kept in the browser cache**, so a password change takes effect immediately for visitors.
- **SEO settings that were saved but never used now work**: site keywords, photographer area served, lazy-loading of gallery images, preloading of the main image and automatic alt text.
- **Diagnostics checks the real storage and media folders** instead of reporting them missing.
- A value with invalid UTF-8 no longer empties a setting silently; the logger no longer fails outside the web bootstrap; a 405 under `/media/*` no longer turns into a 500.

### Changed
- **Calmer password and age-verification screens** with clearer layout, larger fields and a way back to the galleries.
- **Accessibility on the public site**: one visible focus ring for keyboard users, 44px tap targets on phones (header buttons, lightbox arrows, share buttons, breadcrumbs, footer links), keyboard-operable menu on the "modern" home in dark mode, and unified 404 pages.
- **Admin polish**: colours consistently follow the admin palette, many dark-mode contrast fixes (primary buttons, stat cards, table rows, checkboxes, notes, login button), headers that fit on phones, a compact single-list Diagnostics page, reduced-motion support, and a 44px hit area for bulk-selection checkboxes in the media library.

## [1.4.22] - 2026-09-01
### Security
- **Album password grants are now bound to the password.** Rotating (or clearing)
  an album password immediately revokes existing unlock sessions instead of
  leaving them valid for the rest of the 24h window.
- **Password / NSFW gate pages and unlocked-session listings are never stored by
  a shared cache**, closing a cache-poisoning path that could expose an unlocked
  album's state (and CSRF token) to other visitors.
- **NSFW content stays hidden from non-consenting visitors everywhere**: on-site
  search now excludes NSFW albums without consent (consistent with the sitemap/
  feed/home), the age gate follows the server consent state rather than trusting
  `localStorage`, `confirmNsfw` only operates on NSFW albums, and unlock requires
  the album to be published.

### Performance
- **Photo delivery hardening.** `/media/*` no longer builds the full Twig/
  translation environment it never uses; authorized protected media is
  `private, no-cache` (was `no-store`) so the browser can `304` while every view
  still re-checks access; the LQIP loader unblurs on the real resource;
  placeholder variants stay out of every `srcset`; a missing variant serves the
  best existing one instead of the full-resolution original; failed on-demand
  generation is negative-cached; LQIP is generated at upload and blur falls back
  to synchronous generation where `exec()` is disabled; the service-worker cache
  trim moves off the response path; and the album LCP image gets `fetchpriority`.

### Added
- **Reconnected SEO layer across settings, pages and photos.** Much of the SEO
  machinery existed but was disconnected; this wires it up end to end.
  - Per-album `seo_title` / `seo_description` / `og_image_path` / `canonical_url`
    / `schema_type` are now honoured; `og:image` is always a deterministic JPG
    variant (never AVIF/WebP/LQIP, which social scrapers can't render).
  - Per-image `ImageObject` JSON-LD on the real album templates (absolute URLs,
    real dimensions/format, creator/credit, copyright/license), `smart_alt` so
    every photo's `alt` differs, and `fetchpriority` on the album LCP image.
  - Search-engine verification meta tags (`seo.google_verification` /
    `seo.bing_verification`), an editable `seo.expose_gps` toggle (photo GPS is
    rounded to ~1 km by default for privacy), and `seo.local_business_price_range`
    — all editable under **Admin → SEO**.
  - `CIMAISE_NOINDEX=1` forces `X-Robots-Tag: noindex,nofollow` on every response
    (pages, feeds, sitemap) for demo/staging copies.
- **Reverse-proxy-aware canonical URLs.** A trusted-proxy middleware honours
  `X-Forwarded-Proto/Host/Port` (via `TRUSTED_PROXIES`) so canonical/OpenGraph/
  feed/sitemap URLs use the public origin behind a TLS-terminating proxy.

### Fixed
- `/search`, the `/gallery` preview and filtered `/galleries` are now `noindex`,
  and the password lock-screen no longer indexes; canonical URLs are absolute and
  no longer double the base path in subdirectory installs.
- `robots.txt` no longer ships hard-coded `localhost` sitemap URLs; the sitemap
  auto-regenerates on album publish/unpublish/delete, excludes `robots_index=0`
  albums, reads the configured galleries slug, and the image-sitemap falls back
  across variants instead of silently dropping photos.
- Feeds use the configured site title, canonical base and site language;
  category/tag meta descriptions are translated instead of hard-coded English.
- Structured-data toggles now work (a disabled `seo.schema_enabled` really
  suppresses JSON-LD); the frontend CSP allows GA4 / Google Tag Manager so
  configured analytics can load.

## [1.4.21] - 2026-07-09
### Changed
- **Docker installer now explains the MySQL single-container case.** Starting the
  image as a lone container (`docker run`, or Docker Desktop's *Run* button) gives
  you SQLite out of the box but no bundled MySQL — that database is a second
  container defined only by `docker-compose.yml`. Previously, picking *MySQL* in
  that situation failed with a generic "connection failed". The installer now
  detects it (via a `CIMAISE_DOCKER` marker baked into the image) and, when MySQL
  is selected without a bundled database, shows an actionable note: use SQLite, or
  start MySQL with `docker compose --profile mysql up -d`. The guidance appears both
  as an upfront banner in the MySQL panel and in the connection-error message.
  Bare-metal installs are unaffected — the marker exists only inside the Docker image.
- `DOCKER.md`: new *Docker Desktop (GUI users)* section and a matching troubleshooting row.

## [1.4.17] - 2026-07-06
### Fixed
- **Admin changes now reach the frontend immediately.** Saving home, galleries,
  filter, category or album settings soft-invalidates the page cache
  (stale-while-revalidate), so the next visitor — typically the admin checking
  their own change — was still served the OLD page once, and on low-traffic
  sites the stale copy could linger. Affected pages are now re-warmed in the
  background right after the save (single-flight, no admin slowdown): the very
  first visit after saving gets the fresh page.
- **Settings page: Enter now saves.** Pressing Enter in a text field on
  `/admin/settings` triggered "Generate favicons" instead of saving — HTML
  implicit submission fires the first `type=submit` button in the form, which
  was the favicon one. A hidden default submit now makes Enter save the form.

## [1.4.16] - 2026-07-02
### Fixed
- **Every first visit loaded each page twice.** The PWA runtime reloaded the
  page on `controllerchange` when the service worker claimed the page on its
  very first install (~430 ms wasted plus a full refetch for every new
  visitor). The reload now only fires for real updates (after the "Refresh"
  banner); the first-install claim is adopted silently.
- **Horizontal page scroll on mobile.** The home albums-carousel full-bleed
  negative margin exceeded the container padding, making the whole page scroll
  sideways by 16px at 375px and 8px at 768px. Margins now match the padding at
  each breakpoint, with `overflow-x: clip` on the section as a safety net.
- **Oversized image downloads in the dense-grid album layout.** Its
  `<source>` elements had no `sizes` (browsers assumed 100vw on a 3–4 column
  grid) and the `<img>` fallback pointed at the 3840px JPEG; both now carry the
  proper responsive chain.
- **Wasted preloads.** `Link: rel=preload` headers are no longer emitted on
  media/asset responses, and `/fonts/font-faces.css` is no longer preloaded at
  all — no layout references it as a stylesheet (typography.css embeds the
  @font-face rules), so it burned a request per page and spammed "preloaded
  but not used" console warnings.
- **Tracked `vendor/` synced with `composer.lock`.** The 1.4.15 security bumps
  (slim 4.15.2, twig 3.27.1) updated the lock file but not the committed
  vendor tree, so git-clone installs still shipped the old packages. Release
  ZIPs and the Docker image were unaffected (CI runs `composer install`).

### Accessibility
- Mobile menu button now has an `aria-label`; the header logo is no longer a
  second `<h1>`; added a skip-to-content link and a `main` landmark id.

## [1.4.15] - 2026-06-25
### Security
- **slim/slim → 4.15.2** (CVE-2026-48157): reflected XSS in Slim's
  `HtmlErrorRenderer` (affected `>=4.4.0,<=4.15.1`). Exposure here was limited
  because the app overrides the built-in renderer with custom Twig error
  handlers, but the dependency is now patched.
- **twig/twig → 3.27.1** (CVE-2026-48808, CVE-2026-48805): Twig sandbox
  allowlist-bypass / state-regression advisories (affected `<3.27.0`). Not
  exploitable here (the app does not use the Twig sandbox); bumped to stay
  current and clear the advisory.
- **phpunit/phpunit → 10.5.63** (CVE-2026-24765, dev-only): not shipped in the
  production build; bumped so `composer audit` reports no advisories.

### Added
- Official **Docker image** (multi-arch `linux/amd64` + `linux/arm64`):
  `Dockerfile`, `docker-compose.yml`, `docker/` runtime config, and a
  `docker-publish.yml` workflow that builds each architecture on a native runner
  and publishes to Docker Hub (`fabiodalez/cimaise`) and GHCR on every tag. See
  [`DOCKER.md`](DOCKER.md).

## [1.4.14] - 2026-06-18
### Fixed
- **Broken photos / "some images don't load".** When the host had PHP
  `display_errors` on, any warning/deprecation (e.g. a Twig deprecation on PHP
  8.4) was printed into the HTTP response body; for binary `/media` responses
  that prepended HTML to the image bytes, making them undecodable so the photo
  rendered broken (and the service worker then cached the corrupt bytes). PHP
  diagnostics now always go to the error log, never the response body — on-screen
  display is enabled only when `APP_DEBUG=true`.
- **Home (modern):** above-the-fold photos load eagerly (real `srcset` +
  `fetchpriority`) instead of showing LQIP "holes" until JavaScript ran.
- **Home (classic):** the animated infinite-gallery now server-renders the lead
  images of all three columns, so each column's first + next photo are visible at
  first paint instead of empty columns filling in later.
- Admin page editors: the "view page" button now respects the configurable About
  slug, and every `target="_blank"` view-page link carries `rel="noopener
  noreferrer"`.

### Changed
- **Self-updating PWA cache (cleanup for returning visitors on every update).**
  The service-worker cache is now tied to the app version (`cimaise-<version>`,
  derived from the `/sw.js?v=<version>` the page registers), so each update
  automatically purges the previous caches — visitors no longer need to clear
  their browser cache by hand after an update. The worker also leaves
  cross-origin requests to the network and only caches genuine image responses,
  and a broken `/media` image self-heals at runtime (evict the bad cache entry,
  then retry with a cache-bust).

## [1.4.13] - 2026-06-18
### Added
- **Modern image pipeline (#109).** A new capability-detected engine produces
  variants via a fast, low-memory libvips path when available, falling back to
  Imagick/GD so it runs unchanged on any host.
- **HEIC/HEIF import** — iPhone photos are accepted whenever the server can
  decode them (libheif via libvips, or the Imagick HEIC delegate) and converted
  to standard web variants; originals keep their `.heic`/`.heif` extension.
- **JPEG-XL (opt-in)** — when enabled in Settings → Image Processing and the
  server can encode it (a libvips build with libjxl, or the standalone `cjxl`
  binary), Cimaise generates `.jxl` variants and serves them via `<picture>` to
  capable browsers, falling back to AVIF/WebP/JPEG everywhere else.
- **Diagnostics → Imaging Engine** panel showing the active engine and what the
  host supports (libvips, HEIC read, AVIF/JPEG-XL write, optimizers).
- **"Back to Pages" arrow** on the home/about/cookie/license/privacy editors.
- **Admin backend redesign** — the "Mindful Moments" palette (admin-scoped),
  a dashboard with real KPI stat blocks + an analytics snapshot, a refreshed
  launcher grid, and a dark-mode switcher.

### Changed
- `image_variants.format` now allows `jxl` (cross-DB migration 1.4.13 for both
  SQLite and MySQL; prebuilt template regenerated).
- Admin dark-mode toggle and the layout script block are SPA-safe (no duplicate
  listeners after in-place navigation); destructive/disabled buttons are legible
  in both themes.

### Fixed
- Cross-database SQL portability (SQLite + MySQL, incl. 5.7): analytics
  top-pages, updater history, and the image-rating plugin migration no longer
  rely on engine-specific syntax.
- Protected-media serving hardened: the strict DB-path MIME gate verifies the
  JPEG-XL signature directly (libmagic-independent), and all media deletions are
  realpath-confined to the media directories.
- Admin i18n: filled missing `admin.*` translation keys; JPEG-XL settings labels
  use `trans()` like the other formats.
- HEIC dimensions are read with a HEIC-aware reader (no more zeroed height), and
  the "HEIC not supported" message no longer leaks server library details to the
  client (logged server-side instead).

## [1.4.12] - 2026-06-16
### Changed
- Lightbox caption now fully hides when the photo is zoomed in / shown full
  screen, so the enlarged image is unobstructed. Building on 1.4.11 (which keeps
  the caption readable above the photo in the fit view), entering zoom now sets
  the caption to `opacity:0; pointer-events:none` instead of leaving it to
  overlap the enlarged image; returning to fit restores its toggled state.

## [1.4.11] - 2026-06-16
### Fixed
- Lightbox caption was hidden behind the photo at full screen / when zoomed, and
  appeared a beat late when opening. Root cause: PhotoSwipe core styles the
  caption element (it carries `pswp__hide-on-close`) with
  `.pswp .pswp__hide-on-close { z-index: 10 }` (specificity 0,2,0), which sat
  below our zoomed-image `z-index: 30` and beat our single-class caption rule.
  The caption is now pinned above the image with `z-index: 35 !important`,
  removed from the zoom "demote" list (so it stays visible while zoomed/zooming,
  including through the open animation), rendered earlier (PhotoSwipe
  `firstUpdate`), and its fade removed (`transition: none`) so the solid bar
  snaps in instead of appearing late. Service worker cache bumped to v5.

## [1.4.10] - 2026-06-16
### Fixed
- Lightbox caption (mobile): the 1.4.8 "solid background" never actually applied
  because the caption element carried an inline `style=""` (set in JS) that hard
  -overrode the stylesheet — including the mobile rule. The inline appearance is
  removed (all styling now lives in CSS), so on mobile the caption is a clean
  edge-to-edge bar at the bottom: solid background, **no drop shadow, no rounded
  corners**, and generous padding so the text/equipment no longer touch the
  edges. Desktop keeps its centered transparent overlay (also de-rounded).

## [1.4.9] - 2026-06-16
### Fixed
- Updater: a transient GitHub-side failure no longer breaks the update check or
  surfaces as a misleading "Version not found". GitHub GET requests now retry on
  5xx (the "Unicorn!" 502/503/504 page), 429 soft-throttle, and dropped
  connections (up to 3 attempts with a short linear backoff), and when GitHub is
  still unavailable after the retries the error message says so explicitly
  ("GitHub is temporarily unavailable (HTTP 5xx). Please try again in a few
  minutes.") instead of being collapsed into "Version not found" downstream.

## [1.4.8] - 2026-06-16
### Fixed
- Lightbox caption: on mobile the description/equipment area now has a solid
  background (white in light mode, dark in dark mode) so the text no longer
  overlaps and becomes unreadable over the photo.
- Magazine album layout: only the visible responsive variant's marquee tracks
  are cloned/filled now (hidden variants are skipped via an `offsetParent`
  guard, and originals are stored on the track element), and the visible
  variant is (re)filled on resize — aligning album.twig with the shared gallery
  runtime and avoiding ~3× DOM duplication on large albums (CodeRabbit #107).

## [1.4.7] - 2026-06-16
### Fixed
- Magazine album layout (`?template=3`): smoother scroll and no more "the
  preloader adjusts and shifts the text" jump while loading.
  - Reserved the template-switcher row height (`#template-switcher` min-height)
    so it no longer grows when FontAwesome loads async and pushes the gallery
    (and everything below) down — the visible layout jump on load. CLS on the
    page dropped from ~0.38 to ~0.01.
  - Flattened the magazine's `perspective`/`rotateX` (it was visually
    imperceptible but forced the whole animated image subtree into a costly 3D
    compositing context that repainted every frame) and added `contain` to the
    columns, so the marquee scroll is noticeably smoother.

## [1.4.6] - 2026-06-16
### Fixed
- Updater: clear the compiled Twig template cache, the file page cache and the DB
  `page_cache` after installing an update. Previously an update that changed
  templates (inline styles/markup) kept serving the stale compiled templates
  until the caches expired or were cleared by hand.

## [1.4.5] - 2026-06-16
### Fixed
- Home templates no longer scroll horizontally on mobile. The LQIP placeholders
  use `transform: scale(1.1)` (to hide their blurred edges); while still blurred
  the scaled box overflowed its column and, where the wrapper didn't clip,
  pushed the whole page sideways. The masonry items now clip the overflow
  (`overflow: hidden`, which also honours the image border-radius), and a global
  `body { overflow-x: clip }` guard in `app.css` (loaded by every frontend
  layout, including the no-`<main>` modern layout) prevents any accidental
  horizontal page scroll without breaking the sticky header or smooth scroll.

## [1.4.4] - 2026-06-15
### Fixed
- Magazine layout: `applyVariant()` re-queries the wrap nodes on every call so the
  resize handler stays correct after the template switcher replaces the gallery
  contents in place (previously it could style detached, stale nodes).
- Snap home: keep `aria-current` in sync with the visual reset when the breakpoint
  changes, and preserve `env(safe-area-inset-bottom)` at the 480px breakpoint so
  the album text isn't hidden under the home indicator on notched phones.
- Category page: pass the NSFW-consent flag to the parent-category hierarchy so
  admins and consented users see the same listing as the categories list.
- Image variants: force the `jpg` baseline when a persisted formats record is a
  non-empty all-`false` array (legacy/corrupt), in both `VariantMaintenanceService`
  and `UploadService` — this previously slipped through the guard and silently
  disabled all variant generation.

## [1.4.3] - 2026-06-15
### Added
- Updater now merges new default translation keys into preserved translation files
  on update: keys added in newer releases reach existing installs (no more raw
  `admin.x.y` labels after updating), while admin edits are never overwritten.

## [1.4.2] - 2026-06-15
### Fixed
- Admin: mobile-friendly sticky action bars — buttons wrap/stack instead of
  overflowing and being clipped off-screen on narrow viewports (updates, SEO,
  privacy, filter settings, pages, home).
- Frontend: dark-mode fix for the share button label and social icons (they no
  longer render black on a dark background).
### Changed
- Tests: classic-home access tests aligned to the "only real covers on the home"
  behaviour; magazine resize spec hardened; PHPStan baseline regenerated.

## [1.4.1] - 2026-06-15
### Fixed
- Magazine layout: re-apply the responsive variant and load its images on resize
  so narrowing the window no longer leaves the wrong variant or blank photos; the
  bottom veil now covers the desktop 3D-tilt overhang (no 1px sliver).
- Mobile menu: opens to full height in a single tap (height capped to the menu's
  own top edge, not a circular header measurement); scroll lock + close-timer race
  handled.
- Home: shows only real covers — password-protected albums are never previewed,
  NSFW albums are gated by consent, filtered at the SQL level (also in the cache
  warm path).
- Mobile lightbox: counter no longer wraps, fullscreen-exit icon, empty-category
  filtering.
- Home performance: single JS-built desktop marquee; only the visible variant's
  lead images are eager-loaded.
### Changed
- PWA service worker cache version bumped (drops stale cached pages after deploy).

## [1.4.0] - 2026-06-15
### Added
- Signed (Ed25519) plugin/update mechanism, admin-configurable GitHub token
  (encrypted at rest), DELIMITER/BEGIN-END-aware migration SQL splitter, and a
  dual-DB migration smoke test.

[1.4.14]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.14
[1.4.13]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.13
[1.4.12]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.12
[1.4.11]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.11
[1.4.10]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.10
[1.4.9]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.9
[1.4.8]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.8
[1.4.7]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.7
[1.4.6]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.6
[1.4.5]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.5
[1.4.4]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.4
[1.4.3]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.3
[1.4.2]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.2
[1.4.1]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.1
[1.4.0]: https://github.com/fabiodalez-dev/Cimaise/releases/tag/v1.4.0
