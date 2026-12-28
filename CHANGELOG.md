# Change log

All notable changes to DevImages are listed here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), versions follow [Semantic Versioning](https://semver.org/) (from version 1.0.0).

- Changes that affect users or operators are added under **Unreleased**, grouped as *Added*, *Changed*, *Fixed*, *Removed* or *Security*. Anything that requires action when updating is marked as an **update note**.
- The version scheme and release procedure are described in [docs/development.md](docs/development.md#5-release).
- The `1.0-dev-N` entries are development snapshots, not releases.

## [Unreleased]

## [1.2.0] – 2026-12-28

### Added

- Generate avatars by URL or in the browser with one or two letters or digits, or a guest icon, three shapes, configurable typography and custom or seeded colours. SVG, PNG and WebP avatars share the bounded server cache. SVG avatars contain the initials as outlines, so they look the same without Noto Sans on the viewer's device.
- The footer of the generator, documentation and credits pages shows the installed version.

## [1.1.0] – 2026-12-14

### Added

- Setting `log.use_php_error_log`: internal errors go to PHP's error log instead of `storage/logs/devimg.log`, so they can be collected with other logs.
- A `.user.ini` with the PHP settings of your host is treated as your data: it is neither versioned nor packaged.

### Security

- `bin/devimg package` leaves out `library/own/` and `public/own/` in any letter case. Under Windows, a folder written differently, such as `Own`, ended up in the ZIP.
- Photo import: a colour profile embedded in a PNG is unpacked up to 4 MiB only. A crafted file could use an excessive amount of memory.

## [1.0.0] – 2026-12-14

First stable release, functionally unchanged from 1.0.0-rc.4.

## [1.0.0-rc.4] – 2026-12-14

Fourth release candidate.

### Added

- Releases are published on GitHub with the installation ZIP attached.

### Fixed

- Operator pages: headings in the intro block no longer stick to the text above them.
- Rate limit: a request that follows another within a millisecond is no longer rejected although a token is left.

## [1.0.0-rc.3] – 2026-12-13

Third release candidate.

### Added

- Operator pages for legal notice, privacy policy and disclaimer: template `resources/page.example.html`, stored in `public/own/`. The folder is part of neither Git nor the release package and is kept on updates.

### Changed

- Intro texts use the full page width instead of at most 75 characters per line.

## [1.0.0-rc.2] – 2026-12-13

Second release candidate.

### Added

- Optional disclaimer: `site.disclaimer_notice` shows a short notice as an info box on the pages, `site.disclaimer_url` adds a “Disclaimer” link to the footer (plus “Learn more” next to the notice). Both are empty by default.
- “GitHub” link in the footer; `site.repository_url` changes the target, an empty value removes the link.

### Changed

- PHP 8.3 is now the minimum version (previously 8.2); 8.4 or newer is recommended.
- The home page, `/docs/` and `/credits/` are now served by PHP, so the disclaimer, legal notice and privacy links are there without JavaScript.
- The documentation is now in English and has been restructured, with a new configuration reference, a page on resource protection and cache, and [SECURITY.md](SECURITY.md). The API reference is the `/docs/` page of each instance.
- `/docs/` and `/llms.txt` describe seeds, reproducibility, HTTP status codes, CORS and browser caching in more detail.

### Fixed

- Generator: the preview could keep loading forever, for example with invalid form input or an aborted or unanswered request. A message now appears, requests are aborted after 60 s, and a reload hint is shown if the page script does not load.
- `library:add` pointed to `library/categories.json` for a new category, which updates replace; the correct file is `library/own/categories.json`.
- Rate limit: if the server reports IPv4 addresses in IPv6 notation (`::ffff:…`), all visitors shared one budget.
- License information: the home and documentation pages no longer call all photos “public domain / CC0”; `/llms.txt` states the license of each photo.

### Security

- A broken `config/config.php` can no longer put a PHP warning with server paths into a response.
- `bin/devimg package` only includes the shipped files from `config/`, so local copies such as `config.php.bak` (with the diagnostics token) no longer end up in the ZIP.
- `/_diag` with diagnostics disabled or a wrong token now responds exactly like an unknown path.

### Update notes

- PHP 8.3 or newer is required; check the PHP version of your hosting before updating.
- When updating from `1.0.0-rc.1` by ZIP, delete `public/index.html`, `public/docs/`, `public/credits/` and `public/assets/legal-links.js` after uploading. Otherwise the web server keeps serving the old pages. `git pull` removes them itself.

## [1.0.0-rc.1] – 2026-12-12

First release candidate.

### Added

- Server cache and resource protection can be switched off independently (`cache.enabled`, `protection.enabled`), as can the client, global and SVG rate limits and the concurrency limit.
- New settings `cache.max_files`, `cache.prune_target_percent`, `protection.client_burst`, `protection.global_burst` and `protection.svg_limit_factor`.
- `php bin/devimg library:add <image>` adds your own JPEG, PNG or WebP photo: rotated upright, downscaled and saved as JPEG without metadata (EXIF, GPS). Existing entries are not overwritten, and the license defaults to “All rights reserved”.
- Folder `library/own/` for your own photos and category titles and descriptions (`categories.json`). It is part of neither Git nor the release package and is kept on updates. The category ID `categories` is reserved.
- Library photos may have no `source_url` (your own pictures).
- Optional settings `site.imprint_url` and `site.privacy_url` for legal notice and privacy links (also in `/api/meta`).
- `library:check` shows how many photos are sample photos and how many are your own.
- Installation as a Git clone following the `stable` branch, see [Updates](docs/installation.md#updates).
- Generator: a note that the font of an SVG may look slightly different depending on the device.
- `composer demo` runs the application locally; load test `composer test:load`.

### Changed

- **SVG is the default placeholder format** instead of PNG (`defaults.placeholder_format`): URLs without a file extension return SVG. Photos remain JPEG. See [Architecture](docs/architecture.md#decisions).
- Rate limits now have a separate burst and refill rate: per client a burst of 300 and 60/min (previously 120 and 120/min), global 1200 and 300/min (previously 1200 and 1200/min); four times as much for SVG.
- Requests wait up to 30 s (previously 5 s) for a free rendering slot.
- Cache: default size 2 GB instead of 200 MB, at most 10,000 files, stored in `cache/ab/` instead of `cache/ab/cd/`. Cached images are streamed from disk instead of being loaded into PHP memory.
- PHP namespace `Tschueller\DevImages` (previously `DevImg`) and Composer package `tschueller/devimages`. URLs, headers and the CLI are unchanged.
- `doctor` points out that it checks the command-line PHP; for the web PHP use `/_diag`.

### Fixed

- Pages with many new images stayed incomplete (429 and 503 responses). With the new defaults, 200 different images load at the first attempt.
- A full cache stored no new images for up to 6 hours; it is now pruned as soon as a limit is exceeded.
- A failed cache write (permissions, full disk) resulted in a 500 error; the image is now delivered.
- An unusable `storage/` caused 500 errors for the photo list and API; they keep working, and log entries go to the PHP error log.
- Rejected requests without a free rendering slot no longer use up rate limit budget.
- PHP 8.5 deprecation notices led to a 500 error.
- Line breaks in placeholder texts were lost in checkouts and packages with CRLF line endings.
- Generator: late preview responses could overwrite the preview or enable copying for another URL; the character limit now counts `\n` like the API.
- Cache keys and ETags now depend on the content of the font file.
- Diagnostics: `doctor` and `/_diag` no longer report SVG as broken without the XML extension and check the raster test images completely.

### Security

- Added a global SVG budget besides the per-client one.
- If `storage/` is unusable, SVG also returns 503 instead of being served unprotected.
- IP addresses are stored as salted hashes and deleted after a few minutes without use.
- The root `.htaccess` blocks Git data, `vendor/`, `node_modules/`, `dist/` and internal files even without `mod_rewrite`.

### Update notes

- If you changed `library/categories.json`, move your entries to `library/own/categories.json` once, because updates replace the shipped file.
- If you use placeholders without a file extension and need PNG, add `.png` or set `defaults.placeholder_format` to `png`.
- Check your own values for `rate_limit_per_minute`, `global_limit_per_minute` and the cache size, then run `php bin/devimg cache:clear` once, see [Updates](docs/installation.md#updates).
- Cached placeholders are rendered again once.
- Library photos with more than 8 million pixels are not offered since `1.0-dev-2`, see below.

## [1.0-dev-2] – 2026-11-30

Development snapshot after an independent review.

### Fixed

- Cache hits could get lost through a concurrent cleanup.
- Cache keys and ETags include the encoding settings and the font.
- SVG placeholders have their own per-client budget and use the rendering slots; text layout is much faster.
- Incompatible size limits in the configuration are detected.
- Generator: copying only after a confirmed preview, strict size input, URL length check, better contrast and keyboard order.
- The release package includes the documentation linked in the README.

### Update notes

- **`limits.max_source_pixels` now defaults to 8,000,000 instead of 16,000,000.** Larger library photos are no longer offered (their ID returns 404). Downscale them or set the previous value, see [Updates](docs/installation.md#updates).

## [1.0-dev-1] – 2026-11-30

First development snapshot: placeholders (PNG, JPEG, WebP, SVG) with automatic contrast, 24 CC0 or public domain sample photos in six categories, web interface, documentation, `llms.txt`, file cache with resource protection, operator CLI and tests.
