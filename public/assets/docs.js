import { loadMeta, loadPhotos, copyText, createElement } from '/assets/common.js';

const get = (obj, path) => path.split('.').reduce((o, k) => (o == null ? o : o[k]), obj);

/**
 * Builds a live example: the real image, its path and a copy button.
 * @param {string} path Image path.
 * @param {string} title Caption.
 * @returns {HTMLElement} The figure element.
 */
function example(path, title) {
  const full = location.origin + path;
  const img = createElement('img', { src: path, alt: '', loading: 'lazy' });
  const copy = createElement('button', { type: 'button', class: 'btn btn-secondary btn-small', text: 'Copy URL', 'aria-label': 'Copy URL: ' + title });
  copy.addEventListener('click', async () => {
    const ok = await copyText(full);
    copy.textContent = ok ? 'Copied!' : 'Copy failed';
    setTimeout(() => { copy.textContent = 'Copy URL'; }, 1800);
  });
  return createElement('figure', { class: 'example', style: null },
    createElement('div', { class: 'thumb' }, img),
    createElement('figcaption', { class: 'cap' }, createElement('strong', { text: title }), createElement('code', { text: path }), copy));
}

/** Fills live values (limits, defaults) from /api/meta and renders the example sets. */
async function init() {
  let meta;
  let photos = [];
  try {
    [meta, photos] = await Promise.all([loadMeta(), loadPhotos()]);
  } catch (e) {
    document.querySelectorAll('[data-examples]').forEach((n) => n.append(createElement('p', { class: 'noscript', text: 'Live values could not be loaded: ' + e.message })));
    return;
  }

  document.querySelectorAll('[data-meta]').forEach((el) => {
    const v = get(meta, el.dataset.meta);
    if (v != null) el.textContent = String(v);
  });

  const first = photos[0]?.id || 'ID_FROM_API';
  const cat = meta.categories[0]?.slug || 'nature';
  const side = Math.max(meta.avatar.min_size, Math.min(96, meta.avatar.max_size));
  const sets = {
    avatar: side > meta.avatar.max_size ? [] : [
      [`/avatar/${side}.svg?initials=TS`, 'Initials in a circle'],
      [`/avatar/${side}.png?initials=TS&shape=rounded&weight=700&fontsize=50&seed=team-7`, 'Rounded, bold initials at 50%'],
      [`/avatar/${side}.webp?shape=square&bg=1e293b&fg=fff`, 'Guest icon with custom colours'],
    ],
    quick: [
      ['/placeholder/600x400', 'Default placeholder'],
      ['/placeholder/400x300.png?bg=3b82f6&text=Hello%20world', 'Coloured with text'],
      [`/photo/600x400.jpg?category=${cat}&seed=demo`, 'Reproducible photo'],
    ],
    placeholder: [
      ['/placeholder/800x200.svg?bg=1e293b&text=Hero%20banner', 'SVG banner (auto contrast)'],
      ['/placeholder/300x300.webp?bg=ef4444&fg=ffffff&text=Error', 'WebP with custom text colour'],
      ['/placeholder/400x200.jpg?bg=f59e0b&text=Line%20one%0ALine%20two', 'Two lines'],
      ['/placeholder/400x200.png?text=Gr%C3%BC%C3%9Fe%20%CE%A9%20%D0%9F%D1%80%D0%B8%D0%B2%D0%B5%D1%82', 'Unicode text'],
    ],
    photo: [
      [`/photo/400x300.jpg?category=${cat}&seed=card-1`, `Seed in category “${cat}”`],
      [`/photo/400x300.webp?id=${first}`, 'Pinned image (id) as WebP'],
      ['/photo/300x300.jpg?category=' + (meta.categories[1]?.slug || cat), 'Square crop of a random image'],
    ],
  };
  document.querySelectorAll('[data-examples]').forEach((box) => {
    for (const [path, title] of sets[box.dataset.examples] || []) box.append(example(path, title));
  });

  const rows = $('category-rows');
  rows.textContent = '';
  for (const c of meta.categories) {
    rows.append(createElement('tr', {}, createElement('td', {}, createElement('code', { text: c.slug })), createElement('td', { text: c.title + (c.description ? ' – ' + c.description : '') }), createElement('td', { text: String(c.count) })));
  }

  const prompt = document.getElementById('agent-prompt');
  prompt.textContent = prompt.textContent.replace('https://YOUR-HOST', location.origin);
}

/**
 * Shorthand for document.getElementById.
 * @param {string} id Element id.
 */
function $(id) { return document.getElementById(id); }

$('copy-prompt').addEventListener('click', async () => {
  const ok = await copyText($('agent-prompt').textContent);
  const btn = $('copy-prompt');
  btn.textContent = ok ? 'Copied!' : 'Copy failed';
  $('status').textContent = ok ? 'Prompt copied to clipboard.' : 'Copy failed.';
  setTimeout(() => { btn.textContent = 'Copy prompt'; $('status').textContent = ''; }, 1800);
});

init();
