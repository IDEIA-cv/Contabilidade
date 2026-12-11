// Feriados e calendário de trabalho da empresa (v0.20). Dois calendários: o oficial (feriados, para os prazos legais) e o da
// empresa (dias da semana em que trabalha e feriados em que não fecha, para contar faltas). Nada se apaga: alterar ou retirar
// um feriado fica no histórico, e o que já foi calculado (faltas contadas, prazos lançados) não muda sem o utilizador pedir.
import { api } from '../api.js';
import { setCrumbs, cpath, state } from '../main.js';
import { esc, fmtDate, toast, modal, confirmDialog, formData } from '../util.js';

const DAYS = [[1, 'Segunda'], [2, 'Terça'], [3, 'Quarta'], [4, 'Quinta'], [5, 'Sexta'], [6, 'Sábado'], [7, 'Domingo']];
const TYPES = { util: 'dia de trabalho', descanso: 'descanso', feriado: 'feriado' };

/** Registos em aberto (faltas e horas extra) que a alteração muda: o utilizador escolhe se os recalcula. */
export function affectedModal(list, after) {
  if (!list?.length) return;
  const was = (a) => (a.type === 'overtime' ? `${TYPES[a.was] || a.was} → ${TYPES[a.now] || a.now}` : `${a.was} → ${a.now} dias de trabalho`);
  modal({
    title: 'Registos em aberto afetados',
    wide: true,
    body: `<p>Esta alteração muda a contagem de ${list.length} registo${list.length > 1 ? 's' : ''} ainda não lançado${list.length > 1 ? 's' : ''}. Os já lançados nunca mudam.</p>
      <div class="table-wrap"><table><thead><tr><th>Trabalhador</th><th>Registo</th><th>Datas</th><th>Mudança</th></tr></thead>
      <tbody>${list.map((a) => `<tr><td>${esc(a.name)}</td><td>${esc(a.label)}</td><td>${fmtDate(a.date)}${a.to !== a.date ? ' a ' + fmtDate(a.to) : ''}</td><td>${esc(was(a))}</td></tr>`).join('')}</tbody></table></div>
      <p class="small muted">Se não recalcular, estes registos ficam como foram contados quando os gravou.</p>`,
    actions: [{ label: 'Manter como estão' }, { label: 'Recalcular estes registos', primary: true, onClick: async () => {
      const r = await api.post('payroll.recalculate', { items: JSON.stringify(list.map((a) => ({ type: a.type, id: a.id }))) });
      toast(`${r.recalculated} registo${r.recalculated > 1 ? 's' : ''} recalculado${r.recalculated > 1 ? 's' : ''}.`, 'good');
      after?.();
    } }],
  });
}

