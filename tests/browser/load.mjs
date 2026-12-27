// Load test: one HTML page with many different images, loaded by a real browser through ordinary <img> elements.
// No throttling, no retries, no reload. Usually started with `composer test:load`; see docs/development.md.
//
// Each image kind is loaded twice, each time with an empty browser cache: first with nothing generated yet (cold server
// cache), then again with a filled one (warm). PASS means: all images arrived complete and each one is a different
// image (distinct ETags).
//
// Target (first match wins):
//   BASE=https://host   an already running instance (e.g. the real hosting). Its server cache cannot be cleared from
//                       here: empty storage/cache/ there first (the label of the first load says whether it was cold).
//   DEVIMG_HTTPD=path   starts a private Apache with HTTPS and HTTP/2 (many parallel requests, like a real host)
//   otherwise           starts PHP's development server, which answers one request at a time: this checks the limits,
//                       but NOT the behaviour under parallel requests
// Settings (environment variables):
//   KIND            comma separated list of placeholder, photo, svg, avatar (default: all four)
//   COUNT           images per page (default 200)
//   SIZE            base image width in pixels (default 400, height is 3/4 of the width)
//   PAUSE           fixed seconds to wait between placeholders and photos (with BASE only). Without it the test waits
//                   as long as needed: both share one rate limit budget, and the test remembers in
//                   output/load-budget.json what it used, also for the next run. Own test servers start with a full one.
//   RATE_BURST, RATE_PER_MINUTE
//                   raster limit per client of the instance given with BASE, if it differs from the defaults (300, 60)
//   MAX_ERRORS      abort the whole run after this many failed requests; 0 = never (default: 20 with BASE, else 0)
//   PAGE_TIMEOUT    seconds one page may take before the run is aborted (default: 180 with BASE, else 600)
//   CONFIG_JSON     operator config overrides for the own test server (default: {}, i.e. the shipped defaults)
//   DEVIMG_BROWSER  msedge | chrome | chromium | auto (default)
//   PHP_BINARY      PHP executable for the test server (default: php from PATH; set by Composer automatically)
// Every run writes output/load-results-<date>.json. Ctrl+C stops at any time.
import fs from 'node:fs';
import path from 'node:path';
import os from 'node:os';
import net from 'node:net';
import { spawn } from 'node:child_process';

let chromium;
try {
  ({ chromium } = await import('playwright-core'));
} catch {
  console.error('Browser test dependencies are missing. Run once:  cd tests/browser && npm install');
  process.exit(2);
}

const PHP = process.env.PHP_BINARY || 'php';
const REPO = path.resolve(import.meta.dirname, '../..');
const OUT = path.join(import.meta.dirname, 'output');
const COUNT = Number(process.env.COUNT || 200);
const SIZE = Number(process.env.SIZE || 400);
const KINDS = (process.env.KIND || 'placeholder,photo,svg,avatar').split(',').map((k) => k.trim()).filter(Boolean);
const REMOTE = !!process.env.BASE;
const PAUSE = process.env.PAUSE === undefined ? null : Number(process.env.PAUSE);
// Raster budget per client of a running instance. /api/meta does not publish it: these are the shipped defaults.
const RATE_BURST = Number(process.env.RATE_BURST || 300);
const RATE_PER_MINUTE = Number(process.env.RATE_PER_MINUTE || 60);
const BUDGET_FILE = path.join(OUT, 'load-budget.json');
const MAX_ERRORS = Number(process.env.MAX_ERRORS ?? (REMOTE ? 20 : 0));
const PAGE_TIMEOUT = Number(process.env.PAGE_TIMEOUT || (REMOTE ? 180 : 600));
// Certificates are only ignored for test servers on this computer, never for a real host.
const LOCAL_CERT = !REMOTE || ['127.0.0.1', 'localhost'].includes(new URL(process.env.BASE).hostname);
// Against a running instance the run id keeps URLs apart from those of earlier runs.
const RUN = REMOTE ? Date.now() % 100000 : 0;

