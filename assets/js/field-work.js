// Additional workspace views share the sales navigation, forms and permission checks.
Object.assign(Workspace, {
  async expenseView(section, id, ticket) {
    const data = await this.api('expenses');
    if (!this.current(ticket)) return;
    const row = data.rows.find(r => Number(r.id) === id);
    if (id && !row) throw Error('Expense not found.');
    const unlocked = data.global_unlock || row?.unlocked_by;
    const edit = data.can_approve && unlocked && row?.status !== 'cancelled';
    if (section === 'expense_edit' && (!id || edit)) return this.expenseForm(data, row);
    if (row) {
      const cancelled = row.status === 'cancelled';
      const canCancel = row.status !== 'approved' || edit;
      const actions = edit ? this.button('Edit expense', `Workspace.open('expense_edit', ${id})`, 'primary') : '';
      const control = (action, text, extra = '') => `<form class="ws-form" onsubmit="Workspace.expenseAction(event, '${action}', ${id})">
        ${extra}<div><button type="submit" class="ws-button">${text}</button></div><p class="ws-feedback" role="alert"></p></form>`;
      this.frame(row.expense_ref, `<section class="ws-card">
        <div class="ws-subhead"><h2>${App.esc(row.expense_type_name)}</h2>${this.status(row.status)}</div>
        <div class="ws-total"><span>Amount used</span><strong>${this.money(Math.round(row.amount*100))}</strong></div>
        ${Number(row.transaction_cost || 0) > 0 ? `<div class="ws-total"><span>M-Pesa transaction charge</span><strong>${this.money(Math.round(row.transaction_cost*100))}</strong></div>
        <div class="ws-total ws-balance"><span>Total outflow</span><strong>${this.money(Math.round((Number(row.amount)+Number(row.transaction_cost))*100))}</strong></div>` : ''}
        ${this.details([['Date',row.expense_date],['Payee',row.vendor_payee],['Payment method',row.payment_method],
          ['Reference',row.reference_no],['M-Pesa message',row.mpesa_message],['Paid by',row.paid_by_staff_name || 'Company'],['Recorded by',row.recorded_by_name],
          ['Description',row.description],['Reimbursement',row.paid_by_type === 'staff_reimburse' ? row.reimbursement_status : '']])}
        ${!cancelled && data.can_approve ? `<div class="ws-subhead ws-lock"><span>${data.global_unlock ? 'Financial records unlocked in Accounting' : unlocked ? 'Unlocked for one change' : 'Locked · Admin unlock required for editing'}</span>
          ${data.admin && !data.global_unlock ? control(unlocked ? 'lock_expense' : 'unlock_expense', unlocked ? 'Lock expense' : 'Unlock expense') : ''}</div>` : ''}
        ${data.can_approve && row.status === 'pending' ? `<div class="ws-actions">${['approved','rejected'].map(status =>
          control('update_expense_status',status === 'approved' ? 'Approve' : 'Reject',`<input type="hidden" name="status" value="${status}">`)).join('')}</div>` : ''}
        ${cancelled ? control('restore_expense','Restore to pending') : canCancel ? `<details class="ws-transfer"><summary>Cancel expense</summary>
          ${control('cancel_expense','Confirm cancellation','<label>Reason<input name="reason" required maxlength="500"></label>')}</details>` : ''}
        </section>`, actions, 'expenses');
      return;
    }
    this.expenseRows = data.rows;
    this.frame('Expenses', `<div class="ws-sales-tools">
      <input type="search" placeholder="Search expenses" aria-label="Search expenses" oninput="Workspace.filterExpenses()">
      <div class="ws-actions">${['all','pending','approved','rejected','cancelled'].map(status =>
        `<button type="button" class="ws-button" aria-pressed="${status === 'all'}" data-expense="${status}" onclick="Workspace.filterExpenses(this)">${status[0].toUpperCase()+status.slice(1)}</button>`).join('')}</div></div>
      <div class="ws-list" id="ws-expenses"></div><div id="ws-expense-total" class="ws-card ws-total" aria-live="polite"></div>`,
      this.button('Accounting', "Workspace.open('accounting')") +
      (this.can('funds') ? this.button('Cash planning', "Workspace.open('funds')") : '') +
      (this.can('plans') ? this.button('Field plans', "Workspace.open('plans')") : '') +
      this.button('New expense', "Workspace.open('expense_edit')", 'primary'));
    this.filterExpenses();
  },

  filterExpenses(button) {
    if (button) this.panel.querySelectorAll('[data-expense]').forEach(b => b.setAttribute('aria-pressed', String(b === button)));
    const status = this.panel.querySelector('[data-expense][aria-pressed=true]').dataset.expense;
    const term = this.panel.querySelector('.ws-sales-tools input').value.trim().toLowerCase();
    const rows = this.expenseRows.filter(r => (status === 'all' || r.status === status) &&
      [r.expense_ref,r.expense_type_name,r.vendor_payee,r.recorded_by_name,r.description,r.reference_no,r.expense_date].join(' ').toLowerCase().includes(term));
    document.getElementById('ws-expenses').innerHTML = rows.map(r => this.row(r.expense_type_name,
      [r.expense_ref,r.expense_date,r.vendor_payee || r.description].filter(Boolean).join(' · '),
      this.status(r.status) + '<strong>' + this.money(Math.round(r.amount*100)) + '</strong>', `Workspace.open('expense', ${Number(r.id)})`)).join('') ||
      '<p class="ws-empty">No matching expenses.</p>';
    const approved = rows.reduce((sum,r) => sum + (r.status === 'approved' ? Math.round(r.amount*100) : 0),0);
    document.getElementById('ws-expense-total').innerHTML = `<span>${rows.length} expenses · Approved total</span><strong>${this.money(approved)}</strong>`;
  },

  expenseForm(data, row = {}) {
    const id = Number(row.id || 0);
    const options = (pairs, selected) => pairs.map(([value,label]) =>
      `<option value="${App.esc(value)}" ${String(value) === String(selected) ? 'selected' : ''}>${App.esc(label)}</option>`).join('');
    const methods = [['mpesa','M-Pesa'],['cash','Cash'],['bank','Bank'],['card','Card'],['other','Other']];
    if (row.payment_method && !methods.some(m => m[0] === row.payment_method)) methods.push([row.payment_method,row.payment_method]);
    this.frame(id ? 'Edit ' + row.expense_ref : 'New expense', `<form class="ws-form ws-card" onsubmit="Workspace.expenseAction(event,'${id ? 'update_expense' : 'create_expense'}',${id})">
      <div class="ws-fields">
        <label class="ws-field-wide">M-Pesa confirmation message<textarea name="mpesa_message" rows="2" oninput="Workspace.parseMpesaIntoForm(this)" placeholder="Paste full M-Pesa SMS to auto-fill amount, charge, code &amp; payee">${App.esc(row.mpesa_message)}</textarea></label>
        <label>Expense type<select name="expense_type_id" required><option value="">Find a type…</option>${options(data.types.filter(t=>Number(t.is_active) || t.id == row.expense_type_id).map(t=>[t.id,t.name]),row.expense_type_id)}</select></label>
        <label>Date<input name="expense_date" type="date" required value="${App.esc(row.expense_date || data.today)}"></label>
        <label>Amount used (KES)<input type="number" name="amount" required step="0.01" min="0.01" max="9999999999.99" value="${App.esc(row.amount)}"></label>
        <label>Transaction charge (KES)<input type="number" name="transaction_cost" step="0.01" min="0" value="${App.esc(row.transaction_cost ?? 0)}"></label>
        <label>Vendor or payee<input name="vendor_payee" maxlength="150" value="${App.esc(row.vendor_payee)}"></label>
        <label>Method<select name="payment_method">${options(methods,row.payment_method || 'mpesa')}</select></label>
        <label>Reference<input name="reference_no" maxlength="100" value="${App.esc(row.reference_no)}"></label>
        <label>Paid by<select name="paid_by_type" onchange="Workspace.expensePayer(this)">${options([['company','Company'],['staff_reimburse','Staff · Reimburse'],['staff_capital','Staff · Capital contribution']],row.paid_by_type)}</select></label>
        ${data.can_approve ? `<label data-payer>Employee<select name="paid_by_staff_id"><option value="">Current employee</option>${options(data.staff.map(u=>[u.id,u.name]),row.paid_by_staff_id)}</select></label>` : ''}
        <label class="ws-field-wide">Description<textarea name="description" rows="3">${App.esc(row.description)}</textarea></label>
        ${id ? '<label class="ws-field-wide">Reason for edit<input required name="edit_reason" maxlength="500"></label>' : ''}
      </div><div class="ws-actions"><button class="ws-button ws-primary" type="submit">${id ? 'Save changes' : data.can_approve ? 'Save expense' : 'Submit claim'}</button>
      ${this.button('Cancel',id ? `Workspace.open('expense', ${id})` : "Workspace.open('expenses')")}</div><p class="ws-feedback" role="alert"></p></form>`, '', 'expenses');
    this.expensePayer(this.panel.querySelector('[name=paid_by_type]'));
  },

  expensePayer(select) {
    const label = select.form.querySelector('[data-payer]');
    if (!label) return;
    label.hidden = select.value === 'company';
    label.querySelector('select').disabled = label.hidden;
  },

  expenseAction(event, action, id) {
    event.preventDefault();
    const form = event.currentTarget;
    this.submit(form, action, {id, ...Object.fromEntries(new FormData(form))}, result => this.open('expense', id || Number(result.id)));
  },

  cancellation(record, invoice) {
    const id = Number(invoice ? record.invoice_id : record.id);
    const type = invoice ? 'invoice' : 'sales order';
    return `<details class="ws-card ws-danger"><summary>Cancel ${type}</summary>
      <form class="ws-form" onsubmit="Workspace.cancelDocument(event, ${invoice}, ${id}, ${Number(record.revision)}, ${Number(record.paid_cents || 0)})">
        <p>${invoice ? 'This voids the invoice and stops future payments. The order stays in place.' : 'This cancels the order, its active invoice and unfinished projects.'}
        Payment history stays on file. No money is refunded.</p>
        <label>Cancellation reason<input name="reason" maxlength="500" required></label>
        <div><button class="ws-button" type="submit">Confirm cancellation</button></div><p class="ws-feedback" role="alert"></p>
      </form></details>`;
  },

  cancelDocument(event, invoice, id, revision, paid_cents) {
    event.preventDefault();
    const form = event.currentTarget;
    this.submit(form, invoice ? 'cancel_invoice' : 'cancel_order',
      {id, revision, paid_cents, reason:form.elements.reason.value}, () => this.open(invoice ? 'invoice' : 'order',id));
  },
  healthOptions(current, optional = false) {
    const values = [['healthy','Healthy'],['service_due','Needs service'],['faulty','Faulty']];
    if (optional) values.push(['not_used','No machine used']);
    return values.map(([k,label]) => `<option value="${k}" ${current === k ? 'selected' : ''}>${label}</option>`).join('');
  },

  machinesPanel(machines, installers) {
    const form = m => `<form class="ws-form" onsubmit="Workspace.saveMachine(event,${Number(m.id || 0)},${Number(m.version || 0)})">
      <div class="ws-fields">
        ${m.id ? '' : '<label>Machine name<input name="name" required maxlength="150"></label><label>Serial or asset number<input name="serial_no" required maxlength="100"></label>'}
        <label>Assigned installer<select name="installer_id"><option value="0">Storeroom</option>${installers.map(u =>
          `<option value="${Number(u.id)}" ${u.id == m.installer_id ? 'selected' : ''}>${App.esc(u.name)} #${Number(u.id)}</option>`).join('')}</select></label>
        <label>Health<select name="health">${this.healthOptions(m.health)}</select></label>
      </div><div><button class="ws-button ws-primary" type="submit">${m.id ? 'Save assignment and health' : 'Add machine'}</button></div><p class="ws-feedback" role="alert"></p></form>`;
    return `<section class="ws-card"><h2>Machines (${machines.length})</h2>
      <details class="ws-transfer"><summary>+ Add machine</summary>${form({})}</details>
      ${machines.map(m => `<details class="ws-transfer"><summary>${App.esc(m.name)} · ${App.esc(m.serial_no)} · ${App.esc(m.installer || 'Storeroom')} ${this.status(m.health)}</summary>${form(m)}</details>`).join('')}
      </section><h2 class="ws-group-title">Tracked goods</h2>`;
  },

  saveMachine(event, id, version) {
    event.preventDefault();
    const form = event.currentTarget;
    this.submit(form, 'save_machine', {id, version, ...Object.fromEntries(new FormData(form))}, () => this.open('stock'));
  },

  projectPanel(record, work) {
    const id = Number(record.id), version = Number(work.version);
    const active = work.can_work && !['completed','cancelled'].includes(record.status);
    const events = {planned:['accept'],accepted:['start','backorder'],in_progress:['pause','stop','backorder','finish'],
      paused:['resume','stop','backorder','finish'], stopped:['start','backorder','finish'],backorder:['resume'],finished:['done']};
    const labels = {accept:'Accept',start:'Start',pause:'Pause',resume:'Resume',stop:'Stop',finish:'Finish',backorder:'Backorder',done:'Mark as done',before:'Before photo',after:'After photo'};
    const buttons = events[record.status] || [];
    const machine = !work.machine_id && work.machines.length && buttons.some(k=>['start','resume','finish'].includes(k))
      ? `<label>Assigned machine<select name="machine_id"><option value="0">No machine selected</option>${work.machines.map(m =>
        `<option value="${Number(m.id)}">${App.esc(m.name)} · ${App.esc(m.serial_no)}</option>`).join('')}</select></label>` : '';
    const stages = ['before','after'].map(stage => `<section><h2>${stage === 'before' ? 'Before' : 'After'}</h2>
      <div class="ws-pictures">${work.photos.filter(p=>p.stage === stage).map(p =>
        `<figure><img alt="${stage} project photo" data-photo="${Number(p.id)}"><figcaption>${App.esc(p.taken_at)}</figcaption></figure>`).join('')}</div>
      ${active && work.installer_id ? `<label class="ws-button ws-camera">Take ${stage} photo<input type="file" accept="image/*" capture="environment"
        onchange="Workspace.takePhoto(this, ${id}, ${version}, '${stage}')"></label>` : ''}</section>`).join('');
    return `<section class="ws-card"><h2>Installation</h2>
      ${this.details([['Installer',work.installer || 'Available to accept'],['Order confirmed',record.confirmed_at],
        ['Machine',work.machine && work.machine + ' · ' + work.serial_no],['Final health',work.machine_health?.replaceAll('_',' ')]])}
      ${active ? `<form class="ws-form" onsubmit="Workspace.projectAction(event,${id},${version})">
        ${machine}
        ${buttons.includes('finish') ? `<label>Machine health at finish<select name="health"><option value="">Choose when finishing</option>${this.healthOptions('',!work.machine_id)}</select></label>` : ''}
        <label>Work notes<textarea rows="2" name="notes" maxlength="470" placeholder="For a backorder, describe what is outstanding"></textarea></label>
        <div class="ws-actions">${buttons.map((key,i)=>`<button type="submit" value="${key}" class="ws-button ${!i || key === 'finish' ? 'ws-primary' : ''}">${labels[key]}</button>`).join('')}</div>
        <p class="ws-feedback" role="alert"></p></form>` : ''}</section>
      <section class="ws-card"><div class="ws-fields">${stages}</div><p class="ws-feedback" role="alert" id="ws-photo-feedback"></p></section>
      <section class="ws-card"><h2>Activity · Nairobi time</h2>${work.events.length ? work.events.slice().reverse().map(e =>
        this.row(labels[e.event_name] || e.event_name,[e.name,e.notes].filter(Boolean).join(' · '),App.esc(e.happened_at))).join('') : '<p class="ws-muted">No activity recorded yet.</p>'}</section>`;
  },

  projectAction(event,id,version) {
    event.preventDefault();
    const form = event.currentTarget;
    this.submit(form,'update_project',{id,version,event:event.submitter.value,...Object.fromEntries(new FormData(form))},()=>this.open('project',id));
  },

  async loadPhotos() {
    for (const img of this.panel.querySelectorAll('[data-photo]')) {
      if (!img.isConnected) return;
      try { img.src = 'data:image/jpeg;base64,' + (await this.api('project_photo',{id:img.dataset.photo})).jpeg; }
      catch { img.alt = 'Photo unavailable. Reopen the project to retry.'; }
    }
  },

  async takePhoto(input,id,version,stage) {
    const file = input.files[0];
    if (!file) return;
    const ticket = this.request;
    const feedback = document.getElementById('ws-photo-feedback');
    feedback.textContent = 'Saving photo…';
    input.disabled = true;
    try {
      const photo = new Image();
      const url = URL.createObjectURL(file);
      try { photo.src = url; await photo.decode(); } finally { URL.revokeObjectURL(url); }
      const scale = Math.min(1,1440 / Math.max(photo.width,photo.height));
      const canvas = document.createElement('canvas');
      canvas.width = Math.round(photo.width*scale);
      canvas.height = Math.round(photo.height*scale);
      canvas.getContext('2d').drawImage(photo,0,0,canvas.width,canvas.height);
      const jpeg = canvas.toDataURL('image/jpeg',.78).split(',')[1];
      await this.api('update_project',{}, {id,version,event:stage,jpeg});
      if (this.current(ticket)) this.open('project',id);
    } catch (error) {
      feedback.textContent = error.message || 'Unable to save photo.';
      input.value = '';
      input.disabled = false;
    }
  }
});
