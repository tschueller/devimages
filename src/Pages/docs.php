<?php /** Documentation of the URL interface (/docs/). $notice, $footerLinks and $version come from PageController. */ ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Documentation – DevImages</title>
  <meta name="description" content="How to use DevImages URLs: placeholder images, sample photos, avatars, reproducible images, limits and errors.">
  <link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<header class="site-header">
  <div class="container bar">
    <a class="brand" href="/">
      <svg viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="7" fill="#4338ca"/><path d="M6 23l6-8 4 5 3-4 7 7z" fill="#c7d2fe"/><circle cx="21.5" cy="10.5" r="3" fill="#fff"/></svg>
      DevImages
    </a>
    <nav class="nav" aria-label="Main">
      <a href="/">Generator</a>
      <a href="/docs/" aria-current="page">Docs</a>
      <a href="/credits/">Credits</a>
    </nav>
  </div>
</header>

<div class="container doc-layout">
  <details class="toc" open>
    <summary>On this page</summary>
    <nav aria-label="Table of contents">
      <ul>
        <li><a href="#quick">Quick start</a></li>
        <li><a href="#placeholder">Placeholder images</a></li>
        <li><a href="#photo">Photos</a></li>
        <li><a href="#avatar">Avatars</a></li>
        <li><a href="#reproducible">Reproducible images</a></li>
        <li><a href="#sizes">Sizes and limits</a></li>
        <li><a href="#errors">Errors</a></li>
        <li><a href="#caching">Caching and headers</a></li>
        <li><a href="#agents">For coding agents</a></li>
        <li><a href="#snippets">Snippets</a></li>
      </ul>
    </nav>
  </details>

  <main id="main" class="doc">
    <h1>Documentation</h1>
    <p>DevImages serves images from plain <code>GET</code> URLs. There is no API key, no SDK and no sign-up. Put the URL into <code>&lt;img src&gt;</code>, CSS, a Markdown file or a test fixture. <span data-js-only>Values on this page (limits, defaults, categories) are read live from this server.</span></p>