/** Asks the operating system for a free local port. */
function freePort() {
  return new Promise((resolve, reject) => {
    const srv = net.createServer();
    srv.once('error', reject);
    srv.listen(0, '127.0.0.1', () => { const { port } = srv.address(); srv.close(() => resolve(port)); });
  });
}

/**
 * Reads a JSON endpoint of the instance.
 * @param {import('playwright-core').Browser} browser Used for the request, so that test certificates are accepted.
 * @param {string} url Full URL.
 * @returns {Promise<object>} The decoded answer.
 */
async function getJson(browser, url) {
  const context = await browser.newContext({ ignoreHTTPSErrors: LOCAL_CERT });
  try {
    return await (await context.request.get(url)).json();
  } finally {
    await context.close();
  }
}

/**
 * Waits until DevImages answers at the given URL.
 * @param {import('playwright-core').Browser} browser Running browser.
 * @param {string} base Base URL of the instance.
 * @returns {Promise<object>} The answer of /api/meta.
 */
async function waitFor(browser, base) {
  let last = '';
  for (let i = 0; i < 100; i++) {
    try {
      const meta = await getJson(browser, `${base}/api/meta`);
      if (meta.limits) return meta;
    } catch (e) { last = e.message.split('\n')[0]; }
    await new Promise((r) => setTimeout(r, 100));
  }
  throw new Error(`no DevImages instance answers at ${base} ${last}`);
}

/**
 * Starts an instance with its own empty storage, or returns the one given with BASE.
 * @returns {Promise<{base: string, description: string, stop: () => Promise<void>}>} The running instance.
 */
async function startTarget() {
  if (REMOTE) {
    const base = process.env.BASE.replace(/\/$/, '');
    return { base, description: `running instance ${base}`, stop: async () => {} };
  }

  const dir = fs.mkdtempSync(path.join(os.tmpdir(), 'devimg-load-'));
  const config = { ...JSON.parse(process.env.CONFIG_JSON || '{}') };
  config.paths = { library: path.join(REPO, 'library'), storage: path.join(dir, 'storage') };
  const configFile = path.join(dir, 'config.php');
  fs.writeFileSync(configFile, `<?php return json_decode(${JSON.stringify(JSON.stringify(config))}, true);`);
  const env = { ...process.env, DEVIMG_CONFIG: configFile };
  const cleanup = () => { try { fs.rmSync(dir, { recursive: true, force: true }); } catch { /* files may still be open */ } };

  if (process.env.DEVIMG_HTTPD) {
    const proc = spawn(PHP, [path.join(REPO, 'tests/apache/run.php'), 'public', 'serve'], {
      env: { ...env, DEVIMG_HTTPS: '1', DEVIMG_HTTPD_THREADS: process.env.DEVIMG_HTTPD_THREADS || '150' },
      stdio: ['ignore', 'pipe', 'inherit'],
    });
    const { base, stopFile } = await new Promise((resolve, reject) => {
      let output = '';
      proc.stdout.on('data', (chunk) => {
        output += chunk;
        const match = output.match(/SERVING (\S+) \(stop by creating (.+)\)/);
        if (match) resolve({ base: match[1], stopFile: match[2] });
      });
      proc.on('exit', () => reject(new Error('Apache did not start:\n' + output)));
    });
    const stop = async () => {
      fs.writeFileSync(stopFile, '');
      await new Promise((r) => proc.on('exit', r));
      cleanup();
    };
    return { base, description: 'Apache with HTTP/2', stop };
  }

  const port = await freePort();
  const proc = spawn(PHP, ['-S', `127.0.0.1:${port}`, '-t', path.join(REPO, 'public'), path.join(REPO, 'dev/router.php')], { env, stdio: 'ignore' });
  const stop = async () => { proc.kill(); cleanup(); };
  return { base: `http://127.0.0.1:${port}`, description: 'PHP development server (one request at a time!)', stop };
}

/**
 * Builds COUNT URLs that all need a different image (different cache keys, not only different URLs).
 * @param {string} kind placeholder, photo, svg or avatar.
 * @param {string[]} photoIds Ids from /api/photos.
 * @returns {{path: string, width: number, height: number}[]} Path and expected size of every image.
 */
