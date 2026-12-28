// Browser checks for the DevImages UI (dev-only). Usually started with `composer test:browser`; see docs/development.md.
//
// Without BASE the script starts its own PHP development server (default config, temporary storage) and stops it at
// the end. With BASE=http://host:port it tests an already running instance instead (e.g. Apache with the real CSP).
// Further settings (environment variables):
//   DEVIMG_BROWSER  msedge | chrome | chromium | auto (default: auto = first that works, in this order).
//                   "chromium" needs a Playwright browser download: npx playwright-core install chromium
//   PHP_BINARY      PHP executable for the test servers (default: php from PATH; set by Composer automatically)
// The test servers listen on free ports chosen by the operating system.
// Writes screenshots and results.json to ./output.
import { createRequire } from 'node:module';
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import net from 'node:net';
import { spawn } from 'node:child_process';

const require = createRequire(import.meta.url);
let chromium;
try {
  ({ chromium } = await import('playwright-core'));
  require.resolve('axe-core/axe.min.js');
} catch {
  console.error('Browser test dependencies are missing. Run once:  cd tests/browser && npm install');
  process.exit(2);
}
const PHP = process.env.PHP_BINARY || 'php';
const OUT = path.join(import.meta.dirname, 'output');
fs.mkdirSync(OUT, { recursive: true });
const axeSource = fs.readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8');
const contrastFixture = JSON.parse(fs.readFileSync(path.join(import.meta.dirname, '../fixtures/contrast.json'), 'utf8'));

const results = [];
let currentGroup = '';
const check = (name, ok, detail = '') => {
  results.push({ group: currentGroup, name, ok: !!ok, detail: String(detail) });
  console.log(`${ok ? 'PASS' : 'FAIL'}  [${currentGroup}] ${name}${ok ? '' : '  -> ' + detail}`);
};
const group = (g) => { currentGroup = g; };

const VIEWPORTS = { phone: { width: 360, height: 740 }, tablet: { width: 768, height: 1024 }, desktop: { width: 1280, height: 800 } };

/* ---------------------------------------------------------------- test servers */
// Each server gets its own config file and storage directory, so the tests never touch the developer's storage/.
const servers = [];
/** Asks the operating system for a free local port (fixed ports collide with other local services). */
function freePort() {
  return new Promise((resolve, reject) => {
    const srv = net.createServer();
    srv.once('error', reject);
    srv.listen(0, '127.0.0.1', () => { const { port } = srv.address(); srv.close(() => resolve(port)); });
  });
}
/**
 * Starts `php -S` with its own config file and storage directory.
 * @param {object} limitsConfig Operator config overrides (same structure as config/config.php).
 * @returns {Promise<string>} Base URL of the server.
 */
async function startServer(limitsConfig) {
  const port = await freePort();
  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'devimg-'));
  const repo = path.resolve(import.meta.dirname, '../..');
  const cfg = { ...limitsConfig, paths: { library: path.join(repo, 'library'), storage: path.join(dir, 'storage') } };
  const file = path.join(dir, 'config.php');
  fs.writeFileSync(file, `<?php return json_decode(${JSON.stringify(JSON.stringify(cfg))}, true);`);
  const proc = spawn(PHP, ['-S', `127.0.0.1:${port}`, '-t', path.join(repo, 'public'), path.join(repo, 'dev/router.php')], { env: { ...process.env, DEVIMG_CONFIG: file }, stdio: 'ignore' });
  servers.push({ proc, dir });
  let exited = false;
  proc.on('exit', () => { exited = true; });
  proc.on('error', () => { exited = true; });
  for (let i = 0; i < 60 && !exited; i++) {
    try {
      // Only accept an answer from DevImages itself, not from some other service on the same port.
      const meta = await (await fetch(`http://127.0.0.1:${port}/api/meta`)).json();
      if (meta && meta.limits) return `http://127.0.0.1:${port}`;
    } catch { /* not ready yet */ }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error(`test server did not start (PHP: ${PHP}, port ${port})`);
}
function stopServers() {
  for (const { proc, dir } of servers.splice(0)) { proc.kill(); try { fs.rmSync(dir, { recursive: true, force: true }); } catch { /* ignore */ } }
}
process.on('exit', stopServers); // also when a check group throws

const BASE = process.env.BASE || await startServer({});

/* ---------------------------------------------------------------- browser */
async function launchBrowser() {
  const wanted = process.env.DEVIMG_BROWSER || 'auto';
  const candidates = wanted === 'auto' ? ['msedge', 'chrome', 'chromium'] : [wanted];
  const failures = [];
  for (const name of candidates) {
    try {
      const b = await chromium.launch({ headless: true, ...(name === 'chromium' ? {} : { channel: name }) });
      console.log(`Browser: ${name} ${b.version()}, server: ${BASE}`);
      return b;
    } catch (e) {
      failures.push(`  ${name}: ${e.message.split('\n')[0]}`);
    }
  }
  console.error('No usable browser found:\n' + failures.join('\n') + '\nInstall Edge or Chrome, or run: npx playwright-core install chromium');
  process.exit(2);
}
const browser = await launchBrowser();

async function newPage(viewport, opts = {}) {
  const ctx = await browser.newContext({
    viewport, baseURL: BASE, permissions: ['clipboard-read', 'clipboard-write'], bypassCSP: !!opts.bypassCSP,
    colorScheme: opts.colorScheme || 'light', reducedMotion: opts.reducedMotion || 'no-preference',
  });
  const page = await ctx.newPage();
  const errors = [];
  page.on('pageerror', (e) => errors.push('pageerror: ' + e.message));
  page.on('console', (m) => { if (m.type() === 'error') errors.push('console: ' + m.text()); });
  page.errors = errors;
  return page;
}
const stageState = (page) => page.locator('#stage').getAttribute('data-state');
const waitOk = async (page) => { await page.waitForFunction(() => document.getElementById('stage').dataset.state === 'ok', null, { timeout: 15000 }); };
const urlValue = (page) => page.locator('#url').inputValue();
// The UI debounces input (250 ms) and fetches the preview; wait until a new load has started and finished.
const settle = async (page) => { await page.waitForTimeout(450); await waitOk(page); };
const overflow = (page) => page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);

/* ---------------------------------------------------------------- 1. layout at three viewports */
group('layout');
for (const [name, vp] of Object.entries(VIEWPORTS)) {
  const page = await newPage(vp);
  for (const [route, label] of [['/', 'generator'], ['/docs/', 'docs'], ['/credits/', 'credits']]) {
    await page.goto(route);
    await page.waitForLoadState('networkidle');
    if (route === '/') await waitOk(page);
    check(`${label} @${name}: no horizontal overflow`, (await overflow(page)) <= 0, 'overflow ' + (await overflow(page)));
    await page.screenshot({ path: path.join(OUT, `${label}-${name}.png`), fullPage: true });
    check(`${label} @${name}: no console/page errors`, page.errors.length === 0, page.errors.join(' | '));
  }
  // every interactive control on the generator is at least 24x24 CSS px (WCAG 2.2 target size)
  await page.goto('/');
  await waitOk(page);
  const small = await page.evaluate(() => [...document.querySelectorAll('button, input:not([type=range]):not([type=radio]), select, textarea, a:not(p a):not(footer a)')]
    .filter((e) => e.offsetParent !== null).map((e) => [e, e.getBoundingClientRect()]).filter(([e, r]) => (r.width < 24 || r.height < 24) && !e.closest('.skip')).map(([e]) => e.outerHTML.slice(0, 80)));
  check(`generator @${name}: all targets >= 24px`, small.length === 0, small.join(' | '));
  await page.context().close();
}

