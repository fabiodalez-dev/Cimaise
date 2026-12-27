const opener = document.querySelector('[data-preview]');
const frame = opener.querySelector('[data-frame]');
const strip = opener.querySelector('.edition-strip');
const controls = opener.querySelector('.edition-controls');

// Resolve by ID at click time because the layout picker can replace the gallery.
opener.addEventListener('click', event => {
    const link = event.target.closest('[data-frame]');
    if (!link) return;
    const target = document.querySelector('#images-gallery .pswp-link[data-image-id="' + CSS.escape(link.dataset.frame) + '"]');
    if (!target || !window.__pswpLightbox) return;
    event.preventDefault();
    target.click();
});

function viewer() {
    const fullSize = frame.querySelector('source')?.sizes || '100vw';
    const label = opener.dataset.photoLabel;
    const orderedLinks = () => Array.from(document.querySelectorAll('#images-gallery .series-link[data-image-id]'))
        .sort((a,b) => Number(a.dataset.seriesIndex) - Number(b.dataset.seriesIndex));
    const ids = orderedLinks().map(link => link.dataset.imageId);
    const total = ids.length;
    let index = ids.indexOf(frame.dataset.frame);
    if (total < 2 || index < 0) return;
    const number = i => String(i + 1).padStart(2, '0');

    // A compact numeric index avoids a second set of thumbnails.
    const limit = 10;
    let start = -1;
    function update() {
        controls.querySelector('b').textContent = number(index);
        if (!strip) return;
        const from = Math.floor(index / limit) * limit;
        if (start !== from) {
            start = from;
            strip.replaceChildren();
            for (let i = from; i < Math.min(from + limit, total); i++) {
                const button = document.createElement('button');
                button.type = 'button';
                button.setAttribute('aria-label', label + ' ' + number(i));
                button.textContent = number(i);
                button.addEventListener('click', () => select(i));
                strip.append(button);
            }
        }
        for (const [i, button] of Array.from(strip.children).entries()) {
            const active = i + start === index;
            button.setAttribute('aria-pressed', String(active));
            button.tabIndex = active ? 0 : -1;
        }
        const current = strip.children[index - start];
        const offset = current.getBoundingClientRect().left - strip.getBoundingClientRect().left;
        if (offset < 0 || offset + current.offsetWidth > strip.clientWidth) {
            strip.scrollLeft += offset + (current.offsetWidth - strip.clientWidth) / 2;
        }
    }

    function select(i) {
        const next = (i + total) % total;
        if (next === index) return;
        const root = document.getElementById('images-gallery');
        const find = id => root.querySelector('.series-link[data-image-id="' + CSS.escape(id) + '"]');
        const current = find(ids[index]);
        const picture = find(ids[next])?.querySelector('picture');
        const previous = frame.querySelector('picture');
        if (!picture || !previous || !current) return;

        // Move the existing pictures between the viewer and their own links.
        // Query live nodes because the picker can replace the whole series.
        const sizes = current.closest('figure').dataset.gridSizes;
        const tile = picture.closest('figure');
        tile.dataset.gridSizes = picture.querySelector('source')?.sizes || 'auto, 50vw';
        for (const source of previous.querySelectorAll('source')) source.sizes = sizes;
        for (const source of picture.querySelectorAll('source')) source.sizes = fullSize;
        previous.querySelector('img').removeAttribute('fetchpriority');
        picture.querySelector('img').loading = 'eager';
        frame.replaceChildren(picture);
        current.prepend(previous);
        index = next;
        frame.dataset.frame = ids[index];
        frame.setAttribute('aria-label', label + ' ' + number(index));
        root.dispatchEvent(new Event('featured-change'));
        update();
    }

    controls.hidden = false;
    if (strip) strip.hidden = false;
    update();
    controls.addEventListener('click', event => {
        const button = event.target.closest('[data-move]');
        if (button) select(index + Number(button.dataset.move));
        const download = event.target.closest('[data-download]');
        if (download) window.downloadOriginal(download.dataset.download + ids[index], download);
    });
    // Let the browser handle vertical scroll and pinch zoom. A swipe must not
    // trigger a second action by opening the lightbox at the end of the drag.
    let touch;
    frame.addEventListener('touchstart', event => {
        touch = event.touches.length === 1 ? event.touches[0] : null;
    }, {passive:true});
    frame.addEventListener('touchend', event => {
        if (!touch) return;
        const end = event.changedTouches[0];
        const dx = end.clientX - touch.clientX;
        const dy = end.clientY - touch.clientY;
        touch = null;
        if (Math.abs(dx) < 40 || Math.abs(dx) < Math.abs(dy) * 1.4) return;
        if (event.cancelable) event.preventDefault();
        select(index + (dx < 0 ? 1 : -1));
    }, {passive:false});
    opener.addEventListener('keydown', event => {
        if (event.altKey || event.ctrlKey || event.metaKey || !['ArrowLeft','ArrowRight'].includes(event.key)) return;
        event.preventDefault();
        const focusStrip = strip?.contains(event.target);
        select(index + (event.key === 'ArrowLeft' ? -1 : 1));
        if (focusStrip) strip.children[index - start].focus({preventScroll:true});
    });
}
if (controls) viewer();
