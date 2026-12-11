// Fecho do mês (v0.23): lista de verificação de cada mês. Os itens que os dados mostram marcam-se sozinhos (vendas,
// avenças, bancos, salários, INPS e IRPS, IVA); os outros marcam-se à mão, com nota. Não bloqueia lançamentos.
import { api } from '../api.js';
import { setCrumbs, cpath, state } from '../main.js';
import { esc, toast, modal, fmtDate, MONTHS_FULL } from '../util.js';

const STATUS = {
  feito: '<span class="badge good">Feito</span>',
  manual: '<span class="badge good" title="Marcado à mão">Feito (à mão)</span>',
  pendente: '<span class="badge warn">Por fazer</span>',
  na: '<span class="badge">Não se aplica</span>',
};
const pick = { month: null };

export async function render({ view }) {
  const year = Number(state.year) || new Date().getFullYear();
  setCrumbs('Dados e configuração', 'Fecho do mês');
  const y = await api.get('month.close_year', { year });
  const past = y.months.filter((m) => !m.future);
  if (!pick.month || pick.year !== year || y.months[pick.month - 1]?.future) {
    pick.year = year;
    pick.month = (past.find((m) => !m.closed) || past[past.length - 1] || { month: 1 }).month;
  }
  const d = await api.get('month.close', { year, month: pick.month });
  const reload = () => render({ view });
  const label = `${MONTHS_FULL[d.month - 1]} ${d.year}`;
  view.innerHTML = `
    <div class="page-head"><div><h1>Fecho do mês</h1><p class="muted">O que tem de estar feito antes de dar um mês por fechado. O que os dados mostram marca-se sozinho; o resto marca-se à mão. Não impede lançamentos nesse mês (só o fecho do exercício bloqueia).</p></div>
      <div class="toolbar"><a class="btn" href="#/${cpath('exercicios')}">Exercícios e fecho</a><button id="custom" data-edit>Itens da empresa</button></div></div>
    <div class="card"><h2>Meses de ${year}</h2><div class="month-strip" id="months" role="tablist" aria-label="Meses">
      ${y.months.map((m) => `<button type="button" role="tab" class="${m.month === d.month ? 'active' : ''}" data-m="${m.month}" ${m.future ? 'disabled' : ''} aria-selected="${m.month === d.month}">
        <span>${MONTHS_FULL[m.month - 1].slice(0, 3)}</span>${m.future ? '<span class="small muted">—</span>' : m.closed ? '<span class="badge good">Fechado</span>' : `<span class="small">${m.done}/${m.applicable}</span>`}</button>`).join('')}</div></div>
    <div class="card"><div class="card-head"><h2>${esc(label)}</h2>${d.closed ? '<span class="badge good">Mês fechado</span>' : `<span class="badge warn">${d.pending} por fazer</span>`}</div>
      <div class="table-wrap"><table id="close-items"><thead><tr><th>Item</th><th>Estado</th><th>Detalhe</th><th><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${d.items.map((it) => `<tr data-item="${esc(it.key)}"><td>${it.link ? `<a href="#/${cpath(it.link)}">${esc(it.label)}</a>` : esc(it.label)}</td><td>${STATUS[it.status] || esc(it.status)}</td>
        <td class="small">${esc(it.detail || '')}${it.mark ? `<div class="muted">Marcado${it.mark.by ? ' por ' + esc(it.mark.by) : ''} em ${fmtDate(String(it.mark.at).slice(0, 10))}${it.mark.note ? ': ' + esc(it.mark.note) : ''}</div>` : ''}</td>
        <td style="white-space:nowrap">${it.mark ? `<button class="link-btn" data-edit data-unmark="${esc(it.key)}">Desmarcar</button>` : it.status === 'pendente' ? `<button class="link-btn" data-edit data-mark="${esc(it.key)}">Marcar como feito</button>` : ''}</td></tr>`).join('')}</tbody></table></div>
      <p class="small muted">Vendas: nenhum documento do mês em rascunho. Avenças: nada por faturar até ao fim do mês. Bancos: extrato importado até ao fim do mês e nada por conciliar. Salários: processamento lançado e pago. INPS e IRPS do mês anterior entregues até ao dia 15. IVA: o mês está num período apurado.</p></div>`;

  view.querySelectorAll('[data-m]').forEach((b) => { b.onclick = () => { pick.month = Number(b.dataset.m); reload(); }; });
  view.querySelectorAll('[data-mark]').forEach((b) => {
    b.onclick = () => {
      const it = d.items.find((x) => x.key === b.dataset.mark);
      modal({
        title: 'Marcar como feito',
        body: `<p>${esc(it.label)} · ${esc(label)}</p><div class="form" id="mk"><label class="wide">Nota (opcional)<input name="note" maxlength="300" placeholder="ex.: conferido com o extrato de papel"></label></div>
          ${it.auto ? '<p class="small muted">Este item marca-se sozinho quando os dados o mostram. Marque à mão só se já estiver resolvido de outra forma.</p>' : ''}`,
        actions: [{ label: 'Cancelar' }, { label: 'Marcar', primary: true, onClick: async (el) => {
          await api.post('month.close_mark', { year, month: d.month, item: it.key, done: 1, note: el.querySelector('[name=note]').value });
          toast('Marcado.', 'good');
          reload();
        } }],
      });
    };
  });
  view.querySelectorAll('[data-unmark]').forEach((b) => {
    b.onclick = async () => {
      try { await api.post('month.close_mark', { year, month: d.month, item: b.dataset.unmark, done: 0 }); toast('Desmarcado.', 'good'); reload(); } catch (e) { toast(e, 'bad'); }
    };
  });
  view.querySelector('#custom').onclick = () => {
    const custom = d.items.filter((x) => x.custom).map((x) => x.label);
    modal({
      title: 'Itens da empresa',
      body: `<p class="small muted">Tarefas que a empresa faz todos os meses (por exemplo, "Enviar os documentos ao contabilista"). Um item por linha; aparecem em todos os meses e marcam-se à mão.</p>
        <div class="form"><label class="wide">Itens<textarea name="items" rows="6">${esc(custom.join('\n'))}</textarea></label></div>`,
      actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => {
        await api.post('month.close_items', { items: el.querySelector('[name=items]').value.split('\n') });
        toast('Itens guardados.', 'good');
        reload();
      } }],
    });
  };
}
