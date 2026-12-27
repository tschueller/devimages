# Configuration

All settings of DevImages in one place. **The defaults are meant for the normal case; no configuration file is needed.**

## How configuration works

- `config/config.defaults.php` holds all default values. **Do not change** this file, updates replace it.
- Your changes go into `config/config.php`. That file is not part of the package and survives updates. Use `config/config.example.php` as a template.
- Enter **only what you want to change**. Everything else comes from the defaults.
- Changes take effect immediately, without a restart.

```php
<?php
return [
    'site' => [
        'imprint_url' => 'https://example.com/legal',
    ],
    'protection' => [
        'client_burst' => 500,
    ],
];
```

Rules:

- Write numbers and `true`/`false` **without** quotes: `500`, not `'500'`.
- An invalid value or an unknown name is ignored; the default applies. Values outside the allowed range are not capped but ignored entirely.
- `php bin/devimg config:check` and the [diagnostics](installation.md#verify) list ignored entries.
- The environment variable `DEVIMG_CONFIG` can point to another file.

## What operators typically change

| Goal | Setting |
|---|---|
| Link legal notice and privacy policy | `site.imprint_url`, `site.privacy_url` |
| Show a disclaimer | `site.disclaimer_notice`, `site.disclaimer_url` |
| Fit the cache to the disk quota | `cache.max_size_mb`, `cache.max_files` |
| Allow more new images per client | `protection.client_burst`, `protection.rate_limit_per_minute` |
| Other default format or background colour | `defaults.*` |
| Fixed address in `/llms.txt` | `site.base_url` |
| Switch on diagnostics briefly | `diagnostics.token` |
| Behind a proxy or CDN | `protection.trusted_proxies` |
| Collect errors with the other PHP logs | `log.use_php_error_log` |

Everything else can usually stay as it is.

## All settings

### Pages and links

| Setting | Default | Values | Meaning and effect |
|---|---|---|---|
| `site.repository_url` | `'https://github.com/tschueller/devimages'` | like `site.imprint_url` | “GitHub” link to the project at the bottom of the pages; empty = no link |
| `site.imprint_url` | empty | `https://…`, `http://…` or a path starting with `/`, at most 500 characters | “Legal notice” link at the bottom of the pages; empty = no link |
| `site.privacy_url` | empty | as above | “Privacy policy” link |
| `site.disclaimer_notice` | empty | one line of plain text, at most 300 characters | short version of a disclaimer, shown as an info box in the page content; no HTML or Markdown |
| `site.disclaimer_url` | empty | like `site.imprint_url` | “Disclaimer” link at the bottom of the pages and, with a notice, “Learn more” next to it |
| `site.base_url` | empty | `https://host` with optional port and path | base address in `/llms.txt`; empty = derived from the request |

**Your own pages** (legal notice, privacy policy, disclaimer) are optional. The links can point anywhere. To keep the pages on this instance:

1. Copy `resources/page.example.html` to `public/own/`, for example as `public/own/privacy.html`.
2. Write your text in the copy.
3. Set the link: `'privacy_url' => '/own/privacy.html'`.

No release contains `public/own/`, and updates leave it unchanged. Use `.html` files: the shipped `.htaccess` adds the security headers to them, but not to PHP files of your own. The configured footer links do not appear on your pages by themselves.

### Image defaults

They apply when the URL does not say otherwise.

| Setting | Default | Values | Meaning and effect |
|---|---|---|---|
| `defaults.placeholder_format` | `'svg'` | `png`, `jpg`, `webp`, `svg` | format of placeholders without a file extension. SVG placeholders are not stored on the server ([trade-off](architecture.md#decisions)) |
| `defaults.photo_format` | `'jpg'` | `jpg`, `webp`, `png` | format of photos without a file extension |
| `defaults.placeholder_bg` | `'d1d5db'` | 6 hex digits without `#` | background colour of placeholders |
| `defaults.jpeg_quality` | `85` | 30–100 | higher = better quality, larger files |
| `defaults.webp_quality` | `80` | 30–100 | as above |
| `defaults.png_compression` | `6` | 0–9 | higher = smaller files, more processing time |

If you change quality or compression, the affected images are generated again once.

### Request limits

These limits always apply, even with resource protection switched off. Larger values mean more processing time and memory per request.

| Setting | Default | Values | Meaning and effect |
|---|---|---|---|
| `limits.min_size` | `10` | 10–2000, multiple of 10 | smallest width and height in pixels |
| `limits.max_size` | `2000` | 10–4000, multiple of 10 | largest width and height in pixels |
| `limits.max_pixels` | `4000000` | 100–16 000 000 | largest area (width × height) |
| `limits.max_text_length` | `200` | 1–1000 characters | longest label |
| `limits.max_text_lines` | `10` | 1–50 | maximum number of lines |
| `limits.max_url_length` | `2000` | 256–8000 bytes | longest address (path and parameters); longer = HTTP 414 |
| `limits.max_source_pixels` | `8000000` | 10 000–40 000 000 | largest photo in the library; larger ones are not offered. PHP needs about 10 bytes per pixel, which must fit `memory_limit` |
| `limits.time_limit` | `20` | 1–120 seconds | PHP run time per request; the waiting time `protection.lock_wait_ms` is added |

Dependencies: if `min_size` is larger than `max_size`, the defaults apply to both. If not even `min_size × min_size` fits into `max_pixels`, the default applies to `max_pixels`.

Avatars accept 16–512 whole pixels within these limits. If no size fits, the generator hides the Avatar tab and the endpoint returns HTTP 400.

### Cache

Raster images and SVG avatars stored on the server; background in [resource protection and cache](resource-protection.md#cache).

| Setting | Default | Values | Meaning and effect |
|---|---|---|---|
| `cache.enabled` | `true` | `true`, `false` | `false`: every image is generated anew on every request |
| `cache.max_size_mb` | `2048` | 1–100 000 MB | size limit |
| `cache.max_files` | `10000` | 1–1 000 000 | maximum number of stored images (inode quota) |
| `cache.ttl_days` | `30` | 1–3650 days | images nobody has requested for this long are removed |
| `cache.prune_target_percent` | `80` | 10–95 | when a limit is exceeded, the cache is pruned down to this share |
| `cache.prune_interval_minutes` | `360` | 1–10 080 | interval of the regular cleanup |
| `cache.http_max_age` | `604800` | 0–31 536 000 seconds | how long browsers may keep an image (`Cache-Control: max-age`); applies without a server cache too |

### Resource protection

Applies only to **newly generated** images. What the mechanisms do and when each one takes effect: [resource protection and cache](resource-protection.md).

| Setting | Default | Values | Meaning and effect |
|---|---|---|---|
| `protection.enabled` | `true` | `true`, `false` | main switch; `false` switches off all of the following mechanisms |
| `protection.client_limit_enabled` | `true` | `true`, `false` | rate limit per client address |
| `protection.client_burst` | `300` | 1–1 000 000 | burst capacity: this many new images are possible at once per address |
| `protection.rate_limit_per_minute` | `60` | 1–100 000 | refill rate per minute |
| `protection.global_limit_enabled` | `true` | `true`, `false` | global rate limit of all clients together |
| `protection.global_burst` | `1200` | 1–10 000 000 | global burst capacity |
| `protection.global_limit_per_minute` | `300` | 1–1 000 000 | global refill rate per minute |
| `protection.svg_limit_enabled` | `true` | `true`, `false` | rate limits for SVG too (separate budgets) |
| `protection.svg_limit_factor` | `4` | 1–100 | SVG budgets = raster values × factor |
| `protection.concurrency_enabled` | `true` | `true`, `false` | limits simultaneous generations |
| `protection.max_concurrent_generations` | `4` | 1–32 | generation slots; more = faster with many images, more CPU and RAM |
| `protection.lock_wait_ms` | `30000` | 100–120 000 ms | how long a request waits for a free generation slot, then HTTP 503 |
| `protection.trusted_proxies` | `[]` | list of single IP addresses (no ranges such as `10.0.0.0/8`) | proxies whose statement of the client address (`X-Forwarded-For`) is trusted |

Dependencies: if both the per-client and the global rate limit are off, SVG is unlimited too. `global_burst` should be well above `client_burst`, otherwise a single address can use up the global budget on its own.

### Access and diagnostics

| Setting | Default | Values | Meaning and effect |
|---|---|---|---|
| `http.allow_cross_origin` | `true` | `true`, `false` | sends CORS headers: scripts on other sites may read images and `/api/…` (`fetch`, canvas), and cross-origin isolated pages may embed the images. A normal `<img>` on another site works with `false` too |
| `diagnostics.token` | empty | empty or 16–200 characters | enables [`/_diag`](installation.md#verify); set only temporarily |

### Error log

| Setting | Default | Values | Meaning and effect |
|---|---|---|---|
| `log.use_php_error_log` | `false` | `true`, `false` | `false`: internal errors go to `storage/logs/devimg.log`. `true`: they go to PHP's error log, each line starting with `DevImages:`; destination and rotation then follow the PHP settings |

Fatal errors and deprecation notices always go to PHP's error log. To choose its file on a server with PHP-FPM or CGI, put a `.user.ini` into the web root (`public/`); updates keep it:

```ini
log_errors = on
error_log = "/absolute/path/outside/the/web/root/devimages-errors.log"
```

The folder must exist, be writable and be allowed by `open_basedir` if your host sets that. The command line does not read `.user.ini`: with `true`, errors of `bin/devimg` (for example a cron job) go to the error log of the command line PHP.

### Paths

Relative to the project folder or absolute. Normally leave them unchanged.

| Setting | Default | Meaning and effect |
|---|---|---|
| `paths.library` | `'library'` | photo library |
| `paths.storage` | `'storage'` | runtime data; must be writable |
| `paths.font` | `'resources/fonts/NotoSans-Bold.ttf'` | placeholder font. Avatars use their bundled Noto Sans faces |

**With the default paths and `public/` as web root there is nothing to adjust.** Only if you change `paths.library` or `paths.storage` yourself, create those folders outside the web root: the shipped access rules only cover the default locations.
