// Keep the original controls as the source of submitted values and change events.
(() => {
  let serial = 0;
  const fields = new WeakMap();
  const nativeValue = Object.getOwnPropertyDescriptor(HTMLSelectElement.prototype, 'value');
  function enhance(select) {
    if (fields.has(select) || select.multiple) return;
    const input = document.createElement('input');
    const menu = document.createElement('div');
    menu.id = 'matches-' + ++serial;
    menu.className = 'choice-menu';
    menu.setAttribute('role', 'listbox');
    input.type = 'search';
    input.autocomplete = 'off';
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-controls', menu.id);
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-expanded', 'false');
    const label = select.labels?.[0];
    input.setAttribute('aria-label', select.getAttribute('aria-label') ||
      label?.firstChild?.textContent.trim() || select.id.replaceAll('-', ' ') || select.name);
    select.before(input);
    select.setAttribute('data-search-source', '');
    select.tabIndex = -1;
    let active = -1, entries = [];
    const sync = () => {
      input.className = select.className + ' choice-input';
      input.disabled = select.disabled;
      input.required = select.required;
      input.hidden = select.hidden;
      input.placeholder = select.dataset.prompt || select.querySelector('option[value=""]')?.text || 'Search…';
      input.value = select.value ? select.selectedOptions[0]?.text || '' : '';
      if (menu.isConnected) close();
    };
    function close() {
      menu.remove();
      window.removeEventListener('resize', position);
      window.removeEventListener('scroll', position, true);
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
      active = -1;
    }
    function position(e) {
      if (e?.target === menu) return;
      if (!input.isConnected) return close();
      if (!menu.isConnected) return;
      const r = input.getBoundingClientRect();
      const h = window.innerHeight, w = Math.min(innerWidth - 16, Math.max(230, r.width));
      const above = h - r.bottom < 200 && r.top > h - r.bottom;
      Object.assign(menu.style, { width: w + 'px', left: Math.max(8, Math.min(innerWidth - w - 8, r.left)) + 'px',
        top: above ? 'auto' : r.bottom + 4 + 'px', bottom: above ? h - r.top + 4 + 'px' : 'auto',
        maxHeight: Math.max(80, Math.min(320, (above ? r.top : h - r.bottom) - 12)) + 'px' });
    }
    function choose(index) {
      const entry = entries[index];
      if (!entry) return;
      close();
      if (entry.create) {
        sync();
        Workspace.createChoice(select, entry.query);
        return;
      }
      select.selectedIndex = entry.index;
      sync();
      select.dispatchEvent(new Event('input', { bubbles: true }));
      select.dispatchEvent(new Event('change', { bubbles: true }));
    }
    function show(query = '') {
      close();
      const q = query.trim().toLowerCase();
      const phone = /^[+()\d .-]+$/.test(q) && q.replace(/\D/g, '');
      entries = Array.from(select.options).filter(o => !o.disabled && !o.hidden && (o.value || !select.required) &&
        (o.text.toLowerCase().includes(q) || (phone && o.text.replace(/\D/g, '').includes(phone))));
      if (select.dataset.create) entries.unshift({create:true, query:query.trim(),
        text: '+ Create new ' + select.dataset.create + (q ? ' “' + query.trim() + '”' : '')});
      menu.replaceChildren();
      entries.forEach((entry, i) => {
        const item = document.createElement('div');
        item.id = menu.id + '-' + i;
        item.setAttribute('role', 'option');
        item.textContent = entry.text;
        if (entry.create) item.className = 'choice-create';
        item.onclick = () => choose(i);
        menu.append(item);
      });
      if (!entries.length) menu.textContent = 'No matches';
      (input.closest('dialog') || document.body).append(menu);
      input.setAttribute('aria-expanded', 'true');
      window.addEventListener('resize', position);
      window.addEventListener('scroll', position, true);
      position();
    }
    menu.onmousedown = e => e.preventDefault();
    input.onfocus = () => { input.select(); show(); };
    input.onclick = () => { if (!menu.isConnected) show(); };
    input.oninput = () => show(input.value);
    input.onblur = () => { close(); sync(); };
    input.onkeydown = e => {
      if (e.isComposing) return;
      if (e.key === 'Escape' && menu.isConnected) {
        e.preventDefault(); e.stopPropagation(); close(); sync();
      } else if (e.key === 'Enter' && menu.isConnected) {
        e.preventDefault();
        const match = entries.findIndex(o => !o.create);
        choose(active >= 0 ? active : Math.max(0, match));
      } else if (['ArrowDown','ArrowUp'].includes(e.key)) {
        e.preventDefault();
        if (!menu.isConnected) show();
        if (!entries.length) return;
        menu.children[active]?.removeAttribute('aria-selected');
        if (active < 0 && e.key === 'ArrowUp') active = 0;
        active = (active + (e.key === 'ArrowDown' ? 1 : -1) + entries.length) % entries.length;
        const item = menu.children[active];
        item.setAttribute('aria-selected', 'true');
        input.setAttribute('aria-activedescendant', item.id);
        item.scrollIntoView({block:'nearest'});
      }
    };
    // Existing forms set .value directly when restoring a record or resetting filters.
    Object.defineProperty(select, 'value', {
      get: nativeValue.get, set(value) { nativeValue.set.call(this, value); sync(); }
    });
    select.addEventListener('change', sync);
    select.addEventListener('invalid', e => { e.preventDefault(); input.focus(); input.reportValidity(); });
    fields.set(select, sync);
    sync();
  }
  document.querySelectorAll('select').forEach(enhance);
  new MutationObserver(records => {
    const changed = new Set();
    for (const record of records) {
      const select = record.target.closest?.('select');
      if (select) changed.add(select);
      for (const node of record.addedNodes) {
        if (node.nodeType !== 1) continue;
        if (node.matches('select')) enhance(node);
        else node.querySelectorAll('select').forEach(enhance);
      }
    }
    changed.forEach(s => fields.get(s)?.());
  }).observe(document.body, {subtree:true, childList:true, attributes:true, attributeFilter:['disabled','hidden','required','class','selected']});
  document.addEventListener('reset', e => queueMicrotask(() => e.target.querySelectorAll('select').forEach(s => fields.get(s)?.())));
})();
