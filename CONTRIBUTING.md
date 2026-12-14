# Contributing to DevImages

Setup, tests, code conventions and releases are described in [docs/development.md](docs/development.md), the structure in [docs/architecture.md](docs/architecture.md).

## Process

1. Propose larger changes as an issue first; send small fixes directly as a pull request.
2. Change only what is necessary.
3. Every change in behaviour needs a test that checks the **actual result** (image content, headers, what is displayed), not just the status code. `composer test` must pass.
4. Describe briefly in the pull request: what, why, how it was verified.

Add changes that affect users or operators to [CHANGELOG.md](CHANGELOG.md) under “Unreleased”.

## Language and commits

Code, comments, file names, commit messages, documentation and all texts of the application are in **English**.

Write commit messages in the imperative, short and precise (up to 72 characters if possible), for example `Fix line breaks in SVG placeholders`. Add a message body only when it is needed to understand the change.

## New URL parameters

Validate the parameter, include it in the cache key and describe it in two places:

- on the documentation page `src/Pages/docs.php`,
- for `/llms.txt`: this text reference is generated from the configuration and the photo library on every request, there is no file. Maintain its fixed texts in `src/Controller/DocsController.php`.

## Contributing photos

Only photos that are CC0 or public domain are shipped, with proof of origin and complete metadata ([requirements](docs/photo-library.md#licenses)). Then run `php bin/devimg library:credits`.

## Security issues

Do not report them as an issue; follow [SECURITY.md](SECURITY.md).
