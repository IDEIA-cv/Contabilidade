// Faltas e horas extra (v0.20, Código Laboral): registo por trabalhador, com o tipo de ausência do art. 186.º e as licenças
// parentais; horas extra com o tipo de dia tirado do calendário da empresa. Entram sozinhos no processamento do mês em
// rascunho; um registo de um mês já lançado entra no processamento seguinte como acerto.
import { api } from '../api.js';
import { setCrumbs, cpath, state } from '../main.js';
import { esc, money, fmtDate, toast, modal, confirmDialog, formData } from '../util.js';

const PAY = {
  desconta: '<span class="badge warn">Desconta</span>',
  paga: '<span class="badge good">Sem desconto</span>',
  paga_confirmar: '<span class="badge good" title="Quem paga a licença de paternidade ainda não está confirmado (o Código não diz): por agora não desconta">Sem desconto*</span>',
  doenca: '<span class="badge" title="Com atestado, a empresa paga os 3 primeiros dias de cada baixa (até 15 por ano) e o complemento do INPS nos primeiros 90 dias (art. 211.º)">Baixa</span>',
  licenca: '<span class="badge" title="Paga pelo INPS; a empresa paga a diferença para o líquido (art. 212.º)">Licença (INPS)</span>',
};
const DAY = { util: 'Dia de trabalho', descanso: 'Descanso', feriado: 'Feriado' };
const hm = (m) => `${Math.floor(m / 60)}h${String(m % 60).padStart(2, '0')}`;
const pctBp = (bp) => (bp === null || bp === undefined ? '—' : (Number(bp) / 100).toLocaleString('pt-PT', { maximumFractionDigits: 2 }) + '%');

const state2 = { employee: '' };

function where(x) {
  if (!x.run_id) return '<span class="badge">Em aberto</span>';
  const m = `${String(x.run_month).padStart(2, '0')}/${x.run_year}`;
  return `<a href="#/${cpath('pessoal/processamento/' + x.run_id)}">${x.run_status === 'lancado' ? 'Lançado' : 'Rascunho'} ${m}</a>`;
}

function saved(r, what) {
  const runs = Object.values(r.runs || {});
  const parts = r.parts > 1 ? ` Dividido em ${r.parts} registos (um por mês).` : '';
  toast(`${what}.${parts}${runs.length ? ` Processamento de ${runs.join(', ')} atualizado.` : ''}`, 'good');
}

