/** Image generator: controls, URL, preview and copy state for all three image types. */
import { loadMeta, loadPhotos, bindCopy, autoText, createElement } from '/assets/common.js';

const $ = (id) => document.getElementById(id);
const SWATCHES = ['d1d5db', '3b82f6', 'ef4444', '22c55e', 'f59e0b', '8b5cf6', '0f172a', 'ffffff'];
const WORDS = ['amber', 'birch', 'coral', 'delta', 'ember', 'fjord', 'grove', 'harbor', 'iris', 'jade', 'kelp', 'lotus'];
const HEX = /^#?([0-9a-fA-F]{3}|[0-9a-fA-F]{6})$/;
// Longer than the server waits for a free generation (30 s by default), so a slow answer still arrives. Not imported
// from common.js: browsers cache the scripts, and after an update a new app.js may meet an older common.js.
const PREVIEW_TIME_LIMIT_MS = 60000;

const state = {
  type: 'ph',
  meta: null,
  photos: [],
  categories: new Set(),
  // Every change of the form (valid or not) starts a new generation. Only a response that still belongs to the
  // current generation may touch the preview, the copy lock or the status line; older ones are discarded.
  generation: 0,
  pendingPath: null, // URL that is being debounced or fetched right now
  settled: null, // outcome of the last finished load: { path, stage: 'ok'|'error', copyOk }
  abort: null,
  timer: 0,
};

const els = {
  width: $('width'), height: $('height'), wr: $('width-range'), hr: $('height-range'),
  sizeError: $('size-error'), sizeHint: $('size-hint'),
  bgHex: $('bg-hex'), bgPicker: $('bg-picker'), bgError: $('bg-error'),
  fgHex: $('fg-hex'), fgPicker: $('fg-picker'), fgError: $('fg-error'), fgBox: $('fg-custom-box'), fgAutoHint: $('fg-auto-hint'),
  text: $('text'), noText: $('no-text'), textCount: $('text-count'), textMax: $('text-max'), textError: $('text-error'),
  seed: $('seed'), imageId: $('image-id'), pickHint: $('pick-hint'),
  stage: $('stage'), preview: $('preview'), stageMsg: $('stage-msg'), previewMeta: $('preview-meta'),
  url: $('url'), open: $('open'), status: $('status'), pin: null,
  copy: $('copy'), copyHint: $('copy-hint'), urlError: $('url-error'),
};

const radioValue = (name) => document.querySelector(`input[name="${name}"]:checked`).value;
const normHex = (v) => {
  const m = HEX.exec(v.trim());
  if (!m) return null;
  let x = m[1].toLowerCase();
  if (x.length === 3) x = x[0] + x[0] + x[1] + x[1] + x[2] + x[2];
  return x;
};
const fmtNum = (n) => n.toLocaleString('en-US');
const announce = (msg) => { els.status.textContent = msg; setTimeout(() => { if (els.status.textContent === msg) els.status.textContent = ''; }, 2500); };

/**
 * Shows or clears an inline error message and marks the input as invalid for assistive technology.
 * @param {HTMLElement} el Element that holds the message.
 * @param {HTMLElement|null} input Input the message belongs to (gets aria-invalid), or null.
 * @param {string|null} msg Message; empty or null clears it.
 */
function showError(el, input, msg) {
  el.hidden = !msg;
  el.textContent = msg || '';
  if (input) {
    if (msg) input.setAttribute('aria-invalid', 'true'); else input.removeAttribute('aria-invalid');
  }
}

/* ------------------------------------------------------------------ size */

/**
 * Validates width and height against the operator limits from /api/meta.
 * @returns {string|null} Error message, or null if the size is valid.
 */
function sizeError() {
  const { min_size: min, max_size: max, max_pixels: maxPx } = state.meta.limits;
  const w = Number(els.width.value);
  const height = Number(els.height.value);
  for (const [name, v, raw] of [['Width', w, els.width.value], ['Height', height, els.height.value]]) {
    // Digits only: Number() would also accept "1e3" or " 5", which the server rejects.
    if (!/^\d{1,5}$/.test(raw)) return `${name} must be a whole number such as 600.`;
    if (v % 10 !== 0) return `${name} ${v} is not a multiple of 10 (try ${Math.max(min, Math.round(v / 10) * 10)}).`;
    if (v < min || v > max) return `${name} must be between ${min} and ${max}.`;
  }
  if (w * height > maxPx) return `Width × height must not exceed ${fmtNum(maxPx)} pixels (now ${fmtNum(w * height)}).`;
  return null;
}

