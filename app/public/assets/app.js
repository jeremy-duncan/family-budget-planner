/* Family Budget Planner front end: charts, grid editing, scenario editor, quick what-if. */
(function () {
  'use strict';

  const css = (n) => getComputedStyle(document.documentElement).getPropertyValue(n).trim();
  const series = () => [1, 2, 3, 4, 5, 6, 7, 8].map((i) => css('--series-' + i));
  const fmt = (v) => (v < 0 ? '-' : '') + '$' + Math.abs(v).toLocaleString(undefined, { minimumFractionDigits: 2, maximumFractionDigits: 2 });
  const fmt0 = (v) => (v < 0 ? '-' : '') + '$' + Math.abs(v).toLocaleString(undefined, { maximumFractionDigits: 0 });
  const num = (s) => { const n = parseFloat(String(s).replace(/[^0-9.\-]/g, '')); return isNaN(n) ? 0 : n; };

  function baseOptions(stacked) {
    const grid = css('--grid'), txt = css('--text-secondary');
    return {
      responsive: true,
      maintainAspectRatio: false,
      animation: false,
      interaction: { mode: 'index', intersect: false },
      plugins: {
        legend: { position: 'top', labels: { color: css('--text-primary'), boxWidth: 12, boxHeight: 12, usePointStyle: true } },
        tooltip: { callbacks: { label: (c) => ' ' + c.dataset.label + ': ' + fmt(c.parsed.y ?? c.parsed) } },
      },
      scales: {
        x: { stacked: !!stacked, grid: { display: false }, ticks: { color: txt, maxRotation: 0, autoSkip: true } },
        y: { stacked: !!stacked, grid: { color: grid }, border: { display: false }, ticks: { color: txt, callback: (v) => fmt0(v) } },
      },
    };
  }

  function line(label, data, color, dashed) {
    return { type: 'line', label, data, borderColor: color, backgroundColor: color, borderWidth: 2, pointRadius: 0, pointHoverRadius: 5, tension: 0.15, borderDash: dashed ? [6, 4] : [] };
  }

  function bar(label, data, color) {
    return { type: 'bar', label, data, backgroundColor: color, borderColor: css('--surface-1'), borderWidth: { top: 0, bottom: 0, left: 1, right: 1 }, borderRadius: 4, borderSkipped: 'bottom', maxBarThickness: 46 };
  }

  const charts = {};
  function draw(id, cfg) {
    const el = document.getElementById(id);
    if (!el || typeof Chart === 'undefined') return;
    if (charts[id]) charts[id].destroy();
    charts[id] = new Chart(el, cfg);
  }

  function foldCategories(cats, max) {
    // Fixed slot order; anything past slot 7 folds into "Other" (slot 8 is reserved for it).
    if (cats.length <= max) return cats;
    const keep = cats.slice(0, max - 1);
    const rest = cats.slice(max - 1);
    return keep.concat([{ name: 'Other', monthly: rest.reduce((a, c) => a + c.monthly, 0), members: rest.map((c) => c.name) }]);
  }

  // ---------- Budget page ----------
  function budgetCharts(d) {
    const S = series();
    draw('chart-periods', {
      type: 'bar',
      data: { labels: d.periods, datasets: [bar('Income', d.income, S[0]), bar('Expenses', d.expense, S[1]), bar('Remaining', d.remaining, S[2])] },
      options: baseOptions(false),
    });
    const cats = foldCategories(d.cats.filter((c) => c.monthly > 0), 8);
    const o = baseOptions(false);
    delete o.scales;
    o.interaction = { mode: 'nearest', intersect: true };
    o.plugins.legend.position = 'right';
    o.plugins.tooltip.callbacks = { label: (c) => ' ' + c.label + ': ' + fmt(c.parsed) };
    draw('chart-categories', {
      type: 'doughnut',
      data: { labels: cats.map((c) => c.name), datasets: [{ data: cats.map((c) => c.monthly), backgroundColor: S.slice(0, cats.length), borderColor: css('--surface-1'), borderWidth: 2 }] },
      options: Object.assign(o, { cutout: '58%' }),
    });
    quickWhatIf(d);
  }

  function quickWhatIf(d) {
    const inc = document.getElementById('qi-income');
    const exp = document.getElementById('qi-expense');
    if (!inc || !exp) return;
    const S = series();
    const update = () => {
      const fi = 1 + num(inc.value) / 100, fe = 1 + num(exp.value) / 100;
      document.getElementById('qi-income-val').textContent = (num(inc.value) > 0 ? '+' : '') + inc.value + '%';
      document.getElementById('qi-expense-val').textContent = (num(exp.value) > 0 ? '+' : '') + exp.value + '%';
      let bal = 0, baseBal = 0;
      const b = [], s = [];
      d.base.income.forEach((v, i) => {
        baseBal += v - d.base.expense[i];
        bal += v * fi - d.base.expense[i] * fe;
        b.push(Math.round(baseBal * 100) / 100);
        s.push(Math.round(bal * 100) / 100);
      });
      const net = d.base.income[0] * fi - d.base.expense[0] * fe;
      const out = document.getElementById('qi-net');
      out.textContent = fmt(net) + ' per month';
      out.className = net < 0 ? 'neg' : 'pos';
      document.getElementById('qi-end').textContent = fmt(s[s.length - 1]);
      document.getElementById('qs-income').value = inc.value;
      document.getElementById('qs-expense').value = exp.value;
      draw('chart-quick', { type: 'line', data: { labels: d.base.months, datasets: [line('Current budget', b, css('--baseline'), true), line('What-if', s, S[0], false)] }, options: baseOptions(false) });
    };
    inc.addEventListener('input', update);
    exp.addEventListener('input', update);
    update();
  }

  // ---------- Scenario page ----------
  function scenarioCharts(d) {
    const S = series(), B = css('--baseline');
    draw('chart-balance', { type: 'line', data: { labels: d.months, datasets: [line('Current budget', d.base.balance, B, true), line(d.name, d.scen.balance, S[0], false)] }, options: baseOptions(false) });
    draw('chart-net', { type: 'line', data: { labels: d.months, datasets: [line('Current budget', d.base.net, B, true), line(d.name, d.scen.net, S[0], false)] }, options: baseOptions(false) });
    draw('chart-incexp', { type: 'bar', data: { labels: d.months, datasets: [bar('Income', d.scen.income, S[0]), bar('Expenses', d.scen.expense, S[1])] }, options: baseOptions(false) });
    const names = d.stack.names;
    let ds;
    if (names.length > 8) {
      const keep = names.slice(0, 7), rest = names.slice(7);
      ds = keep.map((n, i) => bar(n, d.stack.data[n], S[i]));
      ds.push(bar('Other', d.months.map((_, m) => rest.reduce((a, n) => a + d.stack.data[n][m], 0)), S[7]));
    } else {
      ds = names.map((n, i) => bar(n, d.stack.data[n], S[i]));
    }
    ds.forEach((x) => { x.borderWidth = { top: 2, bottom: 0, left: 0, right: 0 }; x.borderRadius = 0; });
    draw('chart-stack', { type: 'bar', data: { labels: d.months, datasets: ds }, options: baseOptions(true) });
  }

  // ---------- Compare page ----------
  function compareCharts(d) {
    const S = series();
    const ds = (key) => d.series.map((s, i) => (i === 0 && s.baseline ? line(s.name, s[key], css('--baseline'), true) : line(s.name, s[key], S[(i - (d.series[0].baseline ? 1 : 0)) % 8], false)));
    draw('chart-cmp-balance', { type: 'line', data: { labels: d.months, datasets: ds('balance') }, options: baseOptions(false) });
    draw('chart-cmp-net', { type: 'line', data: { labels: d.months, datasets: ds('net') }, options: baseOptions(false) });
  }

  // ---------- Budget grid editor ----------
  function gridEditor() {
    const form = document.getElementById('grid-form');
    if (!form) return;
    const periods = parseInt(form.dataset.periods, 10);
    let seq = 0;

    const recalc = () => {
      const grand = { income: new Array(periods).fill(0), expense: new Array(periods).fill(0) };
      form.querySelectorAll('tbody.cat').forEach((tb) => {
        const kind = tb.querySelector('select.kind').value;
        const tot = new Array(periods).fill(0);
        tb.querySelectorAll('tr.item').forEach((tr) => {
          let m = 0;
          tr.querySelectorAll('input.amt').forEach((inp, i) => { const v = num(inp.value); tot[i] += v; m += v; });
          tr.querySelector('.item-month').textContent = fmt(m);
        });
        tb.querySelectorAll('.cat-period').forEach((td, i) => { td.textContent = fmt(tot[i]); });
        tb.querySelector('.cat-month').textContent = fmt(tot.reduce((a, b) => a + b, 0));
        tot.forEach((v, i) => { grand[kind][i] += v; });
      });
      const set = (sel, arr) => document.querySelectorAll(sel).forEach((td, i) => { td.textContent = fmt(arr[i]); td.classList.toggle('neg', arr[i] < 0); });
      set('#sum-income td.p', grand.income);
      set('#sum-expense td.p', grand.expense);
      set('#sum-remaining td.p', grand.income.map((v, i) => v - grand.expense[i]));
      const ti = grand.income.reduce((a, b) => a + b, 0), te = grand.expense.reduce((a, b) => a + b, 0);
      document.querySelector('#sum-income td.m').textContent = fmt(ti);
      document.querySelector('#sum-expense td.m').textContent = fmt(te);
      const r = document.querySelector('#sum-remaining td.m');
      r.textContent = fmt(ti - te);
      r.classList.toggle('neg', ti - te < 0);
    };

    const itemRow = (catKey) => {
      const k = 'n' + (++seq);
      const tr = document.createElement('tr');
      tr.className = 'item';
      let cells = '<td><div class="name-cell"><input class="name" name="items[' + k + '][name]" required maxlength="120" placeholder="Item name">' +
        '<select class="item-cat" name="items[' + k + '][cat]" aria-label="Category" title="Move to another category"></select></div></td>';
      for (let i = 0; i < periods; i++) cells += '<td class="num"><input class="amt" name="items[' + k + '][a][' + i + ']" value="0.00" inputmode="decimal"></td>';
      cells += '<td class="num item-month">$0.00</td><td><input class="short" name="items[' + k + '][ends]" inputmode="numeric" placeholder="ongoing"></td>' +
        '<td><input class="note" name="items[' + k + '][note]" maxlength="500"></td><td><button type="button" class="icon del-item" title="Remove item">&#x2715;</button></td>';
      tr.innerHTML = cells;
      return tr;
    };

    // Every item row has a category dropdown; keep its options in step with the categories on the page.
    const syncCatOptions = () => {
      const cats = [...form.querySelectorAll('tbody.cat')].map((tb) => ({
        key: tb.dataset.key,
        name: tb.querySelector('input.catname').value.trim() || '(unnamed category)',
      }));
      form.querySelectorAll('select.item-cat').forEach((sel) => {
        const current = sel.closest('tbody.cat').dataset.key;
        sel.replaceChildren(...cats.map((c) => new Option(c.name, c.key, false, c.key === current)));
      });
      form.querySelectorAll('tbody.cat').forEach((tb) => {
        tb.querySelector('.cat-total-name').textContent = tb.querySelector('input.catname').value.trim() || 'New category';
        tb.querySelector('tr.empty').classList.toggle('hidden', tb.querySelectorAll('tr.item').length > 0);
      });
    };

    form.addEventListener('input', (e) => {
      if (e.target.matches('input.amt, select.kind')) recalc();
      if (e.target.matches('input.catname')) syncCatOptions();
    });
    form.addEventListener('change', (e) => {
      if (e.target.matches('select.kind')) recalc();
      if (e.target.matches('select.item-cat')) {
        // Move the row into the chosen category, just above that category's Total row.
        const tr = e.target.closest('tr');
        const target = form.querySelector('tbody.cat[data-key="' + CSS.escape(e.target.value) + '"]');
        if (target && target !== tr.closest('tbody.cat')) {
          target.insertBefore(tr, target.querySelector('tr.cat-total'));
          tr.classList.add('moved');
          recalc();
          syncCatOptions();
        }
      }
    });
    form.addEventListener('click', (e) => {
      const t = e.target;
      if (t.matches('.add-item')) {
        const tb = t.closest('tbody');
        const row = itemRow(tb.dataset.key);
        tb.insertBefore(row, tb.querySelector('tr.cat-total'));
        syncCatOptions();
        recalc();
        row.querySelector('input.name').focus();
      } else if (t.matches('.del-item')) {
        t.closest('tr').remove();
        syncCatOptions();
        recalc();
      } else if (t.matches('.del-cat')) {
        if (window.confirm('Remove this category and all of its items? (Saved when you click Save budget.)')) { t.closest('tbody').remove(); syncCatOptions(); recalc(); }
      }
    });
    form.addEventListener('click', (e) => {
      if (!e.target.matches('button[type="submit"], button:not([type])')) return;
      form.querySelectorAll('tr.item').forEach((tr) => {
        const blankName = tr.querySelector('input.name').value.trim() === '';
        const noAmounts = [...tr.querySelectorAll('input.amt')].every((i) => num(i.value) === 0);
        const noNote = tr.querySelector('input.note').value.trim() === '';
        if (blankName && noAmounts && noNote) tr.remove();
      });
      syncCatOptions();
      recalc();
    });
    const addCat = document.getElementById('add-category');
    if (addCat) {
      addCat.addEventListener('click', () => {
        const k = 'n' + (++seq);
        const tpl = document.getElementById('cat-template').content.cloneNode(true);
        const tb = tpl.querySelector('tbody');
        tb.dataset.key = k;
        tb.querySelectorAll('[name]').forEach((el) => { el.name = el.name.replace('__KEY__', k); });
        form.querySelector('table.grid').insertBefore(tpl, form.querySelector('tbody#grid-summary'));
        const newTb = form.querySelectorAll('tbody.cat');
        const last = newTb[newTb.length - 1];
        syncCatOptions();
        last.scrollIntoView({ block: 'center' });
        last.querySelector('input.catname').focus();
        recalc();
      });
    }
    recalc();
  }

  // ---------- Scenario adjustment editor ----------
  function adjEditor() {
    const form = document.getElementById('adj-form');
    if (!form) return;
    let seq = 1000;
    const sync = (tr) => {
      const isNew = tr.querySelector('select.target').value === 'new_item';
      tr.querySelectorAll('.new-only').forEach((el) => el.classList.toggle('hidden', !isNew));
      const mode = tr.querySelector('select.mode');
      if (isNew) mode.value = 'set';
      mode.disabled = isNew;
      tr.querySelector('input.mode-hidden').value = mode.value;
      const unit = tr.querySelector('.unit');
      unit.textContent = (mode.value === 'percent' || mode.value === 'growth') ? '%' : '$/mo';
    };
    form.querySelectorAll('tr.adj').forEach(sync);
    form.addEventListener('change', (e) => { const tr = e.target.closest('tr.adj'); if (tr) sync(tr); });
    form.addEventListener('click', (e) => {
      if (e.target.matches('.del-adj')) e.target.closest('tr').remove();
    });
    const addAdj = document.getElementById('add-adj');
    if (addAdj) addAdj.addEventListener('click', () => {
      const tpl = document.getElementById('adj-template').content.cloneNode(true);
      const k = 'n' + (++seq);
      tpl.querySelectorAll('[name]').forEach((el) => { el.name = el.name.replace('__KEY__', k); });
      const tb = form.querySelector('tbody.adj-body');
      tb.appendChild(tpl);
      sync(tb.lastElementChild);
    });
  }

  // ---------- Generic: confirm buttons ----------
  document.addEventListener('submit', (e) => {
    const msg = e.target.dataset && e.target.dataset.confirm;
    if (msg && !window.confirm(msg)) e.preventDefault();
  });

  // ---------- Account and admin helpers ----------
  function accountHelpers() {
    document.querySelectorAll('[data-copy]').forEach((btn) => btn.addEventListener('click', () => {
      const text = document.getElementById(btn.dataset.copy).textContent;
      navigator.clipboard.writeText(text).then(() => { btn.textContent = 'Copied'; }, () => { btn.textContent = 'Select and copy manually'; });
    }));
    document.querySelectorAll('[data-print]').forEach((btn) => btn.addEventListener('click', () => window.print()));
    document.querySelectorAll('select.autosubmit').forEach((sel) => sel.addEventListener('change', () => sel.form.submit()));
    const qr = document.getElementById('qr');
    if (qr && typeof qrcode !== 'undefined') {
      const q = qrcode(0, 'M');
      q.addData(qr.dataset.uri);
      q.make();
      const img = new Image();
      img.src = q.createDataURL(6, 4);
      img.alt = 'QR code for your authenticator app';
      qr.appendChild(img);
    }
  }

  document.addEventListener('DOMContentLoaded', () => {
    accountHelpers();
    const el = document.getElementById('chart-data');
    if (el) {
      const d = JSON.parse(el.textContent);
      if (d.type === 'budget') budgetCharts(d);
      if (d.type === 'scenario') scenarioCharts(d);
      if (d.type === 'compare') compareCharts(d);
    }
    gridEditor();
    adjEditor();
  });
})();
