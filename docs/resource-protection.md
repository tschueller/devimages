# Resource protection and cache

**Generating** an image costs processing time and memory; **delivering** a stored one costs little. DevImages therefore limits generation. All numbers are the defaults.

## Overview

| Protection | Purpose | When the limit is reached |
|---|---|---|
| Limits per request (size, text) | no oversized single images | HTTP 400 |
| Cache | generate each image only once | old images are deleted |
| Rate limit per client | one client cannot generate without bound | HTTP 429 |
| Global rate limit | neither can many clients together | HTTP 503 |
| At most 4 generations at a time | the server is not overrun | wait, after 30 s HTTP 503 |

A request passes these stages:

1. **Does the browser still have the image?** Then it does not ask at all, or gets “not modified” (HTTP 304).
2. **Is it in the server cache?** Then it is delivered. This is where most requests end.
3. **Otherwise it is generated:** Is there a token left? Is a generation slot free? Then a token is taken, the image is generated and stored.

## Rate limits (token buckets)

Every **newly generated** image costs one token, whatever its size. The method is called a **token bucket**: each client has a bucket of tokens, its budget.

- **Burst capacity:** the size of the bucket, that is, how many new images are possible at once.
- **Refill rate:** how many tokens come back per minute until the bucket is full again.

| | Raster (PNG, JPEG, WebP) | SVG |
|---|---|---|
| per client | 300, then 60 per minute | 1200, then 240 per minute |
| all together | 1200, then 300 per minute | 4800, then 1200 per minute |

Images from the cache, responses with HTTP 304, the redirect for a random photo, the web pages and `/api/…` cost **no token**. A token is only taken when a generation actually starts.

**Raster and SVG have separate budgets**, but they share the 4 generation slots and the server's processing power.

## Generation slots

At most 4 images are generated at a time; further requests wait for up to 30 seconds. Waiting is better than rejecting right away, because a browser does not reload a failed image. If several requests ask for the **same** new image, it is generated only once.

Waiting requests do occupy PHP processes, though. If the hosting has only a few, other requests have to wait during that time too.

## Cache

| | Server cache | Browser cache |
|---|---|---|
| Where | on the server (`storage/cache/`) | at the visitor |
| What | raster images and SVG avatars | all images, including SVG |
| How long | up to 30 days after the last request, as long as there is room | 7 days without asking, then revalidation (HTTP 304) |
| Effect | saves generation; the request still arrives and costs some server resources | within the 7 days there is usually no request at all |

- **SVG placeholders bypass the server cache.** They take milliseconds to create, and arbitrary texts would fill the cache. The default SVG budget is four times the raster budget.
- Placeholders **without a file extension are SVG**. For frequent requests without a browser cache, for example in automated tests, append `.png`: a stored PNG costs no token anymore.
- The cache is limited to **2048 MB** and **10,000 files**. Beyond that, the images unused for the longest time are deleted until 80 % is in use. With many large photos the size limit applies (200 of them can take over 1 GB), with small images the file limit.
- The header `X-DevImg-Cache` shows `HIT`, `MISS` or `NONE` (without server cache).

### Avatars on live websites

Use stable URLs such as `/avatar/48.svg?initials=TS` to reuse cached images across visitors. All avatar formats share the server cache limits. On a miss, SVG avatars use the SVG budget and PNG and WebP use the raster budget.

## Example: a page with 200 images

A development page embeds 200 different photos.

- **First load:** the budget (300) is enough. The browser requests many images at once, 4 are generated at a time, the rest waits. Whether all of them arrive depends on how fast the server is: a request that has to wait longer than 30 seconds gets HTTP 503. With small images this usually works out, with very large photos or a slow server not necessarily.
- **Reload:** images already generated come from the browser or server cache and cost no token. Only missing ones are still generated.
- **200 more new images right afterwards:** a little over 100 tokens are left, and one is added every second. Some requests are rejected with HTTP 429; after about 100 seconds there is enough for all 200 again.
- **Other visitors** have their own budget. Shared are the global budget, the 4 generation slots and, behind the same internet address (office, VPN), the per-client budget too.
- **As placeholders without a file extension** (SVG) they count against the SVG budget of 1200.

## HTTP 429 and HTTP 503

The `Retry-After` header says after how many seconds another attempt makes sense.

| Status, `code` | Message | Cause |
|---|---|---|
| HTTP 429 `rate_limited` | Too many new images requested from your address | own budget used up |
| HTTP 503 `busy` | The service is at its generation limit | global budget used up |
| HTTP 503 `busy` | Too many images are being generated / The server is busy generating this image | no turn within the waiting time |
| HTTP 503 `service_unavailable` | cannot generate new images at the moment | `storage/` not writable |

## Adjusting the values

| Problem | Setting | Price |
|---|---|---|
| Pages with more than 300 new images | raise `client_burst`, keep `global_burst` well above it | one client can cause more load |
| Frequent HTTP 429 | raise `rate_limit_per_minute` | the same, permanently |
| HTTP 503 “generation limit” | raise `global_burst`, `global_limit_per_minute` | more total load |
| HTTP 503, single images missing | raise `lock_wait_ms` or, with spare processing power, `max_concurrent_generations` | processes occupied longer, or more CPU and RAM |
| Other applications on the server suffer | lower both | HTTP 503 more likely |
| Cache too large for the hosting | lower `cache.max_size_mb`, `cache.max_files` | more regeneration |

In a closed, trusted network you can switch off the protection entirely (`protection.enabled`) or in parts (`client_limit_enabled`, `global_limit_enabled`, `svg_limit_enabled`, `concurrency_enabled`). A faulty loop can then use the server to capacity. All values: [configuration](configuration.md#resource-protection).

## Who counts as one client?

The IP address; with IPv6, the network (`/64`). Only a hash of it is stored, for a short time.

**Behind a proxy or CDN** all clients would arrive with its address. Enter its addresses one by one in `protection.trusted_proxies`; then the address from `X-Forwarded-For` counts. Without such an entry the header is ignored, so that nobody can give themselves an address.

## Limitations

The protection limits generation, not the number of requests or the traffic. **It is no DDoS protection** ([security](../SECURITY.md#limitations)). On some network file systems file locks are unreliable; the [diagnostics](installation.md#verify) check that.