function imageList(kind, photoIds) {
  return Array.from({ length: COUNT }, (_, i) => {
    if (kind === 'avatar') {
      const initials = String.fromCharCode(65 + Math.floor(i / 26) % 26, 65 + i % 26);
      const side = 64 + Math.floor(i / 676);
      return { path: '/avatar/' + side + '.svg?initials=' + initials, width: side, height: side };
    }
    if (kind === 'photo') {
      // Each photo appears several times, each time in another size: id + size make the cache key unique.
      // The run id shifts width and height (300 combinations), so that later runs rarely meet cached sizes.
      const width = SIZE + 10 * (Math.floor(i / photoIds.length) + (Math.floor(RUN / 20) % 15));
      const height = Math.round((width * 0.75) / 10) * 10 + 10 * (RUN % 20);
      return { path: `/photo/${width}x${height}.jpg?id=${photoIds[i % photoIds.length]}`, width, height };
    }
    const width = SIZE + 10 * (i % 10);
    const height = Math.round((width * 0.75) / 10) * 10;
    const format = kind === 'svg' ? 'svg' : 'png';
    return { path: `/placeholder/${width}x${height}.${format}?text=${encodeURIComponent(`Image ${i + 1} / ${RUN}`)}`, width, height };
  });
}

/**
 * New raster images a running instance will still generate for this computer, estimated from what earlier loads used.
 * @param {string} base Base URL of the instance.
 * @returns {number} Between 0 and RATE_BURST; RATE_BURST if nothing is known.
 */
function budgetLeft(base) {
  try {
    const saved = JSON.parse(fs.readFileSync(BUDGET_FILE, 'utf8'));
    if (saved.base === base) return Math.min(RATE_BURST, saved.tokens + ((Date.now() - saved.at) / 1000) * (RATE_PER_MINUTE / 60));
  } catch { /* no earlier run */ }
  return RATE_BURST;
}

/**
 * Remembers the budget for the next load, also of a later run.
 * @param {string} base Base URL of the instance.
 * @param {number} tokens New raster images left now.
 */
function saveBudget(base, tokens) {
  fs.mkdirSync(OUT, { recursive: true });
  fs.writeFileSync(BUDGET_FILE, JSON.stringify({ base, tokens: Math.max(0, tokens), at: Date.now() }));
}

/**
 * Waits until the budget covers the next raster images, or for the fixed time given with PAUSE.
 * @param {string} base Base URL of the running instance.
 * @param {boolean} rasterRan Whether this run has loaded raster images before; PAUSE only applies then.
 */
async function waitForBudget(base, rasterRan) {
  const left = budgetLeft(base);
  const missing = Math.min(COUNT, RATE_BURST) - left;
  // 5 seconds in reserve, because the budget is only an estimate.
  const seconds = PAUSE === null ? (missing > 0 ? Math.ceil((missing * 60) / RATE_PER_MINUTE) + 5 : 0) : (rasterRan ? PAUSE : 0);
  if (seconds <= 0) return;
  const reason = PAUSE === null ? `the rate limit budget covers ${COUNT} new raster images, about ${Math.floor(left)} are left` : 'PAUSE';
  console.log(`\nwaiting ${seconds} s (${reason})`);
  await new Promise((r) => setTimeout(r, seconds * 1000));
}

/**
 * Loads one page with all images in a fresh browser context and reports what arrived.
 * @param {import('playwright-core').Browser} browser Running browser.
 * @param {string} base Base URL of the instance.
 * @param {{path: string, width: number, height: number}[]} images Images of the page.
 * @returns {Promise<object>} Counts of loaded and failed images, status codes, cache states, times, size, protocol and,
 *                            if the page was given up, the reason in "aborted".
 */
