// Home page specific scripts
import './albums-carousel.js'
import { HomeProgressiveLoader } from './home-progressive-loader.js'
import { getBasePath, normalizeBasePath } from './utils/base-path.js'

/**
 * Home Infinite Gallery - Entry animation reveal + Progressive Loading
 * Handles the fade-in animation for .home-item elements in the classic home template
 * and progressive loading of additional images via API
 */
(function () {
  'use strict';

  function onReady(fn) {
    if (document.readyState !== 'loading') fn();
    else document.addEventListener('DOMContentLoaded', fn);
  }

  /**
   * Create a home-item element from API image data
   * @param {Object} img - Image data from API
   * @param {string} basePath - Base URL path
   * @returns {HTMLElement} The created cell element
   */
  function createHomeItem(img, basePath, index, total) {
    const w = Number.parseInt(img.width, 10);
    const h = Number.parseInt(img.height, 10);
    const safeW = Number.isFinite(w) && w > 0 ? w : 1600;
    const safeH = Number.isFinite(h) && h > 0 ? h : 1067;

    // Build srcset strings
    const buildSrcset = (sources) => {
      if (!sources || !sources.length) return '';
      return sources.map(s => {
        const parts = s.split(' ');
        const url = parts[0].startsWith('/') ? basePath + parts[0] : parts[0];
        return `${url} ${parts[1] || '1x'}`;
      }).join(', ');
    };

    const avifSrcset = buildSrcset(img.sources?.avif);
    const webpSrcset = buildSrcset(img.sources?.webp);
    const jpgSrcset = buildSrcset(img.sources?.jpg);

    const fallbackSrc = img.fallback_src || img.url || '';
    // Force the bare <img> fallback to JPEG (the mandatory baseline variant,
    // same {id}_{size} name) so browsers without <picture>/modern-format support
    // get a decodable image; the <source> elements still serve avif/webp/jpeg.
    // Mirrors the server templates (home_modern.twig / _infinite_gallery.twig).
    const jpgFallback = fallbackSrc.replace(/\.(avif|webp|jxl)$/i, '.jpg');
    const imgSrc = jpgFallback && jpgFallback.startsWith('/') ? basePath + jpgFallback : jpgFallback;
    const albumUrl = `${basePath}/album/${encodeURIComponent(img.album_slug || '')}`;
    const alt = img.alt || img.album_title || '';
    const title = img.album_title || '';

    // Create picture element with responsive sources
    const cell = document.createElement('div');
    cell.className = 'home-cell';

    const item = document.createElement('div');
    item.className = 'home-item group overflow-hidden relative';
    item.style.aspectRatio = `${safeW} / ${safeH}`;
    item.dataset.imageId = String(parseInt(img.id, 10) || 0);

    const link = document.createElement('a');
    link.href = albumUrl;
    link.className = 'block w-full h-full relative z-10';
    link.setAttribute('aria-label', title);

    const picture = document.createElement('picture');
    picture.className = 'block w-full h-full';

    const addSource = (type, srcset) => {
      if (!srcset) return;
      const source = document.createElement('source');
      source.type = type;
      source.srcset = srcset;
      source.sizes = '(min-width:768px) 32vw, 94vw';
      picture.appendChild(source);
    };

    addSource('image/avif', avifSrcset);
    addSource('image/webp', webpSrcset);
    addSource('image/jpeg', jpgSrcset);

    const imgEl = document.createElement('img');
    imgEl.src = imgSrc;
    imgEl.alt = alt;
    imgEl.width = safeW;
    imgEl.height = safeH;
    imgEl.loading = 'lazy';
    imgEl.decoding = 'async';
    imgEl.className = 'w-full h-full object-cover block';

    picture.appendChild(imgEl);

    const overlay = document.createElement('div');
    overlay.className = 'folio-caption';

    const caption = document.createElement('span');
    caption.className = 'folio-label';
    const {apSource, apNumbers} = document.documentElement.dataset;
    if (apNumbers && apNumbers !== 'off') {
      const number = document.createElement('span');
      number.className = 'ap-index';
      number.textContent = String(index).padStart(2, '0') + (apNumbers === 'total' ? ' / ' + total : '');
      caption.append(number, ' ');
    }
    caption.append(({photo:img.alt, caption:img.caption})[apSource] || title);
    overlay.appendChild(caption);
    if (img.count_label) {
      const count = document.createElement('small');
      count.textContent = img.count_label;
      overlay.appendChild(count);
    }

    link.appendChild(picture);
    link.appendChild(overlay);
    item.appendChild(link);
    cell.appendChild(item);

    return cell;
  }

  function initCover() {
    const controls = document.querySelector('.folio-steps');
    if (!controls) return;
    const frames = Array.from(document.querySelectorAll('.folio-frame'));
    const credit = document.querySelector('.folio-credit');
    let index = 0;
    let request = 0;
    controls.hidden = false;
    const cover = controls.closest('.folio-cover');
    const progress = cover.querySelector('.cover-progress');
    const navigate = step => controls.querySelector('[data-step="' + step + '"]').click();
    let start = null;
    cover.addEventListener('touchstart', event => {
      start = event.touches.length === 1 ? event.touches[0] : null;
    }, {passive:true});
    cover.addEventListener('touchend', event => {
      if (!start) return;
      const dx = event.changedTouches[0].clientX - start.clientX;
      const dy = event.changedTouches[0].clientY - start.clientY;
      start = null;
      if (Math.abs(dx) > Math.max(50, Math.abs(dy) * 1.6)) navigate(dx < 0 ? 1 : -1);
    }, {passive:true});
    cover.addEventListener('keydown', event => {
      if (event.key === 'ArrowRight' || event.key === 'ArrowLeft') {
        event.preventDefault();
        navigate(event.key === 'ArrowRight' ? 1 : -1);
      }
    });
    controls.addEventListener('click', async (event) => {
      const button = event.target.closest('button');
      if (!button) return;
      const token = ++request;
      index = (index + Number(button.dataset.step) + frames.length) % frames.length;
      const next = frames[index];
      const template = next.querySelector('template');
      if (template) template.replaceWith(template.content);
      const image = next.querySelector('img');
      // Keep the current frame visible while the next selection decodes.
      try { await image.decode(); } catch { if (!image.naturalWidth) return; }
      if (token !== request) return;
      frames.forEach(frame => { frame.hidden = frame !== next; });
      credit.textContent = next.dataset.label;
      credit.href = next.dataset.href;
      progress.style.setProperty('--position', (index + 1) / frames.length);
      controls.querySelector('b').textContent = String(index + 1).padStart(2, '0');
    });
  }

  onReady(() => {
    initCover();
    const gallery = document.getElementById('home-infinite-gallery');
    if (!gallery) return;
    const section = gallery.closest('section');
    const horizontal = section.dataset.scrollDirection === 'horizontal';
    const motion = matchMedia('(min-width: 900px) and (prefers-reduced-motion: no-preference)');
    const trigger = document.getElementById('home-load-trigger');
    const more = section.querySelector('.home-load-more');
    const config = window.homeLoaderConfig;
    const basePath = config?.basePath ? normalizeBasePath(config.basePath) : getBasePath();
    const cells = Array.from(gallery.children);
    const toggle = section.querySelector('.folio-motion');
    let tracks = [];
    let observer;
    const loader = config?.hasMore && new HomeProgressiveLoader({
      apiUrl: basePath + '/api/home/gallery', container: gallery, batchSize: 12,
      extraParams: {
        ...(config.albumsOnly ? {mode:'albums'} : {}),
        template: 'classic',
        ...(new URLSearchParams(location.search).has('ap_preview') ? {ap_preview:new URLSearchParams(location.search).get('ap_preview')} : {})
      },
      shownImageIds: config.shownImageIds, shownAlbumIds: config.shownAlbumIds,
      renderImage: img => {
        const cell = createHomeItem(img, basePath, cells.length + 1, config.totalImages);
        const parent = tracks.length ? tracks[cells.length % tracks.length] : gallery;
        cells.push(cell);
        parent.appendChild(cell);
      }
    });

    // Appending rows on scroll would continually push the footer away on mobile.
    const manual = () => (!tracks.length && !horizontal) || !('IntersectionObserver' in window);
    more?.addEventListener('click', async () => {
      if (!loader || loader.loading) return;
      const start = cells.length;
      more.disabled = true;
      try {
        await loader.loadMore();
        if (manual() && cells[start]) {
          cells[start].querySelector('a')?.focus({preventScroll:true});
          cells[start].scrollIntoView({block:'center'});
        }
      } finally {
        more.disabled = false;
        more.hidden = !manual() || !loader.hasMore;
      }
    });

    // Each image has one node. Recycle a single cell per completed animation,
    // instead of appending complete duplicate tracks for every column.
    function arrange() {
      observer?.disconnect();
      tracks = [];
      const lanes = Number(getComputedStyle(gallery).getPropertyValue('--lanes')) || 3;
      const moving = motion.matches && document.documentElement.dataset.apMotion!=='manual' && cells.length >= lanes*4;
      // Keep one spare cell per track so recycling never exposes an empty row.
      gallery.style.setProperty('--visible-rows', Math.min(4.5, Math.floor(cells.length / lanes) - 1));
      gallery.classList.toggle('is-moving', moving);
      toggle.hidden = !moving;
      if (moving) {
        tracks = Array.from({length: lanes}, () => {
          const track = document.createElement('div');
          track.className = 'folio-track';
          track.addEventListener('animationiteration', () => {
            if (!track.contains(document.activeElement)) track.appendChild(track.firstElementChild);
          });
          return track;
        });
        cells.forEach((cell, index) => tracks[index % lanes].appendChild(cell));
        gallery.replaceChildren(...tracks);
      } else {
        gallery.replaceChildren(...cells);
      }
      if (more) more.hidden = !loader?.hasMore || !manual();
      if (loader && trigger && !manual()) {
        // Horizontal touch scrolling uses a sentinel at the end of the row.
        if (horizontal && !moving) gallery.appendChild(trigger);
        else section.appendChild(trigger);
        observer = new IntersectionObserver(async entries => {
          if (!entries.some(entry => entry.isIntersecting) || !loader.hasMore) return;
          observer.unobserve(trigger);
          const previousCount = cells.length;
          await loader.loadMore();
          if (manual()) {
            if (more) more.hidden = !loader.hasMore;
          } else if (!tracks.length && loader.hasMore && !loader.loading) {
            gallery.appendChild(trigger);
            if (cells.length === previousCount) return;
            observer.observe(trigger);
          }
        }, {rootMargin:'160px'});
        observer.observe(trigger);
      }
    }
    toggle.setAttribute('aria-pressed', 'false');
    toggle.addEventListener('click', () => {
      toggle.setAttribute('aria-pressed', String(toggle.getAttribute('aria-pressed') !== 'true'));
    });
    motion.addEventListener('change', arrange);
    if ('IntersectionObserver' in window) {
      new IntersectionObserver(([entry]) => gallery.classList.toggle('in-view', entry.isIntersecting)).observe(gallery);
    } else gallery.classList.add('in-view');
    arrange();
  });
})();