export async function render({ view }, year = Number(state.year) || new Date().getFullYear()) {
  setCrumbs('Calendário', 'Feriados e dias de trabalho');
  const o = await api.get('calendar.holidays', { year });
  const reload = (y = year) => render({ view }, y);
  const done = (r) => { reload(); affectedModal(r.affected, reload); };
  const hist = (h) => `${fmtDate(h.date)} · ${esc(h.name)}`;
  view.innerHTML = `
    <div class="page-head"><div><h1>Feriados e dias de trabalho</h1><p class="muted">Os feriados oficiais contam para os prazos legais (salários, INPS e IRPS). Os dias de trabalho da empresa contam para as faltas. Alterar um feriado não muda prazos já lançados nem faltas já contadas.</p></div>
      <div class="toolbar"><a class="btn" href="#/${cpath('calendario')}">Voltar ao Calendário</a>
        <label class="inline">Ano <select id="year" aria-label="Ano">${[year - 1, year, year + 1].map((y) => `<option ${y === year ? 'selected' : ''}>${y}</option>`).join('')}</select></label></div></div>
    ${o.holidays.length ? '' : `<div class="alert warn">Ainda não há feriados gravados em ${year}: os prazos legais desse ano só contam sábados, domingos e o 15 de agosto. <button class="link-btn" data-fill data-admin>Preencher com os feriados nacionais sugeridos</button></div>`}
    <div class="card"><h2>Feriados oficiais de ${year}</h2>
      <div class="table-wrap"><table id="hol"><thead><tr><th>Data</th><th>Dia</th><th>Feriado</th><th>Âmbito</th><th>A empresa trabalha</th><th><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${o.holidays.map((h) => `<tr><td>${fmtDate(h.date)}</td><td>${esc(h.weekday)}</td><td>${esc(h.name)}${h.origin === 'sugerido' ? ' <span class="small muted">(lista sugerida)</span>' : ''}</td><td>${h.scope === 'municipal' ? 'Municipal' : 'Nacional'}</td>
        <td><label class="check"><input type="checkbox" data-work="${esc(h.date)}" data-admin ${h.company_works ? 'checked' : ''} aria-label="A empresa trabalha a ${fmtDate(h.date)}"> ${h.company_works ? 'Sim' : 'Não'}</label></td>
        <td style="white-space:nowrap"><button class="link-btn" data-admin data-edit-h="${h.id}">Alterar</button> · <button class="link-btn" data-admin data-rm="${h.id}">Retirar</button></td></tr>`).join('')
        || '<tr><td colspan="6" class="empty">Sem feriados gravados neste ano.</td></tr>'}</tbody></table></div>
      <div class="toolbar" style="margin-top:8px"><button id="new-h" data-admin>Novo feriado</button>${o.missing.length && o.holidays.length ? `<button data-fill data-admin>Acrescentar os sugeridos em falta (${o.missing.length})</button>` : ''}</div>
      <p class="small muted">Fonte da lista sugerida: ${esc(o.source)} "A empresa trabalha" muda só os dias de trabalho da empresa: as horas feitas nesse dia continuam a ter o acréscimo de feriado.</p></div>
    <div class="card"><h2>Dias de trabalho da empresa</h2>
      <div class="form" id="ww"><fieldset class="wide"><legend>A empresa trabalha à</legend><div style="display:flex;flex-wrap:wrap;gap:4px 18px">${DAYS.map(([d, n]) => `<label class="check"><input type="checkbox" name="d${d}" ${o.weekdays.includes(d) ? 'checked' : ''}> ${n}</label>`).join('')}</div></fieldset>
        <label>A partir de<input type="date" name="valid_from"><span class="small muted">vazio = desde sempre (corrige a regra atual)</span></label></div>
      <div class="toolbar"><button id="save-ww" data-admin>Guardar dias de trabalho</button></div>
      ${o.workweek_versions.length ? `<p class="small muted">Versões: ${o.workweek_versions.map((w) => `${w.valid_from ? 'desde ' + fmtDate(w.valid_from) : 'desde sempre'}: ${w.weekdays.split(',').map((d) => DAYS[Number(d) - 1][1].toLowerCase()).join(', ')}`).join(' · ')}.</p>` : '<p class="small muted">Por omissão, de segunda a sexta. Um dia de falta vale as horas semanais ÷ dias de trabalho da semana (44 h ÷ 5 = 8 h 48 min).</p>'}</div>
    ${o.history.length ? `<div class="card"><h2>Histórico de ${year}</h2><div class="table-wrap"><table><thead><tr><th>Feriado</th><th>Situação</th><th>Por</th><th>Motivo</th></tr></thead>
      <tbody>${o.history.map((h) => `<tr><td>${hist(h)}</td><td>${h.removed_at ? `Retirado ou alterado a ${fmtDate(h.removed_at.slice(0, 10))}` : `Criado a ${fmtDate(h.created_at.slice(0, 10))} (substitui outro)`}</td>
        <td>${esc(h.removed_by || h.created_by || '')}</td><td>${esc(h.reason || '')}</td></tr>`).join('')}</tbody></table></div></div>` : ''}`;

  view.querySelector('#year').onchange = (e) => reload(Number(e.target.value));
  view.querySelectorAll('[data-fill]').forEach((b) => {
    b.onclick = async () => {
      const ok = await confirmDialog('Preencher feriados', `São gravados ${o.missing.length} feriados nacionais sugeridos para ${year}: ${o.missing.map((s) => `${fmtDate(s.date)} ${s.name}${s.note ? ` (${s.note})` : ''}`).join('; ')}. Confirme a lista no diploma em vigor e acrescente os feriados municipais.`, 'Gravar');
      if (ok) done(await api.post('calendar.holidays_fill', { year }));
    };
  });
  const form = (h = {}) => modal({
    title: h.id ? `Alterar ${h.name}` : 'Novo feriado',
    body: `<div class="form" id="hf"><label>Data<input type="date" name="date" value="${esc(h.date || '')}"></label>
      <label class="wide">Nome<input name="name" value="${esc(h.name || '')}"></label>
      <label>Âmbito<select name="scope"><option value="nacional">Nacional</option><option value="municipal" ${h.scope === 'municipal' ? 'selected' : ''}>Municipal</option></select></label>
      ${h.id ? '<label class="wide">Motivo da alteração<input name="reason" placeholder="ex.: decreto que mudou a data"></label>' : ''}</div>
      ${h.id ? '<p class="small muted">O registo antigo fica no histórico.</p>' : ''}`,
    actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => done(await api.post('calendar.holiday_save', { ...formData(el.querySelector('#hf')), id: h.id || '' })) }],
  });
  view.querySelector('#new-h').onclick = () => form();
  view.querySelectorAll('[data-edit-h]').forEach((b) => { b.onclick = () => form(o.holidays.find((h) => String(h.id) === b.dataset.editH)); });
  view.querySelectorAll('[data-rm]').forEach((b) => {
    const h = o.holidays.find((x) => String(x.id) === b.dataset.rm);
    b.onclick = () => modal({
      title: `Retirar ${h.name}`,
      body: `<p>${fmtDate(h.date)} deixa de ser feriado. O registo fica no histórico.</p><div class="form" id="rf"><label class="wide">Motivo<input name="reason" placeholder="ex.: não é feriado nacional"></label></div>`,
      actions: [{ label: 'Cancelar' }, { label: 'Retirar', danger: true, onClick: async (el) => done(await api.post('calendar.holiday_remove', { id: h.id, ...formData(el.querySelector('#rf')) })) }],
    });
  });
  view.querySelectorAll('[data-work]').forEach((c) => {
    c.onchange = async () => {
      try { done(await api.post('calendar.holiday_work', { date: c.dataset.work, works: c.checked ? 1 : 0 })); } catch (e) { toast(e, 'bad'); c.checked = !c.checked; }
    };
  });
  view.querySelector('#save-ww').onclick = async () => {
    const f = formData(view.querySelector('#ww'));
    const days = DAYS.filter(([d]) => f['d' + d]).map(([d]) => d);
    try {
      done(await api.post('calendar.workweek_save', { weekdays: days.join(','), valid_from: f.valid_from }));
      toast('Dias de trabalho guardados.', 'good');
    } catch (e) { toast(e, 'bad'); }
  };
}
