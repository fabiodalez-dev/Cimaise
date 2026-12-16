(() => {
    const root = document.getElementById('album-grid-menu-editor');
    if (!root || root.dataset.initialized) return;
    root.dataset.initialized = 'true';

    const {menu: initial, categories, labels, maxGroups, automatic: initialAutomatic} =
        JSON.parse(root.querySelector('[data-menu-data]').textContent);
    const field = root.querySelector('[name="album_grid_menu"]');
    const board = root.querySelector('[data-menu-groups]');
    const preview = root.querySelector('[data-menu-preview]');
    const status = root.querySelector('[data-menu-status]');
    const add = root.querySelector('[data-menu-add]');
    const titleById = new Map(categories.map(category => [Number(category.id), category.name]));
    const reduceMotion = matchMedia('(prefers-reduced-motion: reduce)');
    let menu = initial;
    let automatic = initialAutomatic;
    let drag;

    function element(tag, text, className) {
        const item = document.createElement(tag);
        if (text !== null) item.textContent = text;
        if (className) item.className = className;
        return item;
    }

    const groupTitle = group => group.label.trim() || labels.categories;
    const rowsIn = lane => Array.from(lane.children);
    const idsIn = lane => rowsIn(lane).map(row => Number(row.dataset.menuCategory));

    function refreshPreview() {
        field.value = automatic ? 'null' : JSON.stringify(menu);
        add.disabled = menu.groups.length >= maxGroups;
        preview.replaceChildren(...menu.links.map(id => element('li', titleById.get(id))));
        for (const group of menu.groups) {
            if (!group.ids.length) continue;
            const item = element('li', null);
            const disclosure = element('details', null);
            const links = element('ul', null, 'space-y-1 pl-4 mt-1');
            links.append(...group.ids.map(id => element('li', titleById.get(id))));
            disclosure.append(element('summary', groupTitle(group), 'cursor-pointer'), links);
            item.append(disclosure);
            preview.append(item);
        }
    }

    function changed() {
        automatic = false;
        refreshPreview();
    }

    function categoryRow(id) {
        const title = titleById.get(id);
        const row = element('li', null, 'album-grid-menu-item');
        row.dataset.menuCategory = id;
        const grip = element('button', '⠿', 'album-grid-menu-grip');
        grip.type = 'button';
        grip.dataset.menuGrip = '';
        grip.setAttribute('aria-label', labels.location + ' — ' + title);
        const home = element('label', null, 'flex items-center gap-1');
        const checkbox = element('input', null);
        checkbox.type = 'checkbox';
        checkbox.checked = menu.home_categories.includes(id);
        checkbox.setAttribute('aria-label', labels.home + ' — ' + title);
        checkbox.addEventListener('change', () => {
            if (checkbox.checked) menu.home_categories.push(id);
            else menu.home_categories = menu.home_categories.filter(category => category !== id);
            changed();
        });
        home.append(checkbox, labels.homeShort);
        row.append(grip, element('span', title), home);
        return row;
    }

    function createLane(key, title, ids, group = null) {
        const lane = element('section', null, 'album-grid-menu-lane');
        lane.dataset.menuLane = '';
        const header = element('header', null);
        const list = element('ul', null, 'album-grid-menu-list');
        list.dataset.menuDrop = key;
        list.dataset.empty = labels.dropHere;
        list.setAttribute('aria-label', title);
        list.append(...ids.map(categoryRow));
        if (group) {
            const name = element('input', null, 'form-input');
            name.type = 'text';
            name.setAttribute('aria-label', labels.name);
            name.maxLength = 80;
            name.value = group.label;
            name.placeholder = labels.categories;
            name.addEventListener('input', () => {
                group.label = name.value;
                list.setAttribute('aria-label', groupTitle(group));
                changed();
            });
            const remove = element('button', '×', 'px-2');
            remove.type = 'button';
            remove.setAttribute('aria-label', labels.remove + ' — ' + title);
            remove.addEventListener('click', () => {
                menu.links.push(...group.ids);
                menu.groups = menu.groups.filter(item => item !== group);
                automatic = false;
                render();
                add.focus();
            });
            header.append(name, remove);
        } else {
            header.append(element('h4', title));
        }
        lane.append(header, list);
        board.append(lane);
        return lane;
    }

    function render() {
        board.replaceChildren();
        const selected = new Set([...menu.links, ...menu.groups.flatMap(group => group.ids)]);
        createLane('top', labels.top, menu.links);
        menu.groups.forEach((group, index) => createLane(String(index), groupTitle(group), group.ids, group));
        createLane('hidden', labels.hidden, [...titleById.keys()].filter(id => !selected.has(id)));
        refreshPreview();
    }

    function commitLocation(row) {
        menu.links = idsIn(board.querySelector('[data-menu-drop="top"]'));
        menu.groups.forEach((group, index) => {
            group.ids = idsIn(board.querySelector('[data-menu-drop="' + index + '"]'));
        });
        changed();
        status.textContent = titleById.get(Number(row.dataset.menuCategory)) + ' — '
            + row.parentElement.getAttribute('aria-label');
    }

    function moveRow(row, lane, before) {
        if (row.parentElement === lane && (before === row || before === row.nextElementSibling)) return;
        const affected = new Set([...rowsIn(row.parentElement), ...rowsIn(lane)]);
        affected.delete(row);
        const rects = reduceMotion.matches ? [] : [...affected].map(item => [item, item.getBoundingClientRect()]);
        lane.insertBefore(row, before);
        for (const [item, start] of rects) {
            item.getAnimations().forEach(animation => animation.cancel());
            const end = item.getBoundingClientRect();
            if (start.x !== end.x || start.y !== end.y) {
                item.animate([{transform: 'translate(' + (start.x - end.x) + 'px, ' + (start.y - end.y) + 'px)'},
                    {transform: 'none'}], {duration: 160, easing: 'ease-out'});
            }
        }
    }

    board.addEventListener('keydown', event => {
        const grip = event.target.closest('[data-menu-grip]');
        if (!grip || !event.altKey || !['ArrowUp', 'ArrowDown', 'ArrowLeft', 'ArrowRight'].includes(event.key)) return;
        event.preventDefault();
        const row = grip.closest('[data-menu-category]');
        const lane = row.parentElement;
        if (event.key === 'ArrowUp' || event.key === 'ArrowDown') {
            const neighbor = event.key === 'ArrowUp' ? row.previousElementSibling : row.nextElementSibling;
            if (!neighbor) return;
            moveRow(row, lane, event.key === 'ArrowUp' ? neighbor : neighbor.nextElementSibling);
        } else {
            const lanes = [...board.querySelectorAll('[data-menu-drop]')];
            const adjacent = lanes[lanes.indexOf(lane) + (event.key === 'ArrowLeft' ? -1 : 1)];
            if (!adjacent) return;
            moveRow(row, adjacent, null);
        }
        commitLocation(row);
        grip.focus({preventScroll: true});
    });

    board.addEventListener('pointerdown', event => {
        const grip = event.target.closest('[data-menu-grip]');
        if (!grip || event.button !== 0 || !event.isPrimary || drag) return;
        const listeners = new AbortController();
        drag = {pointer: event.pointerId, row: grip.closest('[data-menu-category]'), x: event.clientX, y: event.clientY, listeners};
        const options = {signal: listeners.signal};
        window.addEventListener('pointermove', movePointer, options);
        window.addEventListener('pointerup', endPointer, options);
        window.addEventListener('pointercancel', endPointer, options);
        window.addEventListener('keydown', cancelWithEscape, options);
    });

    function movePointer(event) {
        if (!drag || event.pointerId !== drag.pointer) return;
        if (!drag.ghost) {
            if (Math.hypot(event.clientX - drag.x, event.clientY - drag.y) < 5) return;
            const rect = drag.row.getBoundingClientRect();
            const ghost = element('div', drag.row.querySelector('span').textContent,
                'album-grid-menu-item album-grid-menu-ghost');
            ghost.style.display = 'block';
            ghost.style.width = rect.width + 'px';
            ghost.setAttribute('aria-hidden', 'true');
            drag.ghost = document.body.appendChild(ghost);
            drag.row.dataset.dragging = '';
            drag.lists = [...board.querySelectorAll('[data-menu-drop]')];
            // Keep later rows of the board under the pointer as the source list shrinks.
            const heights = drag.lists.map(list => list.offsetHeight);
            drag.lists.forEach((list, index) => { list.style.minHeight = heights[index] + 'px'; });
            board.setPointerCapture(event.pointerId);
        }
        event.preventDefault();
        drag.ghost.style.transform = 'translate(' + (event.clientX + 8) + 'px, ' + (event.clientY + 8) + 'px)';
        const {clientX, clientY} = event;
        positionRow(clientX, clientY);
        cancelAnimationFrame(drag.scrollFrame);
        const scroll = clientY < 64 ? -12 : (clientY > window.innerHeight - 64 ? 12 : 0);
        if (scroll) {
            const scrollAtEdge = () => {
                const previous = window.scrollY;
                window.scrollBy({top: scroll, behavior: 'instant'});
                if (window.scrollY === previous) return;
                positionRow(clientX, clientY);
                drag.scrollFrame = requestAnimationFrame(scrollAtEdge);
            };
            drag.scrollFrame = requestAnimationFrame(scrollAtEdge);
        }
    }

    function positionRow(x, y) {
        const lane = document.elementFromPoint(x, y)?.closest('[data-menu-lane]')?.querySelector('[data-menu-drop]');
        drag.lane?.removeAttribute('data-drop-target');
        drag.lane = lane || null;
        if (!lane || !board.contains(lane)) return;
        lane.dataset.dropTarget = '';
        const before = rowsIn(lane).find(row => {
            if (row === drag.row) return false;
            const rect = row.getBoundingClientRect();
            return y < rect.top + rect.height / 2;
        });
        moveRow(drag.row, lane, before || null);
    }

    function finishDrag(commit) {
        const current = drag;
        drag = null;
        current?.listeners.abort();
        if (!current?.ghost) return;
        if (board.hasPointerCapture(current.pointer)) board.releasePointerCapture(current.pointer);
        current.lane?.removeAttribute('data-drop-target');
        cancelAnimationFrame(current.scrollFrame);
        current.ghost.remove();
        current.lists.forEach(list => list.style.removeProperty('min-height'));
        delete current.row.dataset.dragging;
        if (commit && current.lane) commitLocation(current.row);
        else render();
    }

    function endPointer(event) {
        if (event.pointerId === drag?.pointer) finishDrag(event.type === 'pointerup');
    }

    function cancelWithEscape(event) {
        if (event.key === 'Escape' && drag?.ghost) {
            event.preventDefault();
            const category = drag.row.dataset.menuCategory;
            finishDrag(false);
            board.querySelector('[data-menu-category="' + category + '"] [data-menu-grip]').focus({preventScroll: true});
        }
    }

    add.addEventListener('click', () => {
        menu.groups.push({label: labels.newGroup, ids: []});
        automatic = false;
        render();
        board.querySelector('[data-menu-drop="' + (menu.groups.length - 1) + '"]').previousElementSibling.querySelector('input').select();
    });
    root.querySelector('[data-menu-reset]').addEventListener('click', () => {
        const parents = categories.filter(category => category.parent_id === null).map(category => Number(category.id));
        menu = {links: [], groups: [{label: '', ids: parents}], home_categories: []};
        automatic = true;
        render();
    });
    field.form.addEventListener('change', event => {
        if (event.target.name !== 'home_template') return;
        field.disabled = event.target.value !== 'album-grid';
        root.classList.toggle('hidden', field.disabled);
    });
    render();
})();
