Object.assign(Workspace, {
  staffRoles: {marketer:'Marketer', sales:'Sales', installer:'Installer', technician:'Technician', marketer_installer:'Marketer & installer', manager:'Manager', admin:'Administrator'},

  employeeView(data, edit) {
    const person = data.record || {};
    const id = Number(person.id || 0);
    const self = id > 0 && id === Number(App.currentUser?.id || 0);
    const protectedUser = self || person.root;
    const archived = person.account_status === 'suspended';
    const role = person.role || 'marketer';
    const modules = person.modules || data.defaults[role];
    if (edit && data.can_manage) {
      this.staffDefaults = data.defaults;
      this.frame(id ? 'Edit employee' : 'New employee', `<form class="ws-card ws-form" onsubmit="Workspace.saveEmployee(event, ${id})">
        <h2>Employee and sign-in account</h2>
        <div class="ws-fields">
          <label>Full name<input required name="name" maxlength="150" value="${App.esc(person.name)}"></label>
          <label>Phone<input type="tel" name="phone" maxlength="50" value="${App.esc(person.phone)}"></label>
          <label>Sign-in email<input required type="email" name="email" maxlength="191" ${person.root ? 'readonly' : ''} value="${App.esc(person.email)}"></label>
          <label>Role<select name="role" ${protectedUser ? 'disabled' : ''} onchange="Workspace.applyStaffRole(this)">
          ${Object.entries(this.staffRoles).map(([k,label])=>`<option value="${k}" ${k===role?'selected':''}>${App.esc(label)}</option>`).join('')}</select></label>
          ${id ? '' : '<label>Initial password<input type="password" name="password" required minlength="6" autocomplete="new-password"></label>'}
          <label data-territory ${['manager','admin'].includes(role)?'hidden':''}>Territories, one per line<textarea rows="2" name="areas" placeholder="All territories">${App.esc((person.areas || []).join('\n'))}</textarea></label>
        </div>
        <div class="ws-subhead"><h2>App access</h2>${this.button('Use role defaults', "Workspace.applyStaffRole(this.form.elements.role)")}</div>
        <p class="ws-muted">Changing the role loads its default apps. Administrators always have full access.</p>
        <div class="ws-fields">${Object.entries(data.catalog).map(([key,m])=>`<label class="ws-permission" ${key==='app_admin' && role!=='admin'?'hidden':''}>
          <input type="checkbox" name="modules" value="${App.esc(key)}" ${modules.includes(key)?'checked':''} ${role==='admin'?'disabled':''}>${App.esc(m.name)}</label>`).join('')}</div>
        <div class="ws-actions"><button class="ws-button ws-primary" type="submit">${id ? 'Save changes' : 'Create account'}</button>
          ${this.button('Cancel', id ? `Workspace.open('employee', ${id})` : "Workspace.open('employees')")}</div>
        <p class="ws-feedback" role="alert"></p></form>`,'','employees');
      return;
    }
    if (!id) return this.open('employees');
    const control = (action,label,extra='') => `<form class="ws-form" onsubmit="Workspace.staffAction(event,${id},'${action}')">
      ${extra}<div><button class="ws-button" type="submit">${label}</button></div><p class="ws-feedback" role="alert"></p></form>`;
    this.frame(person.name, `<section class="ws-card"><div class="ws-subhead"><h2>Linked user account #${id}</h2>${this.status(person.account_status)}</div>
      ${this.details([['Sign-in email',person.email],['Phone',person.phone],['Role',this.staffRoles[role] || role],['Created',person.created_at?.slice(0,10)],['Territories',person.areas.join(', ') || 'All']])}
      <h2>App access</h2><div class="ws-actions">${modules.map(m=>`<span class="ws-status">${App.esc(data.catalog[m]?.name || m)}</span>`).join('')}</div>
      ${data.can_manage && !protectedUser ? `<div class="ws-actions">${person.account_status!=='active' ? control('active',archived?'Restore employee':'Activate account'):''}
        ${archived ? '' : control('suspended','Archive employee')}</div>
        <p class="ws-muted">Archiving blocks sign-in and keeps the employee’s history.</p>
        <details class="ws-danger"><summary>Delete employee</summary>${control('delete','Permanently delete account',
          `<label>Type ${App.esc(person.email)} to delete the linked login<input required name="confirm" data-email="${App.esc(person.email)}" autocomplete="off"></label>`)}</details>`:''}
      </section>`, data.can_manage ? this.button('Edit employee & access',`Workspace.open('employee_edit', ${id})`,'primary') : '', 'employees');
  },

  applyStaffRole(select) {
    const role = select.value;
    select.form.querySelector('[data-territory]').hidden = ['manager','admin'].includes(role);
    select.form.querySelectorAll('[name=modules]').forEach(box=>{
      box.checked = this.staffDefaults[role].includes(box.value);
      box.disabled = role === 'admin';
      box.closest('label').hidden = box.value === 'app_admin' && role !== 'admin';
    });
  },

  saveEmployee(event,id) {
    event.preventDefault();
    const form = event.currentTarget;
    const data = Object.fromEntries(new FormData(form));
    data.role = form.elements.role.value;
    data.modules = Array.from(form.querySelectorAll('[name=modules]:checked'),box=>box.value);
    data.assigned_areas = ['admin','manager'].includes(data.role) ? [] : data.areas.split('\n').map(v=>v.trim()).filter(Boolean);
    if (id) data.user_id = id;
    this.submit(form,id?'update_user_access':'create_user',data,result=>this.open('employee', id || Number(result.id)));
  },

  staffAction(event,user_id,action) {
    event.preventDefault();
    const form = event.currentTarget;
    const remove = action === 'delete';
    if (remove && form.elements.confirm.value.trim() !== form.elements.confirm.dataset.email) {
      form.querySelector('.ws-feedback').textContent = 'The email does not match this account.';
      return;
    }
    this.submit(form,remove?'delete_user':'update_user_status',{user_id,account_status:action},()=>
      remove ? this.open('employees') : this.open('employee',user_id));
  },

  fundsView(data) {
    const {accounts,planned,days,cents,account_balances:balances=[],account_summary:acctSummary={}} = data;
    const pct = Math.round(days / 30 * 100);
    const choices = [...new Set([...Object.values(accounts),...data.choices])];
    const balanceRows = (balances || []).map(a => this.row(
      a.account_name,
      a.role_tag || 'Account',
      `<span class="ws-row-meta">In: ${this.money(a.in_cents)} · Out: ${this.money(a.out_cents)}</span><strong>Net: ${this.money(a.net_cents)}</strong>`
    )).join('');
    this.frame('Cash planning', `<section class="ws-card">
      <div class="ws-subhead"><h2>Account balances</h2>${this.button('Open statement',"Workspace.open('statement')")}</div>
      <div class="ws-metrics">
        <div>Total inflows<strong>${this.money(acctSummary.total_in_cents || 0)}</strong>${acctSummary.invoice_count || 0} invoices &amp; sales</div>
        <div>Total outflows<strong>${this.money(acctSummary.total_out_cents || 0)}</strong>${acctSummary.expense_count || 0} expenses</div>
        <div>Net cash balance<strong>${this.money(acctSummary.net_cents || 0)}</strong>Unpaid: ${this.money(acctSummary.invoices_balance_cents || 0)}</div>
      </div>
      ${balanceRows ? `<div class="ws-list">${balanceRows}</div>` : '<p class="ws-muted">No posted payments or approved expenses yet.</p>'}
    </section>
    <section class="ws-card">
      <div class="ws-subhead"><h2>Company accounts</h2>${this.button('Expenses',"Workspace.open('expenses')")}</div>
      ${App.currentUser.role === 'admin' ? `<form class="ws-form" onsubmit="Workspace.saveFunds(event)">
        <div class="ws-fields">${['operational','reserve'].map(key=>`<label>${key==='operational'?'Operational':'Reserve'} account<input required name="${key}" list="ws-known-accounts" maxlength="150" placeholder="Choose or type an account name" value="${App.esc(accounts[key])}"></label>`).join('')}</div>
        <datalist id="ws-known-accounts">${choices.map(v=>`<option value="${App.esc(v)}"></option>`).join('')}</datalist>
        <p class="ws-muted">Use distinct account names. These labels are available on expense and payment forms. No bank connection or transfers.</p>
        <div><button class="ws-button ws-primary" type="submit">Save accounts</button></div><p class="ws-feedback" role="alert"></p>
        </form>` : this.details([['Operational',accounts.operational || 'Unassigned'],['Reserve',accounts.reserve || 'Unassigned']])}
      </section>
      <section class="ws-card"><h2>Daily operating expenses</h2><p class="ws-muted">${data.from} to ${data.through} · 30 complete days</p>
        ${days ? `<div class="ws-metrics">
          <div>Days with spending<strong>${pct}%</strong>${days} of 30 days</div>
          <div>Daily average<strong>${this.money(Math.round(cents/30))}</strong>Includes days with no spending</div>
          <div>Average on spending days<strong>${this.money(Math.round(cents/days))}</strong>${this.money(cents)} total</div>
        </div><p class="ws-muted">The percentage measures how often any approved operating expense was recorded. It includes all funding sources and excludes purchases, capital and cancelled claims. Missing entries can lower the estimate.</p>`
          : '<p class="ws-empty">No approved operating expenses in this period. There is no spending estimate yet.</p>'}
      </section>
      <section class="ws-card"><div class="ws-subhead"><h2>Statement of accounts (PDF)</h2>${this.button('Open full statement',"Workspace.open('statement')")}</div>
        <p class="ws-muted">Download a PDF statement with a breakdown of individual invoices, payments, expenses and account balances.</p>
        <form class="ws-form" onsubmit="Workspace.downloadStatementPdf(event)">
          <div class="ws-fields">
            <label>Account<select name="account">
              <option value="">All accounts</option>
              ${accounts.operational ? `<option value="operational">Operational (${App.esc(accounts.operational)})</option>` : ''}
              ${accounts.reserve ? `<option value="reserve">Reserve (${App.esc(accounts.reserve)})</option>` : ''}
              ${choices.filter(c => c !== accounts.operational && c !== accounts.reserve).map(c => `<option value="${App.esc(c)}">${App.esc(c)}</option>`).join('')}
            </select></label>
            <label>From<input type="date" name="from" value="${data.from.slice(0,8)}01"></label>
            <label>To<input type="date" name="to" value="${new Date().toISOString().slice(0,10)}"></label>
          </div>
          <div class="ws-actions">
            <button type="submit" class="ws-button ws-primary">Download PDF statement</button>
            <button type="button" class="ws-button ws-secondary" onclick="Workspace.openStatementWithForm(this.form)">View breakdown</button>
          </div>
          <p class="ws-feedback" role="alert"></p>
        </form>
      </section>
      <section class="ws-card"><div class="ws-subhead"><h2>Field work · next 7 days</h2>${this.button('View plans',"Workspace.open('plans')")}</div>
        <div class="ws-total"><span>${Number(planned.trips)} planned trips</span><strong>${this.money(planned.cents)}</strong></div>
        <p class="ws-muted">Transport and lunch for trips departing today through the next six days. Estimates are kept separate from posted expenses.</p></section>`,'','expenses');
  },

  async openStatementWithForm(form) {
    const params = form ? Object.fromEntries(new FormData(form)) : {};
    const ticket = ++this.request;
    this.frame('Statement of accounts', '<p class="ws-empty" role="status">Loading statement…</p>');
    App.switchView('workspace', '');
    try {
      const data = await this.api('statement', params);
      if (this.current(ticket)) this.statementView(data);
    } catch (err) {
      if (this.current(ticket)) this.frame('Statement of accounts', `<p class="ws-empty" role="alert">${App.esc(err.message)}</p>`);
    }
  },

  async downloadStatementPdf(event, directParams = null) {
    if (event) event.preventDefault();
    const form = event?.currentTarget?.tagName === 'FORM' ? event.currentTarget : null;
    const params = directParams || (form ? Object.fromEntries(new FormData(form)) : {});
    const feedback = form?.querySelector('.ws-feedback');
    const btn = form?.querySelector('[type=submit]');
    if (feedback) feedback.textContent = '';
    if (btn) btn.disabled = true;
    try {
      const data = this.lastStatement && !form && !directParams ? this.lastStatement : await this.api('statement', params);
      const file = await SalesShare.statementPdf(data);
      SalesShare.download(file);
      App.notify(`Statement downloaded (${file.name}).`, 'success');
    } catch (err) {
      if (feedback) feedback.textContent = err.message || 'Could not generate PDF statement.';
      else App.notify(err.message || 'Could not generate PDF statement.', 'error');
    } finally {
      if (btn) btn.disabled = false;
    }
  },

  statementView(data) {
    this.lastStatement = data;
    const { period, accounts, choices, summary, by_account, invoices, expenses, ledger } = data;
    const selAcc = period.account || '';
    const acctOpts = [
      `<option value="" ${selAcc === '' ? 'selected' : ''}>All accounts</option>`,
      accounts.operational ? `<option value="operational" ${selAcc === 'operational' ? 'selected' : ''}>Operational (${App.esc(accounts.operational)})</option>` : '',
      accounts.reserve ? `<option value="reserve" ${selAcc === 'reserve' ? 'selected' : ''}>Reserve (${App.esc(accounts.reserve)})</option>` : '',
      ...(choices || []).filter(c => c !== accounts.operational && c !== accounts.reserve).map(c => `<option value="${App.esc(c)}" ${selAcc === c ? 'selected' : ''}>${App.esc(c)}</option>`)
    ].join('');

    const acctRows = (by_account || []).map(a => this.row(
      a.account_name,
      a.role_tag || 'Account',
      `<span class="ws-row-meta">In: ${this.money(a.in_cents)} · Out: ${this.money(a.out_cents)}</span><strong>Net: ${this.money(a.net_cents)}</strong>`
    )).join('');

    const invRows = (invoices || []).map(inv => this.row(
      `${inv.ref} · ${inv.customer}`,
      `${inv.date} · ${inv.account}${inv.method ? ' · ' + inv.method : ''}`,
      `${this.status(inv.status.toLowerCase())}<strong>${this.money(inv.total_cents)}</strong><span class="ws-row-meta">Paid ${this.money(inv.paid_cents)} · Bal ${this.money(inv.balance_cents)}</span>`
    )).join('');

    const expRows = (expenses || []).map(exp => this.row(
      `${exp.ref} · ${exp.category}`,
      `${exp.date} · ${exp.individual} · ${exp.account}`,
      `<strong>${this.money(exp.amount_cents)}</strong><span class="ws-row-meta">${App.esc(exp.method)}</span>`
    )).join('');

    const ledRows = (ledger || []).map(r => this.row(
      `${r.ref} · ${r.type}`,
      `${r.date} · ${r.individual} · ${r.account}`,
      `<span class="ws-row-meta">${r.credit_cents > 0 ? '+' + this.money(r.credit_cents) : '-' + this.money(r.debit_cents)}</span><strong>Bal: ${this.money(r.running_balance_cents)}</strong>`
    )).join('');

    this.frame('Statement of accounts', `
      <section class="ws-card">
        <form class="ws-form" onsubmit="event.preventDefault(); Workspace.openStatementWithForm(this)">
          <div class="ws-fields">
            <label>Account<select name="account">${acctOpts}</select></label>
            <label>From<input type="date" name="from" value="${App.esc(period.from)}"></label>
            <label>To<input type="date" name="to" value="${App.esc(period.to)}"></label>
          </div>
          <div class="ws-actions">
            <button type="submit" class="ws-button ws-secondary">Apply filter</button>
            <button type="button" class="ws-button ws-primary" onclick="Workspace.downloadStatementPdf(null, {account: this.form.account.value, from: this.form.from.value, to: this.form.to.value})">Download PDF statement</button>
          </div>
        </form>
        <div class="ws-metrics">
          <div>Total inflows<strong>${this.money(summary.total_in_cents)}</strong>${summary.invoice_count} invoices &amp; sales</div>
          <div>Total outflows<strong>${this.money(summary.total_out_cents)}</strong>${summary.expense_count} expenses</div>
          <div>Net cash flow<strong>${this.money(summary.net_cents)}</strong>Bal due: ${this.money(summary.invoices_balance_cents)}</div>
        </div>
      </section>
      ${acctRows ? `<section class="ws-card"><h2>By account</h2><div class="ws-list">${acctRows}</div></section>` : ''}
      <section class="ws-card">
        <div class="ws-subhead"><h2>Individual invoices (${invoices.length})</h2><strong>${this.money(summary.invoices_total_cents)}</strong></div>
        ${invRows ? `<div class="ws-list">${invRows}</div>` : '<p class="ws-muted">No invoices in this period.</p>'}
      </section>
      <section class="ws-card">
        <div class="ws-subhead"><h2>Individual expenses (${expenses.length})</h2><strong>${this.money(summary.expenses_total_cents)}</strong></div>
        ${expRows ? `<div class="ws-list">${expRows}</div>` : '<p class="ws-muted">No approved expenses in this period.</p>'}
      </section>
      <section class="ws-card">
        <div class="ws-subhead"><h2>Chronological ledger (${ledger.length})</h2><strong>${this.money(summary.net_cents)}</strong></div>
        ${ledRows ? `<div class="ws-list">${ledRows}</div>` : '<p class="ws-muted">No ledger entries in this period.</p>'}
      </section>
    `, this.button('Cash planning', "Workspace.open('funds')"), 'funds');
  },

  saveFunds(event) {
    event.preventDefault();
    const form = event.currentTarget;
    this.submit(form,'save_funds',Object.fromEntries(new FormData(form)),()=>{
      App.notify('Accounts saved.', 'success');
      this.open('funds');
    });
  },

  accountChoices(accounts) {
    return `<datalist id="ws-fund-options">${Object.entries(accounts || {}).map(([role,name])=>
      `<option value="${App.esc(name)}">${App.esc(role)}</option>`).join('')}</datalist>`;
  },
  planList({rows,today}) {
    this.plans = rows;
    const upcoming = rows.filter(r=>!r.cancelled_at && r.return_home.slice(0,10)>=today).reverse();
    const past = rows.filter(r=>r.cancelled_at || r.return_home.slice(0,10)<today);
    const list = trips => trips.map(r=>this.row(r.destination, [r.departure.slice(0,16).replace(' ',' · '), r.employee].filter(Boolean).join(' · '),
      (r.cancelled_at ? this.status('cancelled') : '') + '<strong>' + this.money(Number(r.transport_cents)+Number(r.lunch_cents)) + '</strong>',
      `Workspace.open('plan', ${Number(r.id)})`)).join('');
    this.frame('Field plans', `<section class="ws-card"><div class="ws-subhead"><h2>Current and upcoming</h2><strong>${this.money(upcoming.reduce((sum,p)=>sum+Number(p.transport_cents)+Number(p.lunch_cents),0))}</strong></div>
      ${upcoming.length ? `<div class="ws-list">${list(upcoming)}</div>` : '<p class="ws-muted">Plan your next trip to estimate transport and lunch.</p>'}</section>
      ${past.length ? `<section class="ws-card"><h2>Past and cancelled</h2><div class="ws-list">${list(past)}</div></section>`:''}`,
      (this.can('funds')?this.button('Cash planning',"Workspace.open('funds')"):'') + this.button('New field plan',"Workspace.open('plan_edit')",'primary'));
  },

  planView(data, id, edit) {
    const row = data.rows.find(item=>Number(item.id)===id);
    if (id && !row) throw Error('Plan unavailable.');
    const canEdit = !id || (!row.cancelled_at && Number(row.employee_id)===Number(App.currentUser.id));
    const time = raw => raw.slice(0,16).replace(' ','T');
    const start = row ? time(row.departure) : data.today+'T08:00';
    const end = row ? time(row.return_home) : data.today+'T17:00';
    if (edit && canEdit) {
      this.frame(id?'Edit field plan':'New field plan',`<form class="ws-card ws-form" id="ws-plan" onsubmit="Workspace.savePlan(event,${id},${Number(row?.version || 0)})" oninput="Workspace.planEstimate()">
        <label>Destination or site<input required maxlength="150" name="destination" value="${App.esc(row?.destination)}"></label>
        <div class="ws-fields"><label>Leave home · Nairobi time<input required type="datetime-local" name="departure" value="${start}"></label>
          <label>Expected home · Nairobi time<input required type="datetime-local" name="return_home" value="${end}"></label></div>
        <label>Work planned<textarea name="notes" maxlength="500" rows="2">${App.esc(row?.notes)}</textarea></label>
        <div class="ws-subhead"><h2>Transport costs</h2>${this.button('Add journey','Workspace.addFare()')}</div>
        <div id="ws-fares"></div>
        <label>Lunch allowance<select name="lunch_mode" onchange="Workspace.planEstimate()">${[['auto','Automatic · KES 100 per lunch'],['include','Include one lunch · KES 100'],['none','No lunch']].map(([key,label])=>`<option value="${key}" ${row?.lunch_mode===key?'selected':''}>${label}</option>`).join('')}</select></label>
        <p class="ws-muted">Automatic lunch applies for each day the trip overlaps noon to 2 p.m.</p>
        <div id="ws-estimate" aria-live="polite"></div>
        <div class="ws-actions"><button type="submit" class="ws-button ws-primary">Save plan</button>${this.button('Cancel',"Workspace.open('plans')")}</div>
        <p class="ws-feedback" role="alert"></p></form>`,'','plans');
      (row?.legs || [{label:'Outbound',cents:0},{label:'Return home',cents:0}]).forEach(leg=>this.addFare(leg));
      this.planEstimate();
      return;
    }
    this.frame(row.destination,`<section class="ws-card">
      <div class="ws-subhead"><h2>${App.esc(row.employee || 'Former employee')}</h2>${row.cancelled_at?this.status('cancelled'):''}</div>
      ${this.details([['Leave home',row.departure.slice(0,16)],['Expected home',row.return_home.slice(0,16)],['Time away',this.tripDuration(this.minutes(end)-this.minutes(start))],['Work planned',row.notes]])}
      <h2>Estimated costs</h2><div class="ws-list">${row.legs.map(leg=>this.row(leg.label,'',this.money(leg.cents))).join('')}${this.row('Lunch','',this.money(row.lunch_cents))}</div>
      <div class="ws-total"><span>Trip total</span><strong>${this.money(Number(row.transport_cents)+Number(row.lunch_cents))}</strong></div>
      <p class="ws-muted">This plan does not post expenses.</p>
      ${canEdit ? `<details class="ws-danger"><summary>Cancel field plan</summary><form class="ws-form" onsubmit="Workspace.cancelPlan(event,${id},${Number(row.version)})">
        <div><button type="submit" class="ws-button">Confirm cancellation</button></div><p class="ws-feedback" role="alert"></p></form></details>` : ''}</section>`,
      canEdit ? this.button('Edit plan',`Workspace.open('plan_edit',${id})`,'primary') : '', 'plans');
  },

  addFare(leg={}) {
    const fares = document.getElementById('ws-fares');
    if (fares.children.length >= 50) return App.notify('Up to 50 journeys per plan.','warning');
    fares.insertAdjacentHTML('beforeend',`<div class="ws-fare">
      <label>Journey<input name="leg" required maxlength="150" placeholder="Route or transport" value="${App.esc(leg.label)}"></label>
      <label>Fare (KES)<input type="number" name="fare" required min="0" step=".01" max="9999999.99" inputmode="decimal" value="${leg.cents==null?'':Number(leg.cents)/100}"></label>
      <button class="ws-remove" type="button" aria-label="Remove journey" onclick="this.parentElement.remove(); Workspace.planEstimate()">×</button>
    </div>`);
    this.planEstimate();
  },

  // Nairobi has no daylight saving shifts. Use the entered wall times on any device.
  minutes(value) { return Date.parse(value+':00Z') / 60000; },
  tripDuration(min) { return Math.floor(min/60)+' h '+(min%60)+' min'; },

  planEstimate() {
    const form = document.getElementById('ws-plan');
    const start = this.minutes(form.elements.departure.value), end = this.minutes(form.elements.return_home.value);
    const output = document.getElementById('ws-estimate');
    if (!(end>start)) { output.textContent='Choose a return date and time after departure.'; return; }
    const days = Math.floor(end/1440)-Math.floor(start/1440)+1;
    const auto = Math.max(0,days-Number(start%1440>=840)-Number(end%1440<=720));
    const meals = {auto,include:1,none:0}[form.elements.lunch_mode.value];
    const fares = [...form.querySelectorAll('[name=fare]')].reduce((sum,input)=>sum+Math.round(Number(input.value)*100),0);
    output.innerHTML = this.details([['Time away',this.tripDuration(end-start)],['Transport',this.money(fares)],['Lunch',this.money(meals*10000)]]) +
      `<div class="ws-total"><span>Estimated total</span><strong>${this.money(fares+meals*10000)}</strong></div>`;
  },

  savePlan(event,id,version) {
    event.preventDefault();
    const form=event.currentTarget;
    const legs=[...form.querySelectorAll('.ws-fare')].map(row=>({label:row.querySelector('[name=leg]').value,amount:row.querySelector('[name=fare]').value}));
    this.submit(form,'save_plan',{...Object.fromEntries(new FormData(form)),id,version,legs},result=>this.open('plan',Number(result.id)));
  },

  cancelPlan(event,id,version) {
    event.preventDefault();
    this.submit(event.currentTarget,'cancel_plan',{id,version},()=>this.open('plans'));
  }
});
