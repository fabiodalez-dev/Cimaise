// The server renders the selected options. Update only device-specific values on resize.
(() => {
  const root = document.documentElement;
  const mobile = matchMedia('(max-width:767px)');
  const tablet = matchMedia('(max-width:1023px)');
  const touch = matchMedia('(hover:none)');
  const responsive = new WeakMap();
  function apply(node) {
    if (!node) return;
    if (!responsive.has(node)) {
      const names = new Set(node.getAttributeNames().filter(n => n.startsWith('data-ap-') && /(mobile|tablet)$/.test(n)).map(n=>n.replace(/(mobile|tablet)$/,'')));
      responsive.set(node,Array.from(names, n=>[n,node.getAttribute(n)]));
    }
    for (const [name,base] of responsive.get(node)) {
      const value = (mobile.matches ? node.getAttribute(name+'mobile') : null) ??
        (tablet.matches ? node.getAttribute(name+'tablet') : null) ?? base;
      const variable = '--'+name.slice(5);
      if (value === null) {
        node.removeAttribute(name);
        node.style.removeProperty(variable);
      } else {
        node.setAttribute(name,value);
        node.style.setProperty(variable,value);
      }
    }
    const ratio = node.dataset.apRatio;
    if (ratio && /^\d+\/\d+$/.test(ratio)) node.style.setProperty('--ap-ratio',ratio);
    const phonePreview = root.hasAttribute('data-ap-preview') && window.self !== window.top && mobile.matches;
    node.toggleAttribute('data-ap-is-touch',touch.matches || phonePreview);
  }
  function resize() {
    apply(root);
    apply(document.querySelector('#main-header'));
    apply(document.querySelector('.site-footer'));
    apply(document.querySelector('#images-gallery'));
  }
  for(const media of [mobile,tablet,touch]) media.addEventListener('change',resize);
  resize();
  window.addEventListener('cimaise:series-mounted', resize);
  const a = root.dataset;
  if (a.apTitle) {
    for(const node of document.querySelectorAll('main a[href*="/album/"][title],main a[href*="/album/"] img[title],.inf-work_link[title],.inf-work_link img[title]')) {
      if (node.tagName==='A' && !node.hasAttribute('aria-label') && node.title) node.setAttribute('aria-label',node.title);
      node.removeAttribute('title');
    }
  }
  if(a.apRhythm && a.model==='mosaic'){
    const update = () => document.querySelectorAll('.archive-entry').forEach((el,i)=>el.toggleAttribute('data-large',i%Number(a.apRhythm)===0));
    document.addEventListener('cimaise:archive',update);update();
  }
  if(a.apMotion==='manual' && a.model==='classic') {
    const play=document.querySelector('.folio-steps [aria-pressed=false]');
    play?.click();
  }
})();
