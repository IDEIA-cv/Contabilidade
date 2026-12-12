// Férias e 13.º mês (v0.22, Pessoal fase B2, Código Laboral): saldo de férias por trabalhador (arts. 52.º a 56.º e 191.º),
// mapa das férias do ano e o 13.º mês proposto pela assiduidade (art. 206.º, n.os 5 a 7). As férias marcam-se como uma
// ausência do tipo "Férias"; o saldo é sempre calculado (não se grava), com acertos para o saldo inicial e os dias pagos.
import { api } from '../api.js';
import { setCrumbs, cpath, state } from '../main.js';
import { esc, money, fmtDate, toast, modal, confirmDialog, formData } from '../util.js';
import { tableToXlsx } from '../xlsx.js';

const pct = (bp) => (Number(bp) / 100).toLocaleString('pt-PT', { maximumFractionDigits: 2 }) + '%';
const num = (v) => Number(v).toLocaleString('pt-PT', { maximumFractionDigits: 2 });
const days = (v) => (Number(v) ? String(v) : '—');

export async function render({ view }) {
  const year = Number(state.year) || new Date().getFullYear();
  setCrumbs('Pessoal', 'Férias e 13.º mês');
  const d = await api.get('payroll.leave', { year });
  const reload = () => render({ view });
  const emps = d.employees;
  const warnings = emps.flatMap((e) => e.warnings.map((w) => ({ name: e.name, text: w })));
  const periods = emps.flatMap((e) => e.periods.map((p) => ({ ...p, name: e.name })));
  view.innerHTML = `
    <div class="page-head"><div><h1>Férias e 13.º mês</h1><p class="muted">Saldo de férias de cada trabalhador em ${year}, o mapa das férias marcadas e o 13.º mês pela assiduidade. As férias marcam-se como uma ausência do tipo "Férias" e contam em dias de trabalho da empresa (sem descanso nem feriados).</p></div>
      <div class="toolbar"><a class="btn" href="#/${cpath('pessoal')}">Voltar</a><a class="btn" href="#/${cpath('pessoal/faltas')}">Faltas e horas extra</a>
        <button id="adjust" data-edit>Acerto do saldo</button><button id="print" data-print>Imprimir</button><button class="primary" id="mark" data-new>Marcar férias</button></div></div>
    <p class="small muted">${d.params.days} dias úteis por ano (art. 52.º), no máximo ${d.params.max} acumulados (art. 56.º)${d.params.defaults ? ' — valores legais por omissão; pode alterá-los nos Parâmetros fiscais' : ''}. No ano de admissão: 7 dias se admitido no 1.º semestre, vencidos após 6 meses; nenhum se admitido no 2.º semestre (art. 53.º).</p>
    ${warnings.length ? `<div class="alert warn" id="leave-warn"><b>Avisos</b><br>${warnings.map((w) => `${esc(w.name)}: ${esc(w.text)}`).join('<br>')}</div>` : ''}
    <div class="card"><div class="card-head"><h2>Saldo de férias de ${year}</h2><button class="no-print" id="xlsx-bal">Excel</button></div><div class="table-wrap"><table id="balance">
      <thead><tr><th>Trabalhador</th><th class="num">Direito</th><th>Vencem</th><th class="num">Transitado</th><th class="num">Acertos</th><th class="num">Gozado</th><th class="num">Marcado</th>
        <th class="num" title="Faltas trocadas por férias (art. 191.º)">Trocado</th><th class="num" title="Dias pagos em dinheiro (art. 54.º)">Em dinheiro</th><th class="num" title="Dias de férias devolvidos por doença (art. 61.º)">Devolvidos</th><th class="num">Saldo hoje</th><th class="num">Saldo no fim do ano</th></tr></thead>
      <tbody>${emps.map((e) => `<tr data-emp="${e.employee_id}"><td>${esc(e.name)}${e.exit ? `<div class="small muted">Saída a ${fmtDate(e.end_date)}: ${e.exit.available} dia(s) vencidos por gozar e ${e.exit.proportional} proporcionais ao tempo de serviço (a confirmar com o contabilista)</div>` : ''}</td>
        <td class="num" title="${esc(e.rule)}">${e.entitled}</td><td>${e.vests ? fmtDate(e.vests) : '—'}<div class="small muted">${esc(e.rule)}</div></td><td class="num">${days(e.carried)}</td><td class="num">${days(e.initial + e.adjust)}</td>
        <td class="num">${days(e.taken)}</td><td class="num">${days(e.scheduled)}</td><td class="num">${days(e.swapped)}</td><td class="num">${days(e.cash)}</td><td class="num">${days(e.returned)}</td>
        <td class="num"><b class="${e.available < 0 ? 'neg' : ''}">${e.available}</b></td><td class="num">${e.end}</td></tr>`).join('')
        || '<tr><td colspan="12" class="empty">Sem trabalhadores neste ano.</td></tr>'}</tbody></table></div>
      <p class="small muted">Saldo hoje = transitado + direito já vencido + acertos − gozado − marcado − trocado − em dinheiro (os dias devolvidos por doença já estão fora do gozado e do marcado). O transitado é o saldo do ano anterior; os dias de um ano gozam-se até ao fim do ano seguinte (art. 56.º). O saldo começa no primeiro ano com férias marcadas ou acertos no programa: os dias que vêm de antes registam-se com um acerto "Saldo inicial".</p></div>
    <div class="card"><div class="card-head"><h2>Mapa de férias de ${year}</h2><button class="no-print" id="xlsx-map">Excel</button></div><div class="table-wrap"><table id="leave-map">
      <thead><tr><th>Trabalhador</th><th>De</th><th>Até</th><th class="num">Dias de trabalho</th><th class="num">Devolvidos por doença</th><th>Notas</th></tr></thead>
      <tbody>${periods.map((p) => `<tr><td>${esc(p.name)}</td><td>${fmtDate(p.from)}</td><td>${fmtDate(p.to)}</td><td class="num">${p.days}</td><td class="num">${days(p.returned)}</td><td>${esc(p.notes || '')}</td></tr>`).join('')
        || '<tr><td colspan="6" class="empty">Ainda não há férias marcadas neste ano.</td></tr>'}</tbody></table></div>
      <p class="small muted">Para alterar ou apagar um período, use <a href="#/${cpath('pessoal/faltas')}">Faltas e horas extra</a>. Uma baixa de mais de 5 dias de trabalho com atestado durante as férias devolve esses dias ao saldo (art. 61.º).</p></div>
    <div class="card"><div class="card-head"><h2>13.º mês (subsídio de Natal) de ${year}</h2><button class="no-print" id="xlsx-nat">Excel</button></div>
      <p class="small muted">O 13.º mês não é obrigatório. Se a empresa o paga, o valor depende da assiduidade nos 12 meses (art. 206.º, n.os 5 a 7): até 3 faltas 100%, 4 a 6 75%, 7 a 10 50%, mais de 10 nada. As injustificadas contam a dobrar; casamento, falecimento, férias e licenças parentais não contam. Para o pagar, abra o processamento em rascunho do mês e use "Propor 13.º mês".</p>
      <div class="table-wrap"><table id="christmas">
      <thead><tr><th>Trabalhador</th><th class="num">Faltas que contam</th><th class="num">Percentagem</th><th class="num">Valor proposto</th></tr></thead>
      <tbody>${emps.map((e) => `<tr><td>${esc(e.name)}</td><td class="num">${num(e.christmas.absences)}</td><td class="num">${pct(e.christmas.percent_bp)}</td><td class="num">${money(e.christmas.amount_cents)}</td></tr>`).join('')
        || '<tr><td colspan="4" class="empty">Sem trabalhadores neste ano.</td></tr>'}</tbody></table></div>
      <p class="small muted">Sobre o vencimento base da ficha, de ${fmtDate(emps[0]?.christmas.from || `${year}-01-01`)} a ${fmtDate(`${year}-12-31`)}.</p></div>
    <div class="card no-print"><h2>Acertos de ${year}</h2><div class="table-wrap"><table id="adjustments">
      <thead><tr><th>Trabalhador</th><th>Tipo</th><th class="num">Dias</th><th>Notas</th><th><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${d.adjustments.map((a) => `<tr><td>${esc(a.name)}</td><td>${esc(d.adjustment_kinds[a.kind] || a.kind)}</td><td class="num">${['dinheiro', 'gozado'].includes(a.kind) ? '−' : ''}${a.days}</td><td>${esc(a.notes || '')}</td>
        <td><button class="link-btn" data-edit data-dadj="${a.id}">Apagar</button></td></tr>`).join('')
        || '<tr><td colspan="5" class="empty">Sem acertos.</td></tr>'}</tbody></table></div></div>`;

  const title = (t) => `${state.info?.name || ''} · ${t} · ${year}`;
  view.querySelector('#xlsx-bal').onclick = () => tableToXlsx(view.querySelector('#balance'), `saldo_ferias_${year}.xlsx`, { sheet: 'Saldo de férias', title: title('Saldo de férias') });
  view.querySelector('#xlsx-map').onclick = () => tableToXlsx(view.querySelector('#leave-map'), `mapa_ferias_${year}.xlsx`, { sheet: 'Mapa de férias', title: title('Mapa de férias') });
  view.querySelector('#xlsx-nat').onclick = () => tableToXlsx(view.querySelector('#christmas'), `13_mes_${year}.xlsx`, { sheet: '13.º mês', title: title('13.º mês') });
  const empOptions = () => emps.map((e) => `<option value="${e.employee_id}">${esc(e.name)}</option>`).join('');
  const need = () => { if (!emps.length) { toast('Registe primeiro os trabalhadores.', 'bad'); return false; } return true; };

  view.querySelector('#mark').onclick = () => need() && modal({
    title: 'Marcar férias',
    body: `<div class="form" id="mf">
      <label>Trabalhador<select name="employee_id">${empOptions()}</select></label>
      <label>De<input type="date" name="date_from"></label>
      <label>Até<input type="date" name="date_to"><span class="small muted">vazio = só um dia</span></label>
      <label class="wide">Notas<input name="notes"></label></div>
      <p class="small muted">Contam os dias de trabalho da empresa. As férias não descontam na retribuição; um período que passa para o mês seguinte fica dividido em dois registos.</p>`,
    actions: [{ label: 'Cancelar' }, { label: 'Marcar', primary: true, onClick: async (el) => {
      const r = await api.post('payroll.absence_save', { ...formData(el.querySelector('#mf')), kind: 'ferias' });
      toast(`Férias marcadas${r.parts > 1 ? ` (${r.parts} registos, um por mês)` : ''}.`, 'good');
      reload();
    } }],
  });

  view.querySelector('#adjust').onclick = () => {
    if (!need()) return;
    const m = modal({
      title: 'Acerto do saldo de férias',
      body: `<div class="form" id="adj">
        <label>Trabalhador<select name="employee_id">${empOptions()}</select></label>
        <label>Tipo<select name="kind">${Object.entries(d.adjustment_kinds).map(([k, l]) => `<option value="${k}">${esc(l)}</option>`).join('')}</select></label>
        <label>Dias<input name="days" class="num" inputmode="numeric"><span class="small muted" data-hint></span></label>
        <label class="wide">Notas<input name="notes"></label></div>`,
      actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => {
        const r = await api.post('payroll.leave_adjust', { ...formData(el.querySelector('#adj')), year });
        toast(`Acerto gravado. Saldo no fim do ano: ${r.end} dias.`, 'good');
        reload();
      } }],
    });
    const hint = () => {
      m.el.querySelector('[data-hint]').textContent = {
        inicial: 'dias por gozar de anos anteriores, à data em que começou a usar o programa',
        dinheiro: 'dias de férias pagos em vez de gozados: no máximo metade das férias do ano (art. 54.º)',
        ajuste: 'positivo soma, negativo tira; explique nas notas',
      }[m.el.querySelector('[name=kind]').value];
    };
    m.el.querySelector('[name=kind]').onchange = hint;
    hint();
  };

  view.querySelectorAll('[data-dadj]').forEach((b) => {
    b.onclick = async () => {
      if (!(await confirmDialog('Apagar acerto', 'O acerto é apagado e o saldo volta a ser calculado.', 'Apagar'))) return;
      try { await api.post('payroll.leave_adjust_delete', { id: b.dataset.dadj }); toast('Acerto apagado.', 'good'); reload(); } catch (e) { toast(e, 'bad'); }
    };
  });
}