/**
 * On leaving a size field: rounds to the nearest multiple of 10 within the limits and announces the change.
 * @param {HTMLInputElement} input Width or height field.
 */
function snapSize(input) {
  const { min_size: min, max_size: max } = state.meta.limits;
  let v = Math.round(Number(input.value) / 10) * 10;
  if (!Number.isFinite(v) || input.value.trim() === '') v = Number(input.defaultValue) || min;
  v = Math.min(max, Math.max(min, v));
  if (String(v) !== input.value) {
    input.value = String(v);
    announce(`Adjusted to ${v}, sizes are multiples of 10.`);
  }
}

/* ------------------------------------------------------------------ URL building */

/**
 * Builds the image path (with query string) from the form.
 * @returns {string|null} Path such as "/placeholder/600x400.png?bg=3b82f6", or null while an input is invalid.
 */
function buildPath() {
  if (state.type === 'avatar') return avatarPath();
  const err = sizeError();
  showError(els.sizeError, null, err);
  for (const input of [els.width, els.height]) {
    if (err) input.setAttribute('aria-invalid', 'true'); else input.removeAttribute('aria-invalid');
  }
  if (err) return null;
  const size = `${els.width.value}x${els.height.value}`;
  return state.type === 'ph' ? placeholderPath(size) : photoPath(size);
}

/**
 * Path for the placeholder tab; validates colours and text on the way.
 * @param {string} size Size segment, e.g. "600x400".
 * @returns {string|null} Path, or null while an input is invalid.
 */
function placeholderPath(size) {
  const q = [];
  const bg = normHex(els.bgHex.value);
  showError(els.bgError, els.bgHex, bg ? '' : 'Enter 3 or 6 hex digits, e.g. 3b82f6.');
  if (!bg) return null;
  if (bg !== state.meta.placeholder.default_bg) q.push('bg=' + bg);

  if (radioValue('fgmode') === 'custom') {
    const fg = normHex(els.fgHex.value);
    showError(els.fgError, els.fgHex, fg ? '' : 'Enter 3 or 6 hex digits, e.g. ffffff.');
    if (!fg) return null;
    q.push('fg=' + fg);
  }
  const max = state.meta.limits.max_text_length;
  // The server treats a typed backslash-n as one line break and counts the normalised text, so do the same here.
  const normalized = els.text.value.replace(/\\n/g, '\n').replace(/\r\n?/g, '\n');
  const len = [...normalized].length;
  els.textCount.textContent = String(len);
  const lines = normalized.split('\n').length;
  let textErr = '';
  if (len > max) textErr = `Text is longer than ${max} characters.`;
  else if (lines > state.meta.limits.max_text_lines) textErr = `Use at most ${state.meta.limits.max_text_lines} lines.`;
  showError(els.textError, els.text, textErr);
  if (textErr) return null;
  if (els.noText.checked) q.push('text=');
  else if (els.text.value !== '') q.push('text=' + encodeURIComponent(els.text.value));

  const fmt = radioValue('ph-format');
  return `/placeholder/${size}.${fmt}` + (q.length ? '?' + q.join('&') : '');
}

/**
 * Path for the photo tab (random, seed or id mode).
 * @param {string} size Size segment, e.g. "600x400".
 * @returns {string} Path.
 */
function photoPath(size) {
  const q = [];
  const mode = radioValue('pick');
  if (mode === 'id') {
    if (els.imageId.value) q.push('id=' + encodeURIComponent(els.imageId.value));
  } else {
    if (state.categories.size) q.push('category=' + [...state.categories].join(','));
    if (mode === 'seed') q.push('seed=' + encodeURIComponent(els.seed.value || 'seed'));
  }
  const fmt = radioValue('photo-format');
  return `/photo/${size}.${fmt}` + (q.length ? '?' + q.join('&') : '');
}

