<?php /** Sources and licenses of the photos (/credits/). $notice, $footerLinks and $version come from PageController. */ ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Credits – DevImages</title>
  <meta name="description" content="Sources and licenses of the sample photos and fonts shipped with DevImages.">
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
      <a href="/docs/">Docs</a>
      <a href="/credits/" aria-current="page">Credits</a>
    </nav>
  </div>
</header>

<main id="main" class="container">
  <div class="intro">
    <h1>Credits and licenses</h1>
    <p>Every sample image served by this instance is listed here with its author, license and source. The same data is available as JSON at <a href="/api/photos"><code>/api/photos</code></a>.</p>
  </div>
<?= $notice ?>
  <noscript><p class="noscript">The list is loaded with JavaScript. The data is also available at <a href="/api/photos">/api/photos</a>.</p></noscript>
  <h2 class="sr-only">Images</h2>
  <ul class="credits-grid" id="grid" aria-label="Image credits"></ul>

  <h2>Other components</h2>
  <ul>
    <li>Placeholder and avatar fonts (Regular, Medium, SemiBold and Bold): <a href="https://github.com/notofonts/noto-fonts">Noto Sans</a>, SIL Open Font License 1.1.</li>
    <li>DevImages software: MIT License.</li>
  </ul>
</main>
<footer class="site-footer"><div class="container">DevImages &ndash; <a href="/">Generator</a> &middot; <a href="/docs/">Docs</a><?= $footerLinks ?> &middot; Version <?= $version ?></div></footer>
<script type="module" src="/assets/credits.js"></script>
</body>
</html>
