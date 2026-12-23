// Pessoal: trabalhadores, tipos de abono, processamento salarial (INPS pelas taxas e IRPS pela tabela de retenção dos Parâmetros fiscais),
// obrigações do dia 15 (INPS e IRPS) ligadas ao pagamento e avisos (salário mínimo, NIF, n.º de INPS).
import { api } from '../api.js';
import { setCrumbs, go, cpath, state } from '../main.js';
import { esc, money, today, fmtDate, toast, modal, confirmDialog, formData, cashSelect, bindCashSelect, MONTHS_FULL, bpText } from '../util.js';
import { tableToXlsx } from '../xlsx.js';
import { sendByEmail } from '../email.js';
import { irpsTableEditor, fiscalFormData, fillPublished } from '../fiscal-form.js';

export async function render(ctx) {
  if (state.auth?.user && !state.auth.user.payroll) {
    ctx.view.innerHTML = `<div class="page-head"><div><h1>Pessoal</h1></div></div>
      <div class="card"><p>Não tem acesso ao Pessoal. Os salários e os dados dos trabalhadores só são visíveis para quem os processa
      (Código Laboral, arts. 45.º e 47.º). Peça ao administrador para lhe dar o acesso em Empresa e cópias → Utilizadores e acessos.</p></div>`;
    return;
  }
  if (ctx.params?.[0] === 'processamento' && ctx.params[1]) return renderRun(ctx, Number(ctx.params[1]));
  if (ctx.params?.[0] === 'simulador') return renderSimulator(ctx);
  if (ctx.params?.[0] === 'faltas') return (await import('./attendance.js')).render(ctx);
  if (ctx.params?.[0] === 'ferias') return (await import('./leave.js')).render(ctx);
  if (ctx.params?.[0] === 'importar') return (await import('./payroll-import.js')).render(ctx);
  if (ctx.params?.[0] === 'mapa-anual') return (await import('./payroll-annual.js')).render(ctx);
  if (ctx.params?.[0] === 'dpr') return (await import('./dpr.js')).render(ctx);
  return renderHome(ctx);
}

// passo "Horário e acréscimos" do assistente (v0.20) e férias (v0.22)
const LABOUR_KEYS = ['work_week_hours', 'overtime_bp', 'overtime_rest_bp', 'night_bp', 'leave_days', 'leave_max_days'];
const pct = bpText;
const yes = (v) => (Number(v) ? 'Sim' : 'Não');
const STATUS = {
  atraso: '<span class="badge bad">Em atraso</span>',
  por_pagar: '<span class="badge warn">Por pagar</span>',
  pago: '<span class="badge good">Pago</span>',
  rascunho: '<span class="badge">Processamento em rascunho</span>',
  sem_valor: '<span class="badge">Nada a pagar</span>',
  historico: '<span class="badge">Fora do Pessoal</span>',
  por_exportar: '<span class="badge warn">Por exportar</span>',
  exportada: '<span class="badge good">Exportada</span>',
};
/** Ação de uma obrigação: o lançamento do pagamento, registar o pagamento ou, na DPR, exportar / ver a exportação. */
const dprAction = (o, y, m) => `<a href="#/${cpath('pessoal/dpr')}?ano=${y}&mes=${m}">${o.status === 'exportada' ? `exportada a ${fmtDate(o.exported_at)}` : 'Exportar a DPR'}</a>`;
const warnBadge = (w) => (w?.length ? ` <span class="badge warn" title="${esc(w.join(' '))}">${w.length} aviso${w.length > 1 ? 's' : ''}</span>` : '');
const warnList = (w) => (w?.length ? `<div class="small warn-text">${w.map(esc).join('<br>')}</div>` : '');
const CONTRACTS = { sem_termo: 'Sem termo', termo: 'A termo', outro: 'Outro' };
// v0.27: DPR (Declaração Periódica de Rendimentos): tipologia do trabalhador e linha própria dos abonos de retenção autónoma
const DPR_TYPES = { 'A.1': 'A.1 · Trabalhador dependente', 'A.2': 'A.2 · Pensionista', 'A.3': 'A.3 · Trabalhador isento', 'A.4': 'A.4 · Não residente', 'A.5': 'A.5 · Retenções especiais' };
const DPR_PERIODS = { 13: 'Subsídio de Natal (13)', 14: 'Prémio de produtividade (14)', 15: 'Subsídio de férias (15)' };
const DEDUCTIONS = {
  judicial: 'Penhora ou desconto judicial',
  indemnizacao: 'Indemnização à empresa (decisão judicial)',
  multa: 'Multa disciplinar',
  servico: 'Refeição, habitação ou serviço pedido',
  adiantamento: 'Adiantamento por conta do salário',
  sindicato: 'Quota sindical',
  seguro: 'Seguro pago pelo trabalhador',
  outro: 'Outro desconto autorizado pelo trabalhador',
};
const contractLabel = (e) => [e.contract_type && e.contract_type !== 'sem_termo' ? `${CONTRACTS[e.contract_type] || ''}${e.contract_end ? ' até ' + fmtDate(e.contract_end) : ''}` : '',
  e.weekly_hours ? `${e.weekly_hours} h/semana` : ''].filter(Boolean).map(esc).join(' · ');
/** Empresas onde o assistente já abriu sozinho nesta sessão (não volta a abrir a cada recarga do ecrã). */
const wizardShown = new Set();
const irpsLabel = (e) => (e.irps_mode === 'tabela' ? 'Tabela' : (Number(e.irps_bp) ? pct(e.irps_bp) : 'Taxa 0% (indicar no mês)'));

/** Constrói uma tabela (fora do ecrã) a partir de linhas de dados, para exportar para Excel. */
function dataTable(head, rows, foot) {
  const t = document.createElement('table');
  const cell = (tag, v) => `<${tag}${typeof v === 'number' ? ' class="num"' : ''}>${typeof v === 'number' ? money(v) : esc(v ?? '')}</${tag}>`;
  t.innerHTML = `<thead><tr>${head.map((h) => `<th>${esc(h)}</th>`).join('')}</tr></thead><tbody>${rows.map((r) => `<tr>${r.map((v) => cell('td', v)).join('')}</tr>`).join('')}</tbody>`
    + (foot ? `<tfoot><tr class="total">${foot.map((v) => cell('td', v)).join('')}</tr></tfoot>` : '');
  return t;
}

/** Janela de pagamento (salários líquidos ou obrigação do dia 15). */
async function payModal({ title, text, date, onPay }) {
  const meta = await api.get('purchases.meta');
  const m = modal({
    title,
    body: `<p>${text}</p><div class="form"><label>Data<input type="date" name="date" value="${esc(date)}"></label>
      <label>Meio de pagamento<select name="payment_method">${Object.entries(meta.payment_methods).map(([k, v]) => `<option value="${k}" ${k === 'TB' ? 'selected' : ''}>${v}</option>`).join('')}</select></label>
      ${cashSelect(meta, 'TB')}</div>`,
    actions: [{ label: 'Cancelar' }, { label: 'Registar', primary: true, onClick: (el) => onPay(formData(el.querySelector('.form'))) }],
  });
  bindCashSelect(m.el, meta);
}

/** Data proposta para pagar uma obrigação: hoje se for no ano do processamento, senão a data-limite. */
const proposeDate = (o, run) => (today().slice(0, 4) === String(run.year) || today() <= o.due ? (today() < run.date ? run.date : today()) : o.due);

function payObligation(o, run, after) {
  return payModal({
    title: `Pagamento: ${o.label} de ${MONTHS_FULL[run.month - 1]} ${run.year}`,
    text: `Valor: <b>${money(o.amount)}</b> · data-limite ${fmtDate(o.due)}.`,
    date: proposeDate(o, run),
    onPay: async (d) => { await api.post('payroll.pay_obligation', { id: run.id, kind: o.kind, ...d }); toast('Pagamento registado.', 'good'); after(); },
  });
}

/** Editor de uma lista de abonos [{item_id, amount_cents}] com os tipos disponíveis. */
function itemsEditor(container, types, items) {
  const opts = (sel) => `<option value="">Escolha o tipo</option>${types.filter((t) => Number(t.active) || String(t.id) === String(sel)).map((t) => `<option value="${t.id}" ${String(t.id) === String(sel) ? 'selected' : ''}>${esc(t.name)}</option>`).join('')}`;
  const flags = (id) => {
    const t = types.find((x) => String(x.id) === String(id));
    return t ? `INPS ${yes(t.inps)} · IRPS ${yes(t.irps)}${Number(t.irps_separate) ? ' · retenção autónoma' : ''}` : '';
  };
  const row = (it = {}) => `<tr><td><select name="item_id" aria-label="Tipo de abono">${opts(it.item_id)}</select><div class="small muted" data-flags>${flags(it.item_id)}</div></td>
    <td><input name="amount" class="num" style="width:9em" inputmode="decimal" aria-label="Valor do abono" value="${it.amount_cents !== undefined ? money(it.amount_cents) : ''}"></td>
    <td><button type="button" class="link-btn" data-rm aria-label="Retirar abono">Retirar</button></td></tr>`;
  container.innerHTML = `<table class="compact"><thead><tr><th>Abono</th><th class="num">Valor mensal</th><th><span class="sr-only">Ações</span></th></tr></thead><tbody>${items.map(row).join('')}</tbody></table>
    <button type="button" class="link-btn" data-add>+ Acrescentar abono</button>`;
  const tbody = container.querySelector('tbody');
  const bind = () => tbody.querySelectorAll('tr').forEach((tr) => {
    tr.querySelector('[data-rm]').onclick = () => tr.remove();
    tr.querySelector('select').onchange = (e) => { tr.querySelector('[data-flags]').textContent = flags(e.target.value); };
  });
  container.querySelector('[data-add]').onclick = () => { tbody.insertAdjacentHTML('beforeend', row()); bind(); tbody.lastElementChild.querySelector('select').focus(); };
  bind();
  return () => [...tbody.querySelectorAll('tr')].map((tr) => ({ item_id: tr.querySelector('select').value, amount: tr.querySelector('input').value }))
    .filter((x) => x.item_id || x.amount.trim());
}