async function loadPage(browser, base, images) {
  const context = await browser.newContext({ ignoreHTTPSErrors: LOCAL_CERT });
  const page = await context.newPage();
  const statuses = {};
  const cache = {};
  const etags = new Set();
  const errors = {};
  const times = [];
  let bytes = 0; // as transferred, headers included
  let failures = 0;
  let aborted = '';
  const resized = new Map(); // photos larger than their source are delivered smaller, announced in a header
  const abort = async (reason) => {
    if (aborted) return;
    aborted = reason;
    await context.close(); // cancels every request that is still waiting
  };
  const fail = (message) => {
    if (aborted) return;
    errors[message] = (errors[message] || 0) + 1;
    failures++;
    if (MAX_ERRORS > 0 && failures >= MAX_ERRORS) abort(`${failures} failed requests (MAX_ERRORS)`);
  };
  // Chromium's network events name the protocol of every response reliably, and count the bytes that really arrived:
  // not every host sends a Content-Length header.
  const protocols = new Set();
  const imageRequests = new Set();
  const network = await context.newCDPSession(page);
  await network.send('Network.enable');
  network.on('Network.responseReceived', (event) => {
    if (event.type !== 'Image') return;
    protocols.add(event.response.protocol);
    imageRequests.add(event.requestId);
  });
  network.on('Network.loadingFinished', (event) => { if (imageRequests.has(event.requestId)) bytes += event.encodedDataLength; });
  page.on('response', async (response) => {
    if (response.request().resourceType() !== 'image') return;
    const headers = response.headers();
    statuses[response.status()] = (statuses[response.status()] || 0) + 1;
    const state = headers['x-devimg-cache'] || '-';
    cache[state] = (cache[state] || 0) + 1;
    if (headers.etag) etags.add(headers.etag);
    if (headers['x-devimg-size']) resized.set(response.url(), headers['x-devimg-size']);
    if (response.status() >= 400) {
      // A host under stress may answer with its own error page instead of the JSON of DevImages.
      const text = await response.text().then((t) => JSON.parse(t).error.message).catch(() => `HTTP ${response.status()}`);
      fail(text);
    }
  });
  page.on('requestfinished', (request) => {
    if (request.resourceType() === 'image') times.push(request.timing().responseEnd / 1000);
  });
  page.on('requestfailed', (request) => fail(request.failure()?.errorText || 'request failed'));

  let ok = 0;
  const started = Date.now();
  let seconds = 0;
  try {
    // A document of the target's origin whose content is replaced by the test page.
    await page.goto(`${base}/api/meta`);
    const html = '<!DOCTYPE html><title>load test</title>' + images.map((image) => `<img src="${base}${image.path.replace(/&/g, '&amp;')}" alt="">`).join('');
    await page.setContent(html, { waitUntil: 'load', timeout: PAGE_TIMEOUT * 1000 });
    seconds = (Date.now() - started) / 1000;
    const loaded = await page.evaluate(() => [...document.images].map((img) => ({ url: img.src, width: img.naturalWidth, height: img.naturalHeight })));
    ok = loaded.filter((img, i) => {
      const expected = resized.get(img.url) || `${images[i].width}x${images[i].height}`;
      return img.width > 0 && `${img.width}x${img.height}` === expected;
    }).length;
  } catch (e) {
    seconds = (Date.now() - started) / 1000;
    await abort(e.message.split('\n')[0]);
    ok = statuses[200] || 0;
  }
  if (!aborted) await context.close();
  times.sort((a, b) => a - b);
  const at = (share) => times[Math.min(times.length - 1, Math.floor(times.length * share))] ?? 0;
  return {
    ok, failed: images.length - ok, seconds, statuses, cache, distinct: etags.size, errors, aborted,
    perImage: { median: at(0.5), p95: at(0.95), max: at(1) }, megabytes: bytes / 1048576, protocol: [...protocols].join(','),
  };
}

/**
 * Says what state of the server cache a load actually met.
 * @param {Object<string, number>} cache Count per X-DevImg-Cache value.
 */
function cacheLabel(cache) {
  if (cache.NONE) return 'no server cache';
  if (cache.HIT && cache.MISS) return `partly warm: ${cache.HIT} already cached`;
  return cache.HIT ? 'warm' : 'cold';
}