/** Validate avatar fields and omit defaults and inactive controls from the URL. */
function avatarPath() {
  const size = $('avatar-size');
  const spec = state.meta.avatar;
  const valid = /^\d{1,5}$/.test(size.value) && size.validity.valid;
  showError($('avatar-size-error'), size, valid ? '' : 'Use a whole number from ' + size.min + ' to ' + size.max + '.');
  const initials = $('initials').value;
  const letters = /^(?:(?=\p{L})[\p{Script=Latin}\p{Script=Greek}\p{Script=Cyrillic}]){0,2}$/u.test(initials);
  showError($('initials-error'), $('initials'), letters ? '' : 'Use one or two Latin, Greek or Cyrillic letters.');
  const q = [];
  if (initials) q.push('initials=' + encodeURIComponent(initials));
  const shape = radioValue('avatar-shape');
  if (shape !== spec.default_shape) q.push('shape=' + shape);
  const font = $('avatar-fontsize');
  $('avatar-type').hidden = !initials;
  const fontOk = !initials || (/^\d{2}$/.test(font.value) && font.validity.valid);
  showError($('avatar-fontsize-error'), font, fontOk ? '' : `Use a whole number from ${font.min} to ${font.max}.`);
  const weight = Number($('avatar-weight').value);
  $('avatar-type-summary').textContent = fontOk
    ? `· ${spec.weights[weight]}, ${font.value}%`
    : '· Fix font size';
  if (initials && weight !== spec.default_weight) q.push('weight=' + weight);
  if (initials && Number(font.value) !== spec.default_fontsize) q.push('fontsize=' + font.value);
  const automatic = $('avatar-bg-auto').checked;
  $('avatar-seed').disabled = !automatic;
  const seed = automatic ? $('avatar-seed').value : '';
  const seedOk = [...seed].length <= spec.max_seed_length && !/\p{Cc}/u.test(seed);
  showError($('avatar-seed-error'), $('avatar-seed'), seedOk ? '' : 'Use at most 100 printable characters.');
  if (seed) q.push('seed=' + encodeURIComponent(seed));
  let coloursOk = true;
  for (const key of ['bg', 'fg']) {
    const prefix = 'avatar-' + key;
    const auto = $(prefix + '-auto').checked;
    $(prefix + '-box').hidden = auto;
    const input = $(prefix + '-hex');
    const hex = normHex(input.value);
    showError($(prefix + '-error'), input, auto || hex ? '' : 'Enter 3 or 6 hex digits.');
    if (!auto && !hex) coloursOk = false;
    if (!auto) q.push(key + '=' + hex);
  }
  const format = radioValue('avatar-format');
  $('avatar-svg-hint').hidden = format !== 'svg';
  if (!valid || !letters || !fontOk || !seedOk || !coloursOk) return null;
  return '/avatar/' + size.value + '.' + format + (q.length ? '?' + q.join('&') : '');
}

/* ------------------------------------------------------------------ preview */

/**
 * Reacts to every form change: updates URL and copy lock, then loads the preview (debounced).
 * @param {{forceReload?: boolean}} [options] forceReload loads again even if the URL did not change (new random photo).
 */
function refresh({ forceReload = false } = {}) {
  syncAutoHint();
  $('svg-hint').hidden = radioValue('ph-format') !== 'svg';
  const path = buildPath();
  if (path === null) {
    // Invalid input: keep the last valid preview, but do not offer a URL for copying while the form disagrees with it.
    cancelPending();
    restoreStage();
    setCopy(false, 'Fix the highlighted input to update the URL.');
    return;
  }
  const maxUrl = state.meta.limits.max_url_length;
  if (path.length > maxUrl) {
    showError(els.urlError, els.url, `The URL would be ${path.length} bytes long; the server accepts at most ${maxUrl}. Shorten the text or seed.`);
    cancelPending();
    restoreStage();
    setCopy(false, 'The URL is too long.');
    return;
  }
  showError(els.urlError, els.url, '');
  els.url.value = location.origin + path;
  els.open.href = path;
  if (!forceReload) {
    if (path === state.pendingPath) return; // this exact URL is already being loaded
    // A load that got no answer from the server is tried again; an answer, also an error, is shown again.
    if (path === state.settled?.path && !state.settled.retry) {
      // The form is back at the URL the preview shows: drop whatever was pending and show that result again.
      cancelPending();
      restoreStage();
      applyCopyState(state.settled);
      return;
    }
  }
  cancelPending();
  state.pendingPath = path;
  els.stage.dataset.state = 'loading'; // show right away that the preview is outdated
  setCopy(false, 'Updating preview…');
  const generation = state.generation;
  state.timer = setTimeout(() => loadPreview(path, generation), 250); // debounce: avoid a request per keystroke
}

