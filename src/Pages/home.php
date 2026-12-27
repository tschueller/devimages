<?php /** Start page: the generator. $notice and $footerLinks come from PageController. */ ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>DevImages – placeholders, avatars &amp; photos by URL</title>
  <meta name="description" content="Self-hosted image service for developers: generated placeholders, avatars and sample photos, usable directly from a URL.">
  <link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
  <link rel="stylesheet" href="/assets/style.css">
</head>
<body>
<a class="skip" href="#main">Skip to content</a>
<header class="site-header">
  <div class="container bar">
    <a class="brand" href="/">
      <svg viewBox="0 0 32 32" aria-hidden="true"><rect width="32" height="32" rx="7" fill="currentColor" opacity=".12"/><rect width="32" height="32" rx="7" fill="#4338ca"/><path d="M6 23l6-8 4 5 3-4 7 7z" fill="#c7d2fe"/><circle cx="21.5" cy="10.5" r="3" fill="#fff"/></svg>
      DevImages
    </a>
    <nav class="nav" aria-label="Main">
      <a href="/" aria-current="page">Generator</a>
      <a href="/docs/">Docs</a>
      <a href="/credits/">Credits</a>
    </nav>
  </div>
</header>

<main id="main" class="container">
  <div class="intro">
    <h1>Images for developers, by URL</h1>
    <p>Generated placeholders, avatars and sample photos. Pick your options, copy the URL, use it anywhere &ndash; no account, no API key.</p>
  </div>