/* ---------------------------------------------------------------- footer links from the operator config */
group('legal links');
// Part of the page as delivered, so they are there without any script.
{
  const site = { imprint_url: 'https://example.com/legal', privacy_url: 'https://example.com/privacy' };
  const configured = await startServer({ site });
  const noScript = await browser.newContext({ viewport: VIEWPORTS.phone, baseURL: BASE, javaScriptEnabled: false });
  const page = await noScript.newPage();
  page.errors = [];
  for (const route of ['/', '/docs/', '/credits/']) {
    await page.goto(route);
    await page.waitForLoadState('networkidle');
    check(`${route}: no legal links without configuration`, (await page.locator('.site-footer a', { hasText: /Legal notice|Privacy policy/ }).count()) === 0);
    await page.goto(configured + route);
    await page.waitForLoadState('networkidle');
    const hrefs = await page.locator('.site-footer a', { hasText: /Legal notice|Privacy policy/ }).evaluateAll((links) => links.map((a) => a.getAttribute('href')));
    check(`${route}: configured legal links in footer`, hrefs.join(' ') === `${site.imprint_url} ${site.privacy_url}`, hrefs.join(' '));
  }
  check('legal links: no page errors', page.errors.length === 0, page.errors.join(' | '));
  await page.context().close();
}

/* ---------------------------------------------------------------- optional disclaimer of the operator */
group('disclaimer');
{
  // Plain text with markup characters and a long word: must be shown literally and must not widen the page.
  const notice = 'Private DevImages instance for personal development and testing. <img src=x onerror=alert(1)> & ' + 'a'.repeat(60);
  const url = 'https://example.com/disclaimer';
  const combos = [
    ['none', BASE, false, false],
    ['notice only', await startServer({ site: { disclaimer_notice: notice } }), true, false],
    ['url only', await startServer({ site: { disclaimer_url: url } }), false, true],
    ['both', await startServer({ site: { disclaimer_notice: notice, disclaimer_url: url } }), true, true],
  ];
  const look = (page) => page.evaluate(() => {
    const box = (selector) => document.querySelector(selector)?.getBoundingClientRect();
    const aside = document.querySelector('.site-notice');
    return {
      asides: document.querySelectorAll('.site-notice').length,
      text: aside?.querySelector('p').firstChild.textContent.trim() ?? '',
      markup: aside ? aside.querySelectorAll('img, b').length : 0,
      more: [...document.querySelectorAll('.site-notice a')].map((a) => `${a.textContent}=${a.getAttribute('href')}`).join(),
      footer: [...document.querySelectorAll('.site-footer a')].filter((a) => a.textContent === 'Disclaimer').map((a) => a.getAttribute('href')).join(),
      header: Math.round(box('.site-header').height),
      // In the content, directly after the introduction and, on the generator, above the controls.
      placed: !aside || (!!aside.closest('main') && aside.previousElementSibling.matches('.intro, main > p:first-of-type')
        && (!box('.workbench') || box('.site-notice').bottom <= box('.workbench').top)),
      icon: aside?.querySelectorAll('svg[aria-hidden="true"]').length ?? 0,
    };
  });
  const page = await newPage({ width: 320, height: 700 });
  for (const route of ['/', '/docs/', '/credits/']) {
    let headerHeight = 0;
    for (const [name, base, hasNotice, hasUrl] of combos) {
      await page.goto(base + route);
      await page.waitForLoadState('networkidle');
      const seen = await look(page);
      headerHeight ||= seen.header;
      check(`${route} ${name}: notice`, seen.asides === (hasNotice ? 1 : 0) && seen.text === (hasNotice ? notice : '') && seen.markup === 0, JSON.stringify(seen));
      check(`${route} ${name}: links`, seen.more === (hasNotice && hasUrl ? `Learn more=${url}` : '') && seen.footer === (hasUrl ? url : ''), JSON.stringify(seen));
      check(`${route} ${name}: in the content after the introduction, header unchanged`, seen.header === headerHeight && seen.placed && seen.icon === (hasNotice ? 1 : 0), JSON.stringify(seen));
      if (hasNotice) check(`${route} ${name}: no horizontal overflow at 320px`, (await overflow(page)) <= 0);
    }
  }
  check('disclaimer: no page errors', page.errors.length === 0, page.errors.join(' | '));
  await page.context().close();

  for (const scheme of ['light', 'dark']) {
    for (const route of ['/', '/docs/', '/credits/']) {
      const audit = await newPage(VIEWPORTS.desktop, { bypassCSP: true, colorScheme: scheme });
      await audit.goto(combos[3][1] + route);
      await audit.waitForLoadState('networkidle');
      await audit.addScriptTag({ content: axeSource });
      const result = await audit.evaluate(() => axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] } }));
      check(`axe with disclaimer ${route} ${scheme}: no violations`, result.violations.length === 0, result.violations.map((v) => `${v.id}: ${v.nodes[0]?.target.join(' ')}`).join(' | '));
      if (route === '/') await audit.screenshot({ path: path.join(OUT, `disclaimer-${scheme}.png`) });
      await audit.context().close();
    }
  }
}