<?= $notice ?>

    <section id="quick" aria-labelledby="quick-h">
      <h2 id="quick-h">Quick start</h2>
      <div class="examples" data-examples="quick"></div>
    </section>

    <section id="placeholder" aria-labelledby="ph-h">
      <h2 id="ph-h">Placeholder images</h2>
      <pre tabindex="0"><code>/placeholder/{width}x{height}[.{format}]?bg=&amp;fg=&amp;text=</code></pre>
      <p>Generated on demand. <code>/placeholder/300</code> is a shortcut for a square <code>300x300</code> image.</p>
      <div class="table-wrap" tabindex="0"><table>
        <thead><tr><th scope="col">Part</th><th scope="col">Meaning</th><th scope="col">Default</th></tr></thead>
        <tbody>
          <tr><td><code>width</code>, <code>height</code></td><td>Pixels. Multiples of 10 within the limits below.</td><td>required</td></tr>
          <tr><td><code>format</code></td><td>File extension: <code>png</code>, <code>jpg</code> (or <code>jpeg</code>), <code>webp</code>, <code>svg</code>.</td><td><code data-meta="placeholder.default_format">svg</code></td></tr>
          <tr><td><code>bg</code></td><td>Background colour: 3 or 6 hex digits, no <code>#</code> (a <code>#</code> must be written as <code>%23</code>).</td><td><code data-meta="placeholder.default_bg">d1d5db</code></td></tr>
          <tr><td><code>fg</code></td><td>Text colour as hex, or <code>auto</code>. <strong>Auto contrast</strong> chooses black or white, whichever is better readable on <code>bg</code> (contrast of at least 4.5:1).</td><td><code>auto</code></td></tr>
          <tr><td><code>text</code></td><td>Label, URL-encoded. <code>%0A</code> or <code>\n</code> makes a line break. An empty value draws no text. Unicode is supported for Latin, Greek and Cyrillic scripts.</td><td><code>{width} × {height}</code></td></tr>
        </tbody>
      </table></div>
      <p>SVG text is drawn with the fonts of the device that shows it. Append <code>.png</code> where every pixel must be the same, for example in screenshot tests.</p>
      <p>The font size is chosen automatically: as large as fits, with word wrapping. Text that cannot fit even at the smallest size ends with “…”. Images with an edge shorter than about 20 px have no room for text: only the background is drawn (SVG keeps the text in its <code>aria-label</code>). Not supported: CJK, Arabic, Indic scripts and emoji (missing glyphs show as empty boxes), and right-to-left text.</p>
      <div class="examples" data-examples="placeholder"></div>
    </section>

    <section id="photo" aria-labelledby="photo-h">
      <h2 id="photo-h">Photos</h2>
      <pre tabindex="0"><code>/photo/{width}x{height}[.{format}]?category=&amp;seed=&amp;id=</code></pre>
      <p>Real photographs and artworks. The photos shipped with DevImages are public domain or CC0; photos added by the operator of this server can have other terms. The <a href="/credits/">credits page</a> and <code>/api/photos</code> name the license of every photo.</p>
      <div class="table-wrap" tabindex="0"><table>
        <thead><tr><th scope="col">Part</th><th scope="col">Meaning</th><th scope="col">Default</th></tr></thead>
        <tbody>
          <tr><td><code>format</code></td><td><code>jpg</code> (or <code>jpeg</code>), <code>webp</code>, <code>png</code>. <code>svg</code> is not available for photos.</td><td><code data-meta="photo.default_format">jpg</code></td></tr>
          <tr><td><code>category</code></td><td>One category slug or a comma-separated list, e.g. <code>nature,animals</code>.</td><td>all</td></tr>
          <tr><td><code>id</code></td><td>Name of a specific image, e.g. <code>earthrise</code>. Cannot be combined with <code>seed</code> or <code>category</code>.</td><td>none</td></tr>
          <tr><td><code>seed</code></td><td>A word of your choice (1–100 characters) from which the service picks an image: same word, same image. Different words can pick the same one.</td><td>none</td></tr>
        </tbody>
      </table></div>
      <h3>How an image is selected</h3>
      <ul>
        <li><strong>Id – “exactly this image”</strong>: you choose the image by its name (listed on the <a href="/credits/">credits page</a> and by <code>/api/photos</code>). The same id always shows the same image, in every size and format. Use this where you need long-term stability.</li>
        <li><strong>Seed – “some image, but always the same one”</strong>: you make up any word, e.g. <code>card-1</code>, and the service assigns one of the matching images to it, on every request the same one. <strong>Different words do not guarantee different images</strong>, and after images are added to or removed from the library, a word may show a different one. Use ids where that matters.</li>
        <li><strong>Random</strong> (no <code>seed</code>, no <code>id</code>): the server answers with HTTP <code>302</code> to the same URL with <code>?id=…</code>. Every request can give a different image; the redirect itself is never cached, the image behind it is. The response header <code>X-DevImg-Id</code> tells you which image you got.</li>
      </ul>
      <h3>Cropping and scaling</h3>
      <ul>
        <li>The image is cropped from the centre to the requested aspect ratio and scaled down. It is <strong>never distorted</strong>.</li>
        <li>Photos are <strong>never upscaled</strong>. If the original is smaller than the request, you get the largest image with the requested aspect ratio that the original allows (for example <code>1000x600</code> from a 300×200 original gives 300×180). The headers <code>X-DevImg-Size</code> and <code>X-DevImg-Requested</code> report this. Sizes are whole pixels, so very flat or narrow requests (for example <code>2000x10</code> from a 300×200 original gives 300×2) only approximate the aspect ratio.</li>
      </ul>
      <h3>Categories</h3>
      <div class="table-wrap" tabindex="0"><table>
        <thead><tr><th scope="col">Slug</th><th scope="col">Title</th><th scope="col">Images</th></tr></thead>
        <tbody id="category-rows"><tr><td colspan="3">Loading…</td></tr></tbody>
      </table></div>
      <div class="examples" data-examples="photo"></div>
    </section>

    <section id="avatar" aria-labelledby="avatar-h">
      <h2 id="avatar-h">Avatars</h2>
      <pre tabindex="0"><code>/avatar/{size}[.{format}]?initials=&amp;shape=&amp;weight=&amp;fontsize=&amp;seed=&amp;bg=&amp;fg=</code></pre>
      <p>Use <code>/avatar/64?initials=TS</code> for a profile picture or <code>/avatar/64</code> for a guest. Supply just the characters you want to show. URLs can appear in access logs, so keep names and private identifiers out of them.</p>
      <div class="table-wrap" tabindex="0"><table>
        <thead><tr><th scope="col">Part</th><th scope="col">Meaning</th><th scope="col">Default</th></tr></thead>
        <tbody>
          <tr><td><code>size</code></td><td>One whole number from 16 to 512 pixels, e.g. <code>32</code> or <code>48</code>. The square must fit the <a href="#sizes">size and pixel limits</a>.</td><td>required</td></tr>
          <tr><td><code>format</code></td><td><code>svg</code>, <code>png</code> or <code>webp</code>. Initials look the same in all three, whatever fonts the viewer has.</td><td><code data-meta="avatar.default_format">svg</code></td></tr>
          <tr><td><code>initials</code></td><td>One or two characters: Latin, Greek or Cyrillic letters, displayed in uppercase, and digits <code>0</code>–<code>9</code>, for example <code>A7</code> or <code>42</code>. Encode UTF-8 letters such as <code>Ö</code> as <code>%C3%96</code>. Omit or leave empty for a person icon. Noto Sans lacks a few rare letters, such as fullwidth <code>Ａ</code>: SVG shows them in the viewer’s font, PNG and WebP as an empty box.</td><td>person icon</td></tr>
          <tr><td><code>shape</code></td><td><code>circle</code>, <code>rounded</code> (corner radius 20% of the side) or <code>square</code>. Pixels outside the shape are transparent.</td><td><code data-meta="avatar.default_shape">circle</code></td></tr>
          <tr><td><code>weight</code></td><td>Noto Sans <code>400</code> Regular, <code>500</code> Medium, <code>600</code> SemiBold or <code>700</code> Bold. Applies to initials only.</td><td><code>600</code></td></tr>
          <tr><td><code>fontsize</code></td><td>Whole percentage of the side, 20–70 without a percent sign. Initials shrink to fit. Has no effect on the guest icon.</td><td><code>44</code></td></tr>
          <tr><td><code>seed</code></td><td>1–100 printable characters. Picks a repeatable background from 16 colours instead of using the initials. Different seeds can select the same colour.</td><td>none</td></tr>
          <tr><td><code>bg</code></td><td>Background, 3 or 6 hex digits without <code>#</code>. Overrides the seed and initials.</td><td>from seed, then initials, otherwise grey</td></tr>
          <tr><td><code>fg</code></td><td>Letter or icon colour, 3 or 6 hex digits or <code>auto</code> for the higher contrast of black and white.</td><td><code>auto</code></td></tr>
        </tbody>
      </table></div>
      <p>All three formats use the server cache when enabled. A cache hit costs no generation budget, even for SVG.</p>
      <p>In the generator, expand <strong>Typography</strong> to change or reset the font weight and size for initials.</p>
      <div class="examples" data-examples="avatar"></div>
    </section>

    <section id="reproducible" aria-labelledby="repro-h">
      <h2 id="repro-h">Reproducible images</h2>
      <p>For tests, screenshots and documentation you want the same picture every time:</p>
      <ol>
        <li>Pin one image: list the ids with <code>GET /api/photos</code> and use <code>?id=…</code>.</li>
        <li>Or derive images from a stable name: <code>?seed=product-card-1&amp;category=food</code>.</li>
        <li>Placeholders and avatars are reproducible: the same URL gives the same image. Text in SVG placeholders can look slightly different on other devices because of their fonts; use <code>.png</code> where that matters.</li>
      </ol>
      <div class="callout"><p>Tip: open the <a href="/">generator</a>, choose <em>Random</em>, and press <em>Pin this image</em> to turn a random result into a fixed <code>id</code> URL.</p></div>
    </section>

    <section id="sizes" aria-labelledby="sizes-h">
      <h2 id="sizes-h">Sizes and limits</h2>
      <div class="table-wrap" tabindex="0"><table>
        <thead><tr><th scope="col">Limit</th><th scope="col">Value</th></tr></thead>
        <tbody>
          <tr><td>Width and height</td><td>16–512 whole pixels for avatars, multiples of <code>10</code> for photos and placeholders, from <code data-meta="limits.min_size">10</code> to <code data-meta="limits.max_size">2000</code> pixels</td></tr>
          <tr><td>Total pixels</td><td>at most <code data-meta="limits.max_pixels">4000000</code></td></tr>
          <tr><td>Text length</td><td>at most <code data-meta="limits.max_text_length">200</code> characters and <code data-meta="limits.max_text_lines">10</code> lines</td></tr>
          <tr><td>URL length</td><td>at most <code data-meta="limits.max_url_length">2000</code> bytes including the encoded query (non-ASCII text grows when encoded)</td></tr>
        </tbody>
      </table></div>
      <p>Photo and placeholder sizes that are not a multiple of 10 are <strong>rejected</strong> (HTTP <code>400</code>), not rounded, so one URL always means one image. The error message suggests the nearest valid size.</p>
    </section>

    <section id="errors" aria-labelledby="err-h">
      <h2 id="err-h">Errors</h2>
      <p>Errors are JSON with a stable <code>code</code>:</p>
      <pre tabindex="0"><code>{"error": {"status": 400, "code": "invalid_size", "message": "The width 605 is not a multiple of 10.", "hint": "Use a multiple of 10, e.g. 610."}}</code></pre>
      <div class="table-wrap" tabindex="0"><table>
        <thead><tr><th scope="col">HTTP status</th><th scope="col">Codes</th><th scope="col">Meaning</th></tr></thead>
        <tbody>
          <tr><td>400</td><td><code>invalid_size</code> <code>invalid_color</code> <code>invalid_text</code> <code>invalid_initials</code> <code>invalid_shape</code> <code>invalid_weight</code> <code>invalid_fontsize</code> <code>invalid_seed</code> <code>invalid_parameter</code> <code>unsupported_format</code> <code>unknown_category</code> <code>conflicting_parameters</code></td><td>The request is invalid. Fix the parameter named in <code>message</code>.</td></tr>
          <tr><td>404</td><td><code>not_found</code> <code>unknown_image</code> <code>no_images</code></td><td>Unknown path, image id, or no image matches.</td></tr>
          <tr><td>405</td><td><code>method_not_allowed</code></td><td>Only <code>GET</code> and <code>HEAD</code> are supported.</td></tr>
          <tr><td>414</td><td><code>uri_too_long</code></td><td>Shorten the URL, for example by shortening <code>text</code> or <code>seed</code>.</td></tr>
          <tr><td>429</td><td><code>rate_limited</code></td><td>Too many <em>new</em> images from your address. Wait <code>Retry-After</code> seconds. Images that are already cached are not limited. With the default settings an address may request 300 new images at once, then 60 more per minute (SVG four times as many).</td></tr>
          <tr><td>503</td><td><code>busy</code> <code>service_unavailable</code></td><td><code>busy</code>: the limit shared by all visitors is used up, or no generation slot became free in time (only a few images are generated at once). <code>service_unavailable</code>: the server cannot generate new images at the moment. Retry after <code>Retry-After</code> seconds.</td></tr>
          <tr><td>500</td><td><code>internal_error</code></td><td>Unexpected problem. The reference in the message helps the operator.</td></tr>
        </tbody>
      </table></div>
    </section>

    <section id="caching" aria-labelledby="cache-h">
      <h2 id="cache-h">Caching and headers</h2>
      <ul>
        <li>Images carry <code>ETag</code> and <code>Cache-Control: public, max-age=<span data-meta="cache.http_max_age">604800</span></code>; a request whose <code>If-None-Match</code> matches the <code>ETag</code> gets HTTP <code>304</code> instead of the image.</li>
        <li><code>X-DevImg-Cache: HIT|MISS|NONE</code> shows whether the server had the image ready (<code>NONE</code>: generated without server cache, as with SVG placeholders).</li>
        <li>By default the server sends CORS headers (<code>Access-Control-Allow-Origin: *</code>, <code>Cross-Origin-Resource-Policy: cross-origin</code>), so scripts on other sites may read the images; the operator can turn this off (<code>http.allow_cross_origin</code>). A plain <code>&lt;img&gt;</code> works either way.</li>
        <li>Unknown query parameters are ignored: <code>?t=123</code> gets past the browser cache, but does not force the server to generate the image again (SVG placeholders are generated for each unvalidated request).</li>
      </ul>
    </section>

    <section id="agents" aria-labelledby="agents-h">
      <h2 id="agents-h">For coding agents</h2>
      <p>Everything an agent needs is in one plain-text page: <a href="/llms.txt"><code>/llms.txt</code></a> (URL format, parameters, limits, categories and image ids of this server). Machine-readable data:</p>
      <ul>
        <li><a href="/api/meta"><code>GET /api/meta</code></a>: limits, defaults, formats, avatar shapes and categories. Use <code>avatar.min_size</code>, <code>avatar.max_size</code> and <code>avatar.step</code> for avatar sizes. If the minimum exceeds the maximum, avatars are unavailable.</li>
        <li><a href="/api/photos"><code>GET /api/photos</code></a>: every image with <code>id</code>, <code>title</code>, <code>alt</code> (what it shows), <code>categories</code>, <code>author</code>, license, source, <code>width</code> and <code>height</code>. Filter with <code>?category=nature</code>.</li>
      </ul>
      <p>A short instruction you can paste into an agent prompt:</p>
      <pre tabindex="0"><code id="agent-prompt">Use https://YOUR-HOST/llms.txt as the reference for sample images.
