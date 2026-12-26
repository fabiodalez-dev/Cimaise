const archive = document.querySelector('[data-archive]');
const form = document.getElementById('filters-section');
const grid = document.getElementById('galleries-grid');
const toggle = form.querySelector('#toggle-filters');
const panel = form.querySelector('#filters-grid');
// Out of the tab order also in browsers that still find text in hidden content.
panel.inert = panel.hidden;
const count = form.querySelector('#results-count');
const reduced = matchMedia('(prefers-reduced-motion: reduce)');
const wide = matchMedia('(min-width: 860px)');

function filters() {
    const chips = form.querySelector('#active-filters');
    const clear = form.querySelector('#clear-filters');
    const error = form.querySelector('#filter-error-state');
    const quantity = form.querySelector('#filter-quantity');
    let timer, pending;
    function open(value) {
        toggle.setAttribute('aria-expanded',String(value));
        panel.inert = panel.hidden = !value;
    }
    function selected() {
        const params = new URLSearchParams();
        chips.replaceChildren();
        for (const field of form.querySelectorAll('input,select')) {
            if (!field.name || !field.value || (field.type === 'checkbox' && !field.checked)) continue;
            if (field.name === 'sort' && field.value === field.options[0].value) continue;
            params.append(field.name,field.value);
            if (field.name === 'sort') continue;
            const label = field.type === 'checkbox' ? field.nextElementSibling.textContent : field.value;
            const chip = document.createElement('button');
            chip.type = 'button';
            chip.textContent = label + '  ×';
            chip.setAttribute('aria-label', clear.textContent.trim() + ' · ' + label);
            chip.addEventListener('click', () => {
                if (field.type === 'checkbox') field.checked = false;
                else field.value = '';
                apply();
                (chips.firstElementChild || toggle).focus({preventScroll:true});
            });
            chips.append(chip);
        }
        quantity.textContent = chips.childElementCount || '';
        clear.inert = !params.size;
        return params;
    }
    async function apply() {
        clearTimeout(timer);
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        const params = selected();
        params.set('archive',archive.dataset.archive);
        const previewToken = new URLSearchParams(location.search).get('ap_preview');
        if (previewToken) params.set('ap_preview',previewToken);
        params.set('paginate','1');
        error.hidden = true;
        grid.setAttribute('aria-busy','true');
        try {
            const response = await fetch(form.dataset.endpoint+'?'+params, {
                signal:controller.signal, headers:{'X-Requested-With':'XMLHttpRequest'}
            });
            if (!response.ok) throw new Error('HTTP '+response.status);
            const data = await response.json();
            if (controller.signal.aborted) return;
            if (!data.success || typeof data.html !== 'string') throw new Error('Invalid archive response');
            const template = document.createElement('template');
            template.innerHTML = data.html;
            grid.replaceChildren(template.content);
            count.textContent = data.total === 1 ? count.dataset.singular : count.dataset.plural.replace('__n__',data.total);
            initializeCards();
            if (!reduced.matches && parseFloat(getComputedStyle(archive).getPropertyValue('--reveal'))) {
                grid.animate([{opacity:.55},{opacity:1}],{duration:parseFloat(getComputedStyle(archive).getPropertyValue('--reveal'))*1000});
            }
            document.dispatchEvent(new CustomEvent('cimaise:archive',{detail:data}));
            document.dispatchEvent(new CustomEvent('cimaise:galleries-updated',{detail:data}));
        } catch (e) {
            if (!controller.signal.aborted) error.hidden = false;
        } finally {
            if (pending === controller) grid.removeAttribute('aria-busy');
        }
    }
    function reset() {
        for (const field of form.querySelectorAll('input,select')) {
            if (field.type === 'checkbox') field.checked = false;
            else if (field.matches('select')) field.selectedIndex = 0;
            else if (field.type === 'search') field.value = '';
        }
        panel.querySelectorAll('label[hidden]').forEach(label => label.hidden = false);
        toggle.focus({preventScroll:true});
        apply();
    }
    function debounce() {
        pending?.abort();
        clearTimeout(timer);
        timer = setTimeout(apply,260);
    }
    toggle.addEventListener('click',()=>open(panel.hidden));
    form.addEventListener('keydown',e=>{
        if (e.key === 'Escape' && !panel.hidden) {
            open(false);
            toggle.focus();
        }
    });
    archive.addEventListener('click',e=>{ if (e.target.closest('[data-reset]')) reset(); });
    form.addEventListener('input',e=>{
        const field = e.target;
        if (field.matches('[data-find]')) {
            const term = field.value.trim().toLocaleLowerCase();
            for (const opt of field.nextElementSibling.children) {
                opt.hidden = !opt.textContent.toLocaleLowerCase().includes(term);
            }
        } else if (field.name === 'search') debounce();
    });
    form.addEventListener('change',e=>{ if (e.target.matches('select,[type=checkbox]')) apply(); });
    form.addEventListener('submit',e=>{
        e.preventDefault();
        open(false);
        toggle.focus({preventScroll:true});
        apply();
    });
    selected();
    window.applyFilters = apply;
    window.applyFiltersDebounced = debounce;
    window.clearAllFilters = reset;
}

