import { HomeProgressiveLoader } from './home-progressive-loader.js';
import { createFetchPriorityObserver } from './utils/fetch-priority-observer.js';
import { getBasePath, normalizeBasePath } from './utils/base-path.js';

(function () {
  'use strict';

  function onReady(fn) {
    if (document.readyState !== 'loading') fn();
    else document.addEventListener('DOMContentLoaded', fn);
  }

  function createFetchPriorityObserverWrapper(maxHigh = 3) {
    const observer = createFetchPriorityObserver(maxHigh);
    if (!observer) return null;
    return {
      observe(images) {
        const list = Array.from(images || []);
        list.forEach(img => observer.observe(img));
      }
    };
  }

  function buildSrcset(sources) {
    if (!Array.isArray(sources) || sources.length === 0) return '';
    return sources.join(', ');
  }

  onReady(() => {
    document.documentElement.classList.add('no-lenis');

    const grid = document.querySelector('.masonry-grid');
    if (!grid) return;

    const config = window.homeLoaderConfig || null;
    if (!config || !config.hasMore) {
      const observer = createFetchPriorityObserverWrapper(3);
      if (observer) {
        observer.observe(grid.querySelectorAll('img'));
      }
      return;
    }

    const trigger = document.getElementById('home-load-trigger');
    const loadingEl = document.getElementById('masonry-loading');
    const basePath = config.basePath ? normalizeBasePath(config.basePath) : getBasePath();
    const maxImages = Number.parseInt(config.maxImages, 10) || 0;

    const fetchPriorityObserver = createFetchPriorityObserverWrapper(3);
    if (fetchPriorityObserver) {
      fetchPriorityObserver.observe(grid.querySelectorAll('img'));
    }

    let loader = null;

    const setLoading = (active) => {
      if (!loadingEl) return;
      loadingEl.classList.toggle('is-visible', active);
      loadingEl.setAttribute('aria-hidden', active ? 'false' : 'true');
    };

    const renderImage = (img) => {
      if (!loader) return;
      // Skip images without valid album link (prevents broken /album/ links)
      if (!img.album_slug) return;
      // Skip images without valid source (prevents broken img elements)
      const src = img.fallback_src || img.url;
      if (!src) return;

      if (maxImages > 0 && loader.shownImageIds.size >= maxImages) {
        loader.hasMore = false;
        loader.disconnect();
        setLoading(false);
        return;
      }

      const item = document.createElement('div');
      item.className = 'masonry-item';

      const link = document.createElement('a');
      link.href = `${basePath}/album/${encodeURIComponent(img.album_slug)}`;

      const picture = document.createElement('picture');

      const avif = buildSrcset(img.sources?.avif);
      const webp = buildSrcset(img.sources?.webp);
      const jpg = buildSrcset(img.sources?.jpg);

      if (avif) {
        const source = document.createElement('source');
        source.type = 'image/avif';
        source.srcset = avif;
        source.sizes = '(min-width:1024px) 33vw, (min-width:640px) 50vw, 100vw';
        picture.appendChild(source);
      }
      if (webp) {
        const source = document.createElement('source');
        source.type = 'image/webp';
        source.srcset = webp;
        source.sizes = '(min-width:1024px) 33vw, (min-width:640px) 50vw, 100vw';
        picture.appendChild(source);
      }
      if (jpg) {
        const source = document.createElement('source');
        source.type = 'image/jpeg';
        source.srcset = jpg;
        source.sizes = '(min-width:1024px) 33vw, (min-width:640px) 50vw, 100vw';
        picture.appendChild(source);
      }

      const imgEl = document.createElement('img');
      imgEl.src = src;
      imgEl.alt = img.alt || img.album_title || '';
      imgEl.width = img.width || 800;
      imgEl.height = img.height || 600;
      imgEl.loading = 'lazy';
      imgEl.decoding = 'async';
      imgEl.style.aspectRatio = `${imgEl.width} / ${imgEl.height}`;

      picture.appendChild(imgEl);
      link.appendChild(picture);
      item.appendChild(link);
      grid.appendChild(item);

      if (fetchPriorityObserver) {
        fetchPriorityObserver.observe([imgEl]);
      }
    };

    loader = new HomeProgressiveLoader({
      apiUrl: `${basePath}/api/home/gallery`,
      container: grid,
      shownImageIds: config.shownImageIds || [],
      shownAlbumIds: config.shownAlbumIds || [],
      batchSize: 24,
      extraParams: { mode: 'masonry' },
      renderImage
    });

    const originalLoadMore = loader.loadMore.bind(loader);
    loader.loadMore = async () => {
      setLoading(true);
      try {
        await originalLoadMore();
      } finally {
        // Enforce the app-level cap AFTER the loader's own
        // _processImageData(), which overwrites hasMore from the API
        // response and would otherwise re-enable further batches.
        if (maxImages > 0 && loader.shownImageIds.size >= maxImages) {
          loader.hasMore = false;
          loader.disconnect();
        }
        setLoading(false);
      }
    };

    if (trigger) {
      loader.observe(trigger);
    }

    // NOTE: Background loading disabled for masonry template
    // CSS columns reflow ALL items when new ones are added, causing jarring visual shifts.
    // Instead, we rely solely on IntersectionObserver to load more when user scrolls to bottom.
    // This provides a better UX: images only load when user explicitly scrolls down.
  });
})();
