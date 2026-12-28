# Architecture

Structured after arc42, limited to what is necessary.

## Goals

1. Images through simple, predictable URLs, without signing up.
2. Runs on basic shared hosting: uploading the files is enough.
3. Many requests must not overload the server.
4. Small and clear enough to be maintained on the side.

## Constraints

PHP 8.3 or newer with GD, Apache with `.htaccess`. No database, no shell calls, no cron job, no runtime dependencies.

## Context

```mermaid
flowchart LR
    User["Browser, app, test,<br/>coding agent"] -->|"GET URLs"| DevImages
    Operator["Operator"] -->|"config.php, own photos and pages (FTP, CLI)"| DevImages
    DevImages --> Files[("Files:<br/>library/, storage/")]
```

## Building blocks

```mermaid
flowchart LR
    Apache["Apache + .htaccess"] --> FC["public/index.php"]
    FC --> App["App, Router"]
    App --> Ctrl["Controllers"]
    Ctrl --> Pages["PageController,<br/>templates in src/Pages"]
    Ctrl --> Lib["PhotoLibrary, Selector"]
    Ctrl --> Resp["ImageResponder<br/>(ETag, headers)"]
    Resp --> Pipe["GenerationPipeline"]
    Pipe --> Cache[("FileCache, Pruner")]
    Pipe --> Guard["RateLimiter,<br/>ConcurrencyLimiter"]
    Pipe --> Render["Renderers (GD)"]
```

Under `src/`: `Http/`, `Controller/`, `Config/`, `Image/` (size, colour, text, formats), `Library/` (photos), `Cache/`, `Guard/` (limits), `Support/`, `Cli/` (`bin/devimg`), `Pages/` (page templates).

The web interface is HTML, CSS and JavaScript without a build step. Its pages `/`, `/docs/` and `/credits/` are rendered on the server: `PageController` includes the PHP template from `src/Pages/` and inserts the operator's footer links and disclaimer. Stylesheet, scripts and icons are static files in `public/`.

## Runtime view

### Image request

```mermaid
sequenceDiagram
    participant C as Client
    participant R as ImageResponder
    participant P as GenerationPipeline
    participant K as FileCache
    participant G as Limits
    participant X as Renderer
    C->>R: GET /placeholder/600x400.png
    Note over R: check parameters, build cache key
    alt browser's ETag matches
        R-->>C: 304
    else
        R->>P: get image
        P->>K: in the cache?
        alt hit
            K-->>P: open file
        else new
            P->>P: lock for this image
            P->>G: token left? generation slot free? take token
            G-->>P: ok, otherwise 429 or 503
            P->>X: generate
            X-->>P: image data
            P->>K: store atomically
        end
        P-->>R: image
        R-->>C: 200 with ETag and Cache-Control
    end
```

- Order: lock, check the budget, wait for a generation slot, take the token. So waiting costs nothing, and deadlocks are impossible.
- A cache hit is passed on as an open file, so that the cleanup cannot remove it anymore.
- The cache key contains everything that influences the result: parameters, renderer version, quality, font or source file.
- Cache and protection are independent. If the cache fails, images are still delivered; if the counters fail, nothing is generated (503).

### Avatar requests

Avatar requests use the shared image pipeline. A fixed palette maps a hash of the seed or uppercase initials to a background colour. The cache key uses the resolved colours so equivalent seeds can share an entry.

Initials use the selected bundled Noto Sans face in every format. `GlyphOutlines` reads the letter shapes from its TTF file. Their exact box sets size and centring in all formats, because the text box of GD differs between builds. GD draws the initials for PNG and WebP. SVG contains the shapes as a path, so the viewer needs no font. The letters are not kerned, because GD does not do that either. Accepted letters that Noto Sans lacks stay SVG text in the viewer’s font.

`GlyphOutlines` supports only what the bundled files use. `GlyphOutlinesTest` compares it with FreeType and fails if a replaced font needs more. The selected typography and font fingerprint enter the cache key for initials.

### Photo selection

```mermaid
flowchart TD
    A["/photo/WxH"] --> B{id?}
    B -- yes --> F[this photo]
    B -- no --> C[filter by category]
    C --> D{seed?}
    D -- yes --> E["photo from a hash of seed and categories"] --> F
    D -- no --> R["302 to a random ?id="]
    F --> G["crop from the centre, scale down,<br/>never enlarge"]
```

## Decisions

| Decision | Reason |
|---|---|
| PHP without a framework, own autoloader | few routes; no `vendor/` on the server |
| Image processing with GD only | available everywhere; no external programs, no injection risk |
| Files instead of a database (photos with JSON, cache, counters) | nothing to set up, changes by FTP |
| Configuration as a PHP array | never delivered as plain text, allows comments |
| Token bucket for the rate limit | pages with many images are possible without allowing continuous load |
| Requests wait for a free generation slot | an `<img>` does not reload after an error |
| Random photo through a redirect | every result can be repeated, the cache stays small |
| Photos and placeholders in steps of 10, avatars in whole pixels | exact icon sizes such as 32 and 48 px without rounding |
| Cache SVG avatars alongside raster images | repeated profile pictures can be served across visitors without using the generation budget |
| Read SVG avatar outlines from the TTF files on request | no copy of the font data to maintain; usually takes less than a millisecond, once per cached image |
| Placeholders default to SVG | very cheap; in return no server cache and the viewer's font |
| Photos default to JPEG | faster to generate than WebP, readable everywhere |

## Risks and limitations

- Waiting requests occupy PHP processes.
- On file systems with unreliable `flock`, counters are inaccurate.
- A replaced photo with the same size and modification time is not detected.
- No Arabic, CJK or Indic scripts; colour profiles are not carried over.
- Extensions start here: formats in `Image/Formats`, image operations in `PhotoRenderer`, photo sources in `PhotoLibrary`.