async function renderHome({ view, query = {} }) {
  setCrumbs('Pessoal');
  const [emps, runs, fp, types, obligations, setup] = await Promise.all([api.get('payroll.employees'), api.get('payroll.runs', { year: state.year }), api.get('fiscal.params'),
    api.get('payroll.items'), api.get('payroll.obligations', { year: state.year }), api.get('payroll.setup')]);
  const missingInps = (setup.rempe ? ['inps_employee_bp'] : ['inps_employee_bp', 'inps_employer_bp']).filter((k) => fp[k].value === null);
  const needsTable = emps.some((e) => Number(e.active) && e.irps_mode === 'tabela') && !fp.irps_table.value;
  const params = setup.can_save ? '<button type="button" class="link-btn" data-setup>o assistente de configuração</button>' : 'Empresa e cópias → Parâmetros fiscais (peça ao administrador)';
  const open = obligations.filter((o) => o.kind !== 'dpr' && o.status !== 'pago');
  view.innerHTML = `
    <div class="page-head"><div><h1>Pessoal</h1><p class="muted">Trabalhadores e processamento mensal de salários: INPS pelas taxas e IRPS pela tabela de retenção dos Parâmetros fiscais (ou por uma taxa fixa na ficha). INPS e IRPS do mês entregam-se até ao dia 15 do mês seguinte.</p></div>
      <div class="toolbar">${setup.can_save ? '<button id="setup" title="Assistente dos parâmetros fiscais do Pessoal: INPS, IRPS e salário mínimo">Configurar</button>' : ''}<button id="new-emp" data-new>Novo trabalhador</button><button class="primary" id="new-run" data-new>Novo processamento</button></div></div>
    ${setup.needed && !setup.can_save ? '<div class="alert warn">Os parâmetros fiscais do Pessoal (taxas de INPS e tabela de IRPS) ainda não estão configurados. Peça ao administrador para configurar os parâmetros.</div>' : ''}
    ${missingInps.length && setup.can_save ? `<div class="alert warn">Defina primeiro ${setup.rempe ? 'a taxa de INPS do trabalhador' : 'as taxas de INPS (trabalhador e entidade)'} com ${params}.</div>` : ''}
    ${setup.rempe ? '<div class="alert info small">Empresa no REMPE: o INPS da entidade empregadora está incluído no Tributo Especial Unificado (art. 24.º da Lei n.º 70/VIII/2014). Os processamentos só calculam a parte do trabalhador e a retenção de IRPS.</div>' : ''}
    ${needsTable && setup.can_save ? `<div class="alert warn">Há trabalhadores com o IRPS pela tabela de retenção, mas a tabela ainda não está definida. Preencha-a com ${params}.</div>` : ''}
    ${fp.min_wage_cents.value === null && setup.can_save ? `<div class="alert info small">Indique o salário mínimo nacional com ${params} para ser avisado de vencimentos abaixo dele.</div>` : ''}
    <div class="card" id="obligations"><h2>Pagamentos e declarações: salários, INPS, IRPS e DPR <span class="muted small">${state.year}</span> <a class="btn small float-right" href="#/${cpath('pessoal/dpr')}" title="Declaração Periódica de Rendimentos em XML para o Porton di Nos Ilha">DPR (XML)</a></h2>
      ${obligations.length ? `<div class="table-wrap"><table>
        <thead><tr><th>Mês</th><th>Obrigação</th><th class="num">Valor</th><th>Data-limite</th><th>Estado</th><th><span class="sr-only">Ações</span></th></tr></thead>
        <tbody>${obligations.map((o, i) => `<tr><td><a href="#/${cpath('pessoal/processamento/' + o.run_id)}">${MONTHS_FULL[o.month - 1]} ${o.year}</a></td><td>${esc(o.label)}</td>
          <td class="num">${o.amount === null ? '—' : money(o.amount)}</td><td>${fmtDate(o.due)}</td><td>${STATUS[o.status]}${o.late ? ' <span class="small muted">fora do prazo</span>' : ''}</td>
          <td>${o.kind === 'dpr' ? dprAction(o, o.year, o.month) : (o.entry ? `<a href="#/${cpath('lancamento/' + o.entry.id)}">${esc(o.entry.journal)}/${o.entry.number}</a> · ${fmtDate(o.entry.date)}` : `<button class="link-btn" data-pay data-ob="${i}">Registar pagamento</button>`)}</td></tr>`).join('')}</tbody></table></div>
        <p class="small muted">${open.length ? `Por pagar: <b>${money(open.reduce((s, o) => s + o.amount, 0))}</b>.` : 'Tudo pago.'} Salários até ao último dia útil do mês (art. 200.º do Código Laboral); INPS, IRPS e a DPR (declaração em XML) até ao dia 15 do mês seguinte, ou ao dia útil seguinte. Os feriados que contam estão em <a href="#/${cpath('calendario/feriados')}">Calendário → Feriados</a>; num ano sem feriados gravados, só o 15 de agosto.</p>`
        : '<p class="muted">Aparecem aqui os salários, o INPS e o IRPS de cada processamento lançado, com a data-limite e o estado do pagamento.</p>'}</div>
    <div class="card"><h2>Processamentos de ${state.year}</h2><div class="table-wrap"><table>
      <thead><tr><th>Mês</th><th>Data</th><th class="num">Trabalhadores</th><th class="num">Ilíquido</th><th class="num">Líquido</th><th>Estado</th></tr></thead>
      <tbody>${runs.map((r) => `<tr><td><a href="#/${cpath('pessoal/processamento/' + r.id)}">${MONTHS_FULL[r.month - 1]} ${r.year}</a></td><td>${fmtDate(r.date)}</td><td class="num">${r.employees}</td>
        <td class="num">${money(r.gross)}</td><td class="num">${money(r.net)}</td><td>${Number(r.historic) ? '<span class="badge">Histórico</span>' : r.status === 'lancado' ? `<span class="badge good">Lançado</span>${r.payment_entry_id ? ' <span class="badge good">Pago</span>' : ''}` : '<span class="badge warn">Rascunho</span>'}</td></tr>`).join('')
        || '<tr><td colspan="6" class="empty">Ainda não há processamentos neste exercício.</td></tr>'}</tbody></table></div></div>
    <div class="card"><h2>Trabalhadores</h2><div class="table-wrap"><table id="emps">
      <thead><tr><th>Nome</th><th>NIF</th><th>INPS</th><th>Categoria</th><th class="num">Vencimento base</th><th class="num">Abonos fixos</th><th>IRPS</th><th>Estado</th><th><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${emps.map((e) => `<tr><td>${esc(e.name)}${warnBadge(e.warnings)}${warnList(e.warnings)}</td><td class="mono">${esc(e.nif || '')}</td><td class="mono">${esc(e.inps_number || '')}</td><td>${esc(e.role || '')}<div class="small muted">${contractLabel(e)}</div></td>
        <td class="num">${money(e.base_cents)}</td><td class="num" title="${esc(e.items.map((i) => `${i.name}: ${money(i.amount_cents)}`).join('\n'))}">${money(e.allowance_cents)}${e.items.length ? ` <span class="small muted">(${e.items.length})</span>` : ''}</td><td>${irpsLabel(e)}</td>
        <td>${Number(e.active) ? '<span class="badge good">Ativo</span>' : '<span class="badge">Inativo</span>'}</td><td><button class="link-btn" data-edit="${e.id}">Alterar</button></td></tr>`).join('')
        || '<tr><td colspan="9" class="empty">Ainda não há trabalhadores.</td></tr>'}</tbody></table></div></div>
    <div class="card"><h2>Tipos de abono</h2>
      <p class="small muted">Indique para cada abono se conta para a base do INPS e do IRPS e se tem retenção autónoma (subsídios de férias e de Natal, prémios: o IRPS é calculado à parte, sem somar ao mês). Confirme a incidência com o contabilista.</p>
      <div class="table-wrap"><table><thead><tr><th>Abono</th><th>INPS</th><th>IRPS</th><th>Retenção autónoma</th><th>Linha DPR</th><th>Proporcional</th><th>Mínimo legal</th><th>Estado</th><th><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${types.map((t) => `<tr><td>${esc(t.name)}</td><td>${yes(t.inps)}</td><td>${yes(t.irps)}</td><td>${yes(t.irps_separate)}</td><td>${t.dpr_period ? esc(t.dpr_period) : (Number(t.irps_separate) ? '<span class="badge warn">por indicar</span>' : '—')}</td><td>${yes(t.prorate ?? 1)}</td><td>${Number(t.min_base_bp) ? pct(t.min_base_bp) + ' da base' : '—'}</td><td>${Number(t.active) ? '<span class="badge good">Ativo</span>' : '<span class="badge">Inativo</span>'}</td>
        <td><button class="link-btn" data-admin data-item="${t.id}">Alterar</button></td></tr>`).join('')}</tbody></table></div>
      <div class="toolbar mt-8"><button id="new-item" data-admin>Novo tipo de abono</button></div></div>`;

  const reload = () => renderHome({ view });
  const openSetup = () => setupWizard(fp, reload);
  view.querySelector('#setup')?.addEventListener('click', openSetup);
  view.querySelectorAll('[data-setup]').forEach((b) => { b.onclick = openSetup; });
  // assistente: abre sozinho na primeira entrada sem taxas de INPS ou tabela de IRPS, até escolher "Fazer mais tarde"
  if (setup.needed && setup.can_save && !setup.later && !wizardShown.has(state.company)) {
    wizardShown.add(state.company);
    openSetup();
  }
  view.querySelectorAll('[data-ob]').forEach((b) => {
    const o = obligations[Number(b.dataset.ob)];
    b.onclick = async () => payObligation(o, await api.get('payroll.get', { id: o.run_id }), reload);
  });

  const empForm = (e = {}) => {
    const mode = e.irps_mode || 'tabela';
    const m = modal({
      title: e.id ? e.name : 'Novo trabalhador',
      wide: true,
      body: `<div class="form" id="ef">
        <label class="wide">Nome<input name="name" value="${esc(e.name || '')}"></label>
        <label>NIF<input name="nif" class="mono" maxlength="9" value="${esc(e.nif || '')}"></label>
        <label>N.º de INPS<input name="inps_number" class="mono" value="${esc(e.inps_number || '')}"></label>
        <label>Categoria profissional<input name="role" value="${esc(e.role || '')}" placeholder="obrigatória no recibo"></label>
        <label>Vencimento base mensal<input name="base" class="num" inputmode="decimal" value="${e.base_cents !== undefined ? money(e.base_cents) : ''}"></label>
        <label>Retenção de IRPS<select name="irps_mode"><option value="tabela" ${mode === 'tabela' ? 'selected' : ''}>Tabela de retenção (fórmula)</option><option value="taxa" ${mode === 'taxa' ? 'selected' : ''}>Taxa fixa</option></select></label>
        <label data-rate ${mode === 'taxa' ? '' : 'hidden'}>Taxa de IRPS (%)<input name="irps" class="num" inputmode="decimal" value="${Number(e.irps_bp) ? String(e.irps_bp / 100).replace('.', ',') : ''}" placeholder="0 = indicar no mês"></label>
        <label>Admissão<input type="date" name="start_date" value="${esc(e.start_date || '')}"><span class="small muted">a meio do mês: o 1.º mês é proporcional aos dias</span></label>
        <label>Saída<input type="date" name="end_date" value="${esc(e.end_date || '')}"></label>
        <label>Tipo de contrato<select name="contract_type">${Object.entries(CONTRACTS).map(([k, v]) => `<option value="${k}" ${(e.contract_type || 'sem_termo') === k ? 'selected' : ''}>${v}</option>`).join('')}</select></label>
        <label data-cend ${e.contract_type === 'termo' ? '' : 'hidden'}>Fim do contrato a termo<input type="date" name="contract_end" value="${esc(e.contract_end || '')}"><span class="small muted">aviso 30 dias antes; exige contrato escrito</span></label>
        <label>Horas semanais<input name="weekly_hours" class="num" inputmode="numeric" value="${e.weekly_hours ?? ''}" placeholder="44 (tempo inteiro)"><span class="small muted">tempo parcial: o salário mínimo é proporcional; exige contrato escrito</span></label>
        <label>Tipologia na DPR<select name="dpr_type">${Object.entries(DPR_TYPES).map(([k, v]) => `<option value="${k}" ${(e.dpr_type || 'A.1') === k ? 'selected' : ''}>${v}</option>`).join('')}</select><span class="small muted">categoria A do anexo de salários</span></label>
        <label>Email<input name="email" type="email" value="${esc(e.email || '')}" placeholder="para enviar o recibo"></label>
        <label>IBAN ou NIB<input name="iban" class="mono" value="${esc(e.iban ? e.iban.replace(/(.{4})/g, '$1 ').trim() : '')}" placeholder="CV64 …"></label>
        <label class="check"><input type="checkbox" name="active" ${e.id && !Number(e.active) ? '' : 'checked'}> Ativo</label></div>
        <h3 class="mt-12">Abonos fixos mensais</h3><div id="ei"></div>
        <p class="small muted">Os abonos fixos entram em cada processamento; no mês pode acrescentar outros (horas extra, subsídio de férias…).</p>`,
      actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => {
        const saved = await api.post('payroll.employee_save', { ...formData(el.querySelector('#ef')), items: JSON.stringify(getItems()), id: e.id || '' });
        toast(saved.warnings?.length ? `Trabalhador guardado. Atenção: ${saved.warnings.join(' ')}` : 'Trabalhador guardado.', saved.warnings?.length ? "" : "good");
        reload();
      } }],
    });
    const getItems = itemsEditor(m.el.querySelector('#ei'), types, e.items || []);
    m.el.querySelector('[name=irps_mode]').onchange = (ev) => { m.el.querySelector('[data-rate]').hidden = ev.target.value !== 'taxa'; };
    m.el.querySelector('[name=contract_type]').onchange = (ev) => { m.el.querySelector('[data-cend]').hidden = ev.target.value !== 'termo'; };
  };
  view.querySelector('#new-emp').onclick = () => empForm();
  view.querySelectorAll('[data-edit]').forEach((b) => { b.onclick = () => empForm(emps.find((x) => String(x.id) === b.dataset.edit)); });
  // vindo da pesquisa global (#pessoal?trabalhador=ID): abre a ficha
  const fromSearch = query.trabalhador && emps.find((x) => String(x.id) === String(query.trabalhador));
  if (fromSearch) empForm(fromSearch);

  const itemForm = (t = {}) => {
    const m = itemModal(t);
    const sep = m.el.querySelector('[name=irps_separate]');
    sep.onchange = () => { m.el.querySelector('[data-dpr]').hidden = !sep.checked; };
  };
  const itemModal = (t = {}) => modal({
    title: t.id ? t.name : 'Novo tipo de abono',
    body: `<div class="form" id="itf"><label class="wide">Nome<input name="name" value="${esc(t.name || '')}"></label>
      <label class="check"><input type="checkbox" name="inps" ${t.id && !Number(t.inps) ? '' : 'checked'}> Conta para a base do INPS</label>
      <label class="check"><input type="checkbox" name="irps" ${t.id && !Number(t.irps) ? '' : 'checked'}> Conta para a base do IRPS</label>
      <label class="check"><input type="checkbox" name="irps_separate" ${Number(t.irps_separate) ? 'checked' : ''}> Retenção autónoma (IRPS calculado à parte)</label>
      <label data-dpr ${Number(t.irps_separate) ? '' : 'hidden'}>Linha própria na DPR<select name="dpr_period"><option value="">Escolha…</option>${Object.entries(DPR_PERIODS).map(([k, v]) => `<option value="${k}" ${String(t.dpr_period || '') === k ? 'selected' : ''}>${v}</option>`).join('')}</select><span class="small muted">o anexo de salários tem uma linha para cada um</span></label>
      <label class="check"><input type="checkbox" name="prorate" ${t.id && !Number(t.prorate ?? 1) ? '' : 'checked'}> Proporcional aos dias na admissão e na saída</label>
      <label>Mínimo legal (% da base)<input name="min_base" class="num" inputmode="decimal" value="${Number(t.min_base_bp) ? String(t.min_base_bp / 100).replace('.', ',') : ''}" placeholder="sem mínimo"><span class="small muted">ex.: isenção de horário 20%, subsídio nocturno 25%</span></label>
      <label class="check"><input type="checkbox" name="active" ${t.id && !Number(t.active) ? '' : 'checked'}> Ativo</label></div>
      <p class="small muted">As alterações valem para os processamentos novos e para os abonos acrescentados a partir de agora; os já registados num mês mantêm as marcas.</p>`,
    actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => {
      await api.post('payroll.item_save', { ...formData(el.querySelector('#itf')), id: t.id || '' });
      toast('Tipo de abono guardado.', 'good');
      reload();
    } }],
  });
  view.querySelector('#new-item').onclick = () => itemForm();
  view.querySelectorAll('[data-item]').forEach((b) => { b.onclick = () => itemForm(types.find((x) => String(x.id) === b.dataset.item)); });

  view.querySelector('#new-run').onclick = () => {
    const now = new Date();
    modal({
      title: 'Novo processamento de salários',
      body: `<div class="form" id="rf"><label>Mês<select name="month">${MONTHS_FULL.map((m, i) => `<option value="${i + 1}" ${i === now.getMonth() ? 'selected' : ''}>${m}</option>`).join('')}</select></label>
        <label>Ano<input name="year" class="num" value="${state.year}"></label>
        <label>Data do processamento<input type="date" name="date"><span class="small muted">vazio = último dia do mês</span></label></div>
        <p class="small muted">É criada uma linha por trabalhador ativo, com o vencimento e os abonos fixos da ficha. Pode depois acrescentar abonos, faltas e outros descontos, ou indicar o IRPS à mão.</p>`,
      actions: [{ label: 'Cancelar' }, { label: 'Criar', primary: true, onClick: async (el) => {
        const r = await api.post('payroll.create', formData(el.querySelector('#rf')));
        go(cpath('pessoal/processamento/' + r.id));
      } }],
    });
  };
}