/** Invalidates everything that is still on its way (debounce timer, request) and starts a new generation. */
function cancelPending() {
  state.generation++;
  clearTimeout(state.timer);
  if (state.abort) state.abort.abort();
  state.abort = null;
  state.pendingPath = null;
  els.stage.removeAttribute('aria-busy');
}

/**
 * Shows the outcome of the last finished load again after a pending update was cancelled. If no load has finished
 * yet (e.g. the browser restored an invalid value after going back), it says so instead of spinning forever.
 */
function restoreStage() {
  if (state.settled) {
    els.stage.dataset.state = state.settled.stage;
  } else if (els.stage.dataset.state === 'loading') {
    els.stage.dataset.state = 'error';
    els.stageMsg.textContent = 'Fix the highlighted input to see the preview.';
  }
}

/**
 * The copy button stays focusable but inert (aria-disabled) while the URL is not confirmed by the preview.
 * @param {boolean} enabled Whether copying is allowed.
 * @param {string} [note] Explanation shown below the button.
 */
function setCopy(enabled, note = '') {
  els.copy.setAttribute('aria-disabled', String(!enabled));
  els.copyHint.textContent = note;
}

/**
 * Sets the copy lock according to a finished load: allowed after success or a temporary server error.
 * @param {{stage: string, copyOk: boolean}} result Outcome of the load.
 */
function applyCopyState(result) {
  if (result.stage === 'ok') setCopy(true);
  else if (result.copyOk) setCopy(true, 'The server is busy, so the preview could not be updated. The URL itself is valid.');
  else setCopy(false, 'This URL currently returns an error, see the preview.');
}

/**
 * Fetches the image and swaps the preview, unless a newer form state has started in the meantime.
 * @param {string} path Image path to load.
 * @param {number} generation Form generation the request belongs to; stale responses are discarded.
 */
async function loadPreview(path, generation) {
  const isStale = () => generation !== state.generation;
  const ctl = (state.abort = new AbortController());
  const limit = setTimeout(() => ctl.abort(), PREVIEW_TIME_LIMIT_MS);
  els.stage.dataset.state = 'loading';
  els.stage.setAttribute('aria-busy', 'true');
  try {
    const res = await fetch(path, { signal: ctl.signal });
    if (!res.ok) {
      let msg = `The server answered ${res.status}.`;
      try { const j = await res.json(); msg = j.error.message + (j.error.hint ? ' ' + j.error.hint : ''); } catch (e) { /* keep generic text */ }
      const err = new Error(msg);
      err.transient = [429, 502, 503, 504].includes(res.status); // the URL itself is fine, the server is just busy
      err.answered = true;
      throw err;
    }
    const blob = await res.blob();
    if (isStale()) return;
    // Decode in a detached image first: the visible preview is only swapped after the last staleness check.
    const objectUrl = URL.createObjectURL(blob);
    const decoded = new Image();
    try {
      await new Promise((resolve, reject) => {
        decoded.onload = resolve;
        decoded.onerror = () => reject(new Error('The browser could not display this image.'));
        decoded.src = objectUrl;
      });
    } catch (e) {
      URL.revokeObjectURL(objectUrl);
      throw e;
    }
    if (isStale()) {
      URL.revokeObjectURL(objectUrl);
      return;
    }
    const old = els.preview.src;
    els.preview.src = objectUrl;
    if (old.startsWith('blob:')) URL.revokeObjectURL(old);
    els.preview.removeAttribute('width');
    els.preview.removeAttribute('height');
    els.stage.dataset.state = 'ok';
    describeResult(res, blob, decoded);
    finish({ path, stage: 'ok', copyOk: true });
  } catch (e) {
    // Cancelling a load ourselves always starts a new generation. Everything else is a real failure, also an abort
    // by the browser or by the time limit: ignoring it would leave the spinner running.
    if (isStale()) return;
    const message = failureMessage(e, ctl.signal.aborted);
    els.stage.dataset.state = 'error';
    els.stageMsg.textContent = message;
    els.previewMeta.textContent = '';
    finish({ path, stage: 'error', copyOk: !!e.transient || ctl.signal.aborted, retry: !e.answered });
    announce('Preview failed: ' + message);
  } finally {
    clearTimeout(limit);
  }
}

