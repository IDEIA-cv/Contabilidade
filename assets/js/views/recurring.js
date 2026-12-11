// Avenças: faturas recorrentes (mensais, trimestrais…) geradas em rascunho e emitidas quando o utilizador confirma.
import { api } from '../api.js';
import { setCrumbs, cpath, state } from '../main.js';
import { esc, money, today, fmtDate, toast, modal, confirmDialog, formData } from '../util.js';

let META = null;
const STATE = (r) => (!Number(r.active) ? ['Inativa', ''] : r.finished ? ['Terminada', ''] : Number(r.pending) ? ['Por faturar', 'warn'] : ['Em dia', 'good']);
const saleVats = () => state.info.vat_codes.filter((v) => v.kind !== 'dedutivel' && Number(v.active ?? 1));
const vatText = (v) => (Number(v.rate_bp) ? (Number(v.rate_bp) / 100).toLocaleString('pt-PT') + '%' : 'Isento') + (['NOR', 'ISE'].includes(v.code) ? '' : ` (${v.code})`);

export async function render({ view }) {
  setCrumbs('Vendas', 'Avenças');
  META ??= await api.get('sales.meta');
  const { rows, summary: s, frequencies } = await api.get('recurring.list');
  const due = rows.filter((r) => Number(r.pending) > 0);
  view.innerHTML = `
    <div class="page-head"><div><h1>Avenças</h1><p class="muted">Faturas que se repetem todos os meses (ou de 2, 3, 6 ou 12 em 12 meses) para o mesmo cliente: contratos de serviços, rendas, manutenção.</p></div>
      <div class="toolbar"><button data-new id="new">Nova avença</button>${due.length ? `<button class="primary" data-new id="gen">Gerar faturas (${s.periods})</button>` : ''}</div></div>
    ${due.length ? `<div class="alert warn" id="due-alert">Há ${s.periods} fatura(s) de ${due.length} avença(s) por gerar até hoje. Os documentos são criados em <b>rascunho</b>: confira-os e emita-os depois.</div>` : ''}
    ${s.drafts ? `<div class="alert info">Há ${s.drafts} documento(s) gerados por avenças ainda em rascunho (não foram emitidos nem comunicados à e-Fatura). <button class="link-btn" data-new id="issue-drafts">Emitir os rascunhos</button> · <a href="#/${cpath('vendas?status=rascunho')}">Ver rascunhos</a></div>` : ''}
    <div class="kpis">
      <div class="kpi"><div class="label">Avenças ativas</div><div class="value">${s.active}</div><div class="small muted">${rows.length} no total</div></div>
      <div class="kpi"><div class="label">Faturação mensal recorrente</div><div class="value">${money(s.monthly_cents)}</div><div class="small muted">com IVA, média por mês</div></div>
      <div class="kpi"><div class="label">Por faturar até hoje</div><div class="value ${s.periods ? 'neg' : ''}">${s.periods}</div><div class="small muted">fatura(s) de ${s.due} avença(s)</div></div>
    </div>
    <div class="card"><div class="table-wrap"><table id="t-rec"><caption class="sr-only">Avenças</caption>
      <thead><tr><th>Avença</th><th>Periodicidade</th><th class="num">Valor</th><th>Próxima fatura</th><th>Última fatura</th><th>Estado</th><th class="no-print"><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${rows.map((r) => { const [sl, sc] = STATE(r); return `<tr class="clickable" data-id="${r.id}">
        <td><b>${esc(r.name)}</b><div class="small muted">${esc(r.customer)}${r.nif ? ` · <span class="mono">${esc(r.nif)}</span>` : ''} · ${esc(META.types[r.doc_type].name)}</div></td>
        <td>${esc(r.frequency_name)}</td>
        <td class="num">${money(r.total_cents)}</td>
        <td>${r.finished ? '—' : fmtDate(r.next_date)}${r.end_date ? `<div class="small muted">até ${fmtDate(r.end_date)}</div>` : ''}</td>
        <td>${r.last_doc_id ? `<a href="#/${cpath('vendas/' + r.last_doc_id)}" data-stop>${esc(r.last_doc_no || 'Rascunho')}</a><div class="small muted">${fmtDate(r.last_doc_date)} · ${r.docs} doc.</div>` : '<span class="muted">—</span>'}</td>
        <td><span class="badge ${sc}">${sl}${Number(r.pending) > 1 ? ` (${r.pending})` : ''}</span></td>
        <td class="no-print">${Number(r.pending) ? `<button data-new data-gen="${r.id}">Gerar</button>` : ''}</td></tr>`; }).join('')
        || '<tr><td colspan="7" class="empty">Ainda não há avenças. Crie uma para cada cliente a quem fatura sempre o mesmo serviço.</td></tr>'}</tbody></table></div>
      <p class="small muted">Nas descrições das linhas e nas observações pode escrever <code>{mes}</code>, <code>{ano}</code> ou <code>{periodo}</code>: são trocados pelo período faturado (ex.: "Avença de {mes} de {ano}" → "Avença de novembro de 2026").</p></div>`;
  const reload = () => render({ view });
  view.querySelector('#new').onclick = () => editor(null, frequencies, reload);
  view.querySelector('#gen')?.addEventListener('click', () => generateDialog(due, null, reload));
  view.querySelector('#issue-drafts')?.addEventListener('click', () => issueDrafts(s.drafts, reload));
  view.querySelectorAll('[data-gen]').forEach((b) => { b.onclick = (e) => { e.stopPropagation(); generateDialog(due, Number(b.dataset.gen), reload); }; });
  view.querySelectorAll('[data-stop]').forEach((a) => { a.onclick = (e) => e.stopPropagation(); });
  view.querySelectorAll('tr[data-id]').forEach((tr) => { tr.onclick = async () => editor(await api.get('recurring.get', { id: tr.dataset.id }), frequencies, reload); });
}