async function renderRun({ view }, id) {
  const [r, types] = await Promise.all([api.get('payroll.get', { id }), api.get('payroll.items')]);
  const label = `${MONTHS_FULL[r.month - 1]} ${r.year}`;
  setCrumbs('Pessoal', `Salários de ${label}`);
  const draft = r.status === 'rascunho';
  const historic = Number(r.historic) === 1; // recibos importados: os salários foram lançados fora do Pessoal
  const reload = () => renderRun({ view }, id);
  const names = { base: 'Base', absence: 'Faltas', irps: 'IRPS', other_deductions: 'Outros descontos' };
  const irpsHint = (l) => (Number(l.irps_manual) ? 'manual' : (l.irps_mode === 'tabela' ? 'tabela' : `taxa ${pct(l.irps_bp)}`));
  // v20: na coluna das faltas o campo é só o valor indicado à mão; as faltas registadas somam-se e aparecem por baixo
  const val = (l, k) => (k === 'absence' ? Number(l.absence_manual_cents ?? l.absence_cents) : Number(l[k + '_cents']));
  const registered = (l) => Number(l.absence_cents) - Number(l.absence_manual_cents ?? l.absence_cents);
  const attNote = (l) => {
    const a = l.attendance;
    if (!a) return '';
    const abs = (a.absences || []).filter((x) => Number(x.amount_cents) > 0);
    const ot = (a.overtime || []).reduce((t, o) => t + Number(o.minutes), 0);
    const parts = [abs.length ? `${abs.length} falta${abs.length > 1 ? 's' : ''} registada${abs.length > 1 ? 's' : ''} −${money(registered(l))}` : '',
      ot ? `${Math.floor(ot / 60)}h${String(ot % 60).padStart(2, '0')} extra` : '', (a.absences || []).some((x) => x.period) || (a.overtime || []).some((x) => x.period) ? 'com acerto de mês anterior' : ''].filter(Boolean);
    return parts.length ? `<div class="small"><a href="#/${cpath('pessoal/faltas')}" title="${esc((a.absences || []).map((x) => `${x.label} ${fmtDate(x.from)}${x.to !== x.from ? '–' + fmtDate(x.to) : ''}: ${money(x.amount_cents)}${x.period ? ' (' + x.period + ')' : ''}`).join('\n'))}">${parts.join(' · ')}</a></div>` : '';
  };
  const cell = (l, k) => draft
    ? `<input name="${k}" class="num" style="width:7.5em" inputmode="decimal" value="${val(l, k) ? money(val(l, k)) : ''}" aria-label="${names[k]}${k === 'absence' ? ' indicadas à mão' : ''} de ${esc(l.name)}"${k === 'irps' ? ` placeholder="${Number(l.irps_manual) ? '' : 'calculado'}" title="${Number(l.irps_manual) ? 'Indicado à mão; apague para voltar ao cálculo' : 'Calculado; escreva um valor para o indicar à mão'}"` : ''}>${k === 'irps' ? `<div class="small muted">${irpsHint(l)}</div>` : ''}`
    : `${money(l[k + '_cents'])}${k === 'irps' ? `<div class="small muted">${irpsHint(l)}</div>` : ''}`;
  const other = r.other_costs; // salários do mês já lançados à mão ou importados
  const warned = r.lines.filter((l) => l.warnings.length);
  const dedCell = (l) => `${money(l.other_deductions_cents)}<div class="small">${draft
    ? `<button class="link-btn" data-ded="${l.id}" aria-label="Descontos de ${esc(l.name)}">${l.deductions.length ? `${l.deductions.length} desconto${l.deductions.length > 1 ? 's' : ''}` : 'acrescentar'}</button>`
    : (l.deductions.length ? `<span class="muted" title="${esc(l.deductions.map((x) => `${x.label}: ${money(x.amount_cents)}`).join('\n'))}">${l.deductions.length} desconto${l.deductions.length > 1 ? 's' : ''}</span>` : '')}</div>`;
  const obRow = (o) => `<tr><td>${esc(o.label)}</td><td class="num">${o.amount === null ? '—' : money(o.amount)}</td><td>${fmtDate(o.due)}</td><td>${STATUS[o.status]}${o.late ? ' <span class="small muted">fora do prazo</span>' : ''}</td>
    <td>${o.kind === 'dpr' ? (draft ? '' : dprAction(o, r.year, r.month)) : o.entry ? `<a href="#/${cpath('lancamento/' + o.entry.id)}">${esc(o.entry.journal)}/${o.entry.number}</a> · ${fmtDate(o.entry.date)}` : (['por_pagar', 'atraso'].includes(o.status) ? `<button class="link-btn" data-pay data-obk="${o.kind}">Registar pagamento</button>` : '')}</td></tr>`;
  view.innerHTML = `
    <div class="page-head"><div><h1>Salários de ${label}</h1><p>${draft ? '<span class="badge warn">Rascunho</span>' : historic ? '<span class="badge">Histórico</span>' : '<span class="badge good">Lançado</span>'} ${r.payment_entry ? '<span class="badge good">Pago</span>' : ''}
      <span class="small muted">INPS trabalhador ${pct(r.inps_employee_bp)} · entidade ${Number(r.inps_employer_bp) === 0 && state.info?.regime === 'rempe' ? '0% (incluído no TEU)' : pct(r.inps_employer_bp)} · IRPS ${r.irps_table ? 'pela tabela copiada dos parâmetros' : 'sem tabela'} · data ${fmtDate(r.date)}</span></p></div>
      <div class="toolbar"><a class="btn" href="#/${cpath('pessoal')}">Voltar</a><button id="xlsx">Mapa INPS/IRPS (Excel)</button><button id="fos">Folha de remunerações (FOS)</button><button id="slips">Recibos (todos)</button><button id="transfers">Transferências bancárias</button>
        ${draft && r.lines.some((l) => l.end_date && l.end_date.slice(0, 7) === `${r.year}-${String(r.month).padStart(2, '0')}`) ? '<button id="exit-leave" data-edit title="Férias vencidas e não gozadas e proporcionais do ano de quem sai neste mês (art. 62.º)">Propor férias da saída</button>' : ''}${draft ? '<button id="christmas" data-edit title="Põe no abono Subsídio de Natal o 13.º mês de cada trabalhador pela assiduidade dos 12 meses (art. 206.º). Só se a empresa o paga.">Propor 13.º mês</button><button id="sync" data-edit title="Volta a ler as faltas e horas extra registadas">Atualizar faltas e horas</button><button id="refresh" data-edit title="Volta a copiar as taxas de INPS e a tabela de IRPS dos Parâmetros fiscais">Atualizar taxas</button><button class="danger" id="del" data-del>Apagar</button><button class="primary" id="post" data-edit>Lançar na contabilidade</button>' : ''}
        ${historic ? '<button class="danger" id="del" data-del>Apagar histórico</button>' : ''}${!draft && !historic && !r.payment_entry ? '<button id="unpost" class="danger" data-undo>Anular lançamento</button><button class="primary" id="pay" data-pay>Registar pagamento</button>' : ''}</div></div>
    ${historic ? `<div class="alert info" id="historic"><b>Recibos importados.</b> Os salários deste mês foram lançados na contabilidade fora do Pessoal${other ? `: ${money(other.total)}, e estes recibos somam ${money(r.totals.gross)}` : ''}. Aqui servem para os recibos, o mapa anual e as declarações; não mudam as contas.
      ${other ? `<br>${other.entries.slice(0, 5).map((e) => `<a href="#/${cpath('lancamento/' + e.id)}">${esc(e.journal)}${e.number ? '/' + e.number : ' (rascunho)'}</a> · ${fmtDate(e.date)} · ${esc(e.description)} · ${money(e.amount)}`).join('<br>')}` : ''}</div>` : ''}
    ${other && !historic ? `<div class="alert warn" id="other-costs"><b>${label} já tem salários na contabilidade:</b> ${money(other.total)} em ${other.entries.length === 1 ? 'um lançamento' : `${other.entries.length} lançamentos`} que não ${other.entries.length === 1 ? 'veio' : 'vieram'} do Pessoal.
      ${draft ? 'Se forem os mesmos salários, não lance este processamento: contavam a dobrar.' : 'Se forem os mesmos salários, estão a contar a dobrar: anule este lançamento ou o outro.'}
      <br>${other.entries.slice(0, 5).map((e) => `<a href="#/${cpath('lancamento/' + e.id)}">${esc(e.journal)}${e.number ? '/' + e.number : ' (rascunho)'}</a> · ${fmtDate(e.date)} · ${esc(e.description)} · ${money(e.amount)}`).join('<br>')}${other.entries.length > 5 ? `<br>e mais ${other.entries.length - 5}.` : ''}</div>` : ''}
    ${warned.length ? `<div class="alert warn" id="warnings"><b>${r.warnings_count} aviso${r.warnings_count > 1 ? 's' : ''}</b> (não impedem o lançamento):<br>${warned.map((l) => `${esc(l.name)}: ${l.warnings.map(esc).join(' ')}`).join('<br>')}</div>` : ''}
    ${!r.min_wage_set ? `<div class="alert info small">Indique o salário mínimo em <a href="#/${cpath('empresa')}">Parâmetros fiscais</a> para ser avisado de vencimentos abaixo dele.</div>` : ''}
    <div class="card"><div class="table-wrap"><table id="tbl">
      <thead><tr><th>Trabalhador</th><th class="num">Base</th><th class="num">Abonos</th><th class="num">Faltas</th><th class="num">Ilíquido</th>
        <th class="num">Base INPS</th><th class="num">INPS trab.</th><th class="num">IRPS</th><th class="num">Outros desc.</th><th class="num">Líquido</th><th class="num">INPS entidade</th><th><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${r.lines.map((l) => `<tr data-line="${l.id}"><td>${esc(l.name)}${warnBadge(l.warnings)}${daysNote(l, r)}${attNote(l)}<div class="small muted mono nowrap">${l.nif ? 'NIF ' + esc(l.nif) : ''}${l.nif && l.inps_number ? ' · ' : ''}${l.inps_number ? 'INPS ' + esc(l.inps_number) : ''}</div></td>
        <td class="num">${cell(l, 'base')}</td>
        <td class="num" title="${esc(l.items.map((i) => `${i.name}: ${money(i.amount_cents)}`).join('\n'))}">${money(l.allowance_cents + Number(l.other_cents || 0))}<div class="small">${draft ? `<button class="link-btn" data-items="${l.id}" aria-label="Abonos de ${esc(l.name)}">${l.items.length ? `${l.items.length} abono${l.items.length > 1 ? 's' : ''}` : 'acrescentar'}</button>` : (l.items.length ? `<span class="muted">${l.items.length} abono${l.items.length > 1 ? 's' : ''}</span>` : '')}</div></td>
        <td class="num">${cell(l, 'absence')}${registered(l) && draft ? `<div class="small muted">+ registadas ${money(registered(l))}</div>` : ''}</td>
        <td class="num">${money(l.gross_cents)}</td><td class="num">${money(l.inps_base_cents)}</td><td class="num">${money(l.inps_employee_cents)}</td><td class="num">${cell(l, 'irps')}</td><td class="num">${dedCell(l)}</td>
        <td class="num"><b>${money(l.net_cents)}</b></td><td class="num">${money(l.inps_employer_cents)}</td>
        <td class="nowrap"><a href="${api.href('payroll.payslip', { line: l.id })}" target="_blank" rel="noopener">recibo</a>${draft ? '' : ` · <button class="link-btn" data-email="${l.id}" aria-label="Enviar o recibo de ${esc(l.name)} por email">email</button>`}</td></tr>`).join('')}</tbody>
      <tfoot><tr class="total"><td colspan="4">Totais</td><td class="num">${money(r.totals.gross)}</td><td class="num">${money(r.totals.inps_base)}</td><td class="num">${money(r.totals.inps_employee)}</td><td class="num">${money(r.totals.irps)}</td>
        <td class="num">${money(r.totals.other_deductions)}</td><td class="num">${money(r.totals.net)}</td><td class="num">${money(r.totals.inps_employer)}</td><td></td></tr></tfoot></table></div>
      ${draft ? '<p class="small muted">Altere os valores e saia do campo para recalcular. O IRPS em branco é calculado (tabela de retenção ou taxa da ficha); os abonos com retenção autónoma são retidos à parte.</p>' : ''}
      <p class="small">${r.entry ? `Lançamento <a href="#/${cpath('lancamento/' + r.entry.id)}">${esc(r.entry.journal)}/${r.entry.number}</a>` : ''}${r.payment_entry ? ` · pagamento <a href="#/${cpath('lancamento/' + r.payment_entry.id)}">${esc(r.payment_entry.journal)}/${r.payment_entry.number}</a>` : ''}</p></div>
    <div class="card" id="run-obligations"><h2>Obrigações do dia 15</h2>
      <div class="table-wrap"><table><thead><tr><th>Obrigação</th><th class="num">Valor</th><th>Data-limite</th><th>Estado</th><th><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${obRow(r.obligations.inps)}${obRow(r.obligations.irps)}${obRow(r.obligations.dpr)}</tbody></table></div>
      ${draft ? '' : '<p class="small muted">A DPR é a declaração das retenções do mês (salários e, quando houver, fornecedores e clientes), em XML para o Porton di Nos Ilha.</p>'}
      ${draft ? '<p class="small muted">Os pagamentos ficam disponíveis depois de lançar o processamento.</p>' : ''}</div>`;

  if (draft) {
    view.querySelectorAll('tr[data-line] input').forEach((i) => {
      i.addEventListener('change', async () => {
        // envia só o campo alterado: os outros (incluindo o IRPS calculado) ficam como estão no servidor
        try { await api.post('payroll.line_save', { id: i.closest('tr').dataset.line, [i.name]: i.value }); reload(); } catch (e) { toast(e, 'bad'); }
      });
    });
    view.querySelectorAll('[data-ded]').forEach((b) => {
      const l = r.lines.find((x) => String(x.id) === b.dataset.ded);
      b.onclick = () => deductionsModal(l, label, reload);
    });
    view.querySelectorAll('[data-items]').forEach((b) => {
      const l = r.lines.find((x) => String(x.id) === b.dataset.items);
      b.onclick = () => {
        const m = modal({
          title: `Abonos de ${l.name} · ${label}`,
          wide: true,
          body: `<div id="li"></div><p class="small muted">Os abonos fixos vêm da ficha; aqui altera só este mês.</p>
            ${l.items.some((i) => i.source) ? `<h3>Calculados dos registos</h3><table class="compact"><tbody>${l.items.filter((i) => i.source).map((i) => `<tr><td>${esc(i.name)}${i.minutes !== null ? ` <span class="small muted">(${Math.floor(i.minutes / 60)}h${String(i.minutes % 60).padStart(2, '0')} × ${money(i.hourly_cents)} + ${pct(i.uplift_bp)})</span>` : ''}</td><td class="num">${money(i.amount_cents)}</td></tr>`).join('')}</tbody></table>
              <p class="small muted">Horas extra e complementos de baixa: altere-os em <a href="#/${cpath('pessoal/faltas')}">Faltas e horas extra</a>.</p>` : ''}`,
          actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async () => {
            await api.post('payroll.line_save', { id: l.id, items: JSON.stringify(getItems()) });
            reload();
          } }],
        });
        const getItems = itemsEditor(m.el.querySelector('#li'), types, l.items.filter((i) => !i.source));
      };
    });
  }
  // exportações a partir dos dados (os campos editáveis não passam para o Excel pelo texto da tabela)
  view.querySelector('#xlsx').onclick = () => tableToXlsx(dataTable(
    ['Trabalhador', 'NIF', 'N.º INPS', 'Base', 'Abonos', 'Faltas', 'Ilíquido', 'Base INPS', 'INPS trabalhador', 'Base IRPS', 'Base IRPS autónoma', 'IRPS', 'Outros descontos', 'Líquido', 'INPS entidade'],
    r.lines.map((l) => [l.name, l.nif || '', l.inps_number || '', +l.base_cents, +l.allowance_cents + Number(l.other_cents || 0), +l.absence_cents, +l.gross_cents, +l.inps_base_cents, +l.inps_employee_cents,
      +l.irps_base_cents, +l.irps_separate_base_cents, +l.irps_cents, +l.other_deductions_cents, +l.net_cents, +l.inps_employer_cents]),
    ['Totais', '', '', '', '', '', r.totals.gross, r.totals.inps_base, r.totals.inps_employee, '', '', r.totals.irps, r.totals.other_deductions, r.totals.net, r.totals.inps_employer],
  ), `salarios_${r.year}_${String(r.month).padStart(2, '0')}.xlsx`, { sheet: 'Salários', title: `${state.info.name} · Salários de ${label}` });
  view.querySelector('#fos').onclick = () => tableToXlsx(dataTable(
    ['N.º INPS', 'Nome', 'NIF', 'Remuneração (base de incidência)', `Contribuição trabalhador (${pct(r.inps_employee_bp)})`, `Contribuição entidade (${pct(r.inps_employer_bp)})`, 'Total'],
    r.lines.map((l) => [l.inps_number || '', l.name, l.nif || '', +l.inps_base_cents, +l.inps_employee_cents, +l.inps_employer_cents, +l.inps_employee_cents + +l.inps_employer_cents]),
    ['Totais', '', '', r.totals.inps_base, r.totals.inps_employee, r.totals.inps_employer, r.totals.inps_employee + r.totals.inps_employer],
  ), `fos_${r.year}_${String(r.month).padStart(2, '0')}.xlsx`, { sheet: 'FOS', title: `${state.info.name} · Folha de remunerações de ${label} (mapa de apoio; confirme o formato pedido pelo INPS)` });
  view.querySelector('#slips').onclick = () => window.open(api.href('payroll.payslips', { id }), '_blank', 'noopener');
  view.querySelectorAll('[data-email]').forEach((b) => {
    const l = r.lines.find((x) => String(x.id) === b.dataset.email);
    b.onclick = () => sendByEmail({
      title: `Enviar o recibo de ${l.name}`,
      to: l.email || '',
      subject: `Recibo de vencimento de ${label} · ${state.info.name}`,
      body: `Bom dia ${l.name.split(' ')[0]},\n\nSegue em anexo o seu recibo de vencimento de ${label}.\n\nCom os melhores cumprimentos,\n${[state.info.name, state.info.phone].filter(Boolean).join('\n')}${state.info.identity ? `\n\n${state.info.identity}` : ''}`,
      placeholder: 'email@trabalhador.cv',
      missing: l.email ? '' : 'Este trabalhador não tem email na ficha (Pessoal → Trabalhadores → Alterar).',
      openPdf: () => window.open(api.href('payroll.payslip', { line: l.id, autoprint: 1 }), '_blank', 'noopener'),
    });
  });
  view.querySelector('#transfers').onclick = async () => {
    const t = await api.get('payroll.transfers', { id });
    const fmt = (v) => v.replace(/(.{4})/g, '$1 ').trim();
    const m = modal({
      title: `Transferências dos salários de ${label}`,
      wide: true,
      body: `<p class="small muted mt-0">Lista para pagar os salários líquidos de uma vez no homebanking. Cada banco tem o seu formato de pagamentos em lote: o ficheiro CSV (separado por ";") abre no Excel e pode ser adaptado ou copiado.${t.company_iban ? ` Conta de origem: <span class="mono">${esc(t.company_iban)}</span>.` : ''}</p>
        ${t.transfers.length ? `<div class="table-wrap"><table id="tr-tbl"><thead><tr><th>Nome</th><th>NIF</th><th>IBAN/NIB</th><th class="num">Valor</th></tr></thead>
          <tbody>${t.transfers.map((x) => `<tr><td>${esc(x.name)}</td><td class="mono">${esc(x.nif || '')}</td><td class="mono">${esc(fmt(x.iban))}</td><td class="num">${money(x.amount)}</td></tr>`).join('')}</tbody>
          <tfoot><tr class="total"><td colspan="3">${t.count} transferência${t.count > 1 ? 's' : ''} · descritivo "${esc(t.reference)}"</td><td class="num">${money(t.total)}</td></tr></tfoot></table></div>` : '<p>Nenhum trabalhador tem IBAN/NIB na ficha.</p>'}
        ${t.missing.length ? `<div class="alert warn small" id="tr-missing">Sem IBAN/NIB na ficha (pagar por outro meio ou acrescentar o IBAN): ${t.missing.map((x) => `${esc(x.name)} (${money(x.amount)})`).join(', ')}.</div>` : ''}
        ${!draft ? '' : '<div class="alert info small">O processamento ainda está em rascunho: confirme os valores antes de pagar.</div>'}`,
      actions: [{ label: 'Fechar' }],
    });
    if (t.transfers.length) {
      const bar = document.createElement('div');
      bar.className = 'toolbar';
      bar.classList.add('mt-8');
      bar.innerHTML = `<a class="btn primary" id="tr-csv" href="${api.href('payroll.transfers_csv', { id })}">Descarregar CSV</a><button id="tr-xlsx">Excel</button>`;
      m.el.querySelector('.body').appendChild(bar);
      bar.querySelector('#tr-xlsx').onclick = () => tableToXlsx(dataTable(['Nome', 'NIF', 'IBAN/NIB', 'Valor', 'Descritivo'], t.transfers.map((x) => [x.name, x.nif || '', fmt(x.iban), +x.amount, t.reference]), [`Total (${t.count})`, '', '', t.total, '']),
        `transferencias_${r.year}_${String(r.month).padStart(2, '0')}.xlsx`, { sheet: 'Transferências', title: `${state.info.name} · Transferências dos salários de ${label}` });
    }
  };
  view.querySelector('#exit-leave')?.addEventListener('click', async () => {
    if (!(await confirmDialog('Propor férias da saída?', 'A quem sai neste mês, o abono "Férias pagas na cessação" passa a ter as férias vencidas e não gozadas e as proporcionais do ano (art. 62.º), ao valor de um dia de trabalho (art. 55.º). Substitui o valor que lá estiver; pode alterá-lo depois. Regra a confirmar com o contabilista.', 'Propor'))) return;
    try {
      const x = await api.post('payroll.exit_leave', { id });
      modal({
        title: 'Férias da saída propostas',
        body: `<div class="table-wrap"><table><thead><tr><th>Trabalhador</th><th>Saída</th><th class="num">Vencidas por gozar</th><th class="num">Proporcionais</th><th class="num">Valor do dia</th><th class="num">Valor</th></tr></thead>
          <tbody>${x.proposals.map((p) => `<tr><td>${esc(p.name)}</td><td>${fmtDate(p.end_date)}</td><td class="num">${p.available}</td><td class="num">${p.proportional}</td><td class="num">${money(p.day_cents)}</td><td class="num">${money(p.amount_cents)}</td></tr>`).join('')}</tbody></table></div>`,
        actions: [{ label: 'Fechar', primary: true }],
      });
      reload();
    } catch (e) { toast(e, 'bad'); }
  });
  view.querySelector('#christmas')?.addEventListener('click', async () => {
    if (!(await confirmDialog('Propor 13.º mês?', 'Em cada trabalhador, o abono "Subsídio de Natal" passa ao valor pela assiduidade dos 12 meses até ao fim deste mês (art. 206.º: até 3 faltas 100%, 4 a 6 75%, 7 a 10 50%, mais de 10 nada; injustificadas a dobrar). Substitui o valor que lá estiver; pode alterá-lo depois. O 13.º mês não é obrigatório.', 'Propor'))) return;
    try {
      const c = await api.post('payroll.christmas', { id });
      modal({
        title: '13.º mês proposto',
        body: `<div class="table-wrap"><table><thead><tr><th>Trabalhador</th><th class="num">Faltas que contam</th><th class="num">Percentagem</th><th class="num">Valor</th></tr></thead>
          <tbody>${c.proposals.map((p) => `<tr><td>${esc(p.name)}</td><td class="num">${Number(p.absences).toLocaleString('pt-PT')}</td><td class="num">${pct(p.percent_bp)}</td><td class="num">${money(p.amount_cents)}</td></tr>`).join('')}</tbody></table></div>
          <p class="small muted">O detalhe está em <a href="#/${cpath('pessoal/ferias')}">Férias e 13.º mês</a>. O IRPS do subsídio é retido à parte.</p>`,
        actions: [{ label: 'Fechar', primary: true }],
      });
      reload();
    } catch (e) { toast(e, 'bad'); }
  });
  view.querySelector('#sync')?.addEventListener('click', async () => {
    try { await api.post('payroll.sync', { id }); toast('Faltas e horas extra atualizadas.', 'good'); reload(); } catch (e) { toast(e, 'bad'); }
  });
  view.querySelector('#refresh')?.addEventListener('click', async () => {
    if (!(await confirmDialog('Atualizar taxas?', 'As taxas de INPS, a tabela de IRPS, as horas semanais e os acréscimos dos Parâmetros fiscais são copiados de novo para este processamento e os valores recalculados (com as faltas e horas extra registadas). O IRPS indicado à mão mantém-se.', 'Atualizar'))) return;
    try { await api.post('payroll.refresh', { id }); toast('Taxas atualizadas.', 'good'); reload(); } catch (e) { toast(e, 'bad'); }
  });
  view.querySelector('#del')?.addEventListener('click', async () => {
    if (!(await confirmDialog(historic ? 'Apagar histórico?' : 'Apagar processamento?', historic ? 'Os recibos importados deste mês saem do Pessoal. A contabilidade não muda.' : 'O processamento em rascunho é apagado.', 'Apagar', { danger: true }))) return;
    await api.post('payroll.delete', { id }); go(cpath('pessoal'));
  });
  view.querySelector('#post')?.addEventListener('click', async () => {
    const warn = r.warnings_count ? ` Há ${r.warnings_count} aviso${r.warnings_count > 1 ? 's' : ''} por rever (ver no topo).` : '';
    if (!(await confirmDialog('Lançar salários?', `É criado e validado o lançamento de ${label} no diário de salários.${other ? ` Atenção: este mês já tem ${money(other.total)} de salários na contabilidade. Se forem os mesmos, passam a contar a dobrar.` : ''}${warn}`, 'Lançar'))) return;
    try { await api.post('payroll.post', { id }); toast('Salários lançados.', 'good'); reload(); } catch (e) { toast(e, 'bad'); }
  });
  view.querySelector('#unpost')?.addEventListener('click', async () => {
    if (!(await confirmDialog('Anular lançamento?', 'O lançamento é estornado e o processamento volta a rascunho.', 'Anular', { danger: true }))) return;
    try { await api.post('payroll.unpost', { id }); reload(); } catch (e) { toast(e, 'bad'); }
  });
  view.querySelector('#pay')?.addEventListener('click', () => payModal({
    title: `Pagamento dos salários de ${label}`,
    text: `Líquido a pagar: <b>${money(r.totals.net)}</b>.`,
    date: today().slice(0, 4) === String(r.year) && today() > r.date ? today() : r.date,
    onPay: async (d) => { await api.post('payroll.pay', { id, ...d }); toast('Pagamento registado.', 'good'); reload(); },
  }));
  view.querySelectorAll('[data-obk]').forEach((b) => { b.onclick = () => payObligation(r.obligations[b.dataset.obk], r, reload); });
}

