# DevImages – Project Instructions

Binding for everyone working on the project, including AI assistants. General contribution rules and conventions: [CONTRIBUTING.md](CONTRIBUTING.md); tests: [docs/development.md](docs/development.md#3-tests).

## Releases and version number

- Every package and every state installed on a server is a release with **its own version number**. The procedure in [docs/development.md](docs/development.md#5-release) is binding.
- The application version (`ApiController::VERSION`), the section in `CHANGELOG.md`, the Git tag `v<version>` and the ZIP name always match. `ReleaseTest` and `bin/devimg package` check this; do not bypass or weaken these checks.
- Before installing or publishing while there are entries under “Unreleased”, ask whether the version number should be updated.
- Commit, tag, push, advancing `stable` and deployment require explicit approval.
- Pushing a tag `v<version>` publishes a public GitHub release automatically (`.github/workflows/tests.yml`). Approval to push such a tag is approval to publish that release.

## Branches

- `main` is for ongoing development.
- `stable` contains only approved stable releases (`x.y.z`, no release candidates). It moves forward only (fast-forward), never by force-push.
- Version tags `v<version>` mark the state of each release and release candidate.
- Production installations using Git follow `stable` and update with `git pull --ff-only`. Release candidates are installed by tag or ZIP.
- Do not introduce further permanent branches or deployment automation. The release workflow only publishes GitHub releases; deployment stays manual.
- Procedure and commands: [docs/development.md](docs/development.md#branches).

## Update safety

A normal update (unpacking the ZIP over the installation or `git pull`) must neither overwrite nor delete operator data, and must not require backing it up and restoring it.

- Operator data lives only in `config/config.php`, `library/own/` (photos, metadata, `categories.json`), `public/own/` (the operator's own pages) and `.user.ini` (PHP settings of the host). It is never versioned and never packaged.
- Do not introduce a versioned file that operators are meant to edit.
- `library:add` and new categories do not modify any `categories.json`.
- `UpdateSafetyTest` guards these rules.

## Security

- The preferred web root is `public/`. New internal folders get an `.htaccess` with `Require all denied`; new internal files in the root directory must be blocked by the root `.htaccess`. Add the paths to `composer test:apache`.
