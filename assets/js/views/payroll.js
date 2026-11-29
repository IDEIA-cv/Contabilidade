// Pessoal: trabalhadores e processamento salarial simplificado (INPS pelas taxas dos Parâmetros fiscais, IRPS indicado).
import { api } from '../api.js';
import { setCrumbs, go, cpath, state } from '../main.js';
import { esc, money, today, fmtDate, toast, modal, confirmDialog, formData, cashSelect, bindCashSelect, MONTHS_FULL } from '../util.js';
import { tableToXlsx } from '../xlsx.js';

export async function render(ctx) {
  if (ctx.params?.[0] === 'processamento' && ctx.params[1]) return renderRun(ctx, Number(ctx.params[1]));
  return renderHome(ctx);
}

const pct = (bp) => (Number(bp) / 100).toLocaleString('pt-PT', { maximumFractionDigits: 2 }) + '%';

async function renderHome({ view }) {
  setCrumbs('Pessoal');
  const [emps, runs, fp] = await Promise.all([api.get('payroll.employees'), api.get('payroll.runs', { year: state.year }), api.get('fiscal.params')]);
  const missing = ['inps_employee_bp', 'inps_employer_bp'].filter((k) => fp[k].value === null);
  view.innerHTML = `
    <div class="page-head"><div><h1>Pessoal</h1><p class="muted">Trabalhadores e processamento mensal de salários: INPS pelas taxas dos Parâmetros fiscais; IRPS pela taxa indicada na ficha ou no mês (a aplicação não tem as tabelas de retenção).</p></div>
      <div class="toolbar"><button id="new-emp">Novo trabalhador</button><button class="primary" id="new-run">Novo processamento</button></div></div>
    ${missing.length ? `<div class="alert warn">Defina primeiro as taxas de INPS (trabalhador e entidade) em <a href="#/${cpath('empresa')}">Empresa e cópias → Parâmetros fiscais</a>.</div>` : ''}
    <div class="card"><h2>Processamentos de ${state.year}</h2><div class="table-wrap"><table>
      <thead><tr><th>Mês</th><th>Data</th><th class="num">Trabalhadores</th><th class="num">Ilíquido</th><th class="num">Líquido</th><th>Estado</th></tr></thead>
      <tbody>${runs.map((r) => `<tr><td><a href="#/${cpath('pessoal/processamento/' + r.id)}">${MONTHS_FULL[r.month - 1]} ${r.year}</a></td><td>${fmtDate(r.date)}</td><td class="num">${r.employees}</td>
        <td class="num">${money(r.gross)}</td><td class="num">${money(r.net)}</td><td>${r.status === 'lancado' ? `<span class="badge good">Lançado</span>${r.payment_entry_id ? ' <span class="badge">Pago</span>' : ''}` : '<span class="badge warn">Rascunho</span>'}</td></tr>`).join('')
        || '<tr><td colspan="6" class="empty">Ainda não há processamentos neste exercício.</td></tr>'}</tbody></table></div></div>
    <div class="card"><h2>Trabalhadores</h2><div class="table-wrap"><table>
      <thead><tr><th>Nome</th><th>NIF</th><th>INPS</th><th>Função</th><th class="num">Vencimento base</th><th class="num">Subsídios</th><th class="num">IRPS</th><th>Estado</th><th></th></tr></thead>
      <tbody>${emps.map((e) => `<tr><td>${esc(e.name)}</td><td class="mono">${esc(e.nif || '')}</td><td class="mono">${esc(e.inps_number || '')}</td><td>${esc(e.role || '')}</td>
        <td class="num">${money(e.base_cents)}</td><td class="num">${money(e.allowance_cents)}${Number(e.allowance_taxable) ? '' : ' <span class="small muted">(fora da base)</span>'}</td><td class="num">${Number(e.irps_bp) ? pct(e.irps_bp) : '—'}</td>
        <td>${Number(e.active) ? '<span class="badge good">Ativo</span>' : '<span class="badge">Inativo</span>'}</td><td><button class="link-btn" data-edit="${e.id}">Alterar</button></td></tr>`).join('')
        || '<tr><td colspan="9" class="empty">Ainda não há trabalhadores.</td></tr>'}</tbody></table></div></div>`;
  const empForm = (e = {}) => modal({
    title: e.id ? e.name : 'Novo trabalhador',
    body: `<div class="form" id="ef">
      <label class="wide">Nome<input name="name" value="${esc(e.name || '')}"></label>
      <label>NIF<input name="nif" class="mono" maxlength="9" value="${esc(e.nif || '')}"></label>
      <label>N.º de INPS<input name="inps_number" class="mono" value="${esc(e.inps_number || '')}"></label>
      <label>Função<input name="role" value="${esc(e.role || '')}"></label>
      <label>Vencimento base mensal<input name="base" class="num" inputmode="decimal" value="${e.base_cents !== undefined ? money(e.base_cents) : ''}"></label>
      <label>Subsídios fixos mensais<input name="allowance" class="num" inputmode="decimal" value="${e.allowance_cents !== undefined ? money(e.allowance_cents) : ''}"></label>
      <label class="check"><input type="checkbox" name="allowance_taxable" ${e.id && !Number(e.allowance_taxable) ? '' : 'checked'}> Subsídios contam para INPS e IRPS</label>
      <label>Taxa de IRPS (%)<input name="irps" class="num" inputmode="decimal" value="${Number(e.irps_bp) ? String(e.irps_bp / 100).replace('.', ',') : ''}" placeholder="vazio = indicar no mês"></label>
      <label>Admissão<input type="date" name="start_date" value="${esc(e.start_date || '')}"></label>
      <label>Saída<input type="date" name="end_date" value="${esc(e.end_date || '')}"></label>
      <label class="wide">IBAN<input name="iban" class="mono" value="${esc(e.iban || '')}"></label>
      <label class="check"><input type="checkbox" name="active" ${e.id && !Number(e.active) ? '' : 'checked'}> Ativo</label></div>`,
    actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => {
      await api.post('payroll.employee_save', { ...formData(el.querySelector('#ef')), id: e.id || '' });
      toast('Trabalhador guardado.', 'good');
      renderHome({ view });
    } }],
  });
  view.querySelector('#new-emp').onclick = () => empForm();
  view.querySelectorAll('[data-edit]').forEach((b) => { b.onclick = () => empForm(emps.find((x) => String(x.id) === b.dataset.edit)); });
  view.querySelector('#new-run').onclick = () => {
    const now = new Date();
    modal({
      title: 'Novo processamento de salários',
      body: `<div class="form" id="rf"><label>Mês<select name="month">${MONTHS_FULL.map((m, i) => `<option value="${i + 1}" ${i === now.getMonth() ? 'selected' : ''}>${m}</option>`).join('')}</select></label>
        <label>Ano<input name="year" class="num" value="${state.year}"></label>
        <label>Data do processamento<input type="date" name="date"><span class="small muted">vazio = último dia do mês</span></label></div>
        <p class="small muted">É criada uma linha por trabalhador ativo, com o vencimento e os subsídios da ficha. Pode depois acrescentar abonos, faltas, IRPS e outros descontos.</p>`,
      actions: [{ label: 'Cancelar' }, { label: 'Criar', primary: true, onClick: async (el) => {
        const r = await api.post('payroll.create', formData(el.querySelector('#rf')));
        go(cpath('pessoal/processamento/' + r.id));
      } }],
    });
  };
}