export async function render({ view }) {
  setCrumbs('Pessoal', 'Faltas e horas extra');
  const year = Number(state.year) || new Date().getFullYear();
  const [d, emps] = await Promise.all([api.get('payroll.attendance', { year, employee_id: state2.employee }), api.get('payroll.employees')]);
  const reload = () => render({ view });
  const kinds = Object.fromEntries(d.kinds.map((k) => [k.kind, k]));
  const active = emps.filter((e) => Number(e.active));
  const missing = ['overtime_bp', 'overtime_rest_bp', 'night_bp'].filter((k) => d.labour[k] === null);
  view.innerHTML = `
    <div class="page-head"><div><h1>Faltas e horas extra</h1><p class="muted">Registe as ausências e as horas extra de cada trabalhador. Entram sozinhas no processamento do mês (em rascunho); as de um mês já lançado entram no mês seguinte como acerto. Valor-hora = retribuição × 12 ÷ (52 × horas semanais) (art. 210.º).</p></div>
      <div class="toolbar"><a class="btn" href="#/${cpath('pessoal')}">Voltar</a><a class="btn" href="#/${cpath('pessoal/ferias')}">Férias</a><a class="btn" href="#/${cpath('calendario/feriados')}">Feriados e dias de trabalho</a>
        <button id="new-ot" data-new>Registar horas extra</button><button class="primary" id="new-abs" data-new>Registar ausência</button></div></div>
    ${missing.length ? `<div class="alert warn">Faltam os acréscimos das horas extra nos Parâmetros fiscais (${missing.length === 3 ? 'todos' : missing.length}). Sem eles, as horas extra registadas não entram no processamento. Use Pessoal → Configurar (passo "Horário e acréscimos").</div>` : ''}
    <p class="small muted">Em ${year}: ${d.labour.week_hours ?? 44} h por semana${d.labour.week_hours === null ? ' (valor legal por omissão)' : ''} · horas extra em dia de trabalho ${pctBp(d.labour.overtime_bp)} · descanso ou feriado ${pctBp(d.labour.overtime_rest_bp)} · nocturno ${pctBp(d.labour.night_bp)}.</p>
    ${d.warnings.length ? `<div class="alert warn" id="att-warn"><b>Avisos (não impedem o processamento)</b><br>${d.warnings.map((w) => `${esc(w.name)}: ${esc(w.text)}`).join('<br>')}</div>` : ''}
    <div class="toolbar"><label class="inline">Trabalhador <select id="emp"><option value="">Todos</option>${emps.map((e) => `<option value="${e.id}" ${String(e.id) === String(state2.employee) ? 'selected' : ''}>${esc(e.name)}</option>`).join('')}</select></label></div>
    <div class="card"><h2>Ausências de ${year}</h2><div class="table-wrap"><table id="abs">
      <thead><tr><th>Trabalhador</th><th>Tipo</th><th>Datas</th><th class="num">Dias / horas</th><th>Efeito</th><th>Processamento</th><th><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${d.absences.map((a) => `<tr><td>${esc(a.name)}</td><td>${esc(a.label)}<div class="small muted">${esc(a.article)}${a.kind === 'doenca' ? (Number(a.certificate) ? ' · com atestado' : ' · sem atestado') : ''}${a.inps_subsidy_cents !== null ? ' · subsídio INPS ' + money(a.inps_subsidy_cents) : ''}</div>${a.notes ? `<div class="small">${esc(a.notes)}</div>` : ''}</td>
        <td>${fmtDate(a.date_from)}${a.date_to !== a.date_from ? ' a ' + fmtDate(a.date_to) : ''}${a.excluded.length ? `<div class="small muted" title="${esc(a.excluded.map((x) => `${fmtDate(x.date)}: ${x.reason}`).join('\n'))}">${a.excluded.length} dia${a.excluded.length > 1 ? 's' : ''} sem trabalho não contado${a.excluded.length > 1 ? 's' : ''}</div>` : ''}</td>
        <td class="num">${a.minutes !== null ? hm(Number(a.minutes)) : `${a.workdays} d`}</td><td>${Number(a.leave_swap) ? '<span class="badge good" title="Trocada por dias de férias a pedido do trabalhador (art. 191.º): não desconta e tira os dias ao saldo de férias">Trocada por férias</span>' : PAY[a.pay] || ''}</td><td>${where(a)}</td>
        <td style="white-space:nowrap">${a.locked ? '' : `<button class="link-btn" data-edit data-abs="${a.id}">Alterar</button> · <button class="link-btn" data-del data-dabs="${a.id}">Apagar</button>${a.pay === 'desconta' && a.minutes === null ? ` · <button class="link-btn" data-edit data-swap="${a.id}" data-on="${Number(a.leave_swap) ? 0 : 1}" title="A pedido do trabalhador, a falta não desconta e tira os dias às férias (até 1/3 das férias do ano, art. 191.º)">${Number(a.leave_swap) ? 'Desfazer troca' : 'Trocar por férias'}</button>` : ''}`}</td></tr>`).join('')
        || '<tr><td colspan="7" class="empty">Sem ausências registadas.</td></tr>'}</tbody></table></div>
      <p class="small muted">Descontam: faltas injustificadas (art. 190.º), assistência à família e autorizadas sem retribuição (art. 189.º), e as baixas e a licença de maternidade, que o INPS paga. * Quem paga a licença de paternidade ainda não está confirmado.</p></div>
    <div class="card"><h2>Horas extra de ${year}</h2><div class="table-wrap"><table id="ot">
      <thead><tr><th>Trabalhador</th><th>Data</th><th class="num">Horas</th><th>Tipo de dia</th><th>Nocturno</th><th>Processamento</th><th><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${d.overtime.map((o) => `<tr><td>${esc(o.name)}${o.notes ? `<div class="small">${esc(o.notes)}</div>` : ''}</td><td>${fmtDate(o.date)}</td><td class="num">${hm(Number(o.minutes))}</td><td>${DAY[o.day_type] || esc(o.day_type)}</td><td>${Number(o.night) ? 'Sim' : 'Não'}</td><td>${where(o)}</td>
        <td style="white-space:nowrap">${o.locked ? '' : `<button class="link-btn" data-edit data-ot="${o.id}">Alterar</button> · <button class="link-btn" data-del data-dot="${o.id}">Apagar</button>`}</td></tr>`).join('')
        || '<tr><td colspan="7" class="empty">Sem horas extra registadas.</td></tr>'}</tbody></table></div>
      <p class="small muted">O tipo de dia vem do calendário da empresa no momento do registo. Descanso e feriado usam o maior acréscimo (não se somam ao das horas extra); o nocturno (22 h às 6 h) soma-se (art. 209.º). Limites: 2 h por dia e 160 h por ano (art. 161.º).</p></div>`;

  view.querySelector('#emp').onchange = (e) => { state2.employee = e.target.value; reload(); };
  const empOptions = (sel) => active.concat(emps.filter((e) => !Number(e.active) && String(e.id) === String(sel)))
    .map((e) => `<option value="${e.id}" ${String(e.id) === String(sel ?? state2.employee) ? 'selected' : ''}>${esc(e.name)}</option>`).join('');

  const absForm = (a = {}) => {
    const m = modal({
      title: a.id ? 'Alterar ausência' : 'Registar ausência',
      wide: true,
      body: `<div class="form" id="af">
        <label>Trabalhador<select name="employee_id">${empOptions(a.employee_id)}</select></label>
        <label class="wide">Tipo<select name="kind">${d.kinds.map((k) => `<option value="${k.kind}" ${k.kind === (a.kind || 'injustificada') ? 'selected' : ''}>${esc(k.label)}</option>`).join('')}</select><span class="small muted" data-help></span></label>
        <label>De<input type="date" name="date_from" value="${esc(a.date_from || '')}"></label>
        <label>Até<input type="date" name="date_to" value="${esc(a.date_to || '')}"><span class="small muted">vazio = só um dia</span></label>
        <label data-partial>Só parte do dia: horas<input name="hours" inputmode="decimal" placeholder="ex.: 2:30" value="${a.minutes !== null && a.minutes !== undefined ? hm(Number(a.minutes)) : ''}"><span class="small muted">vazio = dias completos</span></label>
        <label class="check" data-sick><input type="checkbox" name="certificate" ${Number(a.certificate) ? 'checked' : ''}> Com atestado médico ou declaração</label>
        <label data-subsidy>Subsídio do INPS (total do período)<input name="inps_subsidy" class="num" inputmode="decimal" value="${a.inps_subsidy_cents !== null && a.inps_subsidy_cents !== undefined ? money(a.inps_subsidy_cents) : ''}"><span class="small muted">para calcular o complemento a pagar pela empresa (estimativa)</span></label>
        <label class="wide">Notas<input name="notes" value="${esc(a.notes || '')}"></label></div>
        <p class="small muted">Os dias contados são os de trabalho da empresa (sem descanso nem feriados). Uma ausência que passa para o mês seguinte fica dividida em dois registos.</p>`,
      actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => {
        const r = await api.post('payroll.absence_save', { ...formData(el.querySelector('#af')), id: a.id || '' });
        saved(r, 'Ausência gravada');
        if (r.warnings?.length) toast(r.warnings.map((w) => w.text).join(' '), '');
        reload();
      } }],
    });
    const sync = () => {
      const k = kinds[m.el.querySelector('[name=kind]').value];
      m.el.querySelector('[data-help]').textContent = `${k.article}. ${{ desconta: 'Desconta pelo valor-hora.', paga: 'Não desconta.', paga_confirmar: 'Não desconta (quem paga ainda por confirmar).', doenca: 'Com atestado, os 3 primeiros dias de cada baixa são pagos pela empresa (até 15 por ano); os restantes descontam e o INPS paga o subsídio.', licenca: 'Desconta (o INPS paga o subsídio); a empresa paga a diferença para o líquido.' }[k.pay]}${k.limit ? ` Limite: ${k.limit} ${k.unit === 'corridos' ? 'dias' : 'dias de trabalho'}${k.scope === 'ano' ? ' por ano' : ''}.` : ''}`;
      m.el.querySelector('[data-partial]').hidden = !k.partial;
      m.el.querySelector('[data-sick]').hidden = k.kind !== 'doenca';
      m.el.querySelector('[data-subsidy]').hidden = !['doenca', 'licenca'].includes(k.pay);
    };
    m.el.querySelector('[name=kind]').onchange = sync;
    sync();
  };
  const otForm = (o = {}) => modal({
    title: o.id ? 'Alterar horas extra' : 'Registar horas extra',
    body: `<div class="form" id="of">
      <label>Trabalhador<select name="employee_id">${empOptions(o.employee_id)}</select></label>
      <label>Data<input type="date" name="date" value="${esc(o.date || '')}"></label>
      <label>Horas<input name="hours" inputmode="decimal" placeholder="ex.: 2:00" value="${o.minutes ? hm(Number(o.minutes)) : ''}"></label>
      <label class="check"><input type="checkbox" name="night" ${Number(o.night) ? 'checked' : ''}> Trabalho nocturno (22 h às 6 h)</label>
      <label class="wide">Notas<input name="notes" value="${esc(o.notes || '')}"></label></div>`,
    actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => {
      const r = await api.post('payroll.overtime_save', { ...formData(el.querySelector('#of')), id: o.id || '' });
      saved(r, 'Horas extra gravadas');
      if (r.warnings?.length) toast(r.warnings.map((w) => w.text).join(' '), '');
      reload();
    } }],
  });
  view.querySelector('#new-abs').onclick = () => (active.length ? absForm() : toast('Registe primeiro os trabalhadores.', 'bad'));
  view.querySelector('#new-ot').onclick = () => (active.length ? otForm() : toast('Registe primeiro os trabalhadores.', 'bad'));
  view.querySelectorAll('[data-abs]').forEach((b) => { b.onclick = () => absForm(d.absences.find((x) => String(x.id) === b.dataset.abs)); });
  view.querySelectorAll('[data-ot]').forEach((b) => { b.onclick = () => otForm(d.overtime.find((x) => String(x.id) === b.dataset.ot)); });
  const del = (what, id, label) => async () => {
    if (!(await confirmDialog(`Apagar ${label}`, 'O registo é apagado e o processamento em rascunho do mês é atualizado.', 'Apagar'))) return;
    try { await api.post(what, { id }); toast('Registo apagado.', 'good'); reload(); } catch (e) { toast(e, 'bad'); }
  };
  view.querySelectorAll('[data-swap]').forEach((b) => {
    b.onclick = async () => {
      const on = b.dataset.on === '1';
      if (on && !(await confirmDialog('Trocar por férias', 'A pedido do trabalhador, esta falta deixa de descontar na retribuição e os dias saem do saldo de férias do ano (no máximo 1/3 das férias, art. 191.º). Peça o pedido por escrito.', 'Trocar'))) return;
      try {
        const r = await api.post('payroll.absence_swap', { id: b.dataset.swap, swap: on ? 1 : 0 });
        saved(r, on ? `Falta trocada por férias (saldo: ${r.balance.end} dias)` : 'Troca desfeita');
        reload();
      } catch (e) { toast(e, 'bad'); }
    };
  });
  view.querySelectorAll('[data-dabs]').forEach((b) => { b.onclick = del('payroll.absence_delete', b.dataset.dabs, 'ausência'); });
  view.querySelectorAll('[data-dot]').forEach((b) => { b.onclick = del('payroll.overtime_delete', b.dataset.dot, 'horas extra'); });
}