/** Launches the first usable browser. */
async function launchBrowser() {
  const wanted = process.env.DEVIMG_BROWSER || 'auto';
  for (const name of wanted === 'auto' ? ['msedge', 'chrome', 'chromium'] : [wanted]) {
    try {
      return await chromium.launch({ headless: true, ...(name === 'chromium' ? {} : { channel: name }) });
    } catch { /* try the next one */ }
  }
  console.error('No usable browser found: install Edge or Chrome, or run: npx playwright-core install chromium');
  process.exit(2);
}

const browser = await launchBrowser();
const results = [];
let failed = false;
let stopped = '';
let rasterRan = false;
let version = '';
for (const kind of KINDS) {
  if (stopped) break;
  // Own test servers: a new instance per kind, with empty server cache and full rate limit budget.
  const target = await startTarget();
  // Only a running instance keeps its budget between loads. SVG has its own, four times as large: not tracked.
  const budgeted = REMOTE && kind !== 'svg' && kind !== 'avatar';
  try {
    const meta = await waitFor(browser, target.base);
    version = meta.version;
    const photoIds = kind === 'photo' ? (await getJson(browser, `${target.base}/api/photos`)).photos.map((p) => p.id) : [];
    const images = imageList(kind, photoIds);
    if (budgeted) {
      await waitForBudget(target.base, rasterRan);
      rasterRan = true;
    }
    console.log(`\n${kind}: ${images.length} images, ${target.description}, version ${version}`);
    for (const pass of ['first load', 'second load']) {
      const before = budgeted ? budgetLeft(target.base) : 0;
      // Assume the worst while the first load runs, in case the run is stopped with Ctrl+C.
      if (budgeted && pass === 'first load') saveBudget(target.base, before - images.length);
      const r = await loadPage(browser, target.base, images);
      if (budgeted) {
        // Every generated image used one token; a server goes on generating for a page that was given up.
        const used = r.aborted ? images.length : (r.cache.MISS || 0) + (r.cache.NONE || 0);
        saveBudget(target.base, r.statuses[429] ? 0 : before - used);
      }
      const warm = kind !== 'avatar' || REMOTE || pass === 'first load' || r.cache.HIT === images.length;
      const passed = warm && !r.aborted && r.failed === 0 && r.distinct === images.length;
      failed ||= !passed;
      console.log(`${passed ? 'PASS' : 'FAIL'}  ${pass} (${cacheLabel(r.cache)}): ${r.ok}/${images.length} loaded in ${r.seconds.toFixed(2)} s (${r.protocol})`);
      console.log(`        per image: median ${r.perImage.median.toFixed(2)} s, 95 % within ${r.perImage.p95.toFixed(2)} s, slowest ${r.perImage.max.toFixed(2)} s; ${r.megabytes.toFixed(2)} MB transferred`);
      console.log(`        status ${JSON.stringify(r.statuses)}, cache ${JSON.stringify(r.cache)}, ${r.distinct} different images`);
      for (const [message, n] of Object.entries(r.errors)) console.log(`        ${n} x ${message}`);
      results.push({ kind, pass, target: target.description, ...r });
      // Never go on against a real host that just failed; an abort ends every run.
      if (r.aborted) stopped = `aborted: ${r.aborted}`;
      else if (!passed && REMOTE) stopped = 'stopped after the first failed load on a running instance';
      if (stopped) break;
    }
  } finally {
    await target.stop();
  }
}
await browser.close();
if (stopped) console.log(`\n${stopped}`);
fs.mkdirSync(OUT, { recursive: true });
const date = new Date().toISOString();
const file = path.join(OUT, `load-results-${date.slice(0, 19).replace(/[:T]/g, '-')}.json`);
fs.writeFileSync(file, JSON.stringify({ date, version, settings: { COUNT, SIZE, PAUSE, MAX_ERRORS, PAGE_TIMEOUT }, stopped, results }, null, 2));
console.log(`\nresults: ${file}`);
process.exit(failed || stopped ? 1 : 0);