For placeholders use /placeholder/{w}x{h}.png?text=...; sizes are multiples of 10.
For avatars use /avatar/64.svg?initials=TS or omit initials for a person icon. Choose 16–512 px within the server limits.
For photos choose a category from /api/meta and pin images with ?id=... (ids from /api/photos)
or ?seed=... so that screenshots and tests stay reproducible.</code></pre>
      <p><button type="button" class="btn btn-secondary btn-small" id="copy-prompt">Copy prompt</button> <span id="status" class="sr-only" role="status" aria-live="polite"></span></p>
    </section>

    <section id="snippets" aria-labelledby="snip-h">
      <h2 id="snip-h">Snippets</h2>
      <pre tabindex="0"><code>&lt;img src="/placeholder/400x300.png?text=Product" width="400" height="300" alt=""&gt;

&lt;img src="/avatar/48.png?initials=TS&amp;shape=rounded" width="48" height="48" alt="TS"&gt;

.hero { background-image: url("/photo/1200x600.jpg?seed=hero&amp;category=nature"); }

![Sample](/photo/600x400.webp?id=ID_FROM_API)</code></pre>
      <p>Use absolute URLs (your server's address in front of the path) when the page is hosted somewhere else.</p>
    </section>
  </main>
</div>
<footer class="site-footer"><div class="container">DevImages &ndash; <a href="/">Generator</a> &middot; <a href="/credits/">Credits</a><?= $footerLinks ?> &middot; Version <?= $version ?></div></footer>
<script type="module" src="/assets/docs.js"></script>
</body>
</html>
