# Third-party notices

DevImages itself is licensed under the MIT License (see [`LICENSE`](LICENSE)). The following bundled assets are **not** covered by that license.

## Fonts

| Asset | License | Source |
|---|---|---|
| `resources/fonts/NotoSans-Bold.ttf` (Noto Sans Bold) | SIL Open Font License 1.1 (`resources/fonts/OFL.txt`) | https://github.com/notofonts/noto-fonts (retrieved via googlefonts/noto-fonts, 2026-11-30) |
| `resources/fonts/NotoSans-Regular.ttf`, `NotoSans-Medium.ttf`, `NotoSans-SemiBold.ttf` (avatar weights 400, 500, 600) | SIL Open Font License 1.1 (`resources/fonts/OFL.txt`) | [Noto Sans hinted TrueType files](https://github.com/notofonts/noto-fonts/tree/main/hinted/ttf/NotoSans) (retrieved 2026-12-26) |

## Sample images

All sample images in `library/images/` are public domain or CC0. Author, license, license URL and source of every image are stored in the matching `.json` file and listed in `library/CREDITS.md` (generated). The images were retrieved from Wikimedia Commons on 2026-11-30; license information was read from the Commons metadata of each file. No independent legal review has been performed.

## Runtime dependencies

None. The application uses only PHP and its bundled extensions (`gd`, `mbstring`; `exif` optional).

## Development tools (not part of the release package)

| Tool | License |
|---|---|
| PHPUnit | BSD-3-Clause |
| playwright-core | Apache-2.0 |
| axe-core | MPL-2.0 |
