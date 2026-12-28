# Installation and operation

Upload DevImages, point the web root to `public/`, done. **You do not need your own `config.php` for normal operation.**

## Requirements

- PHP 8.3 or newer, **8.4 or newer recommended**, with the extensions `gd` (FreeType, JPEG, PNG, WebP) and `mbstring`; `exif` is optional.
- Apache with `.htaccess` and `mod_rewrite`; `mod_headers` recommended. Other web servers have not been tested.
- Write permission for the `storage/` folder.
- Disk space: the cache uses up to about 2.4 GB ([configurable](configuration.md#cache)).

You do not need a shell, Composer, a database or a cron job.

## Installation

### From the ZIP package

1. Unpack the release ZIP into the directory of your domain or subdomain, including the `.htaccess` files.
2. Point the web root to the `public/` subfolder.
3. Set the PHP version of the domain to 8.4 or newer (at least 8.3).
4. [Verify](#verify).

### On shared hosting

Without a shell, FTP is enough: create a subdomain in your provider's control panel, unpack the ZIP locally and upload its content into the subdomain's directory, then follow steps 2 to 4 above. With a small disk quota, lower `cache.max_size_mb` and `cache.max_files`.

### With Git

With a shell on the server, no `composer install` needed:

```
git clone --branch stable https://github.com/tschueller/devimages.git devimages
```

`stable` contains only approved releases. Then follow steps 2 to 4.

## Web root and write permissions

**The web root should point to `public/`.** Then source code, configuration, images and runtime data cannot be reached over the web.

If you cannot set that and the web root points to the project folder, the shipped `.htaccess` redirects to `public/` and blocks everything else. This requires the server to evaluate `.htaccess` files.

The service writes only to `storage/` (usually permissions 755 or 775).

## Verify

1. The start page shows an image preview.
2. The footer of the start page shows the installed version. `https://<host>/api/meta` reports it in `version`.
3. These addresses answer with **403 or 404**, never with content:

```
https://<host>/config/config.defaults.php
https://<host>/src/App.php
https://<host>/library/images/earthrise.json
https://<host>/.git/config
```

**Diagnostics when something is wrong:** temporarily put a random token of at least 16 characters into `config/config.php`, then open `https://<host>/_diag?token=<token>`. Every check shows `ok`, `warn` or `fail` with an explanation. **Remove the token afterwards.**

```php
<?php
return ['diagnostics' => ['token' => '<long-random-word>']];
```

With a shell, `php bin/devimg doctor` works too, but the command line PHP can differ from the web server's PHP.

## Configuration

Only if needed: copy `config/config.example.php` to `config/config.php` and enter the values you change ([configuration](configuration.md)). This is how public instances link their privacy policy and legal notice, for example.

Your own photos belong in `library/own/` ([photo library](photo-library.md)). They are publicly accessible.

## Updates

An update does not overwrite your data:

| Your data | During an update |
|---|---|
| `config/config.php` | stays unchanged |
| `library/own/` (photos, metadata, `categories.json`) | stays unchanged |
| `public/own/` ([your own pages](configuration.md#pages-and-links)) | stays unchanged |
| `public/.user.ini` (PHP settings of your host, see [error log](configuration.md#error-log)) | stays unchanged |
| `storage/` | stays |

Everything else belongs to the application and is replaced. Do not change anything there. Read the notes in the [change log](../CHANGELOG.md) first, for example about new PHP requirements.

- **ZIP:** upload the content of the new package over the existing installation and overwrite files. Do not delete anything first and do not “synchronise”.
- **Git:** `git pull --ff-only`. Never use `git clean -x`: it deletes your data.

Then [verify](#verify) as above.

## Maintenance

Normal operation needs no maintenance; the cache cleans itself. Back up `config/config.php`, `library/own/`, `public/own/` and, if you have one, `public/.user.ini`.

- **Empty the cache:** `php bin/devimg cache:clear`, or delete the content of `storage/cache/`. That is possible at any time.
- **Do not delete while the service is running:** `storage/locks/`, `storage/ratelimit/` and `storage/state/`. Otherwise all rate limits start over, and for a moment more images can be generated at once than intended. Always keep the file `storage/.htaccess`.
- **Log:** `storage/logs/devimg.log` is only created with the first error. To collect errors with your other PHP logs instead, see [error log](configuration.md#error-log).
- **Optional:** `php bin/devimg cache:prune` as a daily cron job takes the cleanup out of the requests.

## Troubleshooting

| Symptom | Remedy |
|---|---|
| Everything except the start page returns 404 | `.htaccess` or `mod_rewrite` is not active |
| 500 or 503 `service_unavailable` | read the log (for `internal_error` with the reference shown), check write permission for `storage/` |
| Avatar font check fails | Check all four Noto Sans files under `resources/fonts/` against the release package |
| Raster images or their lettering are missing | `gd` without FreeType or WebP: run the diagnostics |
| 429 or 503 `busy` | [Resource protection](resource-protection.md#adjusting-the-values) |
| Your own photo is missing | `php bin/devimg library:check` or the diagnostics |
| No TLS certificate can be issued | `.htaccess` blocks `/.well-known/`; issue the certificate at your provider |
