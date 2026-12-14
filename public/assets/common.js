// Shared helpers for all pages: meta loading, clipboard copy, small DOM utilities.

// How long a request may stay unanswered (app.js uses the same value for the preview).
const TIME_LIMIT_MS = 60000;

/**
 * A signal that gives up a request which gets no answer, so that no page waits forever.
 * @returns {AbortSignal} Aborts after TIME_LIMIT_MS.
 */
function timeLimit() {
  const controller = new AbortController();
  setTimeout(() => controller.abort(), TIME_LIMIT_MS);
  return controller.signal;
}

/**
 * Loads limits, defaults and categories from the server (single source of truth).
 * @returns {Promise<object>} The /api/meta document.
 */
export async function loadMeta() {
  const res = await fetch('/api/meta', { headers: { Accept: 'application/json' }, signal: timeLimit() });
  if (!res.ok) throw new Error('Could not load /api/meta (' + res.status + ')');
  return res.json();
}

/**
 * Loads the photo list with license information.
 * @returns {Promise<object[]>} Photos from /api/photos.
 */
export async function loadPhotos() {
  const res = await fetch('/api/photos', { headers: { Accept: 'application/json' }, signal: timeLimit() });
  if (!res.ok) throw new Error('Could not load /api/photos (' + res.status + ')');
  return (await res.json()).photos;
}

/**
 * Copies text; falls back to execCommand where the async clipboard API is unavailable (e.g. plain http).
 * @param {string} text Text to copy.
 * @param {HTMLInputElement} [fallbackInput] Visible field holding the text, used by the fallback.
 * @returns {Promise<boolean>} Whether copying succeeded.
 */
export async function copyText(text, fallbackInput) {
  try {
    if (navigator.clipboard && window.isSecureContext) {
      await navigator.clipboard.writeText(text);
      return true;
    }
  } catch (e) { /* fall through to the legacy path */ }
  const el = fallbackInput || Object.assign(document.createElement('textarea'), { value: text });
  if (!fallbackInput) {
    el.setAttribute('readonly', '');
    el.style.position = 'fixed';
    el.style.opacity = '0';
    document.body.appendChild(el);
  }
  el.select();
  el.setSelectionRange(0, text.length);
  let ok = false;
  try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
  if (!fallbackInput) el.remove();
  return ok;
}

/**
 * Wires a copy button: shows "Copied" feedback and announces it in a live region.
 * Does nothing while the button has aria-disabled="true".
 * @param {HTMLButtonElement} button The copy button.
 * @param {() => string} getText Returns the text to copy at click time.
 * @param {HTMLElement|null} statusEl Live region for the announcement.
 * @param {HTMLInputElement} [fallbackInput] Visible field holding the text, used by the fallback.
 */
export function bindCopy(button, getText, statusEl, fallbackInput) {
  const label = button.textContent;
  let timer = 0;
  button.addEventListener('click', async () => {
    if (button.getAttribute('aria-disabled') === 'true') return; // not confirmed by the preview yet
    const ok = await copyText(getText(), fallbackInput);
    clearTimeout(timer);
    button.textContent = ok ? 'Copied!' : 'Press Ctrl+C';
    button.dataset.done = ok ? 'true' : 'false';
    if (statusEl) statusEl.textContent = ok ? 'URL copied to clipboard.' : 'Copy failed. Select the URL and press Ctrl+C.';
    timer = setTimeout(() => {
      button.textContent = label;
      delete button.dataset.done;
      if (statusEl) statusEl.textContent = '';
    }, 2200);
  });
}

/**
 * WCAG relative luminance contrast, identical to Color::autoText() on the server.
 * @param {string} hex Background colour, six hex digits without "#".
 * @returns {{hex: string, ratio: number}} Black or white, whichever contrasts more, and the contrast ratio.
 */
export function autoText(hex) {
  const n = parseInt(hex, 16);
  const lin = (c) => { const s = c / 255; return s <= 0.03928 ? s / 12.92 : Math.pow((s + 0.055) / 1.055, 2.4); };
  const lum = 0.2126 * lin((n >> 16) & 255) + 0.7152 * lin((n >> 8) & 255) + 0.0722 * lin(n & 255);
  const cBlack = (lum + 0.05) / 0.05;
  const cWhite = 1.05 / (lum + 0.05);
  return cBlack >= cWhite ? { hex: '000000', ratio: cBlack } : { hex: 'ffffff', ratio: cWhite };
}

/**
 * Builds a DOM element: attributes as an object (`text` sets textContent, `false`/`null` skip, `true` sets an empty
 * attribute), then children.
 * @param {string} tag Element name.
 * @param {Object<string, *>} [attrs] Attributes.
 * @param {...(Node|string)} children Child nodes or text.
 * @returns {HTMLElement}
 */
export const createElement = (tag, attrs = {}, ...children) => {
  const el = document.createElement(tag);
  for (const [k, v] of Object.entries(attrs)) {
    if (v === false || v == null) continue;
    if (k === 'text') el.textContent = v; else el.setAttribute(k, v === true ? '' : v);
  }
  for (const c of children) el.append(c);
  return el;
};
