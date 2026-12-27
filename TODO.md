# TODO

Possible extensions that are deliberately not implemented yet. Please discuss one in an issue before implementing it (see [CONTRIBUTING.md](CONTRIBUTING.md)).

## Planned extensions

- **Dynamic IP allowlist:** authenticated registration that grants access for a limited time.

## Optional enhancements

Ideas to consider in the future, without a commitment to implementation.

- **Font-independent SVG avatars:** prototype rendering initials as SVG paths. Compare the rendered glyph shapes for all four weights in a browser without Noto Sans installed. Assess file size, implementation effort and font licensing before deciding whether to adopt the approach. Evaluate placeholders separately.
- **Digits in avatar initials:** allow one or two characters from the currently supported letters and ASCII digits, such as `A7` or `42`. Update API and generator validation, verify the rendered images and document the rule in `/docs/` and `/llms.txt`.