<?= $notice ?>

  <noscript><p class="noscript">The generator needs JavaScript. The images themselves work without it &ndash; see the <a href="/docs/">documentation</a> for the URL format.</p></noscript>

  <div class="workbench">
    <section class="panel controls" aria-labelledby="cfg-h">
      <h2 id="cfg-h" class="sr-only">Configure your image</h2>
      <a class="jump" href="#res-h">Jump to preview and URL</a>

      <div class="tabs" role="tablist" aria-label="Image type">
        <button type="button" role="tab" id="tab-ph" aria-controls="panel-ph" aria-selected="true">Placeholder</button>
        <button type="button" role="tab" id="tab-photo" aria-controls="panel-photo" aria-selected="false" tabindex="-1">Photo</button>
        <button type="button" role="tab" id="tab-avatar" aria-controls="panel-avatar" aria-selected="false" tabindex="-1">Avatar</button>
      </div>

      <fieldset id="size-set">
        <legend>Size (pixels)</legend>
        <div class="row">
          <div>
            <label class="label" for="width">Width</label>
            <input type="number" id="width" inputmode="numeric" value="600" step="10" aria-describedby="size-hint size-error">
            <input type="range" id="width-range" step="10" aria-label="Width slider" tabindex="-1">
          </div>
          <div>
            <label class="label" for="height">Height</label>
            <input type="number" id="height" inputmode="numeric" value="400" step="10" aria-describedby="size-hint size-error">
            <input type="range" id="height-range" step="10" aria-label="Height slider" tabindex="-1">
          </div>
        </div>
        <p class="hint" id="size-hint">Multiples of 10.</p>
        <p class="error-text" id="size-error" hidden></p>
      </fieldset>

      <div id="panel-ph" role="tabpanel" aria-labelledby="tab-ph">
        <div class="field">
          <label class="label" for="bg-hex">Background colour</label>
          <div class="color-row">
            <input type="color" id="bg-picker" aria-label="Background colour picker" value="#d1d5db">
            <input type="text" id="bg-hex" value="d1d5db" maxlength="7" spellcheck="false" autocomplete="off" aria-describedby="bg-error">
          </div>
          <div class="swatches" id="swatches" role="group" aria-label="Colour presets"></div>
          <p class="error-text" id="bg-error" hidden></p>
        </div>

        <fieldset>
          <legend>Text colour</legend>
          <div class="seg seg-wide">
            <input type="radio" name="fgmode" id="fg-auto" value="auto" checked><label for="fg-auto">Auto contrast</label>
            <input type="radio" name="fgmode" id="fg-custom" value="custom"><label for="fg-custom">Custom</label>
          </div>
          <p class="hint" id="fg-auto-hint">Picks black or white for readable contrast.</p>
          <div id="fg-custom-box" hidden>
            <div class="color-row mt-s">
              <input type="color" id="fg-picker" aria-label="Text colour picker" value="#000000">
              <input type="text" id="fg-hex" value="000000" maxlength="7" spellcheck="false" autocomplete="off" aria-label="Text colour hex value" aria-describedby="fg-error">
            </div>
            <p class="error-text" id="fg-error" hidden></p>
          </div>
        </fieldset>

        <div class="field">
          <label class="label" for="text">Text</label>
          <textarea id="text" rows="2" spellcheck="false" aria-describedby="text-hint text-error"></textarea>
          <p class="hint" id="text-hint"><span id="text-count">0</span> / <span id="text-max">200</span> characters. Empty uses the size as label. New lines are kept.</p>
          <label class="hint check"><input type="checkbox" id="no-text"> Draw no text</label>
          <p class="error-text" id="text-error" hidden></p>
        </div>

        <fieldset>
          <legend>Format</legend>
          <div class="seg" id="ph-formats"></div>
          <p class="hint" id="svg-hint" hidden>SVG text is drawn with the fonts installed where the image is viewed, so it can look slightly different there. PNG, JPEG and WebP look the same everywhere.</p>
        </fieldset>
      </div>

      <div id="panel-photo" role="tabpanel" aria-labelledby="tab-photo" hidden>
        <fieldset>
          <legend>Categories</legend>
          <div class="chips" id="categories" role="group" aria-label="Categories"></div>
          <p class="hint">Nothing selected means all categories. Select several to combine them.</p>
        </fieldset>

        <fieldset>
          <legend>Which image?</legend>
          <div class="seg seg-wide">
            <input type="radio" name="pick" id="pick-random" value="random" checked><label for="pick-random">Random</label>
            <input type="radio" name="pick" id="pick-seed" value="seed"><label for="pick-seed">Seed</label>
            <input type="radio" name="pick" id="pick-id" value="id"><label for="pick-id">Specific</label>
          </div>
          <p class="hint" id="pick-hint"></p>
          <div id="seed-box" hidden>
            <div class="row mt-s">
              <div>
                <label class="label" for="seed">Seed</label>
                <input type="text" id="seed" value="hello" maxlength="100" spellcheck="false" autocomplete="off">
              </div>
              <div class="fit"><button type="button" class="btn btn-secondary" id="new-seed">New seed</button></div>
            </div>
          </div>
          <div id="id-box" hidden>
            <label class="label mt-s" for="image-id">Image</label>
            <select id="image-id"></select>
          </div>
          <div id="shuffle-box" class="mt-s">
            <button type="button" class="btn btn-secondary btn-small" id="shuffle">Show another random image</button>
          </div>
        </fieldset>

        <fieldset>
          <legend>Format</legend>
          <div class="seg" id="photo-formats"></div>
        </fieldset>
      </div>

      <div id="panel-avatar" role="tabpanel" aria-labelledby="tab-avatar" hidden>
        <div class="row avatar-inputs">
          <div>
            <label class="label" for="avatar-size">Size (pixels)</label>
            <input id="avatar-size" type="number" inputmode="numeric" step="1" aria-describedby="avatar-size-error">
            <p class="error-text" id="avatar-size-error" hidden></p>
          </div>
          <div>
            <label class="label" for="initials">Initials</label>
            <input id="initials" type="text" value="TS" autocomplete="off" spellcheck="false" aria-describedby="initials-hint initials-error">
            <p class="error-text" id="initials-error" hidden></p>
          </div>
        </div>
        <p class="hint field" id="initials-hint">One or two letters, shown in uppercase. Leave empty for a person icon.</p>

        <fieldset>
          <legend>Shape</legend>
          <div class="seg" id="avatar-shapes"></div>
        </fieldset>

        <details id="avatar-type" class="field">
          <summary>Typography <span id="avatar-type-summary"></span></summary>
          <div class="avatar-type-fields">
            <div>
              <label class="label" for="avatar-weight">Font weight</label>
              <select id="avatar-weight"></select>
            </div>
            <div>
              <label class="label" for="avatar-fontsize">Font size (%)</label>
              <input type="number" id="avatar-fontsize" inputmode="numeric" step="1" aria-describedby="avatar-fontsize-hint avatar-fontsize-error">
            </div>
          </div>
          <p class="hint" id="avatar-fontsize-hint">Wide initials shrink to fit.</p>
          <p class="error-text" id="avatar-fontsize-error" hidden></p>
          <button type="button" class="btn btn-secondary btn-small mt-s" id="avatar-type-reset">Reset typography</button>
        </details>

        <div class="field">
          <label class="label" for="avatar-seed">Colour seed (optional)</label>
          <input type="text" id="avatar-seed" autocomplete="off" spellcheck="false" aria-describedby="avatar-seed-hint avatar-seed-error">
          <p class="hint" id="avatar-seed-hint">Use a seed instead of the initials to pick a repeatable background colour.</p>
          <p class="error-text" id="avatar-seed-error" hidden></p>
        </div>
        <fieldset>
          <legend>Background colour</legend>
          <label class="check"><input type="checkbox" id="avatar-bg-auto" checked> Automatic</label>
          <div id="avatar-bg-box" hidden>
            <div class="color-row mt-s">
              <input type="color" id="avatar-bg-picker" aria-label="Background colour picker">
              <input type="text" id="avatar-bg-hex" maxlength="7" spellcheck="false" autocomplete="off" aria-label="Background hex colour" aria-describedby="avatar-bg-error">
            </div>
            <p class="error-text" id="avatar-bg-error" hidden></p>
          </div>
        </fieldset>
        <fieldset>
          <legend>Text and icon colour</legend>
          <label class="check"><input type="checkbox" id="avatar-fg-auto" checked> Auto contrast</label>
          <div id="avatar-fg-box" hidden>
            <div class="color-row mt-s">
              <input type="color" id="avatar-fg-picker" aria-label="Foreground colour picker">
              <input type="text" id="avatar-fg-hex" maxlength="7" spellcheck="false" autocomplete="off" aria-label="Foreground hex colour" aria-describedby="avatar-fg-error">
            </div>
            <p class="error-text" id="avatar-fg-error" hidden></p>
          </div>
        </fieldset>
        <fieldset>
          <legend>Format</legend>
          <div class="seg" id="avatar-formats"></div>
          <p class="hint" id="avatar-svg-hint">SVG uses the viewer’s fonts and may substitute another weight. Choose PNG or WebP for consistent lettering.</p>
        </fieldset>
      </div>
    </section>

    <section class="panel result" aria-labelledby="res-h">
      <h2 id="res-h">Preview</h2>
      <div class="stage" id="stage" data-state="starting">
        <div class="spinner" aria-hidden="true"></div>
        <img id="preview" alt="Preview of the generated image" width="600" height="400">
        <p class="msg" id="stage-msg">Still loading. If nothing appears, reload the page.</p>
      </div>
      <p class="meta" id="preview-meta"></p>

      <div class="urlbox">
        <label class="label" for="url">Image URL</label>
        <div class="urlrow">
          <input type="text" id="url" readonly spellcheck="false" aria-describedby="url-error">
          <button type="button" class="btn btn-primary" id="copy" aria-describedby="copy-hint">Copy URL</button>
        </div>
        <p class="hint" id="copy-hint"></p>
        <p class="error-text" id="url-error" hidden></p>
        <p class="links"><a id="open" href="/" target="_blank" rel="noopener">Open image in a new tab</a> &middot; <a href="/docs/">How to use these URLs</a></p>
        <p id="status" class="sr-only" role="status" aria-live="polite"></p>
      </div>
    </section>
  </div>
</main>

<footer class="site-footer">
  <div class="container">
    DevImages &ndash; open source image service. Every photo has its own license; see <a href="/credits/">credits</a><?= $footerLinks ?>
  </div>
</footer>
<script type="module" src="/assets/app.js"></script>
</body>
</html>