/** Linha do editor: artigo (opcional), descrição, quantidade, preço, IVA, motivo de isenção e retenção. */
function lineRow(l, items) {
  const vats = saleVats();
  const vat = l.vat_code || 'NOR';
  const exempt = Number(vats.find((v) => v.code === vat)?.rate_bp ?? 1) === 0;
  return `<tr>
    <td><select name="item_id" aria-label="Artigo"><option value="">—</option>${items.map((i) => `<option value="${i.id}" ${String(l.item_id ?? '') === String(i.id) ? 'selected' : ''}>${esc(i.code)} ${esc(i.name)}</option>`).join('')}</select></td>
    <td><input name="description" value="${esc(l.description ?? '')}" placeholder="Serviço de {mes} de {ano}" aria-label="Descrição"></td>
    <td><input name="qty" value="${esc(l.qty ?? '1')}" class="num" style="width:5em" aria-label="Quantidade"></td>
    <td><input name="price" value="${esc(l.price ?? '')}" class="num" style="width:8em" aria-label="Preço sem IVA"></td>
    <td><select name="vat_code" aria-label="IVA">${vats.map((v) => `<option value="${v.code}" ${v.code === vat ? 'selected' : ''}>${esc(vatText(v))}</option>`).join('')}</select>
      <select name="exemption" aria-label="Motivo de isenção" ${exempt ? '' : 'hidden'}><option value="">Motivo de isenção…</option>${Object.entries(META.exemptions).map(([k, v]) => `<option value="${k}" ${String(l.exemption ?? '') === k ? 'selected' : ''}>${k} — ${esc(v)}</option>`).join('')}</select></td>
    <td><input name="withholding" value="${esc(l.withholding ?? '')}" class="num" style="width:4em" placeholder="0" aria-label="Retenção %"></td>
    <td><button type="button" class="icon-btn" data-rm aria-label="Remover linha">✕</button></td></tr>`;
}

