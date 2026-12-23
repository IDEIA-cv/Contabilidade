// Mapa anual por trabalhador (v0.23, Pessoal fase C): só processamentos lançados; conferência com as contas de INPS,
// de retenções e de remunerações a pagar do diário SAL; Excel com um resumo e uma folha por trabalhador; declaração de
// rendimentos e retenções de cada trabalhador para imprimir ou enviar por email.
import { api } from '../api.js';
import { setCrumbs, cpath, state } from '../main.js';
import { esc, money, MONTHS_FULL } from '../util.js';
import { downloadXlsxBook } from '../xlsx.js';
import { sendByEmail } from '../email.js';

const MAIN = ['gross', 'inps_employee', 'inps_employer', 'irps', 'net'];

export async function render({ view }) {
  const year = Number(state.year) || new Date().getFullYear();
  setCrumbs('Pessoal', `Mapa anual ${year}`);
  const a = await api.get('payroll.annual', { year });
  const cols = a.columns;
  const bad = Object.values(a.check).filter((c) => c.diff !== 0);
  const manual = Object.values(a.check).filter((c) => c.manual !== 0);
  view.innerHTML = `
    <div class="page-head"><div><h1>Mapa anual de ${year}</h1><p class="muted">Rendimentos, descontos e retenções de cada trabalhador nos processamentos lançados do ano. Serve para a declaração anual e para conferir a contabilidade (é um mapa de apoio: o modelo oficial da declaração anual ainda não está confirmado).</p></div>
      <div class="toolbar"><a class="btn" href="#/${cpath('pessoal')}">Voltar</a><button id="xlsx" ${a.employees.length ? '' : 'disabled'}>Excel</button><button id="print" data-print>Imprimir / PDF</button></div></div>
    ${a.drafts.length ? `<div class="alert info small">Processamentos em rascunho (não entram no mapa): ${a.drafts.map((m) => MONTHS_FULL[m - 1]).join(', ')}.</div>` : ''}
    <div class="card"><h2>Conferência com a contabilidade</h2><div class="table-wrap" tabindex="0" role="region" aria-label="Conferência"><table id="check">
      <thead><tr><th>O quê</th><th>Conta</th><th class="num">Mapa</th><th class="num">Lançamentos do Pessoal</th><th class="num">Diferença</th><th class="num">Lançado à mão no diário SAL</th></tr></thead>
      <tbody>${Object.values(a.check).map((c) => `<tr><td>${esc(c.label)}</td><td>${esc(c.account)}</td><td class="num">${money(c.map)}</td><td class="num">${money(c.ledger)}${c.historic ? `<div class="small muted">+ ${money(c.historic)} de meses importados</div>` : ''}</td>
        <td class="num">${c.diff ? `<b class="neg">${money(c.diff)}</b>` : '<span class="badge good">Bate</span>'}</td><td class="num">${c.manual ? `<span class="badge warn">${money(c.manual)}</span>` : '—'}</td></tr>`).join('')}</tbody></table></div>
      ${bad.length ? '<div class="alert warn">Os lançamentos do Pessoal no diário SAL não batem com o mapa: algum foi alterado à mão depois de lançado. Veja o diário SAL dessas contas.</div>' : ''}
      ${manual.length ? '<div class="alert info small">Há valores lançados à mão no diário SAL nestas contas (por exemplo, salários lançados antes de usar o Pessoal). Não estão no mapa: some-os na declaração anual, se forem deste ano.</div>' : '<p class="small muted">Movimento líquido das contas nos lançamentos do Pessoal no diário SAL do ano (os estornos de processamentos anulados contam).</p>'}</div>
    <div class="card"><h2>Por trabalhador</h2><div class="table-wrap" tabindex="0" role="region" aria-label="Por trabalhador"><table id="annual">
      <thead><tr><th>Trabalhador</th><th>NIF</th><th class="num">Meses</th>${MAIN.map((k) => `<th class="num">${esc(cols[k])}</th>`).join('')}<th class="no-print"><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${a.employees.map((e) => `<tr><td>${esc(e.name)}</td><td>${esc(e.nif || '—')}</td><td class="num">${Object.keys(e.months).length}</td>${MAIN.map((k) => `<td class="num">${money(e.total[k])}</td>`).join('')}
        <td class="no-print nowrap"><a class="link-btn" href="${api.href('payroll.declaration', { employee_id: e.id, year })}" target="_blank" rel="noopener">Declaração</a> · <button class="link-btn" data-email="${e.id}">Enviar</button></td></tr>`).join('')
        || `<tr><td colspan="${MAIN.length + 4}" class="empty">Sem processamentos lançados em ${year}.</td></tr>`}</tbody>
      ${a.employees.length ? `<tfoot><tr class="total"><td>Total</td><td></td><td></td>${MAIN.map((k) => `<td class="num">${money(a.total[k])}</td>`).join('')}<td class="no-print"></td></tr></tfoot>` : ''}</table></div></div>
    <div class="card"><h2>Por mês</h2><div class="table-wrap" tabindex="0" role="region" aria-label="Por mês"><table id="by-month">
      <thead><tr><th>Mês</th>${Object.entries(cols).map(([, l]) => `<th class="num">${esc(l)}</th>`).join('')}</tr></thead>
      <tbody>${Object.entries(a.months).map(([m, v]) => `<tr><td>${MONTHS_FULL[m - 1]}${a.posted_months.includes(Number(m)) ? '' : ' <span class="small muted">(sem lançado)</span>'}</td>${Object.keys(cols).map((k) => `<td class="num">${money(v[k])}</td>`).join('')}</tr>`).join('')}</tbody>
      <tfoot><tr class="total"><td>Total</td>${Object.keys(cols).map((k) => `<td class="num">${money(a.total[k])}</td>`).join('')}</tr></tfoot></table></div></div>`;

  const cell = (text, opts = {}) => ({ text: String(text ?? ''), ...opts });
  const num = (c) => cell(money(c), { num: true });
  view.querySelector('#xlsx').onclick = () => {
    const keys = Object.keys(cols);
    const head = (first) => [cell(first, { bold: true }), ...keys.map((k) => cell(cols[k], { bold: true }))];
    const sheets = [{
      name: 'Resumo',
      title: `${state.info.name} · Mapa anual do pessoal ${year}`,
      rows: [[cell('Trabalhador', { bold: true }), cell('NIF', { bold: true }), cell('N.º INPS', { bold: true }), ...keys.map((k) => cell(cols[k], { bold: true }))],
        ...a.employees.map((e) => [cell(e.name), cell(e.nif || ''), cell(e.inps_number || ''), ...keys.map((k) => num(e.total[k]))]),
        [cell('Total', { bold: true }), cell(''), cell(''), ...keys.map((k) => ({ ...num(a.total[k]), bold: true }))]],
    }, {
      name: 'Por mês',
      rows: [head('Mês'), ...Object.entries(a.months).map(([m, v]) => [cell(MONTHS_FULL[m - 1]), ...keys.map((k) => num(v[k]))]), [cell('Total', { bold: true }), ...keys.map((k) => ({ ...num(a.total[k]), bold: true }))]],
    }, ...a.employees.map((e) => ({
      name: e.name,
      title: `${e.name} · NIF ${e.nif || '—'} · N.º INPS ${e.inps_number || '—'} · ${year}`,
      rows: [head('Mês'), ...Object.entries(e.months).map(([m, v]) => [cell(MONTHS_FULL[m - 1]), ...keys.map((k) => num(v[k]))]), [cell('Total', { bold: true }), ...keys.map((k) => ({ ...num(e.total[k]), bold: true }))]],
    }))];
    downloadXlsxBook(sheets, `mapa_anual_pessoal_${year}.xlsx`);
  };
  view.querySelectorAll('[data-email]').forEach((b) => {
    const e = a.employees.find((x) => String(x.id) === b.dataset.email);
    b.onclick = () => sendByEmail({
      title: `Enviar a declaração de ${e.name}`,
      to: e.email || '',
      subject: `Declaração de rendimentos e retenções de ${year} · ${state.info.name}`,
      body: `Bom dia ${e.name.split(' ')[0]},\n\nSegue em anexo a declaração dos rendimentos que recebeu em ${year} e das retenções de IRPS e descontos para o INPS.\n\nCom os melhores cumprimentos,\n${[state.info.name, state.info.phone].filter(Boolean).join('\n')}${state.info.identity ? `\n\n${state.info.identity}` : ''}`,
      placeholder: 'email@trabalhador.cv',
      missing: e.email ? '' : 'Este trabalhador não tem email na ficha (Pessoal → Trabalhadores → Alterar).',
      openPdf: () => window.open(api.href('payroll.declaration', { employee_id: e.id, year, autoprint: 1 }), '_blank', 'noopener'),
    });
  });
}