function preview(card) {
    if (!card || !wide.matches) return;
    const frame = grid.querySelector('.archive-preview');
    if (!frame || frame.dataset.id === card.dataset.albumId) return;
    const link = card.querySelector('.archive-link');
    const copy = document.createElement('a');
    copy.href = link.href;
    copy.tabIndex = -1;
    Object.assign(copy.dataset,link.dataset);
    copy.append(card.querySelector('.archive-image').cloneNode(true));
    const image = copy.querySelector('img');
    if (image) image.loading = 'eager';
    frame.replaceChildren(copy);
    frame.dataset.id = card.dataset.albumId;
    grid.querySelector('[data-current]')?.removeAttribute('data-current');
    card.dataset.current = '';
}

const captions = archive.dataset.archive === 'filmstrip' ? new IntersectionObserver(entries => {
    for (const entry of entries) entry.target.toggleAttribute('data-partial', entry.intersectionRatio < .98);
}, {rootMargin:'100% 0px', threshold:.98}) : null;
const strips = new ResizeObserver(entries=>{
    for (const entry of entries) position(entry.target);
});
function position(track) {
    const tools = track.previousElementSibling;
    const max = track.scrollWidth - track.clientWidth;
    for (const button of tools.querySelectorAll('button')) {
        button.hidden = max < 2;
        button.disabled = Number(button.dataset.step) < 0 ? track.scrollLeft < 2 : track.scrollLeft >= max - 2;
    }
}
function initializeCards() {
    if (archive.dataset.archive === 'split-showcase') {
        preview(grid.querySelector('.archive-entry'));
    }
    strips.disconnect();
    captions?.disconnect();
    for (const track of grid.querySelectorAll('.film-row .archive-cards')) {
        if (track.children.length < 2) continue;
        for (const card of track.children) captions.observe(card);
        strips.observe(track);
        track.addEventListener('scroll',()=>position(track),{passive:true});
    }
}
if (archive.dataset.archive === 'split-showcase') {
    for (const event of ['pointerover','focusin']) {
        grid.addEventListener(event,e=>{
            if(document.documentElement.dataset.apInteraction!=='click' || (event==='focusin' && e.target.matches(':focus-visible'))) preview(e.target.closest('.archive-entry'));
        });
    }
    grid.addEventListener('click',event=>{
        // Enter on a focused link and "open in a new tab" keep working.
        if (event.detail === 0 || event.button || event.metaKey || event.ctrlKey || event.shiftKey) return;
        const item=event.target.closest('.archive-entry');
        if (wide.matches && item && document.documentElement.dataset.apInteraction==='click' && !item.hasAttribute('data-current') && matchMedia('(hover:hover)').matches) {
            event.preventDefault();
            preview(item);
        }
    },true);
    wide.addEventListener('change',initializeCards);
}
grid.addEventListener('click',e=>{
    const button = e.target.closest('button[data-step]');
    if (!button) return;
    const track = button.parentElement.nextElementSibling;
    const stride = track.children[1].offsetLeft - track.children[0].offsetLeft;
    const step = Number(button.dataset.step);
    const index = step > 0 ? Math.floor((track.scrollLeft + 2) / stride) : Math.ceil((track.scrollLeft - 2) / stride);
    track.scrollTo({left:(index + step) * stride,behavior:reduced.matches?'instant':'smooth'});
});
if (toggle) filters();
initializeCards();