async function editor(r, frequencies, done) {
  const [parties, items] = await Promise.all([api.get('thirdparties.list'), api.get('items.list')]);
  const customers = parties.filter((t) => t.kind !== 'F');
  const activeItems = items.filter((i) => Number(i.active ?? 1));
  const d = r || { doc_type: 'FT', frequency: 1, next_date: today(), active: 1, lines: [{ qty: '1' }] };
  const T = META.types;
  const m = modal({
    title: r ? `Avença: ${r.name}` : 'Nova avença',
    wide: true,
    body: `<form class="form" id="rec-form">
        <label class="wide">Nome<input name="name" value="${esc(d.name ?? '')}" placeholder="Avença mensal de contabilidade" required></label>
        <label class="wide">Cliente<select name="third_party" required><option value="">Escolha o cliente…</option>${customers.map((c) => `<option value="${c.id}" ${String(d.third_party ?? '') === String(c.id) ? 'selected' : ''}>${esc(c.name)}${c.nif ? ' — ' + esc(c.nif) : ''}</option>`).join('')}</select></label>
        <label>Documento<select name="doc_type">${['FT', 'FR'].map((t) => `<option value="${t}" ${d.doc_type === t ? 'selected' : ''}>${esc(T[t].name)}</option>`).join('')}</select></label>
        <label>Periodicidade<select name="frequency">${Object.entries(frequencies).map(([k, v]) => `<option value="${k}" ${String(d.frequency) === k ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></label>
        <label>Próxima fatura<input type="date" name="next_date" value="${esc(d.next_date)}" required></label>
        <label>Termina em <span class="muted small">(opcional)</span><input type="date" name="end_date" value="${esc(d.end_date ?? '')}"></label>
        <label data-ft>Prazo de pagamento (dias)<input name="due_days" inputmode="numeric" value="${esc(d.due_days ?? '')}" placeholder="${T.FT.due}"></label>
        <label>Meio de pagamento<select name="payment_method"><option value="">${d.doc_type === 'FR' ? 'Transferência bancária' : '—'}</option>${Object.entries(META.payment_methods).map(([k, v]) => `<option value="${k}" ${d.payment_method === k ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></label>
        <label class="wide">Observações no documento<input name="notes" value="${esc(d.notes ?? '')}" placeholder="Serviços de {periodo}"></label>
        <label class="check"><input type="checkbox" name="active" value="1" ${Number(d.active) ? 'checked' : ''}> Ativa (desmarque para suspender sem apagar)</label>
      </form>
      <h3 style="margin:16px 0 4px">Linhas</h3>
      <div class="table-wrap"><table class="lines" id="rec-lines"><thead><tr><th>Artigo</th><th>Descrição</th><th class="num">Qtd.</th><th class="num">Preço s/ IVA</th><th>IVA</th><th class="num">Ret. %</th><th><span class="sr-only">Ações</span></th></tr></thead>
        <tbody>${d.lines.map((l) => lineRow(l, activeItems)).join('')}</tbody></table></div>
      <button type="button" id="add-line" style="margin-top:6px">+ Linha</button>
      ${r?.history?.length ? `<h3 style="margin:16px 0 4px">Documentos gerados</h3><div class="table-wrap"><table><thead><tr><th>Documento</th><th>Data</th><th>Observações</th><th class="num">Total</th><th>Estado</th></tr></thead><tbody>
        ${r.history.map((h) => `<tr><td><a href="#/${cpath('vendas/' + h.id)}" data-close-link>${esc(h.doc_no || T[h.type].name + ' (rascunho)')}</a></td><td>${fmtDate(h.date)}</td><td class="small">${esc(h.notes || '')}</td><td class="num">${money(h.total_cents)}</td><td>${esc(h.status)}</td></tr>`).join('')}</tbody></table></div>` : ''}`,
    actions: [
      ...(r ? [{ label: 'Apagar', danger: true, onClick: async () => {
        if (!(await confirmDialog('Apagar avença', `Apagar a avença "${esc(r.name)}"? Os documentos já gerados mantêm-se.`, 'Apagar'))) return false;
        await api.post('recurring.delete', { id: r.id });
        toast('Avença apagada.', 'good');
        done();
      } }] : []),
      { label: 'Cancelar' },
      { label: 'Guardar avença', primary: true, onClick: async (el) => {
        const f = formData(el.querySelector('#rec-form'));
        const lines = [...el.querySelectorAll('#rec-lines tbody tr')].map((tr) => Object.fromEntries([...tr.querySelectorAll('input, select')].map((i) => [i.name, i.hidden ? '' : i.value])));
        await api.post('recurring.save', { ...f, active: el.querySelector('[name=active]').checked ? 1 : 0, id: r?.id || '', rev: r?.rev || '', lines });
        toast('Avença guardada.', 'good');
        done();
      } },
    ],
  });
  const el = m.el;
  el.querySelector('#rec-form').onsubmit = (e) => e.preventDefault();
  el.querySelectorAll('[data-close-link]').forEach((a) => a.addEventListener('click', () => m.close()));
  const body = el.querySelector('#rec-lines tbody');
  const bindRow = (tr) => {
    tr.querySelector('[data-rm]').onclick = () => { if (body.children.length > 1) tr.remove(); };
    const vat = tr.querySelector('[name=vat_code]');
    const ex = tr.querySelector('[name=exemption]');
    const syncExempt = () => { ex.hidden = Number(saleVats().find((v) => v.code === vat.value)?.rate_bp ?? 1) !== 0; };
    vat.onchange = syncExempt;
    tr.querySelector('[name=item_id]').onchange = (e) => {
      const it = activeItems.find((i) => String(i.id) === e.target.value);
      if (!it) return;
      const desc = tr.querySelector('[name=description]');
      if (!desc.value) desc.value = it.name;
      tr.querySelector('[name=price]').value = (Number(it.price_cents) / 100).toLocaleString('pt-PT', { minimumFractionDigits: 2 });
      vat.value = it.vat_code || 'NOR';
      if (it.exemption) ex.value = it.exemption;
      syncExempt();
    };
  };
  [...body.children].forEach(bindRow);
  el.querySelector('#add-line').onclick = () => { body.insertAdjacentHTML('beforeend', lineRow({ qty: '1' }, activeItems)); bindRow(body.lastElementChild); };
  const type = el.querySelector('[name=doc_type]');
  const syncType = () => { el.querySelector('[data-ft]').hidden = type.value !== 'FT'; };
  type.onchange = syncType;
  syncType();
}

/** Gerar as faturas das avenças por faturar: em rascunho (recomendado) ou emitidas já. */
function generateDialog(due, only, done) {
  const list = only ? due.filter((r) => Number(r.id) === only) : due;
  const efatura = META.efatura;
  const m = modal({
    title: 'Gerar faturas das avenças',
    wide: true,
    body: `<p class="muted" style="margin-top:0">Cria um documento por cada período por faturar até à data indicada (que é também a data dos documentos).</p>
      <div class="table-wrap"><table><thead><tr><th><input type="checkbox" id="g-all" checked aria-label="Todas"></th><th>Avença</th><th>Cliente</th><th class="num">Faturas</th><th class="num">Valor de cada</th></tr></thead>
        <tbody>${list.map((r) => `<tr><td><input type="checkbox" name="g" value="${r.id}" checked aria-label="${esc(r.name)}"></td><td>${esc(r.name)}</td><td>${esc(r.customer)}</td><td class="num">${r.pending}</td><td class="num">${money(r.total_cents)}</td></tr>`).join('')}</tbody></table></div>
      <div class="form" style="margin-top:12px">
        <label>Data dos documentos<input type="date" name="date" value="${today()}" max="${today()}"></label>
        <fieldset class="wide" style="border:0;padding:0;margin:0"><legend class="small muted">Depois de gerar</legend>
          <label class="check"><input type="radio" name="mode" value="draft" checked> Deixar em rascunho para conferir e emitir depois (recomendado)</label>
          <label class="check"><input type="radio" name="mode" value="issue"> Emitir já${efatura ? ' e preparar a comunicação à e-Fatura' : ''}</label></fieldset>
      </div>
      <p class="alert warn small" id="g-warn" hidden>A emissão é definitiva: os documentos ficam numerados${efatura ? ', são comunicados à e-Fatura' : ''} e lançados na contabilidade. Para corrigir depois é preciso uma nota de crédito.</p>`,
    actions: [{ label: 'Cancelar' }, { label: 'Gerar', primary: true, onClick: async (el) => {
      const ids = [...el.querySelectorAll('[name=g]:checked')].map((c) => Number(c.value));
      if (!ids.length) { toast('Escolha pelo menos uma avença.', 'bad'); return false; }
      const issue = el.querySelector('[name=mode]:checked').value === 'issue';
      const res = await api.post('recurring.generate', { ids, date: el.querySelector('[name=date]').value, issue: issue ? 1 : 0 });
      resultDialog(res.created, res.errors, issue ? 'emitidos' : 'gerados em rascunho');
      done();
    } }],
  });
  const { el } = m;
  el.querySelectorAll('[name=mode]').forEach((r) => { r.onchange = () => { el.querySelector('#g-warn').hidden = el.querySelector('[name=mode]:checked').value !== 'issue'; }; });
  const allBox = el.querySelector('#g-all');
  allBox.onchange = () => el.querySelectorAll('[name=g]').forEach((c) => { c.checked = allBox.checked; });
}

async function issueDrafts(n, done) {
  const efatura = META.efatura;
  if (!(await confirmDialog('Emitir rascunhos das avenças', `Emitir os ${n} documento(s) em rascunho gerados pelas avenças? A emissão é definitiva: ficam numerados${efatura ? ', são comunicados à e-Fatura' : ''} e lançados na contabilidade.`, 'Emitir'))) return;
  const res = await api.post('recurring.issue', {});
  resultDialog(res.issued.map((x) => ({ ...x, status: 'emitido' })), res.errors, 'emitidos');
  done();
}

function resultDialog(created, errors, verb) {
  const m = modal({
    title: created.length ? `${created.length} documento(s) ${verb}` : 'Nenhum documento criado',
    body: `${created.length ? `<div class="table-wrap"><table><thead><tr><th>Documento</th><th>Avença</th><th>Período</th><th class="num">Total</th></tr></thead><tbody>
        ${created.map((c) => `<tr><td><a href="#/${cpath('vendas/' + c.id)}" data-close-link>${esc(c.doc_no || 'Rascunho')}</a></td><td>${esc(c.name || '')}</td><td>${esc(c.period || '')}</td><td class="num">${money(c.total_cents)}</td></tr>`).join('')}</tbody></table></div>` : ''}
      ${errors.length ? `<div class="alert bad" style="margin-top:12px"><b>A corrigir:</b><ul style="margin:4px 0 0">${errors.map((e) => `<li>${esc(e.name || '')}: ${esc(e.message)}</li>`).join('')}</ul></div>` : ''}
      ${created.some((c) => c.status === 'rascunho') ? `<p class="small muted">Os rascunhos estão em <a href="#/${cpath('vendas?status=rascunho')}" data-close-link>Vendas → rascunhos</a>. Confira-os e emita-os aqui (Emitir os rascunhos) ou um a um.</p>` : ''}`,
    actions: [{ label: 'Fechar', primary: true }],
  });
  m.el.querySelectorAll('[data-close-link]').forEach((a) => a.addEventListener('click', () => m.close()));
  if (!created.length && !errors.length) toast('Não havia nada por gerar.', '');
}