/**
 * Explains a failed load in plain words; errors answered by the server keep their own message.
 * @param {Error} error What went wrong.
 * @param {boolean} timedOut Whether the time limit ended the request.
 * @returns {string} Text shown in place of the preview.
 */
function failureMessage(error, timedOut) {
  const again = ' Change a value or reload the page to try again.';
  if (timedOut) return 'The server did not answer in time.' + again;
  if (error.name === 'AbortError') return 'Loading the preview was interrupted.' + again;
  if (error.name === 'TypeError') return 'The server could not be reached.' + again;
  return error.message;
}

/**
 * Records the outcome of a load as the state the preview now shows.
 * @param {{path: string, stage: string, copyOk: boolean}} result Outcome of the load.
 */
function finish(result) {
  state.settled = result;
  state.pendingPath = null;
  els.stage.removeAttribute('aria-busy');
  applyCopyState(result);
}

/**
 * Shows size, file size and (for photos) title and id below the preview, and sets its alt text.
 * @param {Response} res Fetch response (custom X-DevImg-* headers).
 * @param {Blob} blob Image data.
 * @param {HTMLImageElement} image Decoded image.
 */
function describeResult(res, blob, image) {
  const w = image.naturalWidth;
  const height = image.naturalHeight;
  const kb = blob.size < 1024 ? blob.size + ' B' : (blob.size / 1024).toFixed(blob.size < 10240 ? 1 : 0) + ' KB';
  let text = `${w} × ${height} px · ${kb}`;
  const id = res.headers.get('X-DevImg-Id');
  const requested = res.headers.get('X-DevImg-Requested');
  state.shownId = null;
  if (state.type === 'photo' && id) {
    const p = state.photos.find((x) => x.id === id);
    text += ` · “${p ? p.title : id}” (${id})`;
    if (radioValue('pick') === 'random') state.shownId = id;
  }
  if (requested) text += ` · The original is smaller than ${requested}; images are never upscaled.`;
  els.previewMeta.textContent = text;
  els.preview.alt = state.type === 'photo' && id ? (state.photos.find((x) => x.id === id)?.alt || 'Sample photo') : `Placeholder image ${w} by ${height} pixels`;
  if (state.type === 'avatar') els.preview.alt = 'Avatar preview: ' + ($('initials').value || 'person icon');
  els.pin.hidden = !state.shownId;
}

/* ------------------------------------------------------------------ small UI pieces */

/** Shows which text colour "Auto" picks for the current background and its contrast ratio. */
function syncAutoHint() {
  const bg = normHex(els.bgHex.value);
  if (!bg) return;
  const a = autoText(bg);
  els.fgAutoHint.textContent = `Auto picks #${a.hex} on this background (contrast ${a.ratio.toFixed(1)}:1).`;
}

/**
 * Sets a colour in the hex field and the colour picker.
 * @param {HTMLInputElement} hexInput Hex text field.
 * @param {HTMLInputElement} picker Colour picker.
 * @param {string} value Six-digit hex without "#".
 */
function setColor(hexInput, picker, value) {
  hexInput.value = value;
  picker.value = '#' + value;
}

/**
 * Keeps hex field and colour picker in sync.
 * @param {HTMLInputElement} hexInput Hex text field.
 * @param {HTMLInputElement} picker Colour picker.
 * @param {() => void} onChange Called after every change.
 */