/** Nota de admissão ou saída a meio do mês (vencimento e abonos proporcionais aos dias de contrato). */
function daysNote(l, r) {
  if (l.days === null || l.days === undefined) return '';
  const first = `${r.year}-${String(r.month).padStart(2, '0')}-01`;
  const parts = [];
  if (l.start_date && l.start_date > first) parts.push(`Admitido a ${fmtDate(l.start_date).slice(0, 5)}`);
  if (l.end_date && l.end_date.slice(0, 7) === first.slice(0, 7)) parts.push(`Saída a ${fmtDate(l.end_date).slice(0, 5)}`);
  return `<div class="small muted">${parts.join(' · ')}${parts.length ? ' · ' : ''}${l.days} de ${l.month_days} dias</div>`;
}

/** Descontos de uma linha por tipo (art. 203.º do Código Laboral). */
function deductionsModal(l, label, after) {
  const opts = (sel) => `<option value="">Escolha o tipo</option>${Object.entries(DEDUCTIONS).map(([k, v]) => `<option value="${k}" ${k === sel ? 'selected' : ''}>${v}</option>`).join('')}`;
  const row = (x = {}) => `<tr><td><select name="kind" aria-label="Tipo de desconto">${opts(x.kind)}</select></td>
    <td><input name="description" aria-label="Descrição" value="${esc(x.description || '')}" placeholder="descrição"></td>
    <td><input name="reference" aria-label="Referência do documento" value="${esc(x.reference || '')}" placeholder="ex.: ofício, recibo assinado"></td>
    <td><input name="amount" class="num" style="width:8em" inputmode="decimal" aria-label="Valor" value="${x.amount_cents ? money(x.amount_cents) : ''}"></td>
    <td><button type="button" class="link-btn" data-rm aria-label="Retirar desconto">Retirar</button></td></tr>`;
  const m = modal({
    title: `Descontos de ${l.name} · ${label}`,
    wide: true,
    body: `<div class="table-wrap"><table class="compact"><thead><tr><th>Tipo</th><th>Descrição</th><th>Referência</th><th class="num">Valor</th><th><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${l.deductions.map(row).join('')}</tbody></table></div><button type="button" class="link-btn" data-add>+ Acrescentar desconto</button>
      <p class="small muted">Só se descontam no salário os valores previstos no art. 203.º do Código Laboral. As penhoras e descontos judiciais, as indemnizações e as multas não podem passar, juntos, 1/3 da retribuição base (${money(Math.floor(l.base_cents / 3))} este mês). O adiantamento pede a referência do documento assinado; o "outro desconto" tem de estar autorizado por escrito pelo trabalhador.</p>`,
    actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => {
      const list = [...el.querySelectorAll('tbody tr')].map((tr) => formData(tr)).filter((x) => x.kind || x.amount.trim() || x.description.trim());
      await api.post('payroll.line_save', { id: l.id, deductions: JSON.stringify(list) });
      after();
    } }],
  });
  const tbody = m.el.querySelector('tbody');
  const bind = () => tbody.querySelectorAll('[data-rm]').forEach((b) => { b.onclick = () => b.closest('tr').remove(); });
  m.el.querySelector('[data-add]').onclick = () => { tbody.insertAdjacentHTML('beforeend', row()); bind(); tbody.lastElementChild.querySelector('select').focus(); };
  if (!l.deductions.length) m.el.querySelector('[data-add]').click();
  bind();
}

