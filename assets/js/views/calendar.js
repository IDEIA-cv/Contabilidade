// Calendário fiscal: prazos dos próximos 45 dias e o que ficou para trás (salários, INPS, IRPS, processamentos, IVA por apurar e contas anuais).
// A mesma lista (Calendar::upcoming) alimenta o alerta do Painel e a notificação do Pessoal.
import { api } from '../api.js';
import { setCrumbs, cpath } from '../main.js';
import { esc, money, fmtDate } from '../util.js';

const BADGE = {
  atraso: '<span class="badge bad">Em atraso</span>',
  proximo: '<span class="badge warn">Próximos dias</span>',
  futuro: '<span class="badge">Mais tarde</span>',
  sem_prazo: '<span class="badge">Prazo a confirmar</span>',
};

/** Uma entrada do calendário, com link para onde se resolve. */
export const calItem = (o) => `<li><span class="cal-date">${o.due ? fmtDate(o.due) : '—'}</span><a href="#/${cpath(o.link)}">${esc(o.label)}</a>${o.amount ? ` <b>${money(o.amount)}</b>` : ''}</li>`;

export async function render(ctx) {
  if (ctx.params?.[0] === 'feriados') return (await import('./holidays.js')).render(ctx);
  const { view } = ctx;
  setCrumbs('Painel', 'Calendário');
  const cal = await api.get('calendar.upcoming', { days: 45 });
  const groups = [['atraso', 'Ficou para trás'], ['proximo', 'Próximos 10 dias'], ['futuro', `Até ${fmtDate(cal.until)}`], ['sem_prazo', 'Sem data-limite confirmada']];
  view.innerHTML = `
    <div class="page-head"><div><h1>Calendário</h1><p class="muted">Prazos dos próximos 45 dias e o que ficou por fazer. Cada linha leva ao ecrã onde se resolve; desaparece quando fica feita.</p></div>
      <div class="toolbar"><a class="btn" href="#/${cpath('calendario/feriados')}">Feriados e dias de trabalho</a><a class="btn" href="#/${cpath('painel')}">Voltar ao Painel</a></div></div>
    ${cal.items.length ? groups.map(([k, title]) => {
      const list = cal.items.filter((o) => o.status === k);
      return list.length ? `<div class="card" data-cal="${k}"><h2>${esc(title)} ${BADGE[k]}</h2><ul class="cal-list">${list.map(calItem).join('')}</ul></div>` : '';
    }).join('') : '<div class="card"><p class="muted">Não há prazos nos próximos 45 dias nem nada em atraso.</p></div>'}
    <p class="small muted">Salários até ao último dia útil do mês (art. 200.º do Código Laboral); INPS e IRPS até ao dia 15 do mês seguinte (ou ao dia útil seguinte); o processamento do mês aparece a partir do dia 25. O prazo de entrega da declaração de IVA ainda não está confirmado: aparece sem data. Contas anuais: aprovar até 31 de março (art. 56.º do Código Comercial) e, nas sociedades, depositar na conservatória; registe as datas em Exercícios e fecho. TEU (empresas no REMPE): cada trimestre até ao último dia útil de abril, julho, outubro e janeiro, e a declaração anual da micro isenta em janeiro. Os dias úteis contam os feriados gravados em Feriados e dias de trabalho; num ano sem feriados gravados, só o 15 de agosto.</p>`;
}
