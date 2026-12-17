const Workspace = {
  request: 0,
  titles: { contacts: 'Contacts', sales: 'Sales', invoices: 'Invoices', projects: 'Projects', employees: 'Employees' },

  can(section) {
    const role = App.currentUser?.role;
    const sales = !['referrer', 'partner'].includes(role) && App.hasModuleAccess('app_sales');
    const manager = ['admin', 'manager'].includes(role);
    const accounting = App.hasModuleAccess('app_accounting') && !['referrer', 'partner'].includes(role);
    if (section === 'projects') return sales || (!['referrer', 'partner'].includes(role) && App.hasModuleAccess('app_jobs'));
    if (section === 'invoices') return sales || (manager && accounting);
    if (section === 'employees') return manager && App.hasModuleAccess('app_dashboard');
    if (['accounting', 'purchases', 'expenses'].includes(section)) return accounting;
    return sales;
  },

  icon(name) {
    return `<svg viewBox="0 0 24 24" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="1.65" stroke-linecap="round" stroke-linejoin="round"><use href="#workspace-icon-${name}"/></svg>`;
  },

  button(label, action, style = 'secondary', icon = '') {
    return `<button type="button" class="ws-button ws-${style}" onclick="${action}">${icon ? this.icon(icon) : ''}${App.esc(label)}</button>`;
  },

  home() {
    if (App.currentUser) App.switchView('home');
  },

  renderHome() {
    const name = App.currentUser?.name;
    document.getElementById('workspace-greeting').textContent = name ? `Welcome, ${name}` : '';
    const search = document.getElementById('workspace-search');
    search.disabled = false;
    search.value = '';

    const quickActions = document.getElementById('workspace-quick-actions');
    quickActions.hidden = !this.can('sales');
    quickActions.querySelectorAll('button').forEach(button => { button.disabled = quickActions.hidden; });
    this.filterApps();
  },

  filterApps() {
    const query = document.getElementById('workspace-search').value.trim().toLowerCase();
    let available = 0;
    let matches = 0;
    for (const [id, selector, allowed] of [
      ['workspace-apps', '[data-home-section]', button => this.can(button.dataset.homeSection)],
      ['workspace-tools', '[data-home-module]', button => App.hasModuleAccess(button.dataset.homeModule)]
    ]) {
      const section = document.getElementById(id);
      let visible = 0;
      for (const button of section.querySelectorAll(selector)) {
        const permitted = allowed(button);
        button.disabled = !permitted;
        button.hidden = !permitted || !button.textContent.toLowerCase().includes(query);
        if (permitted) available++;
        if (!button.hidden) visible++;
      }
      section.hidden = visible === 0;
      matches += visible;
    }
    document.getElementById('workspace-search-bar').hidden = available === 0;
    document.getElementById('workspace-no-apps').hidden = available > 0;
    document.getElementById('workspace-no-matches').hidden = available === 0 || matches > 0;
  },

  async api(action, params = {}, payload = null) {
    const url = 'api/workspace.php?' + new URLSearchParams({ action, ...params });
    const response = await fetch(url, {
      method: payload === null ? 'GET' : 'POST',
      headers: App.getAuthHeaders(payload === null ? {} : { 'Content-Type': 'application/json' }),
      body: payload === null ? undefined : JSON.stringify(payload),
      cache: 'no-store'
    });
    const data = await response.json();
    if (!response.ok || !data.success) throw new Error(data.error || 'The request could not be completed.');
    return data;
  },

  get panel() {
    return document.getElementById('view-workspace');
  },

  current(ticket) {
    return this.request === ticket && !this.panel.classList.contains('hidden');
  },

  frame(title, content, actions = '', section = '') {
    const back = section ? `<button type="button" onclick="Workspace.open('${section}')">${this.titles[section]}</button>` : '';
    this.panel.innerHTML = `
      <nav class="ws-crumb" aria-label="Workspace navigation">
        <button type="button" onclick="Workspace.home()">All apps</button>
        ${back ? '<span aria-hidden="true">/</span>' + back : ''}
      </nav>
      <header class="ws-heading"><h1>${App.esc(title)}</h1><div class="ws-actions">${actions}</div></header>
      ${content}`;
  },

  async open(section, id = 0, contactId = 0, share = false) {
    const access = { contact: 'contacts', contact_edit: 'contacts', quote: 'sales', order: 'sales', order_edit: 'sales', invoice: 'invoices', project: 'projects' };
    if (!this.can(access[section] || section)) return;
    const ticket = ++this.request;
    if (['accounting', 'purchases', 'expenses'].includes(section)) {
      this.accounting(section);
      return;
    }
    const module = access[section] || section;
    const heading = this.titles[module];
    this.frame(heading, '<p class="ws-empty" role="status">Loading…</p>');
    App.switchView('workspace', ['sales', 'invoices', 'projects'].includes(module) ? module : '');
    try {
      let data;
      if (section === 'quote' || section === 'order_edit') {
        const [options, order] = await Promise.all([
          this.api('quote_options'),
          id ? this.api('order', { id }) : null
        ]);
        if (this.current(ticket)) this.quoteForm(options, order, contactId, section === 'order_edit');
      } else if (section === 'contact_edit') {
        data = id ? await this.api('contact', { id }) : {};
        if (this.current(ticket)) this.contactForm(data.record);
      } else {
        data = await this.api(section, id ? { id } : {});
        if (!this.current(ticket)) return;
        if (this.titles[section]) this.list(section, data.contacts || data.rows);
        else if (section === 'contact') this.contactDetail(data);
        else {
          this.documentDetail(section, data);
          if (share) this.panel.querySelector('#ws-send')?.click();
        }
      }
    } catch (error) {
      if (this.current(ticket)) this.frame(heading, `<p class="ws-empty" role="alert">${App.esc(error.message)}</p>`,
        this.button('Try again', `Workspace.open('${section}', ${Number(id)}, ${Number(contactId)})`));
    }
  },

  accounting(section) {
    const ledger = section !== 'accounting';
    document.getElementById('acc-filter-funding').value = section === 'purchases' ? 'product_purchase' : ledger ? 'operating_expense' : '';
    if (ledger) {
      document.getElementById('acc-filter-status').value = '';
      document.getElementById('acc-filter-type').value = '';
    }
    const recordKind = section === 'purchases' ? 'product_purchase' : 'expense';
    document.getElementById('exp-entry-kind').value = recordKind;
    App.onExpenseKindOrFundingChange();
    App.switchAccountingSubTab(ledger ? 'ledger' : 'pnl');
    App.switchView('accounting', section);
  },

  money(cents) {
    return 'KES ' + (Number(cents) / 100).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  },

  ref(prefix, id) {
    return prefix + '-' + String(id).padStart(5, '0');
  },

  status(value) {
    const labels = { draft: 'Draft quote', confirmed: 'Sales order', unpaid: 'Unpaid', partial: 'Part paid', paid: 'Paid', planned: 'Planned', in_progress: 'In progress', completed: 'Completed', personal: 'Personal', business: 'Business' };
    return `<span class="ws-status" data-status="${App.esc(value)}">${App.esc(labels[value] || value)}</span>`;
  },

  invoiceStatus(row) {
    if (Number(row.paid_cents) >= Number(row.total_cents)) return 'paid';
    return Number(row.paid_cents) ? 'partial' : 'unpaid';
  },

  orderRef(row) {
    return this.ref(row.status === 'draft' ? 'QUO' : 'SO', row.id);
  },

  row(name, meta, end, action) {
    const inner = `<span class="ws-row-main"><strong>${App.esc(name)}</strong>${meta ? `<span class="ws-row-meta">${App.esc(meta)}</span>` : ''}</span>
      <span class="ws-row-end">${end}${action ? '<svg class="ws-row-arrow" viewBox="0 0 24 24" aria-hidden="true"><path d="m9 6 6 6-6 6" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>' : ''}</span>`;
    return action ? `<button type="button" class="ws-row" onclick="${action}">${inner}</button>` : `<div class="ws-row">${inner}</div>`;
  },

  list(section, rows) {
    const createActions = {
      contacts: this.button('New contact', "Workspace.open('contact_edit')", 'primary'),
      sales: this.button('Vehicle bookings', "App.switchView('sales')") + this.button('New quote', "Workspace.open('quote')", 'primary'),
      employees: App.hasModuleAccess('app_admin') ? this.button('Manage users', "App.switchView('admin'); App.switchAdminSubTab('users')") : ''
    };
    const empty = { contacts: 'Create a contact to start a quote.', sales: 'Create your first quotation.', invoices: 'Confirmed sales orders appear here as invoices.', projects: 'Confirmed sales orders with services appear here as projects.', employees: 'No employees found.' };
    if (section === 'sales') {
      this.frame(this.titles.sales, this.salesList(rows), createActions.sales);
      return;
    }
    const list = rows.map(row => {
      const id = Number(row.id);
      switch (section) {
        case 'contacts':
          return this.row(row.name, [row.contact_person, row.email, row.phone].filter(Boolean).join(' · '),
            this.status(row.kind), `Workspace.open('contact', ${id})`);
        case 'invoices':
          return this.row(this.ref('INV', id), row.customer_name + ' · ' + row.issued_at.slice(0, 10),
            this.status(this.invoiceStatus(row)) + '<strong>' + this.money(row.total_cents) + '</strong>', `Workspace.open('invoice', ${id})`);
        case 'projects':
          return this.row(this.projectRef(row), row.customer_name, this.status(row.status), `Workspace.open('project', ${id})`);
        case 'employees':
          return this.row(row.name, [row.email, row.phone].filter(Boolean).join(' · '), this.status(row.role) + this.status(row.account_status || 'active'));
      }
    }).join('');
    this.frame(this.titles[section], list ? `
      <div class="ws-list-tools"><input type="search" enterkeyhint="search" aria-label="Search ${this.titles[section].toLowerCase()}" placeholder="Search ${this.titles[section].toLowerCase()}" oninput="Workspace.filter(this.value)"></div>
      <div class="ws-list">${list}</div><p id="ws-no-matches" class="ws-empty hidden" role="status">No matching records.</p>`
      : `<p class="ws-empty">${empty[section]}</p>`, createActions[section]);
  },

  salesList(orders) {
    const rows = orders.map(order => this.row(this.orderRef(order), order.customer_name,
      this.status(order.status) + '<strong>' + this.money(order.total_cents) + '</strong>',
      `Workspace.open('order', ${Number(order.id)})`)).join('');
    this.salesRows = orders;
    return `<section class="ws-sales-list">
      <div class="ws-sales-tools">
        <input type="search" aria-label="Search quotations and orders" placeholder="Search by reference or customer" oninput="Workspace.filterSales()">
        <div class="ws-actions" role="group" aria-label="Filter by status">
          ${[['all','All'],['draft','Draft quotes'],['confirmed','Sales orders']].map(([key,label]) =>
            `<button type="button" class="ws-button" data-filter="${key}" aria-pressed="${key === 'all'}" onclick="Workspace.filterSales(this)">${label}</button>`).join('')}
        </div>
      </div>
      <div class="ws-list">${rows}</div>
      <p class="ws-empty" ${rows ? 'hidden' : ''}>${rows ? 'No matching records.' : 'No quotations or sales orders yet.'}</p>
      <div class="ws-card ws-sales-totals" aria-live="polite">${this.salesTotals(orders)}</div>
    </section>`;
  },

  salesTotals(orders) {
    return [['draft', 'Quotations'], ['confirmed', 'Sales orders']].map(([status, label]) => {
      const matches = orders.filter(order => order.status === status);
      const total = matches.reduce((sum, order) => sum + Number(order.total_cents), 0);
      return `<div class="ws-total"><span>${label} (${matches.length})</span><strong>${this.money(total)}</strong></div>`;
    }).join('');
  },

  filterSales(button) {
    const list = this.panel.querySelector('.ws-sales-list');
    if (button) list.querySelectorAll('[data-filter]').forEach(item => item.setAttribute('aria-pressed', String(item === button)));
    const status = list.querySelector('[aria-pressed=true]').dataset.filter;
    const term = list.querySelector('input').value.trim().toLowerCase();
    const visible = [];
    list.querySelectorAll('.ws-row').forEach((row, index) => {
      const order = this.salesRows[index];
      row.hidden = (status !== 'all' && order.status !== status) || !row.textContent.toLowerCase().includes(term);
      if (!row.hidden) visible.push(order);
    });
    list.querySelector('.ws-empty').hidden = visible.length > 0;
    list.querySelector('.ws-sales-totals').innerHTML = this.salesTotals(visible);
  },

  filter(value) {
    const term = value.trim().toLowerCase();
    const rows = Array.from(this.panel.querySelectorAll('.ws-row'));
    rows.forEach(row => { row.hidden = !row.textContent.toLowerCase().includes(term); });
    document.getElementById('ws-no-matches').classList.toggle('hidden', rows.some(row => !row.hidden));
  },

  async submit(form, action, payload, onSuccess) {
    const button = form.querySelector('[type="submit"]');
    const feedback = form.querySelector('.ws-feedback');
    if (button.disabled) return;
    form.dataset.saving = 'true';
    button.disabled = true;
    feedback.textContent = '';
    const ticket = this.request;
    try {
      const result = await this.api(action, {}, payload);
      if (this.current(ticket)) onSuccess(result);
    } catch (error) {
      if (this.current(ticket)) feedback.textContent = error.message;
    } finally {
      delete form.dataset.saving;
      button.disabled = form.dataset.adding === 'true' && !form.querySelector('.ws-line');
    }
  },

  contactForm(record = {}, inline = false) {
    const id = Number(record.id || 0);
    const content = `
      <form class="ws-card ws-form" onsubmit="Workspace.saveContact(event, ${id})">
        <div class="ws-fields">
          <label>Contact type<select name="kind" onchange="this.form.querySelector('[data-contact-person]').hidden = this.value !== 'business'">
            <option value="personal">Personal</option><option value="business" ${record.kind === 'business' ? 'selected' : ''}>Business</option>
          </select></label>
          <label>Name<input name="name" required maxlength="150" value="${App.esc(record.name)}"></label>
          <label data-contact-person ${record.kind === 'business' ? '' : 'hidden'}>Contact person<input name="contact_person" maxlength="150" value="${App.esc(record.contact_person)}"></label>
          <label>Email<input type="email" name="email" maxlength="191" value="${App.esc(record.email)}"></label>
          <label>Phone<input type="tel" name="phone" maxlength="50" value="${App.esc(record.phone)}"></label>
          <label class="ws-field-wide">Address<textarea name="address" maxlength="500" rows="3">${App.esc(record.address)}</textarea></label>
        </div>
        <div class="ws-actions"><button type="submit" class="ws-button ws-primary">Save contact</button>
        ${this.button('Cancel', inline ? "this.closest('dialog').close()" : id ? `Workspace.open('contact', ${id})` : "Workspace.open('contacts')")}</div>
        <p class="ws-feedback" role="alert"></p>
      </form>`;
    if (!inline) return this.frame(id ? 'Edit contact' : 'New contact', content, '', 'contacts');
    const dialog = document.createElement('dialog');
    dialog.className = 'ws-dialog ws-contact-dialog';
    dialog.setAttribute('aria-label', 'New contact');
    dialog.innerHTML = '<h2>New contact</h2>' + content;
    dialog.onclose = () => dialog.remove();
    this.panel.append(dialog);
    dialog.showModal();
    dialog.querySelector(record.name ? '[name=phone]' : '[name=name]').focus();
  },

  saveContact(event, id) {
    event.preventDefault();
    const form = event.currentTarget;
    const contact = Object.fromEntries(new FormData(form));
    this.submit(form, 'save_contact', { id, ...contact }, result => {
      const dialog = form.closest('dialog');
      if (!dialog) return this.open('contact', result.id);
      const select = document.querySelector('#ws-quote-form [name=contact_id]');
      select.add(new Option(this.contactLabel(contact), result.id));
      select.value = result.id;
      dialog.close();
    });
  },

  contactLabel(contact) {
    return [contact.name, contact.kind === 'business' && contact.contact_person, contact.phone, contact.email,
      contact.kind].filter(Boolean).join(' · ');
  },

  createChoice(select, query) {
    if (select?.name === 'contact_id') {
      const field = /^[+\d ()-]{7,}$/.test(query) ? 'phone' : query.includes('@') ? 'email' : 'name';
      return this.contactForm({ [field]: query }, true);
    }
    const dialog = document.getElementById('ws-product-dialog');
    dialog.targetSelect = select;
    dialog.querySelector('form').reset();
    dialog.querySelector('[name=name]').value = query || '';
    dialog.querySelector('[type=submit]').textContent = select ? 'Create and select' : 'Create and add line';
    dialog.showModal();
  },

  details(fields) {
    return '<dl class="ws-details">' + fields.filter(([, value]) => value !== '' && value != null)
      .map(([label, value]) => `<div><dt>${label}</dt><dd>${App.esc(value)}</dd></div>`).join('') + '</dl>';
  },

  contactDetail({ record, orders }) {
    const id = Number(record.id);
    this.frame(record.name, `
      <div class="ws-card">${this.status(record.kind)}${this.details([
        ['Contact person', record.contact_person], ['Email', record.email], ['Phone', record.phone], ['Address', record.address]
      ])}</div>
      <h2 class="ws-group-title">Quotes &amp; sales orders</h2>
      ${this.salesList(orders)}`,
      this.button('Edit contact', `Workspace.open('contact_edit', ${id})`) +
      this.button('New quote', `Workspace.open('quote', 0, ${id})`, 'primary'), 'contacts');
  },

  quoteForm(options, order, contactId, adding = false) {
    const record = order?.record;
    if (record && (record.status !== (adding ? 'confirmed' : 'draft') || (adding && !order.unlocked))) {
      this.documentDetail('order', order);
      return;
    }
    this.products = options.products;
    const selected = Number(record?.contact_id || contactId);
    const contacts = options.contacts.map(contact =>
      `<option value="${Number(contact.id)}" ${Number(contact.id) === selected ? 'selected' : ''}>${App.esc(this.contactLabel(contact))}</option>`).join('');
    const existing = adding ? `<div class="ws-card"><h2>Current order lines</h2>
      ${this.details([['Customer', record.customer_name]])}
      <p class="ws-muted">Saving updates the invoice and locks this order again. New items create a follow-up project.</p></div>` : '';
    this.frame(record ? 'Edit ' + this.orderRef(record) : 'New quotation', `
      ${existing}
      <form id="ws-quote-form" class="ws-card ws-form" data-adding="${adding}" onsubmit="Workspace.saveQuote(event, ${Number(record?.id || 0)}, ${Number(record?.revision || 0)})">
        ${adding ? '' : `<label>Customer<select name="contact_id" data-create="contact" required><option value="">Type a name, phone or email…</option>${contacts}</select></label>`}
        <div class="ws-subhead"><h2>Order lines</h2><div class="ws-actions">
          ${this.button('Add line', 'Workspace.addLine()')}
          ${this.button('New product', "Workspace.createChoice()")}
        </div></div>
        <p id="ws-no-lines" class="ws-muted">${adding ? 'Use Add more on an existing item or add a new line.' : 'Add a product or service when you’re ready to price the quote.'}</p>
        <div id="ws-quote-lines"></div>
        <div class="ws-total"><span>${adding ? 'Order total' : 'Quote total'}</span><strong id="ws-quote-total"></strong></div>
        <div class="ws-actions ws-submit"><button type="submit" class="ws-button ws-primary">${adding ? 'Save and lock' : 'Save draft'}</button>
        ${adding ? '' : '<button type="submit" data-share class="ws-button">Save &amp; send via WhatsApp</button>'}
        ${this.button('Cancel', record ? `Workspace.open('order', ${Number(record.id)})` : "Workspace.open('sales')")}</div>
        <p class="ws-feedback" role="alert"></p>
      </form>
      <dialog class="ws-dialog" id="ws-product-dialog" aria-labelledby="ws-product-title">
        <form class="ws-form" onsubmit="Workspace.saveProduct(event)">
          <h2 id="ws-product-title">New product</h2>
          <label>Name<input name="name" required maxlength="150" placeholder="e.g. Marking Plastic Chair"></label>
          <label>Product type<select name="kind"><option value="service">Service</option><option value="goods">Goods</option></select></label>
          <label>Default unit price (KES)<input type="number" inputmode="decimal" name="price" required min="0" max="9999999.99" step="0.01" placeholder="0.00"></label>
          <div class="ws-actions"><button type="submit" class="ws-button ws-primary">Create and add line</button>
            ${this.button('Cancel', "document.getElementById('ws-product-dialog').close()")}</div>
          <p class="ws-feedback" role="alert"></p>
        </form>
      </dialog>`, '', 'sales');
    (order?.lines || []).forEach(line => this.addLine(line, true));
    this.updateQuoteTotal();
  },

  productOptions(selected = 0) {
    return '<option value="">Type to find a product…</option>' + this.products.map(product =>
      `<option value="${Number(product.id)}" ${Number(product.id) === Number(selected) ? 'selected' : ''}>${App.esc(product.name)} · ${product.kind === 'service' ? 'Service' : 'Goods'}</option>`).join('');
  },

  addLine(line = {}, loading = false) {
    const lines = document.getElementById('ws-quote-lines');
    const adding = lines.closest('form').dataset.adding === 'true';
    const existing = adding && line.id;
    if (!loading && lines.querySelectorAll('select[name=product_id]').length >= 100) {
      App.notify('You can add up to 100 lines at a time.', 'warning');
      return;
    }
    const price = line.price_cents != null ? (Number(line.price_cents) / 100).toFixed(2) : '';
    lines.insertAdjacentHTML('beforeend', `<div class="ws-line" oninput="Workspace.updateQuoteTotal()">
      ${existing ? `<div class="ws-item-name"><input type="hidden" name="line_id" value="${Number(line.id)}"><strong>${App.esc(line.name)}</strong>
        ${this.button('Add more', `Workspace.addLine({product_id:${Number(line.product_id)},price_cents:${Number(line.price_cents)}})`)}</div>`
        : '<label>Product or service<select name="product_id" data-create="product" onchange="Workspace.chooseProduct(this)" required>' + this.productOptions(line.product_id) + '</select></label>'}
      <label>${adding && !existing ? 'Quantity to add' : 'Quantity'}<input type="number" inputmode="decimal" name="quantity" min="0.001" max="999999.999" step="0.001" required value="${Number(line.quantity_units ?? 1000) / 1000}"></label>
      <label>Unit price (KES)<input type="number" inputmode="decimal" name="price" min="0" max="9999999.99" step="0.01" required value="${price}"></label>
      <div class="ws-line-total"><span>Subtotal</span><output></output></div>
      ${existing ? '' : `<button type="button" class="ws-remove" aria-label="Remove order line" title="Remove order line" onclick="this.closest('.ws-line').remove(); Workspace.updateQuoteTotal()">×</button>`}
    </div>`);
    if (!loading) this.updateQuoteTotal();
  },

  chooseProduct(select) {
    const product = this.products.find(item => Number(item.id) === Number(select.value));
    select.closest('.ws-line').querySelector('[name=price]').value = product ? (Number(product.price_cents) / 100).toFixed(2) : '';
    this.updateQuoteTotal();
  },

  updateQuoteTotal() {
    const lines = this.panel.querySelectorAll('.ws-line');
    const form = document.getElementById('ws-quote-form');
    const share = form.querySelector('[data-share]');
    if (share) share.disabled = !lines.length;
    if (form.dataset.adding === 'true') {
      form.querySelector('[type=submit]').disabled = form.dataset.saving === 'true' || !lines.length;
    }
    document.getElementById('ws-no-lines').classList.toggle('hidden', lines.length > 0);
    let total = 0;
    lines.forEach(line => {
      const quantity = line.querySelector('[name=quantity]');
      const price = line.querySelector('[name=price]');
      const subtotal = quantity.validity.valid && price.validity.valid ?
        Number((BigInt(Math.round(Number(quantity.value) * 1000)) * BigInt(Math.round(Number(price.value) * 100)) + 500n) / 1000n) : 0;
      total += subtotal;
      line.querySelector('output').textContent = this.money(subtotal);
    });
    document.getElementById('ws-quote-total').textContent = this.money(total);
  },

  saveProduct(event) {
    event.preventDefault();
    const form = event.currentTarget;
    this.submit(form, 'create_product', Object.fromEntries(new FormData(form)), ({ product }) => {
      this.products.push(product);
      this.products.sort((a, b) => a.name.localeCompare(b.name));
      this.panel.querySelectorAll('.ws-line select').forEach(select => {
        select.innerHTML = this.productOptions(select.value);
      });
      const target = form.closest('dialog').targetSelect;
      if (target) {
        target.value = product.id;
        this.chooseProduct(target);
      } else this.addLine({ product_id: product.id, price_cents: product.price_cents });
      form.closest('dialog').close();
      form.reset();
    });
  },

  saveQuote(event, id, revision) {
    event.preventDefault();
    const form = event.currentTarget;
    const lines = Array.from(form.querySelectorAll('.ws-line'), line =>
      Object.fromEntries(Array.from(line.querySelectorAll('select, input[name]'), input => [input.name, input.value])));
    if (form.dataset.adding === 'true') {
      this.submit(form, 'add_order_lines', { id, revision, lines: lines.filter(line => !line.line_id), edits: lines.filter(line => line.line_id) }, result => {
        App.notify(result.project_number ? `Project ${result.project_number} created. Order locked.` : 'Order updated and locked.', 'success');
        this.open('order', result.id);
      });
      return;
    }
    const share = event.submitter?.hasAttribute('data-share');
    this.submit(form, 'save_quote', { id, revision, contact_id: form.elements.contact_id.value, lines },
      result => this.open('order', result.id, 0, share));
  },

  projectRef(project) {
    return `Project ${Number(project.project_number)} · ${this.ref('PRJ', project.id)}`;
  },

  orderItems(lines, project) {
    if (!lines.length) return '<p class="ws-empty">No order lines have been added.</p>';
    return `<ul class="ws-items" role="list">
      ${lines.map(line => `<li class="ws-item">
        <div class="ws-item-name"><strong>${App.esc(line.name)}</strong>
        <span class="ws-row-meta">${line.kind === 'service' ? 'Service' : 'Goods'}${line.project_number ? ` · Project ${Number(line.project_number)}` : ''}</span>
        </div>
        ${this.details([
          ['Quantity', Number(line.quantity_units) / 1000],
          ...(!project ? [['Unit price', this.money(line.price_cents)], ['Subtotal', this.money(line.subtotal_cents)]] : [])
        ])}
      </li>`).join('')}
      </ul>`;
  },

  documentDetail(section, data) {
    const { record, lines } = data;
    const project = section === 'project';
    const invoice = section === 'invoice';
    const draft = section === 'order' && record.status === 'draft';
    const id = Number(invoice ? record.invoice_id : record.id);
    const linked = [];
    if (section !== 'order' && (project ? record.order_id : data.can_see_order)) {
      const orderId = Number(project ? record.order_id : record.id);
      linked.push(this.button('Sales order · ' + this.ref('SO', orderId), `Workspace.open('order', ${orderId})`, 'secondary', 'sales'));
    }
    if (!invoice && record.invoice_id) {
      linked.push(this.button('Invoice · ' + this.ref('INV', record.invoice_id), `Workspace.open('invoice', ${Number(record.invoice_id)})`, 'secondary', 'invoices'));
    }
    for (const linkedProject of data.projects || []) {
      linked.push(this.button(this.projectRef(linkedProject), `Workspace.open('project', ${Number(linkedProject.id)})`, 'secondary', 'projects'));
    }
    if (section === 'order') {
      linked.push(this.button('Contact', `Workspace.open('contact', ${Number(record.contact_id)})`, 'secondary', 'contacts'));
    }
    const title = invoice ? this.ref('INV', id) : project ? this.projectRef(record) : this.orderRef(record);
    const customer = data.billing || {};
    const summary = this.details([
      ['Customer', record.customer_name],
      ['Email', customer.email], ['Phone', customer.phone], ['Billing address', customer.address],
      ['Issued', invoice ? record.issued_at?.slice(0, 10) : '']
    ]);
    const balance = Number(record.total_cents) - Number(record.paid_cents);
    const confirmed = section === 'order' && record.status === 'confirmed';
    const actions = draft || (confirmed && data.unlocked)
      ? this.button(draft ? 'Edit quote' : 'Edit sales order', `Workspace.open('${draft ? 'quote' : 'order_edit'}', ${id})`, 'primary') : '';
    const lock = confirmed ? `<div class="ws-subhead ws-lock">
      <span>${data.unlocked ? 'Unlocked for one save' : 'Locked · Only an admin can unlock this order'}</span>
      ${data.can_manage_lock && App.currentUser?.role === 'admin' ? `<form class="ws-form" onsubmit="Workspace.changeLock(event, ${id}, ${Number(record.revision)}, ${!data.unlocked})">
        <button type="submit" class="ws-button ${data.unlocked ? '' : 'ws-primary'}">${data.unlocked ? 'Lock sales order' : 'Unlock sales order'}</button>
        <p class="ws-feedback" role="alert"></p></form>` : ''}
    </div>` : '';
    this.frame(title, `
      <div class="ws-card">
        <div class="ws-subhead"><h2>${invoice ? 'Customer invoice' : project ? (Number(record.project_number) === 1 ? 'Service project' : 'Follow-up project') : draft ? 'Quotation' : 'Sales order'}</h2>
          ${this.status(invoice ? this.invoiceStatus(record) : record.status)}</div>
        ${summary}
        ${lock}
        ${linked.length ? '<div class="ws-linked" aria-label="Linked records">' + linked.join('') + '</div>' : ''}
      </div>
      <div class="ws-card">
        <h2>${project ? 'Project items' : 'Order lines'}</h2>
        ${this.orderItems(lines, project)}
        ${project ? '' : `<div class="ws-total"><span>Total</span><strong>${this.money(record.total_cents)}</strong></div>`}
        ${invoice ? `<div class="ws-total ws-balance"><span>Balance due</span><strong>${this.money(balance)}</strong></div>` : ''}
        ${draft && lines.length ? `<form class="ws-form" onsubmit="Workspace.confirmQuote(event, ${id}, ${Number(record.revision)})">
          <div><button type="submit" class="ws-button ws-primary">Confirm sales order</button></div><p class="ws-feedback" role="alert"></p></form>` : ''}
      </div>
      ${project && record.can_update ? this.projectForm(id, record.status) : ''}
      ${invoice ? this.paymentsPanel(id, data.payments, data.can_record_payment, balance) : ''}`,
      actions + ((invoice || draft) && lines.length ? '<button type="button" class="ws-button ws-primary" id="ws-send">Send via WhatsApp</button>' : ''),
      invoice ? 'invoices' : project ? 'projects' : 'sales');
    const send = document.getElementById('ws-send');
    if (send) send.onclick = () => SalesShare.open({
      type: invoice ? 'Invoice' : 'Quotation', ref: title, name: record.customer_name, business: data.business,
      phone: customer.phone, address: customer.address, date: invoice ? record.issued_at : record.created_at,
      lines, total: record.total_cents, paid: invoice ? record.paid_cents : null
    });
  },

  changeLock(event, id, revision, unlock) {
    event.preventDefault();
    this.submit(event.currentTarget, unlock ? 'unlock_order' : 'lock_order', { id, revision },
      () => this.open('order', id));
  },

  confirmQuote(event, id, revision) {
    event.preventDefault();
    this.submit(event.currentTarget, 'confirm_quote', { id, revision }, () => {
      App.notify('Sales order confirmed.', 'success');
      this.open('order', id);
    });
  },

  projectForm(id, selected) {
    const statuses = { planned: 'Planned', in_progress: 'In progress', completed: 'Completed' };
    return `<form class="ws-card ws-form" onsubmit="Workspace.updateProject(event, ${id})">
      <label>Project status<select name="status">${Object.entries(statuses).map(([value, title]) =>
        `<option value="${value}" ${value === selected ? 'selected' : ''}>${title}</option>`).join('')}</select></label>
      <div><button type="submit" class="ws-button ws-primary">Update status</button></div><p class="ws-feedback" role="alert"></p>
    </form>`;
  },

  updateProject(event, id) {
    event.preventDefault();
    this.submit(event.currentTarget, 'update_project', { id, status: event.currentTarget.elements.status.value },
      () => this.open('project', id));
  },

  paymentsPanel(id, payments, canRecord, balance) {
    return `<div class="ws-card"><h2>Payments</h2>
      ${payments.length ? '<div class="ws-list">' + payments.map(payment => this.row(payment.method,
        payment.paid_at.slice(0, 10) + ' · ' + payment.reference, '<strong>' + this.money(payment.amount_cents) + '</strong>')).join('') + '</div>'
        : '<p class="ws-muted">No payments recorded.</p>'}
      ${canRecord && balance > 0 ? `<form class="ws-form" onsubmit="Workspace.recordPayment(event, ${id})">
        <div class="ws-fields">
          <label>Payment amount (KES)<input type="number" inputmode="decimal" name="amount" required min="0.01" max="${Math.min(balance, 999999999) / 100}" step="0.01"></label>
          <label>Method<select name="method"><option>Cash</option><option>M-Pesa</option><option>Bank</option><option>Other</option></select></label>
          <label>Payment reference<input name="reference" required maxlength="100"></label>
        </div>
        <div><button type="submit" class="ws-button ws-primary">Record payment</button></div><p class="ws-feedback" role="alert"></p>
      </form>` : ''}
    </div>`;
  },

  recordPayment(event, id) {
    event.preventDefault();
    this.submit(event.currentTarget, 'record_payment', { id, ...Object.fromEntries(new FormData(event.currentTarget)) },
      () => this.open('invoice', id));
  }
};