function bindColor(hexInput, picker, onChange) {
  hexInput.addEventListener('input', () => {
    const v = normHex(hexInput.value);
    if (v) picker.value = '#' + v;
    onChange();
  });
  picker.addEventListener('input', () => {
    hexInput.value = picker.value.slice(1);
    onChange();
  });
}

/** Creates the preset background colour buttons. */
function buildSwatches() {
  const box = $('swatches');
  for (const hex of SWATCHES) {
    const b = createElement('button', { type: 'button', class: 'swatch', 'aria-label': `Use colour #${hex}`, 'aria-pressed': 'false', 'data-hex': hex });
    b.style.background = '#' + hex;
    b.addEventListener('click', () => {
      setColor(els.bgHex, els.bgPicker, hex);
      markSwatch();
      refresh();
    });
    box.append(b);
  }
}
/** Marks the swatch that matches the current background as pressed. */
function markSwatch() {
  const cur = normHex(els.bgHex.value);
  document.querySelectorAll('.swatch').forEach((b) => b.setAttribute('aria-pressed', String(b.dataset.hex === cur)));
}

/**
 * Creates format or shape radio buttons.
 * @param {string} boxId Container element id.
 * @param {string} name Radio group name.
 * @param {string[]} options Formats or shapes from /api/meta.
 * @param {string} def Default selection (checked).
 */
function buildOptions(boxId, name, options, def) {
  const box = $(boxId);
  for (const f of options) {
    const id = `${name}-${f}`;
    const input = createElement('input', { type: 'radio', name, id, value: f });
    if (f === def) input.checked = true;
    const label = name === 'avatar-shape' ? f[0].toUpperCase() + f.slice(1) : f.toUpperCase();
    box.append(input, createElement('label', { for: id, text: f === 'jpg' ? 'JPEG' : label }));
    input.addEventListener('change', () => refresh());
  }
}

/** Creates the category filter chips ("All" plus one per category with its photo count). */
function buildCategories() {
  const box = $('categories');
  box.textContent = '';
  const all = createElement('button', { type: 'button', class: 'chip', 'aria-pressed': 'true', text: 'All' });
  box.append(all);
  const chips = [];
  for (const c of state.meta.categories) {
    const b = createElement('button', { type: 'button', class: 'chip', 'aria-pressed': 'false', 'data-slug': c.slug }, c.title + ' ', createElement('small', { text: String(c.count) }));
    if (c.description) b.title = c.description;
    b.addEventListener('click', () => {
      if (state.categories.has(c.slug)) state.categories.delete(c.slug); else state.categories.add(c.slug);
      syncChips(all, chips);
      fillImageSelect();
      refresh();
    });
    chips.push(b);
    box.append(b);
  }
  all.addEventListener('click', () => {
    state.categories.clear();
    syncChips(all, chips);
    fillImageSelect();
    refresh();
  });
}
/**
 * Updates the pressed state of the category chips.
 * @param {HTMLButtonElement} all The "All" chip.
 * @param {HTMLButtonElement[]} chips One chip per category.
 */
function syncChips(all, chips) {
  all.setAttribute('aria-pressed', String(state.categories.size === 0));
  chips.forEach((b) => b.setAttribute('aria-pressed', String(state.categories.has(b.dataset.slug))));
}

/**
 * Fills the "specific image" list with the photos of the selected categories.
 * @param {string} [preferId] Photo id to select if it is in the list; otherwise the current choice is kept.
 */
function fillImageSelect(preferId) {
  const keep = preferId || els.imageId.value;
  els.imageId.textContent = '';
  const list = state.photos.filter((p) => state.categories.size === 0 || p.categories.some((c) => state.categories.has(c)));
  for (const p of list) els.imageId.append(createElement('option', { value: p.id, text: `${p.title} (${p.categories.join(', ')})` }));
  if (list.some((p) => p.id === keep)) els.imageId.value = keep;
}