/**
 * Assistente dos Parâmetros fiscais do Pessoal: INPS, tabela de IRPS, salário mínimo e resumo. Cada passo pode ser preenchido
 * com os valores publicados (mostra a fonte); só grava no fim. "Fazer mais tarde" não volta a abrir sozinho nesta empresa.
 */
async function setupWizard(fp, after) {
  const pub = await api.get('fiscal.published').catch(() => null);
  const rate = (k) => (fp[k].value !== null ? String(fp[k].value / 100).replace('.', ',') : '');
  const steps = [
    { title: 'Taxas de INPS', html: `<p>Contribuições para a segurança social sobre a base de incidência de cada trabalhador.</p><div class="form">
        <label>${esc(fp.inps_employee_bp.label)} (%)<input name="inps_employee_bp" class="num" inputmode="decimal" value="${rate('inps_employee_bp')}" placeholder="por definir"></label>
        <label>${esc(fp.inps_employer_bp.label)} (%)<input name="inps_employer_bp" class="num" inputmode="decimal" value="${rate('inps_employer_bp')}" placeholder="por definir"></label></div>`,
      keys: ['inps_employee_bp', 'inps_employer_bp'] },
    { title: 'Tabela de retenção de IRPS', html: `<p>Retenção mensal do IRPS dos trabalhadores dependentes (taxa × rendimento − parcela a abater). Quem tiver uma taxa fixa na ficha não usa a tabela.</p><div class="form">${irpsTableEditor('irps_table', fp.irps_table)}</div>`,
      keys: ['irps_table'] },
    { title: 'Salário mínimo', html: `<p>Serve para avisar de vencimentos abaixo do mínimo (proporcional às horas em tempo parcial).</p><div class="form">
        <label>${esc(fp.min_wage_cents.label)}<input name="min_wage_cents" class="num" inputmode="decimal" value="${fp.min_wage_cents.value !== null ? money(fp.min_wage_cents.value) : ''}" placeholder="por definir"></label></div>`,
      keys: ['min_wage_cents'] },
    { title: 'Horário e acréscimos', html: `<p>Servem para o valor-hora (faltas), para as horas extra e para o saldo de férias (Código Laboral). São mínimos legais: a convenção coletiva ou o contrato podem dar mais.</p><div class="form">
        ${LABOUR_KEYS.map((k) => (fp[k] ? `<label>${esc(fp[k].label)}${fp[k].type === 'rate' ? ' (%)' : ''}<input name="${k}" class="num" inputmode="decimal" value="${fp[k].value === null ? '' : (fp[k].type === 'rate' ? rate(k) : fp[k].value)}" placeholder="por definir"></label>` : '')).join('')}</div>`,
      keys: LABOUR_KEYS },
    { title: 'Feriados', html: `<p>Os feriados contam para os prazos legais (salários, INPS e IRPS) e para os dias de falta. O Código Laboral não os fixa: a lista sugerida tem de ser confirmada no diploma em vigor.</p>
        <div id="wz-hol" class="small muted">A carregar…</div>`, keys: [] },
    { title: 'Resumo', html: '<div id="wz-summary"></div>', keys: [] },
  ];
  const holYear = Number(state.year) || new Date().getFullYear();
  const hol = await api.get('calendar.holidays', { year: holYear }).catch(() => null);
  let at = 0;
  const m = modal({
    title: 'Configurar o Pessoal',
    wide: true,
    body: `<ol class="steps wz-steps">${steps.map((st, i) => `<li data-wz-dot="${i}">${esc(st.title)}</li>`).join('')}</ol>
      ${steps.map((st, i) => `<section data-wz="${i}" ${i ? 'hidden' : ''}><h3>${i + 1}. ${esc(st.title)}</h3>${st.html}
        ${st.keys.length && pub ? `<div class="toolbar"><button type="button" data-wz-fill>Preencher com os valores publicados</button></div><p class="small muted" data-wz-src hidden>Fonte: ${esc(pub.source || '')}</p>` : ''}</section>`).join('')}
      <div class="toolbar mt-12 justify-between"><button type="button" data-wz-later>Fazer mais tarde</button>
        <span><button type="button" data-wz-prev>Anterior</button> <button type="button" class="primary" data-wz-next>Seguinte</button></span></div>`,
  });
  const el = m.el;
  const holBox = el.querySelector('#wz-hol');
  holBox.innerHTML = !hol ? 'Não foi possível ler os feriados.' : (hol.missing.length
    ? `<label class="check"><input type="checkbox" id="wz-hol-fill" checked> Gravar os ${hol.missing.length} feriados nacionais sugeridos de ${holYear}</label>
      <ul>${hol.missing.map((h) => `<li>${fmtDate(h.date)} · ${esc(h.name)}${h.note ? ` <span class="muted">(${esc(h.note)})</span>` : ''}</li>`).join('')}</ul>
      <p>Pode alterá-los ou acrescentar os municipais em Calendário → Feriados e dias de trabalho.</p>`
    : `Os feriados de ${holYear} já estão gravados (${hol.holidays.length}). Pode revê-los em Calendário → Feriados e dias de trabalho.`);
  const values = () => { const v = fiscalFormData(el.querySelector('.body')); delete v['wz-hol-fill']; return v; };
  const summary = () => {
    const v = values();
    const t = v.irps_table ? JSON.parse(v.irps_table) : null;
    const row = (label, val) => `<tr><td>${esc(label)}</td><td>${val ? esc(val) : '<span class="badge warn">por definir</span>'}</td></tr>`;
    el.querySelector('#wz-summary').innerHTML = `<table class="compact"><tbody>
      ${row(fp.inps_employee_bp.label, v.inps_employee_bp && v.inps_employee_bp + '%')}${row(fp.inps_employer_bp.label, v.inps_employer_bp && v.inps_employer_bp + '%')}
      ${row(fp.irps_table.label, t && t.brackets.filter((b) => b.rate).map((b) => `${b.rate}%${b.upto ? ' até ' + b.upto : ''}`).join(' · '))}
      ${row(fp.min_wage_cents.label, v.min_wage_cents)}
      ${LABOUR_KEYS.filter((k) => fp[k]).map((k) => row(fp[k].label, v[k] && v[k] + (fp[k].type === 'rate' ? '%' : k === 'work_week_hours' ? ' h' : ' dias'))).join('')}
      ${row(`Feriados de ${holYear}`, hol ? (hol.missing.length ? (el.querySelector('#wz-hol-fill')?.checked ? `${hol.missing.length} a gravar` : 'não gravar agora') : `${hol.holidays.length} gravados`) : '')}</tbody></table>
      <p class="small muted">Os valores valem desde já e ficam no histórico das regras fiscais (Empresa e cópias → Parâmetros fiscais).</p>`;
  };
  const show = (i) => {
    at = i;
    el.querySelectorAll('[data-wz]').forEach((x) => { x.hidden = Number(x.dataset.wz) !== i; });
    el.querySelectorAll('[data-wz-dot]').forEach((x) => { x.className = Number(x.dataset.wzDot) < i ? 'done' : (Number(x.dataset.wzDot) === i ? 'current' : ''); x.toggleAttribute('aria-current', Number(x.dataset.wzDot) === i); });
    el.querySelector('[data-wz-prev]').hidden = i === 0;
    el.querySelector('[data-wz-next]').textContent = i === steps.length - 1 ? 'Guardar' : 'Seguinte';
    if (i === steps.length - 1) summary();
    el.querySelector(`[data-wz="${i}"] input, [data-wz="${i}"] button`)?.focus();
  };
  el.querySelectorAll('[data-wz-fill]').forEach((b) => {
    b.onclick = () => { fillPublished(b.closest('section'), pub); b.closest('section').querySelector('[data-wz-src]').hidden = false; };
  });
  el.querySelector('[data-wz-prev]').onclick = () => show(at - 1);
  el.querySelector('[data-wz-next]').onclick = async (ev) => {
    if (at < steps.length - 1) { show(at + 1); return; }
    ev.target.disabled = true;
    try {
      await api.post('fiscal.save', values());
      if (hol?.missing.length && el.querySelector('#wz-hol-fill')?.checked) await api.post('calendar.holidays_fill', { year: holYear });
      toast('Parâmetros do Pessoal guardados.', 'good');
      m.close();
      after();
    } catch (err) { toast(err, 'bad'); } finally { ev.target.disabled = false; }
  };
  el.querySelector('[data-wz-later]').onclick = async () => {
    try { await api.post('payroll.setup_later'); } catch { /* perfil sem escrita: fecha na mesma */ }
    m.close();
    toast('Pode configurar mais tarde no botão "Configurar" do Pessoal.');
  };
  show(0);
}

