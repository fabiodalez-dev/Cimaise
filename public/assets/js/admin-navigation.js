/* Keep plugin anchors and existing URLs intact when grouping the admin menu. */
(() => {
  if (window.AdminNavigation) return;
  let groups = [];
  let entries = [];
  let source;
  let heading;
  let tabs;
  let basePath = '';

  const normalize = path => path.replace(/\/+$/, '') || '/';
  const matches = (path, route) => {
    if (route.includes('#')) return path === route;
    const pathname = path.split('#')[0];
    return pathname === route || (route !== `${basePath}/admin` && pathname.startsWith(`${route}/`));
  };

  // Compatibility for bookmarks to the former logo section inside Settings,
  // both on load and when only the fragment changes on an open Settings page.
  function redirectLegacyBranding() {
    if (location.hash !== '#site-branding' || normalize(location.pathname) !== `${basePath}/admin/settings`) return false;
    location.replace(`${basePath}/admin/branding`);
    return true;
  }
  window.addEventListener('hashchange', redirectLegacyBranding);

  function init() {
    if (groups.length) return;
    const primary = document.getElementById('admin-primary-navigation');
    source = document.getElementById('admin-navigation-source');
    heading = document.getElementById('admin-section-title');
    tabs = document.getElementById('admin-section-tabs');
    if (!primary || !source || !heading || !tabs) return;
    basePath = normalize(primary.dataset.basePath || '') === '/' ? '' : normalize(primary.dataset.basePath);
    if (redirectLegacyBranding()) return;
    groups = Array.from(primary.querySelectorAll('[data-nav-group]')).map(link => ({
      id: link.dataset.navGroup,
      label: link.textContent.trim(),
      link,
      routes: JSON.parse(link.dataset.navRoutes).map(route => `${basePath}${route}`)
    }));
    entries = Array.from(source.querySelectorAll('a[href]')).map(link => {
      const url = new URL(link.href, location.href);
      const route = normalize(url.pathname) + url.hash;
      // Unknown plugin menus remain available under System; metadata hooks keep their section.
      const group = groups.find(item => item.routes.some(prefix => matches(route, prefix)))
        || groups.find(item => item.id === link.closest('[data-nav-fallback]')?.dataset.navFallback)
        || groups.find(item => item.id === 'system');
      link.classList.add('admin-section-tab');
      if (group.id === 'dashboard' || group.id === 'gallery') {
        const title = link.querySelector('.nav-title');
        const subtitle = link.querySelector('.nav-sub');
        if (title && subtitle) title.textContent = subtitle.textContent;
      }
      return { link, route, group };
    }).sort((a, b) => {
      const rank = item => {
        const index = item.group.routes.indexOf(item.route);
        return index < 0 ? item.group.routes.length : index;
      };
      return groups.indexOf(a.group) - groups.indexOf(b.group) || rank(a) - rank(b);
    });
    bindPanelControls();
    initLists();
    source.hidden = true;
    primary.hidden = false;
    document.getElementById('admin-section-navigation').hidden = false;
    update(location.href);
  }

  function bindPanelControls() {
    const collapse = document.getElementById('nav-collapse');
    if (collapse === null) return;
    const storageKey = 'cimaise-admin-compact-nav';
    const setCompact = compact => {
      document.body.classList.toggle('compact-nav', compact);
      collapse.setAttribute('aria-expanded', String(!compact));
    };
    try { setCompact(localStorage.getItem(storageKey) === '1'); } catch {}
    collapse.addEventListener('click', () => {
      const compact = !document.body.classList.contains('compact-nav');
      setCompact(compact);
      try { localStorage.setItem(storageKey, compact ? '1' : '0'); } catch {}
    });

    const dialog = document.getElementById('page-finder');
    const trigger = document.getElementById('nav-search');
    const input = dialog.querySelector('input');
    const list = dialog.querySelector('nav');
    const empty = dialog.querySelector('p');
    const fold = value => value.normalize('NFD').replace(/\p{M}/gu, '').toLowerCase();
    const results = entries.map(({link, group}) => {
      const title = link.querySelector('.nav-title')?.textContent || link.textContent.trim();
      const result = document.createElement('a');
      result.href = link.href;
      result.textContent = title;
      const section = document.createElement('small');
      section.textContent = group.label;
      result.append(section);
      result.addEventListener('click', event => {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        event.preventDefault();
        dialog.close();
        link.click();
      });
      list.append(result);
      return { result, text: fold(title + ' ' + group.label) };
    });
    function filter() {
      const query = fold(input.value.trim());
      for (const {result, text} of results) result.hidden = !text.includes(query);
      empty.hidden = !!list.querySelector('a:not([hidden])');
      list.scrollTop = 0;
    }
    function open() {
      input.value = '';
      filter();
      dialog.showModal();
      input.focus();
    }
    trigger.addEventListener('click', open);
    if (!/Mac|iPhone|iPad/.test(navigator.platform)) trigger.querySelector('kbd').textContent = 'Ctrl K';
    dialog.querySelector('button').addEventListener('click', () => dialog.close());
    dialog.addEventListener('click', event => {
      if (event.target === dialog) dialog.close();
    });
    document.addEventListener('keydown', event => {
      if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k' && !document.body.classList.contains('sidebar-open')) {
        event.preventDefault();
        if (dialog.open) dialog.close();
        else open();
      }
    });
    input.addEventListener('input', filter);
    dialog.addEventListener('keydown', event => {
      const links = Array.from(list.querySelectorAll('a:not([hidden])'));
      const index = links.indexOf(document.activeElement);
      if (event.key === 'Enter' && event.target === input) {
        event.preventDefault();
        links[0]?.click();
        return;
      }
      if (event.key !== 'ArrowDown' && event.key !== 'ArrowUp') return;
      event.preventDefault();
      const next = index + (event.key === 'ArrowDown' ? 1 : -1);
      (links[next] || input).focus();
    });
  }

  function update(href) {
    if (!groups.length) return;
    const url = new URL(href, location.href);
    const currentPath = normalize(url.pathname) + url.hash;
    const selected = entries.filter(item => matches(currentPath, item.route)).sort((a, b) => b.route.length - a.route.length)[0];
    const group = selected?.group || groups.find(item => item.id === 'system');
    heading.textContent = group.label;
    groups.forEach(item => {
      item.link.classList.toggle('active', item === group);
      if (item === group) item.link.setAttribute('aria-current', 'true');
      else item.link.removeAttribute('aria-current');
    });
    entries.forEach(item => {
      const parent = item.group === group ? tabs : source;
      if (item.link.parentElement !== parent) parent.appendChild(item.link);
      item.link.classList.toggle('active', item === selected);
      if (item === selected) item.link.setAttribute('aria-current', 'page');
      else item.link.removeAttribute('aria-current');
    });
    document.getElementById('admin-section-navigation').hidden = tabs.childElementCount < 2;
    if (selected) {
      const link = selected.link;
      const offset = link.offsetLeft - tabs.offsetLeft;
      if (offset < tabs.scrollLeft) tabs.scrollLeft = offset;
      else if (offset + link.offsetWidth > tabs.scrollLeft + tabs.clientWidth) tabs.scrollLeft = offset + link.offsetWidth - tabs.clientWidth;
    }
  }

  function initLists() {
    const page = document.getElementById('page-content');
    if (!page) return;
    for (const table of page.querySelectorAll('[data-responsive-list]')) {
      const titles = Array.from(table.querySelectorAll('thead th'), th => th.textContent.trim());
      for (const row of table.querySelectorAll('tbody tr')) {
        Array.from(row.cells).forEach((cell, index) => {
          if (cell.colSpan === 1) cell.dataset.label = titles[index] || '';
        });
      }
    }
    for (const label of page.querySelectorAll('.record-editor label:not([for]), .page-editor label:not([for])')) {
      if (label.querySelector('input,textarea,select')) continue;
      const next = label.nextElementSibling;
      const field = next?.matches('input,textarea,select') ? next : next?.querySelector('.form-input');
      if (field && field.name && !field.labels?.length) {
        field.id ||= 'record-' + field.name;
        label.htmlFor = field.id;
      }
    }
    for (const input of page.querySelectorAll('input[data-filter-items]')) {
      if (input.dataset.bound) continue;
      input.dataset.bound = '1';
      const empty = document.createElement('span');
      empty.setAttribute('role','status');
      empty.textContent = page.dataset.empty;
      empty.hidden = true;
      input.after(empty);
      const normalize = value => value.normalize('NFD').replace(/\p{M}/gu,'').toLowerCase().trim();
      input.addEventListener('input', () => {
        const query = normalize(input.value);
        let matches = 0;
        for (const item of page.querySelectorAll(input.dataset.filterItems)) {
          const match = normalize(item.textContent).includes(query);
          item.classList.toggle('list-excluded', !match);
          if (match) matches++;
        }
        empty.hidden = !query || matches > 0;
      });
    }
  }

  window.AdminNavigation = { init, update, initLists };
  // This deferred script needs no widget bundle; hydrate page tools as soon as the DOM is parsed.
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init, { once: true });
  else init();
})();
