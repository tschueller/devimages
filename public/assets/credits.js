// Credits page: lists the sample photos with their license information.
import { loadPhotos, createElement } from '/assets/common.js';

/** Lists every sample photo with thumbnail, author, license and source. */
async function init() {
  const grid = document.getElementById('grid');
  let photos;
  try {
    photos = await loadPhotos();
  } catch (e) {
    grid.append(createElement('li', { class: 'noscript', text: 'Could not load the list: ' + e.message }));
    return;
  }
  if (photos.length === 0) grid.append(createElement('li', { text: 'This instance has no sample photos.' }));
  for (const p of photos) {
    const img = createElement('img', { src: `/photo/480x340.jpg?id=${encodeURIComponent(p.id)}`, alt: p.alt, loading: 'lazy', width: '480', height: '340' });
    // "All rights reserved" has no license text and own photos have no source page: no links to show then.
    const lic = p.license_url
      ? createElement('a', { href: p.license_url, rel: 'noopener', text: p.license })
      : createElement('span', { text: p.license });
    const src = p.source_url ? [' · ', createElement('a', { href: p.source_url, rel: 'noopener', text: 'Source' })] : [];
    grid.append(createElement('li', { class: 'credit' }, img, createElement('div', {},
      createElement('h3', { text: p.title }),
      createElement('p', { text: `${p.author} · ${p.categories.join(', ')}` }),
      createElement('p', {}, lic, ...src, ` · id: ${p.id}`))));
  }
}

init();
