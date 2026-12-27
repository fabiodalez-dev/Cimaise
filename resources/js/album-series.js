// Each mounted gallery owns its observers and input handlers. Only replace it
// once the new markup and styles are ready, including on slow connections.
const picker = document.getElementById('template-switcher');
const reduced = matchMedia('(prefers-reduced-motion: reduce)');
let mounted;
let pending;

// Do layout writes outside ResizeObserver delivery. Changing the sheet height
// in the callback re-enters WebKit's layout pass on orientation changes.
function observeSheet(sheet, layout, signal) {
    let frame;
    const observer = new ResizeObserver(() => {
        if (frame) return;
        frame = requestAnimationFrame(() => {
            frame = 0;
            layout();
        });
    });
    observer.observe(sheet);
    signal.addEventListener('abort', () => {
        observer.disconnect();
        cancelAnimationFrame(frame);
    }, {once:true});
}

function wall(root, sheet, signal) {
    const controls = root.querySelector('.series-wall-controls');
    if (!controls) return;
    const story = root.closest('[data-edition="split-story"]')?.querySelector('.story-navigation');
    if (story) {
        story.append(controls);
        signal.addEventListener('abort', () => controls.remove(), {once:true});
    }
    const narrow = matchMedia('(max-width:768px)');
    let header = 0, distance = 0, frame = 0, drag;
    const [back, forward] = controls.querySelectorAll('button');
    const counter = controls.querySelector('.series-position');
    let points = [], max = 0, index = -1;
    const offset = () => header - root.getBoundingClientRect().top;
    function paint() {
        frame = 0;
        if (!max) return;
        const x = Math.max(0, Math.min(max, distance ? offset() : sheet.scrollLeft));
        if (distance) sheet.scrollLeft = x;
        back.disabled = x < 1;
        forward.disabled = x >= max - 1;
        let active = index < 0 ? 0 : index;
        while (active < points.length - 1 && x >= (points[active] + points[active+1])/2) active++;
        while (active && x < (points[active-1] + points[active])/2) active--;
        if (active !== index) {
            index = active;
            const fmt = n => String(n).padStart(2, '0');
            if (counter) counter.textContent = fmt(index+1) + ' / ' + fmt(points.length);
            if (story) controls.style.setProperty('--progress', (index + 1) / points.length);
        }
    }
    function measure() {
        header = document.querySelector('#main-header')?.offsetHeight || 0;
        root.style.setProperty('--series-top', header + 'px');
        max = narrow.matches ? 0 : Math.max(0, sheet.scrollWidth - sheet.clientWidth);
        controls.hidden = !max;
        points = Array.from(sheet.children, el => Math.min(max, el.offsetLeft));
        distance = reduced.matches ? 0 : max;
        root.style.height = distance ? (sheet.offsetHeight + distance) + 'px' : '';
        document.body.classList.toggle('gallery-wall-page', !!distance);
        paint();
    }
    function moveTo(target, smooth) {
        const behavior = smooth && !reduced.matches ? 'smooth' : 'instant';
        if (distance) {
            const delta = Math.min(distance, Math.max(0, target)) - offset();
            window.scrollBy({top:delta, behavior});
        } else {
            sheet.scrollTo({left:target, behavior});
        }
    }
    controls.addEventListener('click', event => {
        const step = Number(event.target.closest('button')?.dataset.step);
        if (!step) return;
        const x = sheet.scrollLeft;
        const dest = step > 0 ? points.find(p => p > x + 3) : points.slice().reverse().find(p => p < x - 3);
        moveTo(dest ?? (step > 0 ? sheet.scrollWidth : 0), true);
    }, {signal});
    sheet.addEventListener('focusin', e => {
        if (!narrow.matches && e.target.matches(':focus-visible')) moveTo(e.target.closest('figure').offsetLeft, false);
    }, {signal});
    sheet.addEventListener('pointerdown', e => {
        if (!distance || e.button !== 0 || e.target.closest('button')) return;
        drag = {id:e.pointerId,x:e.clientX,from:sheet.scrollLeft};
    }, {signal});
    sheet.addEventListener('dragstart', e => { if (distance) e.preventDefault(); }, {signal});
    sheet.addEventListener('pointermove', e => {
        if (drag?.id !== e.pointerId || Math.abs(drag.x - e.clientX) < 6) return;
        sheet.setPointerCapture(e.pointerId);
        moveTo(drag.from + drag.x - e.clientX, false);
    }, {signal});
    for (const type of ['pointerup','pointercancel']) {
        window.addEventListener(type, () => { drag = null; }, {signal});
    }
    sheet.addEventListener('scroll', () => {
        if (!distance && !frame) frame = requestAnimationFrame(paint);
    }, {passive:true,signal});
    window.addEventListener('scroll', () => {
        if (distance && !frame) frame = requestAnimationFrame(paint);
    }, {passive:true,signal});
    observeSheet(sheet, measure, signal);
    reduced.addEventListener('change', measure, {signal});
    signal.addEventListener('abort', () => {
        cancelAnimationFrame(frame);
        document.body.classList.remove('gallery-wall-page');
    });
    measure();
}