/* ---------------------------------------------------------------- 2. placeholder workflow */
group('placeholder');
{
  const page = await newPage(VIEWPORTS.desktop);
  await page.goto('/');
  await waitOk(page);
  check('default URL', (await urlValue(page)) === BASE + '/placeholder/600x400.svg', await urlValue(page));
  const dims = await page.evaluate(() => [document.getElementById('preview').naturalWidth, document.getElementById('preview').naturalHeight]);
  check('preview shows 600x400', dims.join('x') === '600x400', dims.join('x'));

  await page.fill('#width', '800');
  await page.waitForFunction(() => document.getElementById('preview').naturalWidth === 800, null, { timeout: 8000 });
  check('width change updates URL', (await urlValue(page)).endsWith('/placeholder/800x400.svg'), await urlValue(page));

  // invalid size is explained and does not change the URL
  const before = await urlValue(page);
  await page.fill('#width', '805');
  check('invalid size shows error', await page.locator('#size-error').isVisible() && /multiple of 10/.test(await page.locator('#size-error').innerText()));
  check('invalid size marks field invalid', (await page.locator('#width').getAttribute('aria-invalid')) === 'true');
  check('invalid size keeps last valid URL', (await urlValue(page)) === before);
  await page.locator('#width').blur();
  await page.locator('#width').dispatchEvent('change');
  check('size snaps to a valid value on change', ['800', '810'].includes(await page.locator('#width').inputValue()), await page.locator('#width').inputValue());
  check('error cleared after snapping', !(await page.locator('#size-error').isVisible()));
  await page.fill('#width', '2000');
  await page.fill('#height', '2000');
  await page.locator('#height').dispatchEvent('change');
  await page.fill('#height', '2010');
  check('pixel limit explained', /pixels|between/.test(await page.locator('#size-error').innerText()), await page.locator('#size-error').innerText());
  await page.fill('#width', '600'); await page.fill('#height', '400');
  await page.locator('#height').dispatchEvent('change');
  await waitOk(page);

  // auto contrast: default + hint + URL has no fg param; preview matches server output byte for byte
  await page.fill('#bg-hex', '000000');
  await page.waitForFunction(() => document.getElementById('url').value.includes('bg=000000'));
  check('auto hint mentions white on black', /#ffffff/.test(await page.locator('#fg-auto-hint').innerText()), await page.locator('#fg-auto-hint').innerText());
  check('auto mode omits fg param', !(await urlValue(page)).includes('fg='));
  await settle(page);
  const same = await page.evaluate(async () => {
    // Compare decoded pixels of the displayed preview with a fresh download of the URL (blob: URLs are not fetchable under the page CSP).
    const url = document.getElementById('url').value;
    // Through an <img>, because createImageBitmap() cannot decode an SVG blob.
    const bmp = new Image();
    bmp.src = URL.createObjectURL(await (await fetch(url)).blob());
    await bmp.decode();
    const img = document.getElementById('preview');
    if (bmp.width !== img.naturalWidth || bmp.height !== img.naturalHeight) return false;
    const px = (src, w, h) => { const c = document.createElement('canvas'); c.width = w; c.height = h; const x = c.getContext('2d'); x.drawImage(src, 0, 0); return x.getImageData(0, 0, w, h).data; };
    const a = px(bmp, bmp.width, bmp.height);
    const b = px(img, bmp.width, bmp.height);
    return a.length === b.length && a.every((v, i) => v === b[i]);
  });
  check('preview pixels are identical to the delivered image', same);

  // shared contrast fixtures: UI hint colour == server rule
  let mismatches = [];
  for (const [bg, fg] of contrastFixture.cases) {
    await page.fill('#bg-hex', bg);
    const hint = await page.locator('#fg-auto-hint').innerText();
    if (!hint.includes('#' + fg)) mismatches.push(`${bg}->${hint}`);
  }
  check('auto-contrast hint matches shared fixtures', mismatches.length === 0, mismatches.join(' | '));

  // custom colour
  await page.fill('#bg-hex', 'ffffff');
  await page.check('#fg-custom', { force: true }).catch(async () => { await page.locator('label[for=fg-custom]').click(); });
  await page.fill('#fg-hex', 'ff0000');
  await page.waitForFunction(() => document.getElementById('url').value.includes('fg=ff0000'));
  check('custom colour appears in URL', (await urlValue(page)).includes('fg=ff0000'));
  await page.fill('#fg-hex', 'zz');
  check('invalid hex explained', await page.locator('#fg-error').isVisible());
  await page.fill('#fg-hex', 'f00');
  check('3-digit hex normalised', (await urlValue(page)).includes('fg=ff0000'), await urlValue(page));
  await page.locator('label[for=fg-auto]').click();
  check('back to auto removes fg', !(await urlValue(page)).includes('fg='));

  // text: multi-line + unicode
  await page.fill('#text', 'Grüße Ω\nZeile 2');
  await page.waitForFunction(() => document.getElementById('url').value.includes('text='));
  check('text is URL-encoded incl. newline', (await urlValue(page)).includes('text=Gr%C3%BC%C3%9Fe%20%CE%A9%0AZeile%202'), await urlValue(page));
  await waitOk(page);
  check('char counter updates', (await page.locator('#text-count').innerText()) === '15', await page.locator('#text-count').innerText());
  await page.fill('#text', 'x'.repeat(201));
  check('over-long text explained', await page.locator('#text-error').isVisible());
  await page.fill('#text', '');
  await page.check('#no-text');
  check('"no text" sends empty text param', (await urlValue(page)).includes('text='), await urlValue(page));
  await page.uncheck('#no-text');

  // formats; only SVG (the default) carries the note about fonts
  check('default format SVG: preselected with font note', (await page.locator('#ph-format-svg').isChecked()) && (await page.locator('#svg-hint').isVisible()));
  for (const f of ['jpg', 'webp', 'png', 'svg']) {
    await page.locator(`label[for=ph-format-${f}]`).click();
    await page.waitForFunction((ext) => document.getElementById('url').value.includes('.' + ext), f);
    await waitOk(page);
    const ok = await page.evaluate(() => document.getElementById('preview').naturalWidth > 0);
    check(`format ${f}: URL and preview`, ok && (await urlValue(page)).includes('.' + f), await urlValue(page));
    check(`format ${f}: font note ${f === 'svg' ? 'shown' : 'hidden'}`, (await page.locator('#svg-hint').isVisible()) === (f === 'svg'));
  }

  // preview error state (server answers 400); the browser logs that failed request as a console error by design
  page.errors.length = 0;
  await page.route('**/placeholder/**', (r) => r.fulfill({ status: 400, contentType: 'application/json', body: JSON.stringify({ error: { status: 400, code: 'invalid_size', message: 'Simulated failure.', hint: 'Test.' } }) }));
  await page.fill('#bg-hex', 'abcdef');
  await page.waitForFunction(() => document.getElementById('stage').dataset.state === 'error', null, { timeout: 8000 });
  check('error state shows server message', /Simulated failure/.test(await page.locator('#stage-msg').innerText()));
  await page.screenshot({ path: path.join(OUT, 'generator-error-state.png') });
  await page.unroute('**/placeholder/**');
  page.errors.length = 0;
  await page.fill('#bg-hex', 'fedcba');
  await settle(page);
  check('recovers after error', (await stageState(page)) === 'ok');

  // swatch
  await page.locator('.swatch[data-hex="ef4444"]').click();
  check('swatch sets colour', (await urlValue(page)).includes('bg=ef4444'));

  // copy feedback
  await page.locator('#copy').click();
  await page.waitForFunction(() => document.getElementById('copy').textContent === 'Copied!', null, { timeout: 3000 }).catch(() => {});
  check('copy button gives feedback', (await page.locator('#copy').innerText()) === 'Copied!');
  check('clipboard has the URL', (await page.evaluate(() => navigator.clipboard.readText())) === (await urlValue(page)));
  check('live region announces copy', /copied/i.test(await page.locator('#status').innerText()));
  check('page had no errors', page.errors.length === 0, page.errors.join(' | '));
  await page.context().close();
}

/* ---------------------------------------------------------------- 3. photo workflow */
group('photo');
{
  const page = await newPage(VIEWPORTS.desktop);
  await page.goto('/');
  await waitOk(page);
  await page.locator('#tab-photo').click();
  await settle(page);
  check('photo tab selected', (await page.locator('#tab-photo').getAttribute('aria-selected')) === 'true' && await page.locator('#panel-photo').isVisible());
  check('placeholder panel hidden', !(await page.locator('#panel-ph').isVisible()));
  check('random mode URL has no seed/id', !/seed=|id=/.test(await urlValue(page)), await urlValue(page));
  check('pin button appears for random photo', await page.locator('button', { hasText: 'Pin this image' }).isVisible());
  check('meta shows image title', /·\s+“/.test(await page.locator('#preview-meta').innerText()), await page.locator('#preview-meta').innerText());

  await page.locator('#categories .chip', { hasText: 'Space' }).click();
  await page.waitForFunction(() => document.getElementById('url').value.includes('category=space'));
  await waitOk(page);
  check('category chip pressed state', (await page.locator('#categories .chip', { hasText: 'Space' }).getAttribute('aria-pressed')) === 'true');
  await page.locator('#categories .chip', { hasText: 'Art' }).click();
  await page.waitForFunction(() => document.getElementById('url').value.includes('category=space,art'));
  check('several categories combine', true);
  await page.locator('#categories .chip', { hasText: 'All' }).click();
  check('"All" clears categories', !(await urlValue(page)).includes('category='));

  await page.locator('label[for=pick-seed]').click();
  await page.waitForFunction(() => document.getElementById('url').value.includes('seed=hello'));
  await waitOk(page);
  const a = await page.locator('#preview-meta').innerText();
  await page.locator('#new-seed').click();
  await page.waitForFunction(() => !document.getElementById('url').value.includes('seed=hello'));
  check('new seed changes URL', /seed=[a-z]+-\d{3}/.test(await urlValue(page)), await urlValue(page));
  await waitOk(page);

  await page.locator('label[for=pick-id]').click();
  await page.waitForFunction(() => document.getElementById('url').value.includes('id='));
  await waitOk(page);
  check('specific mode uses id', /\?id=[a-z0-9-]+/.test(await urlValue(page)) && !/seed=|category=/.test(await urlValue(page)), await urlValue(page));
  const opts = await page.locator('#image-id option').count();
  const total = (await (await fetch(BASE + '/api/photos')).json()).photos.length;
  check('image list is filled', opts === total, `options: ${opts} of ${total}`);
  await page.selectOption('#image-id', 'earthrise');
  await page.waitForFunction(() => document.getElementById('url').value.includes('id=earthrise'));
  await settle(page);
  check('chosen id in URL and shown', /earthrise/i.test(await page.locator('#preview-meta').innerText()), await page.locator('#preview-meta').innerText());

  // small original -> explanatory note (earthrise is 2400x2400; request 2000x1000 is fine, so use a size beyond: none) -> use 'Pin'
  await page.locator('label[for=pick-random]').click();
  await settle(page);
  await page.locator('button', { hasText: 'Pin this image' }).click();
  check('pin switches to specific image', (await page.locator('#pick-id').isChecked()) && /\?id=/.test(await urlValue(page)));

  // format + size on photos
  await page.locator('label[for=photo-format-webp]').click();
  await page.fill('#width', '1000');
  await page.fill('#height', '300');
  await page.waitForFunction(() => document.getElementById('url').value.includes('1000x300.webp'));
  await settle(page);
  const d = await page.evaluate(() => [document.getElementById('preview').naturalWidth, document.getElementById('preview').naturalHeight]);
  check('photo delivered at requested size', d.join('x') === '1000x300', d.join('x'));
  await page.screenshot({ path: path.join(OUT, 'generator-photo-desktop.png'), fullPage: true });

  // tabs keyboard: arrow keys move between tabs
  await page.locator('#tab-photo').focus();
  await page.keyboard.press('ArrowLeft');
  check('ArrowLeft selects previous tab', (await page.locator('#tab-ph').getAttribute('aria-selected')) === 'true' && await page.locator('#tab-ph').evaluate((e) => e === document.activeElement));
  check('page had no errors', page.errors.length === 0, page.errors.join(' | '));
  await page.context().close();
}

// Match the README example with a stable host name instead of the temporary test server port.
if (!process.env.BASE) {
  const page = await newPage({ width: 1200, height: 800 });
  await page.goto('/');
  await waitOk(page);
  await page.locator('#tab-photo').click();
  await page.locator('#categories .chip', { hasText: 'Nature' }).click();
  await page.locator('label[for=pick-seed]').click();
  await page.locator('#seed').fill('card-1');
  await settle(page);
  await page.locator('#seed').blur();
  await page.locator('#url').evaluate((input) => { input.value = input.value.replace(location.origin, 'http://images.example.com'); });
  await page.screenshot({ path: path.join(OUT, 'generator-readme.png'), fullPage: true });
  await page.context().close();
}

group('avatar');
{
  const page = await newPage(VIEWPORTS.desktop);
  await page.goto('/');
  await waitOk(page);
  await page.locator('#tab-ph').focus();
  await page.keyboard.press('End');
  await settle(page);
  check('End selects the avatar tab', (await urlValue(page)).endsWith('/avatar/80.svg?initials=TS'));
  await page.screenshot({ path: path.join(OUT, 'generator-avatar-desktop.png'), fullPage: true });
  const typography = page.locator('#avatar-type summary');
  const inputsAligned = () => page.evaluate(() => {
    const size = document.getElementById('avatar-size').getBoundingClientRect();
    const initials = document.getElementById('initials').getBoundingClientRect();
    return Math.abs(size.top - initials.top) < 1;
  });
  check('avatar typography starts collapsed with the defaults visible', await page.locator('#avatar-weight').isHidden() && (await typography.innerText()).includes('SemiBold, 44%'));
  await page.locator('#avatar-size').fill('513');
  check('oversized avatar blocked', await page.locator('#avatar-size-error').isVisible());
  check('avatar inputs stay aligned with a size error', await inputsAligned());
  await page.locator('#avatar-size').fill('32');
  await typography.focus();
  await page.keyboard.press('Enter');
  await page.locator('#avatar-weight').selectOption('700');
  await page.locator('#avatar-fontsize').fill('71');
  check('invalid font size blocked', await page.locator('#avatar-fontsize-error').isVisible());
  await typography.click();
  check('collapsed typography signals invalid input', (await typography.innerText()).includes('Fix font size') && await page.locator('#copy').isDisabled());
  await typography.click();
  await page.locator('#avatar-fontsize').fill('50');
  await page.locator('#initials').fill('ABC');
  check('invalid initials block copying', await page.locator('#initials-error').isVisible() && await page.locator('#copy').isDisabled());
  check('avatar inputs stay aligned with an initials error', await inputsAligned());
  await page.locator('#initials').fill('+3');
  check('other characters than letters and digits are blocked', await page.locator('#initials-error').isVisible() && await page.locator('#copy').isDisabled());
  for (const text of ['0', '42', 'A7']) {
    await page.locator('#initials').fill(text);
    await settle(page);
    check(`digits accepted: ${text}`, await page.locator('#initials-error').isHidden() && await page.locator('#avatar-type').isVisible() && (await urlValue(page)).includes('initials=' + text)
      && await page.locator('#preview').evaluate((img) => img.naturalWidth > 0));
  }
  await page.locator('#initials').fill('Ö');
  await page.locator('label[for="avatar-shape-rounded"]').click();
  await page.locator('label[for="avatar-format-png"]').click();
  await page.locator('#avatar-seed').fill('team 7');
  await settle(page);
  check('avatar URL matches controls', (await urlValue(page)).endsWith('/avatar/32.png?initials=%C3%96&shape=rounded&weight=700&fontsize=50&seed=team%207'));
  await typography.click();
  check('collapsed typography shows changed settings', (await typography.innerText()).includes('Bold, 50%') && await page.locator('#avatar-weight').isHidden());
  await page.locator('#initials').fill('');
  check('guest icon hides font controls', await page.locator('#avatar-type').isHidden());
  await page.locator('#avatar-bg-auto').uncheck();
  await page.locator('#avatar-bg-hex').fill('abc');
  await page.locator('#avatar-fg-auto').uncheck();
  await settle(page);
  await page.locator('#copy').click();
  const copied = await page.evaluate(() => navigator.clipboard.readText());
  check('person icon with custom colours', copied.endsWith('/avatar/32.png?shape=rounded&bg=aabbcc&fg=ffffff'));
  await page.setViewportSize({ width: 320, height: 740 });
  check('avatar at 320px fits', await overflow(page) <= 0);
  await page.screenshot({ path: path.join(OUT, 'generator-avatar-mobile.png'), fullPage: true });
  await page.locator('#initials').fill('TS');
  await typography.click();
  check('expanded typography fits at 320px', await overflow(page) <= 0);
  await page.locator('#avatar-type-reset').click();
  await settle(page);
  check('reset restores both typography defaults and omits the URL parameters', (await typography.innerText()).includes('SemiBold, 44%') && !/[?&](weight|fontsize)=/.test(await urlValue(page)));
  await page.locator('#tab-avatar').focus();
  await page.keyboard.press('ArrowRight');
  await settle(page);
  check('wrap to placeholder keeps original dimensions', (await urlValue(page)).includes('/placeholder/600x400.'));
  check('no avatar page errors', page.errors.length === 0, page.errors.join(' | '));
  await page.context().close();
}

/* ---------------------------------------------------------------- 4. keyboard-only flow and focus visibility */
group('keyboard');
{
  const page = await newPage(VIEWPORTS.desktop);
  await page.goto('/');
  await waitOk(page);
  const seq = [];
  for (let i = 0; i < 40; i++) {
    await page.keyboard.press('Tab');
    const info = await page.evaluate(() => {
      const e = document.activeElement;
      const cs = getComputedStyle(e);
      return { id: e.id || e.getAttribute('aria-label') || e.textContent.trim().slice(0, 20), outline: cs.outlineStyle + ' ' + cs.outlineWidth, tag: e.tagName };
    });
    seq.push(info);
    if (info.id === 'copy') break;
  }
  check('Tab reaches the Copy button', seq.some((s) => s.id === 'copy'), seq.map((s) => s.id).join(' > '));
  check('first Tab stop is the skip link', seq[0].id.startsWith('Skip'), seq[0].id);
  check('focused elements show an outline', seq.every((s) => s.outline.startsWith('solid') && !s.outline.endsWith(' 0px') || s.tag === 'INPUT'), JSON.stringify(seq.filter((s) => !s.outline.startsWith('solid'))));
  await page.keyboard.press('Enter');
  check('Enter on Copy works', (await page.locator('#copy').innerText()) === 'Copied!');
  await page.context().close();
}

/* ---------------------------------------------------------------- 5. docs and credits pages */
group('docs');
{
  const page = await newPage(VIEWPORTS.desktop);
  await page.goto('/docs/');
  await page.waitForLoadState('networkidle');
  await page.waitForSelector('.example img');
  await page.evaluate(() => { for (const img of document.querySelectorAll('.example img')) img.loading = 'eager'; });
  await page.waitForTimeout(2500);
  const broken = await page.evaluate(() => [...document.querySelectorAll('.example img')].filter((i) => !i.complete || i.naturalWidth === 0).map((i) => i.getAttribute('src')));
  check('all example images load', broken.length === 0, broken.join(' | '));
  const avatars = page.locator('[data-examples="avatar"] img');
  await avatars.first().scrollIntoViewIfNeeded();
  await page.waitForFunction(() => [...document.querySelectorAll('[data-examples="avatar"] img')].every((img) => img.complete));
  check('three working avatar examples', await avatars.count() === 3 && await avatars.evaluateAll((imgs) => imgs.every((img) => img.naturalWidth === 96)));
  check('example count', (await page.locator('.example').count()) >= 10, 'examples: ' + (await page.locator('.example').count()));
  check('live limits filled in', (await page.locator('[data-meta="limits.max_size"]').first().innerText()) === '2000');
  const categoryCount = (await (await fetch(BASE + '/api/meta')).json()).categories.length;
  const rows = await page.locator('#category-rows tr').count();
  check('category table filled', rows === categoryCount, `rows ${rows} of ${categoryCount}`);
  check('prompt uses this origin', (await page.locator('#agent-prompt').innerText()).includes(BASE));
  await page.locator('.example button').first().click();
  check('example copy button copies absolute URL', (await page.evaluate(() => navigator.clipboard.readText())).startsWith(BASE + '/placeholder/'));
  await page.locator('#copy-prompt').click();
  check('prompt copy button', (await page.evaluate(() => navigator.clipboard.readText())).includes('/llms.txt'));
  check('TOC link navigates', await page.locator('.toc a[href="#errors"]').isVisible());
  await page.screenshot({ path: path.join(OUT, 'docs-desktop-viewport.png') });
  await page.context().close();
}
group('credits');
{
  const page = await newPage(VIEWPORTS.desktop);
  await page.goto('/credits/');
  await page.waitForSelector('.credit');
  await page.evaluate(async () => { for (const img of document.querySelectorAll('.credit img')) img.loading = 'eager'; });
  await page.waitForTimeout(2500);
  // Expected numbers come from the API, so adding photos never requires a change here.
  const { photos } = await (await fetch(BASE + '/api/photos')).json();
  const cards = await page.locator('.credit').count();
  check('one credit card per photo', cards === photos.length, `cards ${cards} of ${photos.length}`);
  const broken = await page.evaluate(() => [...document.querySelectorAll('.credit img')].filter((i) => !i.complete || i.naturalWidth === 0).length);
  check('all credit images load', broken === 0, 'broken ' + broken);
  const links = photos.filter((p) => p.license_url).length + photos.filter((p) => p.source_url).length;
  check('license and source are linked where they exist', (await page.locator('.credit a').count()) === links);
  await page.context().close();
}

/* ---------------------------------------------------------------- 6. accessibility (axe-core, WCAG 2.2 AA tags) in both colour schemes */
group('a11y');
for (const scheme of ['light', 'dark']) {
  for (const [vpName, route] of [['desktop', '/'], ['phone', '/'], ['desktop', '/docs/'], ['phone', '/docs/'], ['desktop', '/credits/']]) {
    const page = await newPage(VIEWPORTS[vpName], { bypassCSP: true, colorScheme: scheme });
    await page.goto(route);
    await page.waitForLoadState('networkidle');
    if (route === '/') {
      await waitOk(page);
      await page.locator('#fg-custom').evaluate((e) => e.click()); // reveal custom colour controls for the audit
    }
    if (route === '/credits/') await page.waitForSelector('.credit');
    await page.addScriptTag({ content: axeSource });
    const res = await page.evaluate(() => axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] } }));
    const v = res.violations.map((x) => `${x.id} (${x.impact}): ${x.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(', ')}`);
    check(`axe ${route} ${vpName} ${scheme}: no violations`, v.length === 0, v.join(' || '));
    if (route === '/' && vpName === 'desktop') {
      // also audit the photo tab
      await page.locator('#tab-photo').click();
      await page.waitForTimeout(600);
      const r2 = await page.evaluate(() => axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] } }));
      const v2 = r2.violations.map((x) => `${x.id}: ${x.nodes.slice(0, 3).map((n) => n.target.join(' ')).join(', ')}`);
      check(`axe photo tab ${scheme}: no violations`, v2.length === 0, v2.join(' || '));
      await page.screenshot({ path: path.join(OUT, `generator-photo-${scheme}.png`), fullPage: true });
      await page.locator('#tab-avatar').click();
      await settle(page);
      const avatar = await page.evaluate(() => axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'wcag22aa', 'best-practice'] } }));
      check('axe avatar tab ' + scheme, !avatar.violations.length, avatar.violations.map((v) => v.id).join(', '));
    }
    await page.context().close();
  }
}


