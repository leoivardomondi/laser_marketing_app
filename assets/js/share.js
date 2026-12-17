const SalesShare = {
  phone(raw) {
    if (!/^[+()\d .-]+$/.test(raw.trim())) return '';
    let digits = raw.replace(/\D/g, '');
    if (digits.startsWith('00')) digits = digits.slice(2);
    else if (/^0?[17]\d{8}$/.test(digits)) digits = '254' + digits.slice(-9);
    return /^[1-9]\d{7,14}$/.test(digits) ? digits : '';
  },

  download(file) {
    const link = document.createElement('a');
    link.href = URL.createObjectURL(file);
    link.download = file.name;
    link.click();
    setTimeout(() => URL.revokeObjectURL(link.href), 60000);
  },

  async open(doc) {
    const host = document.createElement('div');
    host.className = 'workspace';
    host.innerHTML = `<dialog class="ws-dialog ws-share" aria-labelledby="share-title">
      <div class="ws-form">
        <h2 id="share-title">Send via WhatsApp</h2>
        <label>Message<textarea rows="4"></textarea></label>
        <div class="ws-muted" role="status">Preparing PDF…</div>
        <div data-native hidden>
          <button type="button" class="ws-button ws-primary">Share PDF and message</button>
          <p class="ws-muted">Choose WhatsApp, then select the customer. Check the caption before sending. Some apps only accept the file.</p>
        </div>
        <label>WhatsApp number for direct chat<input type="tel" placeholder="+254 712 345 678"></label>
        <p class="ws-muted">Direct chat downloads the PDF and opens your message. Attach the downloaded PDF in WhatsApp before sending.</p>
        <div class="ws-actions">
          <button class="ws-button ws-primary" data-app disabled>Open WhatsApp</button>
          <button class="ws-button" data-web disabled>WhatsApp Web</button>
        </div>
        <div class="ws-actions">
          <button class="ws-button" data-download disabled>Download PDF</button>
          <button class="ws-button" data-copy>Copy message</button>
          <button class="ws-button" data-close>Close</button>
        </div>
        <div class="ws-feedback" role="alert"></div>
      </div>
    </dialog>`;
    document.body.append(host);
    const find = selector => host.querySelector(selector);
    const dialog = find('dialog'), message = find('textarea'), phone = find('input');
    const status = find('[role=status]'), error = find('[role=alert]');
    const due = doc.paid == null ? '' : ' Balance due is ' + Workspace.money(Math.max(0, doc.total - doc.paid)) + '.';
    message.value = `Hello${doc.name ? ' ' + doc.name : ''}, please find attached ${doc.purchase ? 'our' : 'your'} ${doc.type.toLowerCase()} ${doc.ref} from ${doc.business?.name || 'LaserTag Pro'} for ${Workspace.money(doc.total)}.${due} Thank you!`;
    phone.value = doc.phone || '';
    find('[data-close]').onclick = () => dialog.close();
    dialog.onclose = () => host.remove();
    dialog.showModal();
    find('[data-copy]').onclick = async () => {
      try { await navigator.clipboard.writeText(message.value); status.textContent = 'Message copied'; }
      catch { message.select(); error.textContent = 'Copy the selected message.'; }
    };
    let file;
    try {
      file = await this.pdf(doc);
    } catch (err) {
      console.error(err);
      status.textContent = 'Could not prepare the PDF. Reload the page and try again.';
      return;
    }
    if (!dialog.open) return;
    status.textContent = file.name;
    const download = () => this.download(file);
    find('[data-download]').onclick = download;
    for (const button of host.querySelectorAll('button')) button.disabled = false;
    for (const target of ['app','web']) {
      find('[data-' + target + ']').onclick = () => {
        const number = this.phone(phone.value);
        if (!number) {
          error.textContent = 'Enter a Kenyan mobile number or an international number with country code.';
          phone.focus();
          return;
        }
        error.textContent = '';
        const url = target === 'web' ? 'https://web.whatsapp.com/send?phone=' + number + '&text=' :
          'https://wa.me/' + number + '?text=';
        download();
        window.open(url + encodeURIComponent(message.value), '_blank', 'noopener,noreferrer');
      };
    }
    if (navigator.share && navigator.canShare?.({files:[file]})) {
      const native = find('[data-native]');
      native.hidden = false;
      native.querySelector('button').onclick = async () => {
        try { await navigator.share({files:[file], text:message.value, title:doc.ref}); }
        catch (err) {
          if (err.name !== 'AbortError') error.textContent = 'File sharing failed. Use direct chat and attach the PDF.';
        }
      };
    }
  },

  // Render with the device fonts so names and addresses retain non-Latin characters.
  async pdf(doc) {
    const pdf = await PDFLib.PDFDocument.create();
    pdf.setTitle(doc.type + ' ' + doc.ref);
    const canvas = document.createElement('canvas');
    canvas.width = 1190;
    canvas.height = 1684;
    const ctx = canvas.getContext('2d');
    ctx.scale(2, 2);
    const ink = '#14253a', teal = '#14665e', muted = '#526578';
    const amount = cents => Workspace.money(cents).slice(4);
    let y = 0;
    function text(value, x, top, size, width, bold = false, right = false, color = ink) {
      ctx.font = (bold ? 'bold ' : '') + size + 'px Arial, sans-serif';
      ctx.fillStyle = color;
      ctx.textAlign = right ? 'right' : 'left';
      ctx.fillText(value || '', x, top, width);
    }
    function wrap(value, width) {
      ctx.font = '11px Arial, sans-serif';
      const lines = [];
      let line = '';
      for (const char of String(value || '')) {
        if (char === '\n' || ctx.measureText(line + char).width > width) {
          const cut = char === '\n' ? line.length : line.lastIndexOf(' ') > 0 ? line.lastIndexOf(' ') : line.length;
          lines.push(line.slice(0, cut));
          line = line.slice(cut).trimStart();
        }
        if (char !== '\n') line += char;
      }
      if (line) lines.push(line);
      return lines;
    }
    function start(first, items = true) {
      ctx.fillStyle = 'white';
      ctx.fillRect(0, 0, 595, 842);
      text(doc.business?.name || 'LaserTag Pro', 38, 52, 18, 280, true, false, teal);
      text([doc.business?.phone, doc.business?.email].filter(Boolean).join('   '), 38, 72, 10, 280, false, false, muted);
      text(doc.type, 557, 52, 20, 220, true, true);
      text([doc.ref, doc.date?.slice(0, 10)].filter(Boolean).join('   /   '), 557, 72, 11, 220, true, true, teal);
      y = 104;
      if (first) {
        text(doc.purchase ? 'SUPPLIER' : 'CUSTOMER', 38, y, 9, 180, true, false, muted);
        for (const line of wrap([doc.name, doc.phone, doc.address].filter(Boolean).join(' · ').replace(/\s+/g, ' '), 505)) {
          text(line, 38, y += 16, 11, 519);
        }
        y += 26;
      }
      if (!items) return;
      ctx.fillStyle = teal;
      ctx.fillRect(38, y, 519, 29);
      for (const [title,x] of [['Product or service',47],['Qty',315],['Unit (KES)',425],['Amount (KES)',548]]) {
        text(title, x, y + 19, 10, 190, true, x !== 47, 'white');
      }
      y += 29;
    }
    async function finish() {
      text(doc.ref, 38, 808, 10, 350, false, false, muted);
      text('Page ' + (pdf.getPageCount() + 1), 557, 808, 10, 95, false, true, muted);
      const image = await pdf.embedJpg(canvas.toDataURL('image/jpeg', .94));
      pdf.addPage([595,842]).drawImage(image, {x:0,y:0,width:595,height:842});
    }
    start(true);
    for (const line of doc.lines) {
      const rows = wrap(line.name, 202);
      const height = 17 + 15 * Math.max(1, rows.length);
      if (y + height > 775) { await finish(); start(false); }
      rows.forEach((row, i) => text(row, 47, y + 20 + i * 15, 11, 205));
      text(String(Number(line.quantity_units) / 1000), 315, y + 20, 10, 58, false, true);
      text(amount(line.price_cents), 425, y + 20, 10, 103, false, true);
      text(amount(line.subtotal_cents), 548, y + 20, 10, 116, true, true);
      y += height;
      ctx.fillStyle = '#dae4ed';
      ctx.fillRect(38, y, 519, 1);
    }
    if (doc.payments?.length) {
      for (const [index, payment] of doc.payments.entries()) {
        if (y > 714) { await finish(); start(false, false); }
        if (!index || y === 104) {
          y += 30;
          text('PAYMENT DATE', 47, y, 10, 130, true, false, teal);
          text('METHOD / REFERENCE', 188, y, 10, 200, true, false, teal);
          text('AMOUNT PAID', 548, y, 10, 120, true, true, teal);
        }
        y += 21;
        text(payment.paid_at.slice(0, 10), 47, y, 11, 125);
        text(payment.method + ' / ' + payment.reference, 188, y, 10, 207);
        text(Workspace.money(payment.amount_cents), 548, y, 11, 142, false, true);
      }
    }
    const totals = [];
    if (doc.discount) totals.push(['Discount', -doc.discount]);
    totals.push(['Total', doc.total]);
    if (doc.paid != null) totals.push(['Amount paid', doc.paid], ['Balance due', Math.max(0, doc.total - doc.paid)]);
    if (y + totals.length * 27 + 12 > 780) { await finish(); start(false, false); }
    if (doc.payments) {
      const state = Number(doc.paid) >= Number(doc.total) ? 'PAID' : Number(doc.paid) ? 'PARTIALLY PAID' : 'UNPAID';
      text(state, 47, y + 37, 12, 175, true, false, teal);
    }
    y += 10;
    for (const [label, value] of totals) {
      y += 27;
      text(label, 352, y, 12, 120, true, true);
      text(Workspace.money(value), 548, y, 13, 186, true, true, teal);
    }
    await finish();
    return new File([await pdf.save()], String(doc.ref).replace(/[^\w-]/g, '_') + '.pdf', {type:'application/pdf'});
  },

  async statementPdf(stmt) {
    const pdf = await PDFLib.PDFDocument.create();
    const period = stmt.period || {};
    const biz = stmt.business || {};
    const summary = stmt.summary || {};
    pdf.setTitle(`Statement of Accounts (${period.from || ''} to ${period.to || ''})`);

    const canvas = document.createElement('canvas');
    canvas.width = 1190;
    canvas.height = 1684;
    const ctx = canvas.getContext('2d');
    ctx.scale(2, 2);

    const ink = '#14253a', teal = '#14665e', muted = '#526578', rose = '#942334', bgTint = '#f4f8fa';
    const money = cents => {
      const n = Number(cents || 0) / 100;
      const abs = Math.abs(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      return (n < 0 ? '-KES ' : 'KES ') + abs;
    };
    const num = cents => {
      const n = Number(cents || 0) / 100;
      const abs = Math.abs(n).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
      return (n < 0 ? '-' : '') + abs;
    };

    let y = 0;
    function text(value, x, top, size, width, bold = false, right = false, color = ink) {
      ctx.font = (bold ? 'bold ' : '') + size + 'px Arial, sans-serif';
      ctx.fillStyle = color;
      ctx.textAlign = right ? 'right' : 'left';
      ctx.fillText(String(value ?? ''), x, top, width);
    }

    function startPage(isFirst) {
      ctx.fillStyle = 'white';
      ctx.fillRect(0, 0, 595, 842);
      text(biz.name || 'LaserTag Pro Kenya', 38, 46, 16, 290, true, false, teal);
      text([biz.phone, biz.email].filter(Boolean).join('  ·  '), 38, 63, 9.5, 290, false, false, muted);
      if (biz.location) text(biz.location, 38, 76, 9, 290, false, false, muted);

      text('STATEMENT OF ACCOUNTS', 557, 46, 16, 230, true, true, ink);
      text(`${period.from || ''} to ${period.to || ''}`, 557, 63, 10, 230, true, true, teal);
      text(`Account: ${period.account_label || 'All Accounts'}`, 557, 76, 9.5, 230, false, true, muted);

      ctx.fillStyle = '#d3e1e8';
      ctx.fillRect(38, 86, 519, 1);
      y = 100;

      if (isFirst) {
        // Summary 4-column box
        ctx.fillStyle = bgTint;
        ctx.fillRect(38, y, 519, 52);
        ctx.strokeStyle = '#d3e1e8';
        ctx.lineWidth = 1;
        ctx.strokeRect(38, y, 519, 52);

        const boxes = [
          ['TOTAL INFLOWS', money(summary.total_in_cents), teal],
          ['TOTAL OUTFLOWS', money(summary.total_out_cents), rose],
          ['NET CASH FLOW', money(summary.net_cents), Number(summary.net_cents || 0) >= 0 ? teal : rose],
          ['INVOICE RECEIVABLES', money(summary.invoices_balance_cents), ink]
        ];
        boxes.forEach(([lbl, val, col], idx) => {
          const bx = 48 + idx * 128;
          text(lbl, bx, y + 18, 8, 120, true, false, muted);
          text(val, bx, y + 38, 11.5, 120, true, false, col);
        });
        y += 68;
      }
    }

    async function finishPage() {
      text(`Generated: ${stmt.generated_at || ''}  ·  ${period.account_label || 'All Accounts'}`, 38, 812, 8.5, 390, false, false, muted);
      text('Page ' + (pdf.getPageCount() + 1), 557, 812, 8.5, 95, false, true, muted);
      const image = await pdf.embedJpg(canvas.toDataURL('image/jpeg', 0.94));
      pdf.addPage([595, 842]).drawImage(image, { x: 0, y: 0, width: 595, height: 842 });
    }

    async function ensureSpace(need) {
      if (y + need > 785) {
        await finishPage();
        startPage(false);
      }
    }

    async function drawSectionHeader(title, cols) {
      await ensureSpace(46);
      text(title, 38, y + 12, 11, 519, true, false, ink);
      y += 18;
      ctx.fillStyle = teal;
      ctx.fillRect(38, y, 519, 22);
      cols.forEach(([lbl, x, right]) => {
        text(lbl, x, y + 14.5, 8.5, 180, true, !!right, 'white');
      });
      y += 22;
    }

    startPage(true);

    // 1. Account Breakdown
    if (stmt.by_account?.length) {
      await drawSectionHeader('ACCOUNT BREAKDOWN', [
        ['Account', 44, false],
        ['Role', 240, false],
        ['Inflows (KES)', 355, true],
        ['Outflows (KES)', 455, true],
        ['Net (KES)', 551, true]
      ]);
      for (const acc of stmt.by_account) {
        await ensureSpace(20);
        text(acc.account_name, 44, y + 14, 9.5, 185, true);
        text(acc.role_tag || 'Account', 240, y + 14, 9, 80, false, false, muted);
        text(num(acc.in_cents), 355, y + 14, 9.5, 85, false, true, teal);
        text(num(acc.out_cents), 455, y + 14, 9.5, 85, false, true, rose);
        text(num(acc.net_cents), 551, y + 14, 9.5, 85, true, true, Number(acc.net_cents) >= 0 ? ink : rose);
        y += 20;
        ctx.fillStyle = '#e6eef3';
        ctx.fillRect(38, y, 519, 1);
      }
      y += 14;
    }

    // 2. Individual Invoices Breakdown
    await drawSectionHeader(`INDIVIDUAL INVOICES & SALES (${stmt.invoices?.length || 0})`, [
      ['Ref', 44, false],
      ['Date', 112, false],
      ['Individual / Client', 172, false],
      ['Status', 330, false],
      ['Total', 415, true],
      ['Paid', 485, true],
      ['Balance', 551, true]
    ]);
    if (!stmt.invoices?.length) {
      await ensureSpace(22);
      text('No invoices or sales recorded in this period.', 44, y + 14, 9.5, 450, false, false, muted);
      y += 24;
    } else {
      for (const inv of stmt.invoices) {
        await ensureSpace(20);
        text(inv.ref, 44, y + 14, 9, 64, true);
        text(inv.date, 112, y + 14, 8.5, 56, false, false, muted);
        text(inv.customer, 172, y + 14, 9, 152, false);
        text(inv.status, 330, y + 14, 8.5, 48, true, false, inv.status === 'Paid' ? teal : rose);
        text(num(inv.total_cents), 415, y + 14, 9, 65, false, true);
        text(num(inv.paid_cents), 485, y + 14, 9, 65, false, true, teal);
        text(num(inv.balance_cents), 551, y + 14, 9, 62, true, true, Number(inv.balance_cents) > 0 ? rose : ink);
        y += 20;
        ctx.fillStyle = '#e6eef3';
        ctx.fillRect(38, y, 519, 1);
      }
      await ensureSpace(22);
      ctx.fillStyle = bgTint;
      ctx.fillRect(38, y, 519, 20);
      text('Invoices Totals', 44, y + 14, 9, 200, true);
      text(num(summary.invoices_total_cents), 415, y + 14, 9, 65, true, true);
      text(num(summary.invoices_paid_cents), 485, y + 14, 9, 65, true, true, teal);
      text(num(summary.invoices_balance_cents), 551, y + 14, 9, 62, true, true, rose);
      y += 26;
    }

    y += 10;

    // 3. Individual Expenses Breakdown
    await drawSectionHeader(`INDIVIDUAL EXPENSES (${stmt.expenses?.length || 0})`, [
      ['Ref', 44, false],
      ['Date', 110, false],
      ['Category', 168, false],
      ['Staff / Payee', 288, false],
      ['Account / Method', 405, false],
      ['Amount (KES)', 551, true]
    ]);
    if (!stmt.expenses?.length) {
      await ensureSpace(22);
      text('No approved expenses recorded in this period.', 44, y + 14, 9.5, 450, false, false, muted);
      y += 24;
    } else {
      for (const exp of stmt.expenses) {
        await ensureSpace(20);
        text(exp.ref, 44, y + 14, 8.5, 62, true);
        text(exp.date, 110, y + 14, 8.5, 54, false, false, muted);
        text(exp.category, 168, y + 14, 8.5, 114, false);
        text(exp.individual, 288, y + 14, 8.5, 112, false);
        text(exp.account, 405, y + 14, 8, 86, false, false, muted);
        text(num(exp.amount_cents), 551, y + 14, 9, 64, true, true, rose);
        y += 20;
        ctx.fillStyle = '#e6eef3';
        ctx.fillRect(38, y, 519, 1);
      }
      await ensureSpace(22);
      ctx.fillStyle = bgTint;
      ctx.fillRect(38, y, 519, 20);
      text('Expenses Total', 44, y + 14, 9, 200, true);
      text(money(summary.expenses_total_cents), 551, y + 14, 9.5, 120, true, true, rose);
      y += 26;
    }

    y += 10;

    // 4. Chronological Account Ledger
    if (stmt.ledger?.length) {
      await drawSectionHeader(`CHRONOLOGICAL ACCOUNT LEDGER (${stmt.ledger.length} entries)`, [
        ['Date', 44, false],
        ['Ref', 102, false],
        ['Individual / Details', 170, false],
        ['In (KES)', 405, true],
        ['Out (KES)', 475, true],
        ['Balance', 551, true]
      ]);
      for (const row of stmt.ledger) {
        await ensureSpace(20);
        text(row.date, 44, y + 14, 8.5, 54, false, false, muted);
        text(row.ref, 102, y + 14, 8.5, 64, true);
        text(`${row.type}: ${row.individual}`, 170, y + 14, 8.5, 175, false);
        text(row.credit_cents > 0 ? num(row.credit_cents) : '-', 405, y + 14, 8.5, 56, false, true, teal);
        text(row.debit_cents > 0 ? num(row.debit_cents) : '-', 475, y + 14, 8.5, 62, false, true, rose);
        text(num(row.running_balance_cents), 551, y + 14, 8.5, 70, true, true, Number(row.running_balance_cents) >= 0 ? ink : rose);
        y += 20;
        ctx.fillStyle = '#e6eef3';
        ctx.fillRect(38, y, 519, 1);
      }
    }

    await finishPage();
    const safeAcct = String(period.account_label || 'all').replace(/[^\w-]+/g, '_').replace(/^_+|_+$/g, '') || 'all';
    const fileName = `Statement_${safeAcct}_${period.from || ''}_to_${period.to || ''}.pdf`;
    return new File([await pdf.save()], fileName, { type: 'application/pdf' });
  }
};
