# Development

How to contribute: [CONTRIBUTING.md](../CONTRIBUTING.md). Structure of the code: [architecture](architecture.md).

## 1. Prerequisites

- PHP 8.3 or newer with `gd` (FreeType, WebP), `mbstring`, `zip`, `curl`
- Composer
- optional: Node.js 20 or newer with Edge or Chrome (browser tests), Apache 2.4 with mod_php (Apache checks)

## 2. Run locally

```
composer demo
```

Then open `http://127.0.0.1:8080/`. The PHP development server handles one request at a time; `dev/router.php` mimics the `.htaccess` rules.

Runtime data is written to `storage/`. Another configuration can be given with the environment variable `DEVIMG_CONFIG`, `php bin/devimg doctor` checks the environment.

## 3. Tests

Run `composer install` once, and `npm install` in `tests/browser` for the browser tests.

| Command | Checks | When |
|---|---|---|
| `composer test` | PHP tests (also separately: `test:unit`, `test:integration`) | before every commit |
| `composer test:browser` | web interface, interaction, accessibility (WCAG 2.2 AA) | changes in `public/` or `src/Pages/` |
| `composer test:apache` | `.htaccess`, access rules, headers, parallel requests; needs `DEVIMG_HTTPD` (path to Apache) | changes to `.htaccess` |
| `composer test:load` | 200 images per type, including SVG avatars, on first and repeat loads | changes to cache or resource protection |

The local browser run writes the README screenshot to `tests/browser/output/generator-readme.png` with the example host shown in the URL field. Review it before updating `docs/images/generator.png`.

Run `composer test:load` with `KIND=avatar` to test repeated SVG avatar requests. The second local pass checks that every response is a server cache hit.

Further settings are listed at the top of the scripts (`tests/browser/run.mjs`, `tests/browser/load.mjs`, `tests/apache/run.php`). CI (`.github/workflows/tests.yml`) runs `composer test` on Linux with PHP 8.3, 8.4 and 8.5 for every push and pull request. If that passes, it builds the installation ZIP and keeps it for 14 days as the artifact `package` of the workflow run, without publishing anything.

**Load test against an installation** (`BASE=https://<host> composer test:load`): it creates real load. On shared hosting, pick a quiet time and start with `COUNT=20`.

## 4. Conventions

- No new runtime dependencies without a clear benefit.
- If the appearance of images changes, increase `RENDER_VERSION` in `PlaceholderSpec`, `AvatarSpec` or `PhotoRenderer`.
- Add new settings to `config.defaults.php`, `ConfigValidator`, `config.example.php` and the [configuration](configuration.md) together.
- Write line breaks in PHP strings as `"\n"`, never as a real line break (`LineBreakTest`).
- No functions deprecated in PHP 8.5 such as `imagedestroy()` or `curl_close()`.
- Line endings are LF (`.gitattributes`).

### Source code documentation

Every class, every public method and every top-level JavaScript function gets a doc block stating its purpose, with a `@param` per parameter; `@return` and `@throws` where needed. Comments explain the why. `CodeDocumentationTest` checks this.

## 5. Release

Every package and every state installed on a server is a release with its own version number.

### Version

[Semantic Versioning](https://semver.org/): `1.0.0-rc.1` is a release candidate, `1.0.0` the release. A number is never reused. It is defined only in `ApiController::VERSION`; `version` in `/api/meta` and the ZIP name are derived from it.

### Branches

| Branch / tag | Content |
|---|---|
| `main` | ongoing development |
| `stable` | only approved stable releases (`x.y.z`), moves forward only (never force-push) |
| Tag `v<version>` | state of a release or release candidate |

Production installations using Git follow `stable`. Release candidates are installed by tag or ZIP.

### Procedure

1. Set the version in `ApiController::VERSION`.
2. In `CHANGELOG.md`, turn “Unreleased” into a section `## [<version>] – YYYY-MM-DD`; mark update notes clearly.
3. `composer test`, plus the other tests depending on the change.
4. Commit.
5. `git tag -a v<version> -m "DevImages <version>"`, then `composer test -- --filter ReleaseTest`.
6. `git push origin main v<version>`. **Pushing the tag publishes the release** (see below).
7. Check that the workflow run of the tag succeeded and that the release has its ZIP.
8. Stable releases only, after step 7: `git push origin "v<version>^{commit}:refs/heads/stable"`.

`ReleaseTest` checks that version, change log and tag match. A package with unreleased changes is named `…+unreleased.zip`.

**Patch release while `main` contains unfinished work:** commit on `stable`, run steps 1 to 5 there, `git push origin v<version>`, check the run (step 7), then `git push origin stable` and merge `stable` into `main`.

### Automated GitHub release

A pushed tag `v<version>` runs the tests and builds the ZIP from the tagged commit. Only if both succeed, the workflow creates the GitHub release `DevImages <version>` and attaches `devimages-<version>.zip`; a release candidate is marked as pre-release. It publishes nothing if the tag differs from `ApiController::VERSION` or `CHANGELOG.md` still has entries under “Unreleased”. It uses the built-in `GITHUB_TOKEN`; no further access token is needed.

If the run fails for a passing reason (for example a network error), start its failed jobs again on GitHub. If the code has to change, do not move the tag: release the fix under the next version number.

The release does not install anything: deployment to a server remains a manual step ([installation](installation.md)).

**Package without releasing:** `php bin/devimg package` writes `dist/devimages-<version>.zip` locally, from the files in the working directory (so commit first). Alternatively take the artifact `package` of any workflow run.