/** Shows the controls and the explanation for the selected photo mode (random, seed, id). */
function updatePickMode() {
  const mode = radioValue('pick');
  $('seed-box').hidden = mode !== 'seed';
  $('id-box').hidden = mode !== 'id';
  $('shuffle-box').hidden = mode !== 'random';
  els.pickHint.textContent = {
    random: 'A different image on every request. The server redirects to a fixed URL for that image.',
    seed: 'The same word always returns the same image (as long as the photo library is unchanged). No need to know the images.',
    id: 'Always this exact image. The most stable choice. Categories are ignored.',
  }[mode];
}

/**
 * Switches image types while preserving the other tabs’ input values.
 * @param {'ph'|'photo'|'avatar'} type Tab to show.
 * @param {boolean} [focus] Move keyboard focus to the tab (arrow key navigation).
 */
function setType(type, focus) {
  state.type = type;
  for (const tab of document.querySelectorAll('[role="tab"]')) {
    const active = tab.id === 'tab-' + type;
    tab.setAttribute('aria-selected', String(active));
    tab.tabIndex = active ? 0 : -1;
    $(tab.getAttribute('aria-controls')).hidden = !active;
    if (active && focus) tab.focus();
  }
  $('size-set').hidden = type === 'avatar';
  els.stage.dataset.type = type;
  els.pin.hidden = true;
  state.settled = null; // switching the tab must reload even if the URL happens to be the same
  refresh();
}

/** Tab switching by click and by arrow, Home and End keys (WAI-ARIA tabs pattern). */
function bindTabs() {
  const types = ['ph', 'photo', 'avatar'].filter((type) => !$('tab-' + type).hidden);
  for (const type of types) $('tab-' + type).addEventListener('click', () => setType(type));
  document.querySelector('[role="tablist"]').addEventListener('keydown', (e) => {
    if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(e.key)) return;
    e.preventDefault();
    const offset = e.key === 'ArrowLeft' ? -1 : 1;
    const index = (types.indexOf(state.type) + types.length + offset) % types.length;
    const next = e.key === 'Home' ? types[0] : e.key === 'End' ? types.at(-1) : types[index];
    setType(next, true);
  });
}

/**
 * Starts with 600 x 400 if the operator limits allow it; otherwise with the closest valid size.
 * @param {{min_size: number, max_size: number, max_pixels: number}} limits Limits from /api/meta.
 */
function setInitialSize({ min_size: min, max_size: max, max_pixels: maxPx }) {
  const fit = (v) => Math.min(max, Math.max(min, Math.round(v / 10) * 10));
  let w = fit(600);
  let height = fit(400);
  while (w * height > maxPx && (w > min || height > min)) {
    if (w >= height && w > min) w -= 10; else if (height > min) height -= 10; else w -= 10;
  }
  els.width.value = els.wr.value = String(w);
  els.height.value = els.hr.value = String(height);
}

/* ------------------------------------------------------------------ init */