// The print dimensions are known up front. Pack shortest columns without
// waiting for any image download or measuring the individual tiles.
function masonry(sheet, signal) {
    let lastWidth = 0;
    const regular = sheet.closest('[data-ap-balance]')?.dataset.apBalance === 'auto' || window.templateSettings.masonry?.type === 'regular';
    function arrange() {
        const width = sheet.clientWidth;
        if (!width || lastWidth === width) return;
        lastWidth = width;
        const css = getComputedStyle(sheet);
        const count = Math.max(1, Number(css.getPropertyValue('--cols')) || 1);
        const gapX = parseFloat(css.columnGap) || 0;
        const gapY = parseFloat(css.rowGap) || 0;
        const heights = new Array(count).fill(0);
        const colWidth = (width - gapX * (count - 1)) / count;
        Array.from(sheet.children).forEach((tile, index) => {
            const col = regular ? index % count : heights.indexOf(Math.min(...heights));
            const height = colWidth * Number(tile.style.getPropertyValue('--height')) / Number(tile.style.getPropertyValue('--width'));
            Object.assign(tile.style, {
                width:colWidth + 'px', left:col*(colWidth+gapX) + 'px', top:heights[col] + 'px'
            });
            heights[col] += height + gapY + (tile.querySelector('.series-legend')?.offsetHeight || 0);
        });
        sheet.style.height = Math.max(0, Math.max(...heights) - gapY) + 'px';
        sheet.dataset.packed = 'true';
    }
    observeSheet(sheet, arrange, signal);
    arrange();
}

function magazine(root, sheet, signal) {
    const button = root.querySelector('.series-pause');
    if (!button) return;
    if (root.dataset.apMotion==='manual') button.setAttribute('aria-pressed','true');
    const tiles = Array.from(sheet.children);
    const durations = window.templateSettings.magazine?.durations || [60,72,84];
    let animations = [], visible = true, oldSize = '';
    function sync() {
        const paused = !visible || document.hidden || sheet.matches(':hover,:focus-within') || document.documentElement.classList.contains('pswp-open');
        for (const anim of animations) paused ? anim.pause() : anim.play();
    }
    function arrange() {
        const cols = Math.min(tiles.length, Number(getComputedStyle(sheet).getPropertyValue('--cols')) || 1);
        const motion = cols > 1 && !reduced.matches && tiles.length > cols;
        const enabled = motion && button.getAttribute('aria-pressed') !== 'true';
        button.hidden = !motion;
        const size = [cols, sheet.clientWidth, window.innerHeight, enabled].join(':');
        if (oldSize === size) return;
        oldSize = size;
        animations.forEach(a => a.cancel());
        animations = [];
        sheet.dataset.moving = String(enabled);
        if (!enabled) {
            sheet.replaceChildren(...tiles);
            return;
        }
        const tracks = Array.from({length:cols}, () => document.createElement('div'));
        tiles.forEach((tile, index) => tracks[index % cols].append(tile));
        sheet.replaceChildren(...tracks);
        const height = sheet.clientHeight;
        tracks.forEach((track,index) => {
            const distance = Math.max(0, track.offsetHeight - height);
            if (!distance) return;
            const keyframes = [{transform:'translateY(0)'},{transform:'translateY(-'+distance+'px)'}];
            // Start the magazine page at the top of each print, including the centre spread.
            const reverse = index % 2 && !root.closest('[data-edition="magazine"]');
            animations.push(track.animate(reverse ? keyframes.reverse() : keyframes, {
                duration:Math.max(5,Number(durations[index]) || 60)*1000,
                direction:'alternate',iterations:Infinity
            }));
        });
        sync();
    }
    button.addEventListener('click', () => {
        const paused = button.getAttribute('aria-pressed') !== 'true';
        button.setAttribute('aria-pressed',String(paused));
        button.textContent = paused ? '▶' : 'Ⅱ';
        arrange();
    }, {signal});
    sheet.addEventListener('focusin', e => {
        if (e.target.matches(':focus-visible') && animations.length) {
            const tile = e.target;
            button.click();
            tile.focus();
        }
    }, {signal});
    for (const type of ['mouseenter','mouseleave','focusin','focusout']) sheet.addEventListener(type,sync,{signal});
    document.addEventListener('visibilitychange',sync,{signal});
    reduced.addEventListener('change',arrange,{signal});
    const visibility = new IntersectionObserver(([entry]) => { visible = entry.isIntersecting; sync(); });
    visibility.observe(sheet);
    observeSheet(sheet, arrange, signal);
    signal.addEventListener('abort', () => {
        animations.forEach(a => a.cancel());
        visibility.disconnect();
        sheet.replaceChildren(...tiles);
    });
    arrange();
}

