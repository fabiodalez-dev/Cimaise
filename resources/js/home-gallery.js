/**
 * Home Gallery Wall - Horizontal scroll using native scroll
 */
import { createFetchPriorityObserver } from './utils/fetch-priority-observer.js';

(function() {
  'use strict';

  const gallerySection = document.getElementById('galleryWallSection');
  const track = document.getElementById('galleryWallTrack');
  const staticLayout = matchMedia('(max-width:768px),(prefers-reduced-motion:reduce)');
  let headerHeight = 0;

  if (!gallerySection || !track) return;

  let isMobile = staticLayout.matches || document.documentElement.dataset.apDirection==='vertical';
  let rafId = null;
  // Cached measurements (recomputed only on init/resize, not per frame)
  let cachedMaxScroll = 0;
  let cachedSectionScrollHeight = 1;

  function stopRaf() {
    if (rafId !== null) { cancelAnimationFrame(rafId); rafId = null; }
  }

  function setupFetchPriorityObserver() {
    if (!('IntersectionObserver' in window)) return;

    const images = Array.from(document.querySelectorAll('#galleryWallSection img'));
    if (!images.length) return;

    const observer = createFetchPriorityObserver(3);
    if (!observer) return;
    images.forEach(img => observer.observe(img));
  }

  // Map scroll position to horizontal translate. Reads only rect.top (changes
  // with scroll); section height / max scroll are cached. Skips the write when
  // the section is fully out of view.
  function updateGallery() {
    const rect = gallerySection.getBoundingClientRect();
    if (rect.bottom <= 0 || rect.top >= window.innerHeight) return;
    const scrollInSection = Math.max(0, headerHeight - rect.top);
    const progress = cachedSectionScrollHeight > 0
      ? Math.min(1, scrollInSection / cachedSectionScrollHeight)
      : 0;
    gallerySection.style.setProperty('--progress', progress);
    track.style.transform = 'translateX(' + (-progress * cachedMaxScroll) + 'px)';
  }

  function initDesktopGallery() {
    if (isMobile) return;

    const container = track.parentElement;
    headerHeight = document.getElementById('main-header')?.offsetHeight || 0;
    gallerySection.style.setProperty('--header-height', headerHeight + 'px');
    cachedMaxScroll = Math.max(0, track.scrollWidth - container.clientWidth);
    cachedSectionScrollHeight = cachedMaxScroll;
    gallerySection.style.height = (cachedMaxScroll + container.offsetHeight) + 'px';
    updateGallery();
  }

  window.addEventListener('scroll', () => {
    if (isMobile || rafId !== null) return;
    rafId = requestAnimationFrame(() => {
      rafId = null;
      updateGallery();
    });
  }, { passive: true });

  function initMobileGallery() {
    stopRaf();
    gallerySection.style.height = '';
    track.style.transform = '';
  }

  function init() {
    isMobile = staticLayout.matches || document.documentElement.dataset.apDirection==='vertical';

    if (isMobile) {
      initMobileGallery();
    } else {
      initDesktopGallery();
    }
  }

  init();

  staticLayout.addEventListener('change', init);
  track.addEventListener('focusin', event => {
    if (isMobile || !event.target.matches(':focus-visible')) return;
    const distance = Math.min(event.target.offsetLeft, cachedMaxScroll);
    window.scrollBy({top: gallerySection.getBoundingClientRect().top - headerHeight + distance, behavior:'instant'});
  });

  // Debounce resize
  let resizeTimeout;
  window.addEventListener('resize', function() {
    clearTimeout(resizeTimeout);
    resizeTimeout = setTimeout(function() {
      const wasMobile = isMobile;
      isMobile = staticLayout.matches || document.documentElement.dataset.apDirection==='vertical';

      if (wasMobile !== isMobile) {
        init();
      } else if (!isMobile) {
        // Recalculate desktop dimensions
        initDesktopGallery();
      }
    }, 200);
  });

  setupFetchPriorityObserver();

})();
