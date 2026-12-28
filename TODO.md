# TODO

Possible extensions that are deliberately not implemented yet. Please discuss one in an issue before implementing it (see [CONTRIBUTING.md](CONTRIBUTING.md)).

## Planned extensions

- **Dynamic IP allowlist:** authenticated registration that grants access for a limited time.

## Optional enhancements

Ideas to consider in the future, without a commitment to implementation.

- **Font-independent SVG placeholders:** evaluate paths, as used for avatar initials, for short texts and the default size label, where the look matters most and files stay small. A test with 600 × 400 px took about 20% more time; the size label grew from 0.4 to 2.3 KB, but a text of 200 characters from 1 to 48 KB. Decide between a length limit and a URL parameter, and what happens to characters that Noto Sans lacks, such as emoji.
- **Custom font for SVG placeholders with text:** let the URL name a font of the target system, for placeholders that keep `<text>`. In an `<img>`, only fonts installed on the viewer's device work, not web fonts of the page. Line breaks and size are measured with Noto Sans, so other fonts may need more room. Validate the name strictly, because it ends up in the SVG.
- **Server cache for SVG placeholders:** review together with the two ideas above. SVG placeholders are not cached today because they are cheap and arbitrary texts would fill the cache. Paths and long texts (about 43 ms for 200 characters) change that balance. Avoid that one-off texts displace photos and avatars, and include every new parameter in the cache key.
- **Digits in avatar initials:** allow one or two characters from the currently supported letters and ASCII digits, such as `A7` or `42`. Update API and generator validation, verify the rendered images and document the rule in `/docs/` and `/llms.txt`.