function activate(root) {
    window.dispatchEvent(new Event('cimaise:series-mounted'));
    mounted = new AbortController();
    const signal = mounted.signal;
    root.addEventListener('click', event => {
        const button = event.target.closest('[data-action="download-image"]');
        if (button) window.downloadOriginal(button.dataset.downloadUrl,button);
    },{signal});
    // Uploaded templates bring their own markup and may have no sheet.
    const sheet = root.querySelector('.series-sheet');
    // The toolbar and the equipment are as wide as the photos of this layout.
    const edition = root.closest('.edition');
    if (sheet?.dataset.view === 'dense_grid') edition?.style.setProperty('--measure', sheet.style.getPropertyValue('--bound'));
    else edition?.style.removeProperty('--measure');
    if (!sheet) return;
    // Keep the featured link in PhotoSwipe's ordered collection, outside
    // the layout so it occupies no cell, column or scroll distance.
    const frame = document.querySelector('.edition-frame[data-frame]');
    const link = frame && sheet.querySelector('[data-image-id="' + CSS.escape(frame.dataset.frame) + '"]');
    const tile = link?.closest('.series-tile');
    const gridIndex = tile ? Array.prototype.indexOf.call(sheet.children, tile) : -1;
    if (tile) {
        const picture = link.querySelector('picture');
        if (picture) {
            // A freshly switched layout arrives with all photos.
            tile.dataset.gridSizes = picture.querySelector('source')?.sizes || 'auto, 50vw';
            picture.remove();
        }
        tile.hidden = true;
        root.append(tile);
    }
    if (sheet.dataset.view === 'gallery_wall') wall(root,sheet,signal);
    if (sheet.dataset.view === 'masonry') masonry(sheet,signal);
    if (sheet.dataset.view === 'magazine') magazine(root,sheet,signal);
    if (tile) {
        root.addEventListener('featured-change', () => {
            mounted.abort();
            tile.hidden = false;
            sheet.insertBefore(tile, sheet.children[gridIndex] || null);
            activate(root);
        }, {signal});
    }
}

function assetURL(path) {
    const url = new URL(path,location.origin);
    const prefix = (window.basePath || '').replace(/\/$/,'') + '/plugins/custom-templates-pro/';
    if (url.origin !== location.origin || !url.pathname.startsWith(prefix)) throw new Error('Invalid template asset');
    return url.href;
}

function stylesheet(href, signal) {
    return new Promise((resolve,reject) => {
        const link = document.createElement('link');
        link.rel = 'stylesheet';
        link.href = href;
        link.dataset.seriesAsset = '';
        link.onload = resolve;
        link.onerror = () => reject(new Error('Missing template CSS'));
        signal.addEventListener('abort', () => { link.remove(); reject(signal.reason); },{once:true});
        document.head.append(link);
    });
}

async function changeLayout(button) {
    pending?.abort();
    const controller = new AbortController();
    pending = controller;
    const {signal} = controller;
    const current = document.getElementById('images-gallery');
    const notify = detail => picker.dispatchEvent(new CustomEvent('layout-result',{detail}));
    try {
        const query = new URLSearchParams({album:button.dataset.albumRef,template:button.dataset.templateId,series:'1'});
        const preview = new URLSearchParams(location.search).get('ap_preview');
        if (preview) query.set('ap_preview',preview);
        const response = await fetch(window.basePath+'/api/gallery/template?'+query, {
            signal, headers:{'Accept':'text/html','X-Requested-With':'XMLHttpRequest'}
        });
        if (!response.ok) throw new Error('HTTP '+response.status);
        const fragment = document.createElement('template');
        fragment.innerHTML = await response.text();
        signal.throwIfAborted();
        const next = fragment.content.querySelector('#images-gallery.album-series');
        if (!next) throw new Error('Missing gallery');
        const settings = JSON.parse(next.dataset.settings);
        const assets = JSON.parse(next.dataset.assets);
        const scripts = assets.js.map(assetURL);
        const previous = document.querySelectorAll('[data-series-asset]');
        await Promise.all(assets.css.map(path => stylesheet(assetURL(path),signal)));
        signal.throwIfAborted();
        mounted?.abort();
        previous.forEach(node => node.remove());
        window.templateSettings = settings;
        current.replaceWith(next);
        activate(next);
        notify(button);
        for (const src of scripts) {
            const script = document.createElement('script');
            script.src = src;
            script.nonce = document.querySelector('script[nonce]')?.nonce || '';
            script.dataset.seriesAsset = '';
            document.body.append(script);
        }
        window.initLightbox?.();
        window.lenisResize?.();
    } catch (error) {
        if (signal.aborted) return;
        controller.abort();
        notify(null);
        console.error('Gallery layout:',error);
    } finally {
        if (pending === controller) pending = null;
    }
}

activate(document.getElementById('images-gallery'));
picker?.addEventListener('click', event => {
    const button = event.target.closest('.tpl-switch');
    if (button) changeLayout(button);
});