/* ---------------------------------------------------------------- 7. operator profiles, copy gating, input validation (review follow-up) */
async function profilePage(base, vp = VIEWPORTS.desktop) {
  const ctx = await browser.newContext({ viewport: vp, baseURL: base, permissions: ['clipboard-read', 'clipboard-write'] });
  const page = await ctx.newPage();
  page.errors = [];
  page.on('pageerror', (e) => page.errors.push(e.message));
  return page;
}
const copyDisabled = (page) => page.locator('#copy').getAttribute('aria-disabled');

group('profiles');
try {
  // a raster format as configured default: preselected, and no font note
  const pngDefault = await startServer({ defaults: { placeholder_format: 'png' } });
  const pngPage = await profilePage(pngDefault);
  await pngPage.goto('/');
  await waitOk(pngPage);
  check('configured default PNG: preselected without font note', (await urlValue(pngPage)).endsWith('.png') && (await pngPage.locator('#svg-hint').isHidden()));
  await pngPage.context().close();

  // M4: restricted limits must still start in a usable state (valid size, preview, URL)
  const small = await startServer({ limits: { max_size: 300 } });
  let page = await profilePage(small);
  await page.goto('/');
  await waitOk(page);
  check('max_size=300: valid initial size and preview', (await urlValue(page)).endsWith('/placeholder/300x300.svg'), await urlValue(page));
  check('max_size=300: copy enabled after preview', (await copyDisabled(page)) === 'false');
  check('max_size=300: slider limits follow the profile', (await page.locator('#width-range').getAttribute('max')) === '300');
  await page.context().close();

  const budget = await startServer({ limits: { max_pixels: 100000 } });
  page = await profilePage(budget);
  await page.goto('/');
  await waitOk(page);
  const dimsB = (await urlValue(page)).match(/placeholder\/(\d+)x(\d+)/).slice(1).map(Number);
  check('max_pixels=100000: initial size fits the pixel budget', dimsB[0] * dimsB[1] <= 100000 && dimsB[0] % 10 === 0 && dimsB[1] % 10 === 0, dimsB.join('x'));
  check('max_pixels=100000: no error on start', !(await page.locator('#size-error').isVisible()));
  await page.context().close();

  const odd = await startServer({ limits: { min_size: 100, max_size: 500, max_pixels: 9000 } });
  page = await profilePage(odd);
  await page.goto('/');
  await waitOk(page);
  check('impossible limits are corrected: generator works', (await stageState(page)) === 'ok' && (await urlValue(page)).includes('/placeholder/500x400.svg'), await urlValue(page));
  await page.context().close();

  // M6: URL length limit and strict integers
  const short = await startServer({ limits: { max_url_length: 256 } });
  page = await profilePage(short);
  await page.goto('/');
  await waitOk(page);
  const okUrl = await urlValue(page);
  await page.fill('#text', 'ế'.repeat(60));
  check('URL length: text counter shows 60', (await page.locator('#text-count').innerText()) === '60');
  check('URL length: error shown for over-long encoded URL', (await page.locator('#url-error').isVisible()) && /at most 256/.test(await page.locator('#url-error').innerText()), await page.locator('#url-error').innerText());
  check('URL length: copy blocked', (await copyDisabled(page)) === 'true');
  check('URL length: URL field keeps the last valid URL', (await urlValue(page)) === okUrl);
  await page.fill('#text', 'ế'.repeat(5));
  await settle(page);
  check('URL length: error clears after shortening', !(await page.locator('#url-error').isVisible()) && (await copyDisabled(page)) === 'false');
  await page.context().close();

  page = await profilePage(BASE);
  await page.goto('/');
  await waitOk(page);
  const before = await urlValue(page);
  await page.fill('#width', '1e3');
  check('"1e3" is rejected with an explanation', await page.locator('#size-error').isVisible(), await page.locator('#size-error').innerText());
  check('"1e3" does not change the URL and blocks copy', (await urlValue(page)) === before && (await copyDisabled(page)) === 'true');
  await page.fill('#width', '600');
  await settle(page);

  // M5: the copy button is inert until the preview confirms the URL
  await page.route('**/placeholder/1000x400.svg', async (route) => { await new Promise((r) => setTimeout(r, 1500)); await route.continue(); });
  await page.evaluate(() => navigator.clipboard.writeText('SENTINEL'));
  await page.fill('#width', '1000');
  check('copy blocked while the preview is outdated', (await copyDisabled(page)) === 'true');
  check('stage shows the loading state immediately', (await stageState(page)) === 'loading');
  check('reason is visible', /Updating preview/.test(await page.locator('#copy-hint').innerText()));
  await page.locator('#copy').click({ force: true }); // Playwright would otherwise wait for aria-disabled to clear
  const clip = await page.evaluate(() => navigator.clipboard.readText());
  check('click on the inert button copies nothing', clip === 'SENTINEL', 'clipboard: ' + clip);
  await page.waitForFunction(() => document.getElementById('copy').getAttribute('aria-disabled') === 'false', null, { timeout: 8000 });
  check('copy enabled once the preview matches', (await stageState(page)) === 'ok' && (await page.evaluate(() => document.getElementById('preview').naturalWidth)) === 1000);
  await page.locator('#copy').click();
  check('copy then delivers the confirmed URL', (await page.evaluate(() => navigator.clipboard.readText())).endsWith('/placeholder/1000x400.svg'));
  await page.unroute('**/placeholder/1000x400.svg');

  const failWith = (status, headers = {}) => (r) => r.fulfill({ status, contentType: 'application/json', headers, body: JSON.stringify({ error: { status, code: 'x', message: 'Simulated.', hint: '' } }) });
  await page.route('**/placeholder/**', failWith(400));
  await page.fill('#bg-hex', '123456');
  await page.waitForFunction(() => document.getElementById('stage').dataset.state === 'error');
  check('copy blocked when the URL returns an error', (await copyDisabled(page)) === 'true' && /returns an error/.test(await page.locator('#copy-hint').innerText()));
  await page.unroute('**/placeholder/**');
  await page.route('**/placeholder/**', failWith(429, { 'Retry-After': '5' }));
  await page.fill('#bg-hex', '654321');
  await page.waitForFunction(() => document.getElementById('stage').dataset.state === 'error');
  check('copy stays possible for transient 429/503 (the URL itself is fine)', (await copyDisabled(page)) === 'false');
  await page.unroute('**/placeholder/**');
  await page.fill('#width', '20000');
  check('invalid input blocks copy with an explanation', (await copyDisabled(page)) === 'true' && /Fix the highlighted/.test(await page.locator('#copy-hint').innerText()));
  await page.context().close();

  // Race conditions: delayed and out-of-order preview responses must never confirm, change or unlock another URL.
  {
    const p = await profilePage(BASE);
    await p.goto('/');
    await waitOk(p);
    const baseWidth = await p.evaluate(() => document.getElementById('preview').naturalWidth);
    const held = new Map(); // width -> { release(), seen, action }
    const hold = (w, action = 'continue') => {
      let release;
      const gate = new Promise((r) => { release = r; });
      held.set(w, { release, gate, action, seen: false });
    };
    const jsonError = (status) => ({ status, contentType: 'application/json', headers: status === 503 ? { 'Retry-After': '5' } : {}, body: JSON.stringify({ error: { status, code: 'x', message: 'Simulated.', hint: '' } }) });
    await p.route('**/placeholder/*', async (route) => {
      const m = route.request().url().match(/placeholder\/(\d+)x/);
      const h = m && held.get(Number(m[1]));
      if (!h) return route.continue();
      h.seen = true;
      await h.gate;
      return h.action === 'continue' ? route.continue() : route.fulfill(jsonError(Number(h.action)));
    });
    const waitSeen = async (w) => { for (let i = 0; i < 100 && !held.get(w)?.seen; i++) await p.waitForTimeout(50); return !!held.get(w)?.seen; };
    const shown = () => p.evaluate(() => document.getElementById('preview').naturalWidth);
    const hint = () => p.locator('#copy-hint').innerText();
    const fillAndFlush = async (sel, value) => { await p.fill(sel, value); };
    const clipboardOf = async () => { await p.locator('#copy').click({ force: true }); return p.evaluate(() => navigator.clipboard.readText()); };
    const waitFor = (fn) => p.waitForFunction(fn, null, { timeout: 8000 });

    // 1. The first response arrives while a newer URL is already in the form (before its own fetch has started).
    hold(800);
    await fillAndFlush('#width', '800');
    check('race 1: first request is on its way', await waitSeen(800));
    await fillAndFlush('#width', '900'); // the 250 ms debounce for 900 is running
    held.get(800).release();
    await p.waitForTimeout(150);
    check('race 1: stale response does not change the preview', (await shown()) === baseWidth, `shown ${await shown()}`);
    check('race 1: stage keeps showing the update in progress', (await stageState(p)) === 'loading');
    check('race 1: copy stays locked', (await copyDisabled(p)) === 'true');
    await waitFor(() => document.getElementById('copy').getAttribute('aria-disabled') === 'false');
    check('race 1: only the matching response unlocks copy', (await shown()) === 900 && (await urlValue(p)).endsWith('/placeholder/900x400.svg'));

    // 2. Responses arrive in the wrong order (the older one last).
    hold(700);
    hold(750);
    await fillAndFlush('#width', '700');
    await waitSeen(700);
    await fillAndFlush('#width', '750');
    await waitSeen(750);
    held.get(750).release();
    await waitFor(() => document.getElementById('preview').naturalWidth === 750);
    held.get(700).release(); // arrives late
    await p.waitForTimeout(300);
    check('race 2: late older response is ignored', (await shown()) === 750 && (await stageState(p)) === 'ok' && (await urlValue(p)).endsWith('/placeholder/750x400.svg'), `shown ${await shown()}`);
    check('race 2: copy unlocked for the newest URL only', (await copyDisabled(p)) === 'false');

    // 3. An input becomes invalid while a request is running: its response must not unlock copy.
    hold(800);
    await fillAndFlush('#width', '800');
    await waitSeen(800);
    await p.fill('#bg-hex', 'oops');
    check('race 3: invalid input locks copy', (await copyDisabled(p)) === 'true');
    held.get(800).release();
    await p.waitForTimeout(400);
    check('race 3: response for the superseded URL keeps the lock', (await copyDisabled(p)) === 'true' && /Fix the highlighted/.test(await hint()), await hint());
    check('race 3: the preview did not change', (await shown()) === 750);
    await p.evaluate(() => navigator.clipboard.writeText('SENTINEL'));
    check('race 3: clicking the locked button copies nothing', (await clipboardOf()) === 'SENTINEL');
    // back to a valid state that equals the preview: instantly confirmed, no stuck loading state
    await p.fill('#width', '750');
    await p.fill('#bg-hex', 'd1d5db');
    await p.waitForTimeout(100);
    check('race 3: returning to the shown URL restores state and copy', (await stageState(p)) === 'ok' && (await copyDisabled(p)) === 'false', `${await stageState(p)} ${await copyDisabled(p)}`);

    // 4. Typing within the debounce period sends only the final URL.
    hold(820);
    hold(850);
    await fillAndFlush('#width', '820');
    await p.waitForTimeout(80);
    await fillAndFlush('#width', '850');
    await waitSeen(850);
    check('race 4: the intermediate URL was never requested', held.get(820).seen === false);
    held.get(850).release();
    await waitFor(() => document.getElementById('preview').naturalWidth === 850);

    // 5. A late error for an old URL must not mark the newer, working URL as broken.
    hold(860, '400');
    await fillAndFlush('#width', '860');
    await waitSeen(860);
    await fillAndFlush('#width', '870');
    await waitFor(() => document.getElementById('preview').naturalWidth === 870);
    held.get(860).release();
    await p.waitForTimeout(300);
    check('race 5: late error of an old URL is ignored', (await stageState(p)) === 'ok' && (await copyDisabled(p)) === 'false' && (await shown()) === 870);

    // 6. Temporary server errors: the URL stays copyable and the preview says why it is not updated.
    for (const status of [429, 503]) {
      hold(880, String(status));
      await fillAndFlush('#width', '880');
      await waitSeen(880);
      held.get(880).release();
      await waitFor(() => document.getElementById('stage').dataset.state === 'error');
      check(`temporary ${status}: URL stays copyable`, (await copyDisabled(p)) === 'false' && /server is busy/.test(await hint()), await hint());
      check(`temporary ${status}: copied URL is the one in the field`, (await clipboardOf()).endsWith('/placeholder/880x400.svg'));
      held.delete(880);
      const recover = status === 429 ? 890 : 910; // a width that is not on screen yet
      await fillAndFlush('#width', String(recover));
      await p.waitForFunction((w) => document.getElementById('stage').dataset.state === 'ok' && document.getElementById('preview').naturalWidth === w, recover, { timeout: 8000 });
      check(`temporary ${status}: recovers with the next request`, (await stageState(p)) === 'ok' && (await hint()) === '');
    }
    // permanent error for contrast
    hold(900, '400');
    await fillAndFlush('#width', '900');
    held.get(900).release();
    await waitFor(() => document.getElementById('stage').dataset.state === 'error');
    check('HTTP 400: copy stays locked', (await copyDisabled(p)) === 'true');
    await p.context().close();
  }

  // UI and API count the text the same way (typed "\n" and real line breaks are one character each)
  {
    const lim = await startServer({ limits: { max_text_length: 8 } });
    const p = await profilePage(lim);
    await p.goto('/');
    await waitOk(p);
    await p.fill('#text', 'ab\\ncd\\nef');
    check('text limit: typed \\n counts as one character', (await p.locator('#text-count').innerText()) === '8' && !(await p.locator('#text-error').isVisible()), await p.locator('#text-count').innerText());
    await settle(p);
    check('text limit: copy possible and API accepts the same text', (await copyDisabled(p)) === 'false' && (await fetch(lim + '/placeholder/200x100.png?text=ab%5Cncd%5Cnef')).status === 200);
    await p.fill('#text', 'ab\ncd\nef');
    check('text limit: real line breaks count the same', (await p.locator('#text-count').innerText()) === '8' && !(await p.locator('#text-error').isVisible()));
    await p.fill('#text', 'ab\ncd\nefg');
    check('text limit: 9 characters are rejected by UI and API', (await p.locator('#text-error').isVisible()) && (await fetch(lim + '/placeholder/200x100.png?text=ab%0Acd%0Aefg')).status === 400);
    await p.context().close();
  }

  // M8: control borders reach 3:1 against their background in both colour schemes
  for (const scheme of ['light', 'dark']) {
    const ctx = await browser.newContext({ viewport: VIEWPORTS.desktop, baseURL: BASE, colorScheme: scheme });
    const p = await ctx.newPage();
    await p.goto('/');
    await waitOk(p); // the tabs only react once the page has loaded /api/meta
    await p.locator('#tab-photo').click();
    const ratios = await p.evaluate(() => {
      const parse = (c) => c.match(/[\d.]+/g).slice(0, 3).map(Number);
      const lum = (rgb) => { const f = (v) => { v /= 255; return v <= 0.03928 ? v / 12.92 : ((v + 0.055) / 1.055) ** 2.4; }; return 0.2126 * f(rgb[0]) + 0.7152 * f(rgb[1]) + 0.0722 * f(rgb[2]); };
      const ratio = (a, b) => { const x = lum(a); const y = lum(b); return (Math.max(x, y) + 0.05) / (Math.min(x, y) + 0.05); };
      const surface = parse(getComputedStyle(document.querySelector('.panel')).backgroundColor);
      const out = {};
      const measure = (sels) => { for (const sel of sels) { const el = document.querySelector(sel); if (el && el.offsetParent) out[sel] = +ratio(parse(getComputedStyle(el).borderTopColor), surface).toFixed(2); } };
      measure(['#width', '#height', '#seed', '#url', '#image-id', '.chip', '#shuffle']);
      document.getElementById('tab-ph').click();
      measure(['#text', '#bg-hex', '#bg-picker', '.swatch']);
      return out;
    });
    const low = Object.entries(ratios).filter(([, r]) => r < 3);
    check(`control borders >= 3:1 (${scheme}): ${Object.keys(ratios).length} controls`, Object.keys(ratios).length >= 8 && low.length === 0, JSON.stringify(low) + ' all: ' + JSON.stringify(ratios));
    await ctx.close();
  }

  // M8: focus order equals visual order on a 320 px wide screen
  {
    const ctx = await browser.newContext({ viewport: { width: 320, height: 680 }, baseURL: BASE });
    const p = await ctx.newPage();
    await p.goto('/');
    await waitOk(p);
    check('320px: jump link to the preview is available', await p.locator('.jump').isVisible());
    const tops = [];
    let reachedCopy = false;
    for (let i = 0; i < 60 && !reachedCopy; i++) {
      await p.keyboard.press('Tab');
      const info = await p.evaluate(() => { const e = document.activeElement; const r = e.getBoundingClientRect(); return { id: e.id || e.textContent.trim().slice(0, 15), top: Math.round(r.top + scrollY) }; });
      tops.push(info);
      reachedCopy = info.id === 'copy';
    }
    const backwards = tops.slice(1).filter((t, i) => t.top < tops[i].top - 60);
    check('320px: Tab never jumps backwards on the page', reachedCopy && backwards.length === 0, JSON.stringify(backwards) + ' path: ' + tops.map((t) => `${t.id}@${t.top}`).join(' > '));
    check('320px: no horizontal overflow after interaction', (await overflow(p)) <= 0);
    await p.screenshot({ path: path.join(OUT, 'generator-320.png'), fullPage: true });
    await ctx.close();
    const ctx2 = await browser.newContext({ viewport: VIEWPORTS.desktop, baseURL: BASE });
    const p2 = await ctx2.newPage();
    await p2.goto('/');
    check('desktop: jump link hidden', !(await p2.locator('.jump').isVisible()));
    await ctx2.close();
  }

  // The preview must never stay in the loading state: after returning to the page, after an aborted, failed or
  // unanswered request.
  group('preview recovery');
  {
    const settled = (p) => p.waitForFunction(() => document.getElementById('stage').dataset.state !== 'loading', null, { timeout: 5000 }).then(() => true, () => false);
    const message = (p) => p.locator('#stage-msg').innerText();
    // Leaves the form invalid for a moment and returns: the URL is the same as before.
    const sameUrlLoads = async (p, width) => {
      await p.fill('#bg-hex', 'x');
      await p.fill('#bg-hex', 'd1d5db');
      return p.waitForFunction((w) => document.getElementById('stage').dataset.state === 'ok' && document.getElementById('preview').naturalWidth === w, width, { timeout: 8000 }).then(() => true, () => false);
    };

    // Going back rebuilds the page and the browser puts the old form values back, also an invalid one.
    // (Playwright runs without the back/forward cache, so this is the path of a rebuilt page.)
    let p = await profilePage(BASE);
    await p.goto('/');
    await waitOk(p);
    await p.fill('#text', 'a'.repeat(205));
    await p.goto('/docs/');
    await p.goBack();
    await p.waitForFunction(() => document.getElementById('text-error').offsetParent !== null, null, { timeout: 8000 });
    check('return with a restored invalid value: no endless spinner', (await settled(p)) && /highlighted input/.test(await message(p)), await message(p));
    await p.fill('#text', 'ok');
    await settle(p);
    check('return with a restored invalid value: preview works after correcting it', (await stageState(p)) === 'ok' && (await copyDisabled(p)) === 'false');

    // A request the browser gives up by itself looks like our own cancelling, but must not be ignored.
    await p.evaluate(() => {
      const real = window.fetch;
      window.fetch = (url, options) => {
        if (!String(url).includes('/placeholder/640x')) return real(url, options);
        window.fetch = real;
        return Promise.reject(new DOMException('Aborted', 'AbortError'));
      };
    });
    await p.fill('#width', '640');
    await p.waitForTimeout(400);
    check('aborted request: error instead of a spinner', (await settled(p)) && /interrupted/.test(await message(p)), await message(p));
    check('aborted request: the same URL is loaded again', await sameUrlLoads(p, 640));

    await p.fill('#text', '');
    await settle(p);
    await p.route('**/placeholder/660x400.svg', (route) => route.abort());
    await p.fill('#width', '660');
    await p.waitForTimeout(400);
    check('server unreachable: understandable error', (await settled(p)) && /could not be reached/.test(await message(p)), await message(p));
    await p.unroute('**/placeholder/660x400.svg');
    check('server unreachable: the same URL is loaded again', await sameUrlLoads(p, 660));
    await p.context().close();

    // No answer at all: give up after a time limit. The clock is fast-forwarded instead of waiting a minute.
    p = await profilePage(BASE);
    await p.clock.install();
    await p.goto('/');
    await waitOk(p);
    await p.route('**/placeholder/680x400.svg', () => {}); // never answered
    await p.fill('#width', '680');
    await p.waitForTimeout(600);
    await p.clock.fastForward(61000);
    check('unanswered preview request: error after the time limit', (await settled(p)) && /did not answer/.test(await message(p)), await message(p));
    check('unanswered preview request: URL stays copyable', (await copyDisabled(p)) === 'false');
    await p.context().close();

    p = await profilePage(BASE);
    await p.clock.install();
    await p.route('**/api/meta', () => {});
    await p.goto('/', { waitUntil: 'domcontentloaded' });
    await p.waitForTimeout(500);
    await p.clock.fastForward(61000);
    check('unanswered start-up request: error after the time limit', (await settled(p)) && /Could not reach the server/.test(await message(p)), await message(p));
    await p.context().close();

    // If the script itself does not arrive, nothing can end a spinner: the page must not show one forever.
    p = await profilePage(BASE);
    await p.route('**/assets/app.js', (route) => route.abort());
    await p.goto('/');
    const hint = await p.locator('#stage-msg').waitFor({ state: 'visible', timeout: 9000 }).then(() => p.locator('#stage-msg').innerText(), () => '');
    check('script not loaded: no endless spinner, a hint to reload', !(await p.locator('.spinner').isVisible()) && /reload the page/i.test(hint), `spinner=${await p.locator('.spinner').isVisible()} hint=${hint}`);
    await p.context().close();
  }
} finally {
  stopServers();
}

await browser.close();
fs.writeFileSync(path.join(OUT, 'results.json'), JSON.stringify({ base: BASE, date: new Date().toISOString(), results }, null, 2));
const failed = results.filter((r) => !r.ok);
console.log(`\n${results.length - failed.length}/${results.length} checks passed`);
process.exit(failed.length ? 1 : 0);
