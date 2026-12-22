// Utilitários de interface: formatação, escape, avisos, janelas modais e exportação CSV.

export const MONTHS = ['Jan', 'Fev', 'Mar', 'Abr', 'Mai', 'Jun', 'Jul', 'Ago', 'Set', 'Out', 'Nov', 'Dez'];
export const MONTHS_FULL = ['Janeiro', 'Fevereiro', 'Março', 'Abril', 'Maio', 'Junho', 'Julho', 'Agosto', 'Setembro', 'Outubro', 'Novembro', 'Dezembro'];

export function esc(v) {
  return String(v ?? '').replace(/[&<>"']/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
}

/** Centavos -> "1 234,56" */
export function money(cents, { blankZero = false } = {}) {
  const n = Number(cents || 0);
  if (blankZero && n === 0) return '';
  const neg = n < 0;
  const abs = Math.abs(n);
  const int = Math.floor(abs / 100).toString().replace(/\B(?=(\d{3})+(?!\d))/g, ' ');
  return (neg ? '-' : '') + int + ',' + String(abs % 100).padStart(2, '0');
}

/** Centavos -> "1,2 M" para eixos de gráficos */
export function compact(cents) {
  const v = Number(cents || 0) / 100;
  const a = Math.abs(v);
  if (a >= 1e9) return (v / 1e9).toFixed(1).replace('.', ',') + ' mM';
  if (a >= 1e6) return (v / 1e6).toFixed(1).replace('.', ',') + ' M';
  if (a >= 1e3) return (v / 1e3).toFixed(0) + ' mil';
  return v.toFixed(0);
}

/** "1.234,56" / "1234.56" -> centavos (mesmas regras que Money::toCents no servidor) */
export function toCents(text) {
  let s = String(text ?? '').trim().replace(/[\s\u00a0$]/g, '');
  if (!s) return 0;
  let neg = false;
  if (s.startsWith('-')) { neg = true; s = s.slice(1); }
  const lc = s.lastIndexOf(','), ld = s.lastIndexOf('.');
  if (lc >= 0 && ld >= 0) s = lc > ld ? s.replace(/\./g, '').replace(',', '.') : s.replace(/,/g, '');
  else if (lc >= 0) s = (s.length - lc - 1 <= 2 && s.split(',').length === 2) ? s.replace(',', '.') : s.replace(/,/g, '');
  else if (ld >= 0) {
    // "1.234.567" ou "1.500" (um ponto seguido de exatamente 3 dígitos = milhares, à portuguesa)
    const int = s.slice(0, ld);
    if ((s.match(/\./g) || []).length > 1 || (s.length - ld - 1 === 3 && int.replace(/^0+/, '') !== '')) s = s.replace(/\./g, '');
  }
  if (!/^\d*(\.\d+)?$/.test(s)) return NaN;
  const [i, f = ''] = s.split('.');
  const c = Number(i || 0) * 100 + Math.round(Number((f + '000').slice(0, 3)) / 10);
  return neg ? -c : c;
}

export function pct(v, digits = 1) {
  return v === null || v === undefined ? '—' : Number(v).toFixed(digits).replace('.', ',') + '%';
}

/** Taxa guardada em pontos base (1500 = 15%) como texto: "15%", "2,5%". */
export function bpText(bp) { return (Number(bp) / 100).toLocaleString('pt-PT', { maximumFractionDigits: 2 }) + '%'; }
/** Código de IVA para listas: taxa (ou "Isento") e o código quando não é o normal (NOR) nem o isento (ISE). */
export function vatLabel(v) { return (Number(v.rate_bp) ? bpText(v.rate_bp) : 'Isento') + (['NOR', 'ISE'].includes(v.code) ? '' : ` (${v.code})`); }

export function signClass(v) { return Number(v) < 0 ? 'neg' : ''; }

/**
 * Data de hoje (AAAA-MM-DD) na hora de Cabo Verde, a mesma do servidor (bootstrap.php). v0.23.1: antes era a data UTC,
 * que entre as 23h e a meia-noite já é amanhã: a fatura nova vinha com data futura e era recusada.
 */
export function today() {
  try {
    return new Intl.DateTimeFormat('en-CA', { timeZone: 'Atlantic/Cape_Verde', year: 'numeric', month: '2-digit', day: '2-digit' }).format(new Date());
  } catch {
    const d = new Date();
    return new Date(d.getTime() - d.getTimezoneOffset() * 60000).toISOString().slice(0, 10);
  }
}

export function fmtDate(iso) {
  if (!iso) return '';
  const [y, m, d] = iso.slice(0, 10).split('-');
  return `${d}/${m}/${y}`;
}

/** Mensagem breve. Aceita também um erro (Error): mostra a mensagem e, se for um erro da aplicação no browser
 *  (não uma recusa do servidor), regista-o para o IdeiaBugCatcher. */
export function toast(message, kind = '') {
  if (message && typeof message === 'object' && 'message' in message) {
    if (kind === 'bad') window.IdeiaBug?.notify(message);
    message = message.message;
  }
  const el = document.createElement('div');
  el.className = 'toast ' + kind;
  el.textContent = message;
  document.getElementById('toasts').appendChild(el);
  setTimeout(() => el.remove(), kind === 'bad' ? 7000 : 3500);
}

/** Janela modal. Devolve { el, close }. `onSubmit` recebe o elemento e pode devolver false para manter aberta. */
export function modal({ title, body, actions = [], wide = false }) {
  const root = document.getElementById('modal-root');
  const back = document.createElement('div');
  back.className = 'modal-back';
  back.innerHTML = `<div class="modal ${wide ? 'wide' : ''}" role="dialog" aria-modal="true" aria-label="${esc(title)}">
      <header><h2>${esc(title)}</h2><button class="icon-btn" data-close aria-label="Fechar">✕</button></header>
      <div class="body">${body}</div>
      <footer></footer></div>`;
  const footer = back.querySelector('footer');
  // fecha também ao mudar de página (antes o diálogo ficava aberto por cima do ecrã seguinte)
  // ao fechar, o foco volta ao botão que abriu o diálogo (teclado e leitores de ecrã não se perdem)
  const opener = document.activeElement;
  const close = () => {
    back.remove(); document.removeEventListener('keydown', onKey); window.removeEventListener('hashchange', close);
    if (opener && opener.isConnected && typeof opener.focus === 'function') opener.focus({ preventScroll: true });
  };
  const onKey = (e) => {
    if (!back.isConnected || root.lastElementChild !== back) return; // só o diálogo de cima reage
    if (e.key === 'Escape') { close(); return; }
    if (e.key !== 'Tab') return;
    // Tab e Shift+Tab ficam dentro do diálogo (aria-modal)
    const f = [...back.querySelectorAll('a[href], button:not([disabled]), input:not([disabled]):not([type=hidden]), select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')].filter((x) => x.offsetParent !== null);
    if (!f.length) return;
    const first = f[0]; const last = f[f.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    else if (!back.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
  };
  document.addEventListener('keydown', onKey);
  window.addEventListener('hashchange', close);
  back.addEventListener('mousedown', (e) => { if (e.target === back) close(); });
  back.querySelector('[data-close]').onclick = close;
  for (const a of actions) {
    const b = document.createElement('button');
    b.textContent = a.label;
    if (a.primary) b.className = 'primary';
    if (a.danger) b.className = 'danger';
    b.onclick = async () => {
      if (!a.onClick) return close();
      b.disabled = true;
      try {
        const r = await a.onClick(back);
        if (r !== false) close();
      } catch (err) {
        toast(err, 'bad');
      } finally { b.disabled = false; }
    };
    footer.appendChild(b);
  }
  if (!actions.length) footer.remove();
  root.appendChild(back);
  const first = back.querySelector('input, select, textarea, button.primary');
  if (first) first.focus();
  return { el: back, close };
}

/** Confirmação. `message` é HTML (dados por esc()). `danger`: para apagar ou anular (docs/33-design-system.md). */
export function confirmDialog(title, message, label = 'Confirmar', { danger = false } = {}) {
  return new Promise((resolve) => {
    const m = modal({
      title, body: `<p>${message}</p>`,
      actions: [{ label: 'Cancelar', onClick: () => resolve(false) }, { label, primary: !danger, danger, onClick: () => resolve(true) }],
    });
    m.el.querySelector('[data-close]').addEventListener('click', () => resolve(false));
  });
}

/**
 * Campo "Conta de caixa/banco" (contas de tesouraria de movimento). meta: { cash_accounts, cash_defaults: {cash, bank} }.
 * Por omissão: caixa para numerário, banco para os outros meios. Se a conta por omissão não for de movimento, obriga a escolher.
 */
export function cashSelect(meta, method, current = '') {
  const list = meta.cash_accounts || [];
  const def = (method === 'NU' || !method) ? meta.cash_defaults?.cash : meta.cash_defaults?.bank;
  const val = current || def || '';
  const has = list.some((a) => a.code === val);
  return `<label>Conta de caixa/banco<select name="cash_account" data-cash>
    ${has ? '' : `<option value="" selected>Escolha a conta${val ? ` (${esc(val)} não é de movimento)` : ''}</option>`}
    ${list.map((a) => `<option value="${esc(a.code)}" ${a.code === val ? 'selected' : ''}>${esc(a.code)} · ${esc(a.name)}</option>`).join('')}</select></label>`;
}

/** Ao mudar o meio de pagamento, propõe a conta por omissão (caixa ou banco) enquanto o utilizador não escolher outra. */
export function bindCashSelect(root, meta) {
  const pm = root.querySelector('[name=payment_method]');
  const sel = root.querySelector('[data-cash]');
  if (!pm || !sel) return;
  let touched = false;
  sel.addEventListener('change', () => { touched = true; });
  pm.addEventListener('change', () => {
    if (touched) return;
    const def = pm.value === 'NU' ? meta.cash_defaults?.cash : meta.cash_defaults?.bank;
    if ([...sel.options].some((o) => o.value === def && def)) {
      sel.value = def;
      return;
    }
    // a conta por omissão deste meio não é de movimento: obriga a escolher (não deixa ficar a conta do outro meio)
    let blank = sel.querySelector('option[value=""]');
    if (!blank) {
      blank = document.createElement('option');
      blank.value = '';
      sel.prepend(blank);
    }
    blank.textContent = `Escolha a conta${def ? ` (${def} não é de movimento)` : ''}`;
    sel.value = '';
  });
}

/** Lê os campos de um formulário (name -> valor). */
export function formData(el) {
  const out = {};
  el.querySelectorAll('[name]').forEach((i) => {
    out[i.name] = i.type === 'checkbox' ? i.checked : i.value;
  });
  return out;
}

/** Exporta uma tabela HTML para CSV (separador ;, compatível com Excel PT). */
export function tableToCsv(table, filename) {
  const rows = [...table.querySelectorAll('tr')].map((tr) => [...tr.children].map((td) => {
    let t = td.innerText.replace(/\s+/g, ' ').trim();
    if (td.classList.contains('num')) t = t.replace(/ /g, '');
    return '"' + t.replace(/"/g, '""') + '"';
  }).join(';'));
  const blob = new Blob(['﻿' + rows.join('\r\n')], { type: 'text/csv;charset=utf-8' });
  const a = document.createElement('a');
  a.href = URL.createObjectURL(blob);
  a.download = filename;
  a.click();
  setTimeout(() => URL.revokeObjectURL(a.href), 1000);
}

export function debounce(fn, ms = 250) {
  let t;
  return (...args) => { clearTimeout(t); t = setTimeout(() => fn(...args), ms); };
}

export function monthOptions(selected) {
  return MONTHS_FULL.map((m, i) => `<option value="${i + 1}" ${Number(selected) === i + 1 ? 'selected' : ''}>${m}</option>`).join('');
}

/** Navegação entre páginas. onGo(novoOffset). Devolve '' quando cabe tudo numa página. */
export const PAGE_SIZES = [25, 50, 100, 200];

/** Linhas por página escolhidas pelo utilizador (guardado neste browser). */
export function pageSize(def = 50) {
  try {
    const n = Number(localStorage.getItem('ideia.pageSize'));
    return PAGE_SIZES.includes(n) ? n : def;
  } catch { return def; }
}

/**
 * Barra de paginação. Mostra sempre o total; os botões só aparecem com mais de uma página.
 * sizes: mostra "Por página" (a escolha fica guardada e bindPager chama onGo(0, tamanho)).
 */
export function pager(total, offset, limit, label = 'linhas', { sizes = false, bottom = false } = {}) {
  // duas barras na mesma página (topo e fundo) precisam de nomes diferentes para os leitores de ecrã
  const aria = bottom ? 'Paginação (fundo da lista)' : 'Paginação';
  if (!limit || !total) return '';
  const pages = Math.ceil(total / limit);
  if (pages <= 1 && !sizes) return '';
  const page = Math.floor(offset / limit) + 1;
  const sizeSel = sizes ? `<label class="pager-size">Por página <select data-size aria-label="Linhas por página">${PAGE_SIZES.map((n) => `<option ${n === limit ? 'selected' : ''}>${n}</option>`).join('')}</select></label>` : '';
  if (pages <= 1) return `<nav class="pager no-print" aria-label="${aria}"><span>${total} ${label}</span>${total > PAGE_SIZES[0] ? sizeSel : ''}</nav>`;
  return `<nav class="pager no-print" aria-label="${aria}">
    <button data-off="0" ${page === 1 ? 'disabled' : ''} aria-label="Primeira página">«</button>
    <button data-off="${Math.max(0, offset - limit)}" ${page === 1 ? 'disabled' : ''}>‹ Anterior</button>
    <span>Página ${page} de ${pages} · ${offset + 1}–${Math.min(offset + limit, total)} de ${total} ${label}</span>
    <button data-off="${offset + limit}" ${page === pages ? 'disabled' : ''}>Seguinte ›</button>
    <button data-off="${(pages - 1) * limit}" ${page === pages ? 'disabled' : ''} aria-label="Última página">»</button>${sizeSel}</nav>`;
}

export function bindPager(root, onGo) {
  root.querySelectorAll('.pager [data-off]').forEach((b) => { b.onclick = () => onGo(Number(b.dataset.off)); });
  root.querySelectorAll('.pager [data-size]').forEach((sel) => {
    sel.onchange = () => {
      try { localStorage.setItem('ideia.pageSize', sel.value); } catch { /* sem armazenamento: vale só agora */ }
      onGo(0, Number(sel.value));
    };
  });
}

/** Explica os saldos que vêm de anos ainda sem abertura no exercício $year (stats.dashboard e stats.ratios: carried_years). */
export function carriedText(years, year) {
  const list = years.length > 1 ? `${years[0]} a ${years[years.length - 1]}` : String(years[0]);
  return `Os saldos de caixa, bancos e dívidas incluem o que vem de ${list}, porque ${year} ainda não tem lançamento de abertura. O Balanço, o balancete e os extratos de conta só mostram esses saldos depois de fechar ${list} e abrir o ano seguinte, em Exercícios e fecho.`;
}