/** Simulador "quanto custa contratar": a partir do ilíquido ou do líquido pretendido. Não grava nada. */
async function renderSimulator({ view }) {
  setCrumbs('Pessoal', 'Simulador de custo');
  const types = (await api.get('payroll.items')).filter((t) => Number(t.active));
  view.innerHTML = `
    <div class="page-head"><div><h1>Simulador: quanto custa contratar</h1><p class="muted">Usa o mesmo cálculo do processamento, com os parâmetros fiscais de hoje. Não grava nada.</p></div>
      <div class="toolbar"><a class="btn" href="#/${cpath('pessoal')}">Voltar</a></div></div>
    <div class="grid cols-2">
      <div class="card"><h2>Dados</h2><div class="form" id="sf">
        <label>Calcular a partir de<select name="mode"><option value="gross">Vencimento base (ilíquido)</option><option value="net">Líquido pretendido</option></select></label>
        <label data-m="gross">Vencimento base mensal<input name="base" class="num" inputmode="decimal"></label>
        <label data-m="net" hidden>Líquido mensal pretendido<input name="net" class="num" inputmode="decimal"></label>
        <label>Retenção de IRPS<select name="irps_mode"><option value="tabela">Tabela de retenção</option><option value="taxa">Taxa fixa</option></select></label>
        <label data-rate hidden>Taxa de IRPS (%)<input name="irps" class="num" inputmode="decimal"></label>
        <label class="check"><input type="checkbox" name="holiday"> Somar subsídio de férias ao custo anual</label>
        <label class="check"><input type="checkbox" name="christmas"> Somar subsídio de Natal (13.º mês) ao custo anual</label></div>
        <h3 class="mt-12">Abonos mensais</h3><div id="si"></div>
        <p class="small muted">Os subsídios de férias e de Natal não são obrigatórios por lei; marque-os se a empresa os paga.</p>
        <div class="toolbar mt-12"><button class="primary" id="sim">Simular</button></div></div>
      <div class="card" id="sr"><h2>Resultado</h2><p class="muted">Preencha os dados e carregue em "Simular".</p></div></div>`;
  const form = view.querySelector('#sf');
  const getItems = itemsEditor(view.querySelector('#si'), types, []);
  form.querySelector('[name=mode]').onchange = (e) => form.querySelectorAll('[data-m]').forEach((x) => { x.hidden = x.dataset.m !== e.target.value; });
  form.querySelector('[name=irps_mode]').onchange = (e) => { form.querySelector('[data-rate]').hidden = e.target.value !== 'taxa'; };
  view.querySelector('#sim').onclick = async () => {
    let r;
    try { r = await api.get('payroll.simulate', { ...formData(form), holiday: form.querySelector('[name=holiday]').checked ? 1 : 0, christmas: form.querySelector('[name=christmas]').checked ? 1 : 0, items: JSON.stringify(getItems()) }); } catch (err) { toast(err, 'bad'); return; }
    const rows = [
      ['Vencimento base', r.base_cents], ...r.items.map((i) => [i.name, i.amount_cents]), ['Ilíquido', r.gross_cents, true],
      [`INPS do trabalhador (${pct(r.inps_employee_bp)})`, -r.inps_employee_cents], [`IRPS (${r.irps_mode === 'tabela' ? 'tabela' : 'taxa fixa'})`, -r.irps_cents], ['Líquido do trabalhador', r.net_cents, true],
      [`INPS da entidade (${pct(r.inps_employer_bp)})`, r.inps_employer_cents], ['Custo mensal para a empresa', r.month_cost_cents, true],
      ...r.extras.map((x) => [`${x.label} (com INPS da entidade)`, x.cost_cents]), ['Custo anual para a empresa', r.year_cost_cents, true],
    ];
    const box = view.querySelector('#sr');
    box.innerHTML = `<h2>Resultado</h2><table id="sim-tbl"><tbody>${rows.map(([l, v, b]) => `<tr${b ? ' class="total"' : ''}><td>${esc(l)}</td><td class="num">${money(v)}</td></tr>`).join('')}</tbody></table>
      ${r.mode === 'net' ? `<p class="small muted">Vencimento base que dá o líquido pretendido de ${money(r.target_net_cents)}.</p>` : ''}
      <p class="small muted">Simulação com os parâmetros de ${fmtDate(r.date)}; custo anual = 12 meses${r.extras.length ? ' mais os subsídios marcados' : ''}. Não substitui o processamento.</p>
      <div class="toolbar"><button id="sim-print">Imprimir</button><button id="sim-xlsx">Exportar para Excel</button></div>`;
    box.querySelector('#sim-print').onclick = () => window.print();
    box.querySelector('#sim-xlsx').onclick = () => tableToXlsx(dataTable(['Descrição', 'Valor'], rows.map(([l, v]) => [l, v])), `simulacao-custo-${r.date}.xlsx`,
      { sheet: 'Simulação', title: `${state.info.name} · Simulação de custo com os parâmetros de ${fmtDate(r.date)} (não substitui o processamento)` });
  };
}