/** Loads limits and photos from the server, builds the form and wires all events. */
async function init() {
  els.stage.dataset.state = 'loading'; // the script runs: from here on every path ends the spinner
  try {
    [state.meta, state.photos] = await Promise.all([loadMeta(), loadPhotos()]);
  } catch (e) {
    els.stage.dataset.state = 'error';
    const reason = e.name === 'AbortError' ? 'no answer in time' : e.message;
    els.stageMsg.textContent = `Could not reach the server: ${reason}. Reload the page to try again.`;
    return;
  }
  const m = state.meta;
  const { min_size: min, max_size: max } = m.limits;
  for (const el of [els.width, els.height, els.wr, els.hr]) { el.min = min; el.max = max; }
  setInitialSize(m.limits);
  els.sizeHint.textContent = `Multiples of 10 from ${min} to ${max}, at most ${fmtNum(m.limits.max_pixels)} pixels in total.`;
  els.text.maxLength = m.limits.max_text_length * 2; // soft guard; exact count is validated and shown
  els.textMax.textContent = String(m.limits.max_text_length);
  setColor(els.bgHex, els.bgPicker, m.placeholder.default_bg);

  // Pin button next to the preview meta line (random photo mode only)
  els.pin = createElement('button', { type: 'button', class: 'btn btn-secondary btn-small mt-s', hidden: true, text: 'Pin this image' });
  els.previewMeta.after(els.pin);
  els.pin.addEventListener('click', () => {
    if (!state.shownId) return;
    $('pick-id').checked = true;
    fillImageSelect(state.shownId);
    updatePickMode();
    els.pin.hidden = true;
    announce('Pinned. The URL now selects this exact image.');
    refresh();
  });

  const side = $('avatar-size');
  side.min = m.avatar.min_size;
  side.max = m.avatar.max_size;
  side.value = Math.max(m.avatar.min_size, Math.min(80, m.avatar.max_size));
  if (m.avatar.min_size > m.avatar.max_size) $('tab-avatar').hidden = true;
  const font = $('avatar-fontsize');
  font.min = m.avatar.min_fontsize;
  font.max = m.avatar.max_fontsize;
  font.value = m.avatar.default_fontsize;
  const weight = $('avatar-weight');
  for (const [value, text] of Object.entries(m.avatar.weights)) {
    weight.append(createElement('option', { value, text }));
  }
  weight.value = m.avatar.default_weight;
  weight.addEventListener('change', () => refresh());
  $('avatar-type-reset').addEventListener('click', () => {
    weight.value = m.avatar.default_weight;
    font.value = m.avatar.default_fontsize;
    refresh();
  });
  buildOptions('avatar-formats', 'avatar-format', m.avatar.formats, m.avatar.default_format);
  buildOptions('avatar-shapes', 'avatar-shape', m.avatar.shapes, m.avatar.default_shape);
  for (const id of ['avatar-size', 'avatar-fontsize', 'initials', 'avatar-seed', 'avatar-bg-auto', 'avatar-fg-auto']) {
    $(id).addEventListener('input', () => refresh());
  }
  for (const key of ['bg', 'fg']) {
    const hex = $('avatar-' + key + '-hex');
    const picker = $('avatar-' + key + '-picker');
    setColor(hex, picker, key === 'bg' ? '2563eb' : 'ffffff');
    bindColor(hex, picker, () => refresh());
  }

  buildSwatches();
  buildOptions('ph-formats', 'ph-format', m.placeholder.formats, m.placeholder.default_format);
  buildOptions('photo-formats', 'photo-format', m.photo.formats, m.photo.default_format);
  $('ph-format-svg')?.setAttribute('aria-describedby', 'svg-hint'); // read out together with the SVG option
  buildCategories();
  fillImageSelect();
  updatePickMode();
  markSwatch();
  bindTabs();

  // size inputs: number and slider stay in sync; invalid values are explained, not silently changed while typing
  for (const [num, range] of [[els.width, els.wr], [els.height, els.hr]]) {
    num.addEventListener('input', () => { if (num.value !== '' && Number.isFinite(Number(num.value))) range.value = num.value; refresh(); });
    num.addEventListener('change', () => { snapSize(num); range.value = num.value; refresh(); });
    range.addEventListener('input', () => { num.value = range.value; refresh(); });
  }
  bindColor(els.bgHex, els.bgPicker, () => { markSwatch(); refresh(); });
  bindColor(els.fgHex, els.fgPicker, () => refresh());
  document.querySelectorAll('input[name="fgmode"]').forEach((r) => r.addEventListener('change', () => {
    const custom = radioValue('fgmode') === 'custom';
    els.fgBox.hidden = !custom;
    els.fgAutoHint.hidden = custom;
    refresh();
  }));
  els.text.addEventListener('input', () => refresh());
  els.noText.addEventListener('change', () => { els.text.disabled = els.noText.checked; refresh(); });
  document.querySelectorAll('input[name="pick"]').forEach((r) => r.addEventListener('change', () => { updatePickMode(); els.pin.hidden = true; refresh(); }));
  els.seed.addEventListener('input', () => refresh());
  els.imageId.addEventListener('change', () => refresh());
  $('new-seed').addEventListener('click', () => {
    els.seed.value = WORDS[Math.floor(Math.random() * WORDS.length)] + '-' + Math.floor(Math.random() * 900 + 100);
    refresh();
  });
  $('shuffle').addEventListener('click', () => refresh({ forceReload: true }));

  bindCopy(els.copy, () => els.url.value, els.status, els.url);
  els.url.addEventListener('focus', () => els.url.select());
  refresh();
}

init();
