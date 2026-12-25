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
    const photos = Array.from(document.querySelectorAll('#images-gallery .pswp-link[data-image-id]'));
    const total = photos.length;
    let index = photos.findIndex(photo => photo.dataset.imageId === frame.dataset.frame);
    if (total < 2 || index < 0 || !photos.every(photo => photo.querySelector('picture'))) return;

    const number = i => String(i + 1).padStart(2, '0');
    // Keep clones inert until sizes are set, so thumbnails never request the wall-sized image.
    const template = document.createElement('template');
    function picture(i, small) {
        const node = template.content.ownerDocument.importNode(photos[i].querySelector('picture'), true);
        const image = node.querySelector('img');
        image.loading = small ? 'lazy' : 'eager';
        image.removeAttribute('fetchpriority');
        if (small) image.alt = '';
        for (const source of node.querySelectorAll('source, img')) {
            source.sizes = small ? 'auto, 120px' : fullSize;
        }
        return node;
    }

    // Only mount a short contact sheet, including on albums with hundreds of images.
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
                button.append(picture(i, true));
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

    let revision = 0;
    async function select(i) {
        const token = ++revision;
        index = (i + total) % total;
        update();
        const next = picture(index, false);
        const img = next.querySelector('img');
        // Decode while detached from the visible frame, keeping the previous photo in place.
        document.adoptNode(next);
        try { await img.decode(); } catch {
            if (!img.naturalWidth) {
                if (revision === token) {
                    index = photos.findIndex(photo => photo.dataset.imageId === frame.dataset.frame);
                    update();
                }
                return;
            }
        }
        if (token !== revision) return;
        frame.dataset.frame = photos[index].dataset.imageId;
        frame.setAttribute('aria-label', label + ' ' + number(index));
        frame.replaceChildren(next);
    }

    controls.hidden = false;
    if (strip) strip.hidden = false;
    update();
    controls.addEventListener('click', event => {
        const button = event.target.closest('[data-move]');
        if (button) select(index + Number(button.dataset.move));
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
