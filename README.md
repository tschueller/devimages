# DevImages

DevImages is a self-hosted image service for software and web developers. It serves configurable placeholder images, avatars and free-to-use sample photos by URL – for development, prototypes, automated tests and documentation.

![The DevImages generator with a sample photo and its image URL](docs/images/generator.png)

An address in `<img src>`, CSS or Markdown is all it takes. The service needs nothing but PHP: no database, no external services and no API key, and it runs on shared hosting.

## Features

- **Placeholders** as SVG, PNG, JPEG or WebP with your own size, colour and label; the text colour adapts to the background.
- **Avatars** with one or two letters or digits, or a guest icon. Choose a circle, rounded square or square in SVG, PNG or WebP.
- **Sample photos** (CC0 or public domain) in six categories: random, reproducible or specific, cropped to fit.
- **Your own photos** can be added without changing any code.
- **Generator** in the browser, documentation at `/docs/` and a text reference for coding agents at `/llms.txt`.
- **Resource protection and caching**, so that a small server is not overloaded.

## Examples

```url
GET /placeholder/600x400.png
GET /placeholder/300
GET /placeholder/800x200.svg?bg=1e293b&text=Hero%20banner
GET /placeholder/400x200.png?text=Line%20one%0ALine%20two
GET /avatar/80.svg?initials=TS
GET /avatar/32.png?initials=TS&shape=rounded&weight=700&fontsize=50&seed=team-7
GET /photo/800x600.jpg?category=nature&seed=card-1
GET /photo/1200x630.webp?id=earthrise
```

```html
<img src="https://<your-instance>/placeholder/400x300.png?text=Product" width="400" height="300" alt="">
```

Avatar sizes range from 16 to 512 pixels within the server limits. Initials look the same in SVG, PNG and WebP, whatever fonts the viewer’s device has. A few rare letters are an exception, see `/docs/`.

For photos, the same `seed` or `id` returns the same image; without either, the photo is random. Photo and placeholder widths and heights are multiples of 10 (by default 10 to 2000 pixels, at most 4 million pixels). The `/docs/` page of every instance lists all parameters and error messages.

## Quick start

**Try it locally** (from the repository; PHP 8.3 or newer, 8.4 recommended, with `gd` and `mbstring`):

```
composer demo
```

Then open <http://127.0.0.1:8080/>, stop with Ctrl+C. Without Composer: `php -S 127.0.0.1:8080 -t public dev/router.php`.

**Run it on a web server** (ready-made release package): unpack the ZIP and point the web root to the `public/` folder. No configuration is needed. See [installation](docs/installation.md).

## Documentation

| I want to … | Document |
|---|---|
| use images by URL | `/docs/` and `/llms.txt` of the running instance |
| install and update the service | [Installation and operation](docs/installation.md) |
| change a setting | [Configuration](docs/configuration.md) |
| understand what happens under many requests | [Resource protection and cache](docs/resource-protection.md) |
| run the service securely or report a vulnerability | [Security](SECURITY.md) |
| add my own photos | [Photo library](docs/photo-library.md) |
| know what has changed | [Change log](CHANGELOG.md) |
| contribute | [Contributing](CONTRIBUTING.md), [development](docs/development.md), [architecture](docs/architecture.md) |

## License

Code: [MIT](LICENSE). The fonts and the sample photos have their own free licenses: [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md), [image credits](library/CREDITS.md).
