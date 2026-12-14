# Security

## Reporting a vulnerability

Please report it privately, not as a public issue: use GitHub’s [private vulnerability reporting](https://github.com/tschueller/devimages/security/advisories/new) or send it to **security@schueller.me**. Name the version, describe the problem, give the steps to reproduce it and the impact you expect. The newest published version is supported.

## What DevImages protects

DevImages has no user accounts, no uploads through the web and no database. Requests change nothing but the service's own runtime data.

- Input is checked before any work is done; text in SVG is escaped, so embedded scripts are not possible.
- No shell calls, no file paths built from input.
- Internal files live next to the web root `public/` and are additionally blocked by `.htaccess`.
- [Resource protection](docs/resource-protection.md) limits how many new images are generated.
- Error messages contain no server paths, and PHP messages are not displayed.

## What you need to take care of as an operator

- **Point the web root to `public/`.** If that is not possible, the server must evaluate the shipped `.htaccess` files. Web servers other than Apache do not read them: there, `public/` as web root is mandatory.
- **Check the blocked addresses** as described in [installation](docs/installation.md#verify).
- Use **HTTPS**.
- Keep **PHP at 8.3 or newer** (8.4 or newer recommended) and DevImages up to date.
- **All photos you add are publicly accessible**, whatever their license. Only store images that anyone may see.
- **Diagnostics token:** DevImages needs no database credentials and no API keys. The only secret is the optional [diagnostics token](docs/installation.md#verify). Set it only temporarily.
- **Own paths:** the default locations for images and runtime data are protected. Only if you change `paths.library` or `paths.storage`, choose folders outside the web root.
- **Privacy:** the web server usually logs IP addresses; for resource protection DevImages stores only a hash of them, for a short time. Publicly run instances usually need a privacy policy, which you can link with [`site.privacy_url`](docs/configuration.md#pages-and-links).

## Limitations

- **No DDoS protection:** the number of requests and the traffic are not limited. That takes measures at your hosting provider or a service in front.
- Waiting requests occupy PHP processes: many simultaneous requests for new images can delay other requests by up to 30 seconds.
- **No access control:** whoever can reach the service may use it. For internal use, restrict access on the web server.

These measures are verified by automated tests and code review, not by an external penetration test. Complete security cannot be guaranteed.