async function renderRun({ view }, id) {
  const r = await api.get('payroll.get', { id });
  const label = `${MONTHS_FULL[r.month - 1]} ${r.year}`;
  setCrumbs('Pessoal', `Salários de ${label}`);
  const draft = r.status === 'rascunho';
  const names = { base: 'Base', allowance: 'Subsídios', other: 'Outros abonos', absence: 'Faltas', irps: 'IRPS', other_deductions: 'Outros descontos' };
  const cell = (l, k) => draft
    ? `<input name="${k}" class="num" style="width:7.5em" inputmode="decimal" value="${Number(l[k + '_cents']) ? money(l[k + '_cents']) : ''}" aria-label="${names[k]} de ${esc(l.name)}"${k === 'irps' ? ` placeholder="${Number(l.irps_manual) ? '' : 'pela ficha'}" title="${Number(l.irps_manual) ? 'Indicado à mão; apague para voltar à taxa da ficha' : 'Calculado pela taxa da ficha'}"` : ''}>${k === 'irps' && Number(l.irps_manual) ? '<span class="small muted"> manual</span>' : ''}`
    : money(l[k + '_cents']);
  view.innerHTML = `
    <div class="page-head"><div><h1>Salários de ${label}</h1><p>${draft ? '<span class="badge warn">Rascunho</span>' : '<span class="badge good">Lançado</span>'} ${r.payment_entry ? '<span class="badge">Pago</span>' : ''}
      <span class="small muted">INPS trabalhador ${pct(r.inps_employee_bp)} · entidade ${pct(r.inps_employer_bp)} · data ${fmtDate(r.date)}</span></p></div>
      <div class="toolbar"><a class="btn" href="#/${cpath('pessoal')}">Voltar</a><button id="xlsx">Mapa INPS/IRPS (Excel)</button>
        ${draft ? '<button class="danger" id="del">Apagar</button><button class="primary" id="post">Lançar na contabilidade</button>' : ''}
        ${!draft && !r.payment_entry ? '<button id="unpost" class="danger">Anular lançamento</button><button class="primary" id="pay">Registar pagamento</button>' : ''}</div></div>
    <div class="card"><div class="table-wrap"><table id="tbl">
      <thead><tr><th>Trabalhador</th><th>NIF</th><th>INPS</th><th class="num">Base</th><th class="num">Subsídios</th><th class="num">Outros abonos</th><th class="num">Faltas</th><th class="num">Ilíquido</th>
        <th class="num">INPS trab.</th><th class="num">IRPS</th><th class="num">Outros desc.</th><th class="num">Líquido</th><th class="num">INPS entidade</th><th></th></tr></thead>
      <tbody>${r.lines.map((l) => `<tr data-line="${l.id}"><td>${esc(l.name)}</td><td class="mono">${esc(l.nif || '')}</td><td class="mono">${esc(l.inps_number || '')}</td>
        <td class="num">${cell(l, 'base')}</td><td class="num">${cell(l, 'allowance')}</td><td class="num">${cell(l, 'other')}</td><td class="num">${cell(l, 'absence')}</td>
        <td class="num">${money(l.gross_cents)}</td><td class="num">${money(l.inps_employee_cents)}</td><td class="num">${cell(l, 'irps')}</td><td class="num">${cell(l, 'other_deductions')}</td>
        <td class="num"><b>${money(l.net_cents)}</b></td><td class="num">${money(l.inps_employer_cents)}</td>
        <td><a href="${api.href('payroll.payslip', { line: l.id })}" target="_blank" rel="noopener">recibo</a></td></tr>`).join('')}</tbody>
      <tfoot><tr class="total"><td colspan="7">Totais</td><td class="num">${money(r.totals.gross)}</td><td class="num">${money(r.totals.inps_employee)}</td><td class="num">${money(r.totals.irps)}</td>
        <td class="num">${money(r.totals.other_deductions)}</td><td class="num">${money(r.totals.net)}</td><td class="num">${money(r.totals.inps_employer)}</td><td></td></tr></tfoot></table></div>
      ${draft ? '<p class="small muted">Altere os valores e saia do campo para recalcular. O IRPS em branco usa a taxa da ficha do trabalhador.</p>' : ''}
      <p class="small">${r.entry ? `Lançamento <a href="#/${cpath('lancamento/' + r.entry.id)}">${esc(r.entry.journal)}/${r.entry.number}</a>` : ''}${r.payment_entry ? ` · pagamento <a href="#/${cpath('lancamento/' + r.payment_entry.id)}">${esc(r.payment_entry.journal)}/${r.payment_entry.number}</a>` : ''}</p></div>
    <div class="alert info">Total a entregar ao INPS: <b>${money(r.totals.inps_employee + r.totals.inps_employer)}</b> · IRPS retido a entregar: <b>${money(r.totals.irps)}</b>.</div>`;
  if (draft) {
    view.querySelectorAll('tr[data-line] input').forEach((i) => {
      i.addEventListener('change', async () => {
        // envia só o campo alterado: os outros (incluindo o IRPS calculado) ficam como estão no servidor
        try { await api.post('payroll.line_save', { id: i.closest('tr').dataset.line, [i.name]: i.value }); renderRun({ view }, id); } catch (e) { toast(e.message, 'bad'); }
      });
    });
  }
  view.querySelector('#xlsx').onclick = () => tableToXlsx(view.querySelector('#tbl'), `salarios_${r.year}_${String(r.month).padStart(2, '0')}.xlsx`, { sheet: 'Salários', title: `${state.info.name} · Salários de ${label}` });
  view.querySelector('#del')?.addEventListener('click', async () => {
    if (!(await confirmDialog('Apagar processamento', 'O processamento em rascunho é apagado.', 'Apagar'))) return;
    await api.post('payroll.delete', { id }); go(cpath('pessoal'));
  });
  view.querySelector('#post')?.addEventListener('click', async () => {
    if (!(await confirmDialog('Lançar salários', `É criado e validado o lançamento de ${label} no diário de salários.`, 'Lançar'))) return;
    try { await api.post('payroll.post', { id }); toast('Salários lançados.', 'good'); renderRun({ view }, id); } catch (e) { toast(e.message, 'bad'); }
  });
  view.querySelector('#unpost')?.addEventListener('click', async () => {
    if (!(await confirmDialog('Anular lançamento', 'O lançamento é estornado e o processamento volta a rascunho.', 'Anular'))) return;
    try { await api.post('payroll.unpost', { id }); renderRun({ view }, id); } catch (e) { toast(e.message, 'bad'); }
  });
  view.querySelector('#pay')?.addEventListener('click', async () => {
    const meta = await api.get('purchases.meta');
    const m = modal({
      title: `Pagamento dos salários de ${label}`,
      body: `<p>Líquido a pagar: <b>${money(r.totals.net)}</b>.</p><div class="form"><label>Data<input type="date" name="date" value="${today().slice(0, 4) === String(r.year) && today() > r.date ? today() : r.date}"></label>
        <label>Meio de pagamento<select name="payment_method">${Object.entries(meta.payment_methods).map(([k, v]) => `<option value="${k}" ${k === 'TB' ? 'selected' : ''}>${v}</option>`).join('')}</select></label>
        ${cashSelect(meta, 'TB')}</div>`,
      actions: [{ label: 'Cancelar' }, { label: 'Registar', primary: true, onClick: async (el) => {
        await api.post('payroll.pay', { id, ...formData(el.querySelector('.form')) });
        toast('Pagamento registado.', 'good');
        renderRun({ view }, id);
      } }],
    });
    bindCashSelect(m.el, meta);
  });
}
