// Painel de gestão em dois separadores: "Resumo" (indicadores do ano até ao último mês com movimentos, gráficos e tabelas)
// e "Notificações" (avisos do que está por fazer). O separador aberto fica no endereço (?tab=notificacoes).
import { api } from '../api.js';
import { state, go, cpath, setCrumbs } from '../main.js';
import { barChart, hbars, pieChart } from '../charts.js';
import { carriedText, esc, money, MONTHS, pct, signClass } from '../util.js';
import { calItem } from './calendar.js';

/** Aviso sobre o uso por várias pessoas (pasta partilhada, rede local, gravações em simultâneo); fecha-se uma vez por browser. */
const NOTICE_KEY = 'ideia.aviso-uso-partilhado.v2';
function noticeDismissed() { try { return localStorage.getItem(NOTICE_KEY) === '1'; } catch { return false; } }
function dismissNotice() { try { localStorage.setItem(NOTICE_KEY, '1'); } catch { /* sem armazenamento: volta a aparecer */ } }
const sharedNotice = (remote) => `<div class="alert info" id="shared-notice" role="note">
    <b>Uso por várias pessoas: o que deve saber</b>
    <ul class="notice-list">
      ${document.body.dataset.mode === 'servidor' ? '' : `<li><b>Não abra os dados numa pasta partilhada</b> (unidade de rede, Dropbox, OneDrive, Google Drive). Se dois computadores abrirem a mesma empresa ao mesmo tempo, o ficheiro pode estragar-se. Guarde cópias de segurança nessas pastas, mas trabalhe numa pasta deste computador.</li>`}
      ${document.body.dataset.mode === 'servidor'
        ? '<li><b>Instalação num servidor.</b> Cada pessoa entra com o seu utilizador e palavra-passe, sempre por HTTPS. Termine a sessão (menu do avatar, no canto superior direito) quando usar um computador partilhado.</li>'
        : remote
        ? '<li><b>Acesso pela rede ligado.</b> Outros computadores podem entrar neste programa. Use-o só numa rede de confiança e com utilizadores e palavras-passe ativos.</li>'
        : '<li><b>Só este computador.</b> A versão para PC não aceita ligações de outros computadores da rede. Quem precisar de trabalhar noutro PC deve usar uma cópia de segurança, não o mesmo ficheiro em simultâneo.</li>'}
      <li><b>Várias janelas ou utilizadores ao mesmo tempo</b> neste programa: as gravações são feitas uma de cada vez, sem perder dados. Se duas pessoas alterarem o mesmo rascunho, a segunda gravação é recusada com um aviso para recarregar; assim ninguém apaga sem saber o trabalho do outro.</li>
    </ul>
    <button type="button" id="shared-notice-ok">Percebi, não mostrar mais</button></div>`;

/** Cartões "Orçamentos de <ano>" e "Prazos médios": escondidos para o Resumo ter menos informação. Pôr a true volta a mostrá-los. */
const SHOW_QUOTES_AND_TERMS = false;

const LINKS = { vn: 'relatorios/razao?account=7', mb: 'relatorios/dr', ebitda: 'relatorios/dr', rl: 'relatorios/dr', mfl: 'relatorios/razao?account=1', iva: 'iva', teu: 'teu' };

/**
 * Indicação discreta "com IVA" / "sem IVA" de cada cartão. Vendas, gastos e bens vêm dos lançamentos, sem o IVA dedutível; as dívidas
 * e o dinheiro contam o total das faturas. No REMPE as vendas não têm IVA e o IVA das compras não se deduz: fica nos gastos e nos bens.
 */
function vatLabels(rempe) {
  const COM = 'com IVA', SEM = 'sem IVA';
  const cost = 'O IVA que não é dedutível conta como gasto.';
  const mixed = rempe ? ['compras com IVA', 'No REMPE o IVA das compras não é dedutível e conta como gasto.'] : [SEM, cost];
  const spent = rempe ? [COM, mixed[1]] : [SEM, cost];
  const sales = [SEM, 'Vendas e serviços sem IVA (contas 71 e 72).'];
  return {
    vn: sales, mb: mixed, ebitda: mixed, rl: mixed,
    mfl: [COM, 'Dinheiro em caixa e nos bancos: os recebimentos e pagamentos incluem o IVA das faturas.'],
    debts: [rempe ? 'fornecedores com IVA' : COM, 'Total das faturas por receber e por pagar, com o IVA.'],
    overdue: rempe ? null : [COM, 'Total das faturas por receber, com o IVA.'],
    month: sales, sold: sales, top: sales, flow: mixed, costs: spent,
    assets: rempe ? [COM, 'No REMPE o IVA dos bens não é dedutível e faz parte do custo.'] : [SEM, 'O IVA que não é dedutível faz parte do custo do bem.'],
  };
}

export async function render({ view, query }) {
  setCrumbs('Painel');
  const y = state.year;
  const [d, costs, top, info, sales, items, buys, rec, rem, debts, sold, cal, fp, ob, panel] = await Promise.all([
    api.get('stats.dashboard', { year: y }),
    api.get('stats.costs', { year: y }),
    api.get('stats.top', { year: y, kind: 'C', limit: 5 }),
    Promise.resolve(state.info),
    api.get('sales.summary', { year: y }),
    api.get('items.list'),
    api.get('purchases.summary', { year: y }),
    api.get('recurring.summary'),
    api.get('reminders.summary'),
    api.get('stats.debts', { year: y }),
    api.get('stats.sales', { year: y }),
    api.get('calendar.upcoming', { days: 45 }).catch(() => ({ items: [] })),
    api.get('fiscal.params').catch(() => null),
    api.get('onboarding.status').catch(() => null),
    api.get('stats.panel', { year: y }).catch(() => null),
  ]);

  // primeiros passos para quem começa a faturar: dados da empresa, artigos, primeira fatura
  const steps = [
    [Boolean(info.nif && info.address), 'Complete os dados da empresa (NIF, morada, telefone, logótipo)', 'empresa'],
    [items.length > 0, 'Registe os produtos e serviços que vende', 'artigos'],
    [sales.invoiced !== 0 || sales.drafts > 0, 'Emita a primeira fatura', 'vendas/novo?type=FT'],
    // 4.º passo: parâmetros fiscais (não abre nenhuma janela sozinho; o assistente do Pessoal abre na primeira entrada no Pessoal)
    [!fp || ['inps_employee_bp', 'inps_employer_bp', 'irps_table', 'min_wage_cents'].every((k) => fp[k]?.value !== null), 'Confirme os parâmetros fiscais (IVA, INPS, IRPS, salário mínimo)', 'empresa'],
  ];
  // prazos: vencidos (amarelo) e próximos 10 dias (azul); a lista completa fica no Calendário
  const late = cal.items.filter((o) => o.status === 'atraso');
  const soon = cal.items.filter((o) => o.status === 'proximo');
  const undated = cal.items.filter((o) => o.status === 'sem_prazo');
  const calLink = `<a href="#/${cpath('calendario')}">Ver calendário</a>`;
  const vat = vatLabels(d.kpis.some((k) => k.key === 'teu'));
  const note = (key) => (vat[key] ? `<span class="title-note" data-vat="${key}" title="${esc(vat[key][1])}">${vat[key][0]}</span>` : '');
  const title = (text, key) => `<span>${text} ${note(key)}</span>`;
  const carried = d.carried_years || [];
  const pending = steps.filter(([done]) => !done);
  const noData = d.monthly.vendas.every((v) => !v) && d.monthly.gastos.every((v) => !v);
  view.innerHTML = `
    <div class="page-head"><div><h1>Painel ${y}</h1><p class="muted">Acumulado de janeiro a ${MONTHS[d.to - 1].toLowerCase()}${d.has_previous ? `, comparado com o mesmo período de ${y - 1}` : ''}.</p></div>
      <div class="toolbar"><a class="btn primary" href="#/${cpath('vendas/novo?type=FT')}">Nova fatura</a><a class="btn" href="#/${cpath('vendas/novo?type=OR')}">Novo orçamento</a><a class="btn" href="#/${cpath('lancamento/novo')}">Novo lançamento</a></div></div>
    <div class="tabs no-print" role="tablist" aria-label="Painel">
      <button type="button" role="tab" id="pt-resumo" data-tab="resumo" aria-controls="pp-resumo">Resumo</button>
      <button type="button" role="tab" id="pt-notificacoes" data-tab="notificacoes" aria-controls="pp-notificacoes">Notificações <span class="badge" id="pt-count" hidden></span></button></div>
    <div role="tabpanel" id="pp-notificacoes" aria-labelledby="pt-notificacoes">
    ${noticeDismissed() ? '' : sharedNotice(Boolean(info.allow_remote))}
    ${pending.length || (ob && !ob.finished && (ob.later || ob.auto_open)) ? `<div class="card"><h2>Primeiros passos</h2>${ob && !ob.finished ? `<p><a class="btn" data-admin href="#/${cpath('arranque')}">Abrir o assistente de arranque</a> <span class="small muted">dados da empresa, regime, parâmetros fiscais, saldos de abertura e faturação, passo a passo</span></p>` : ''}<ol class="steps">${steps.map(([done, label, href]) => `<li class="${done ? 'done' : ''}">${done ? '✓ ' : ''}<a href="#/${cpath(href)}">${esc(label)}</a></li>`).join('')}</ol></div>` : ''}
    ${late.length ? `<div class="alert warn" id="cal-late"><b>Prazos ultrapassados</b><ul class="cal-list">${late.map(calItem).join('')}</ul>${calLink}</div>` : ''}
    ${soon.length || undated.length ? `<div class="alert info" id="cal-soon">${soon.length ? `<b>Nos próximos 10 dias</b><ul class="cal-list">${soon.map(calItem).join('')}</ul>` : ''}${undated.length ? `<b>Por fazer (prazo a confirmar)</b><ul class="cal-list">${undated.map(calItem).join('')}</ul>` : ''}${calLink}</div>` : ''}
    ${sales.open ? `<div class="alert ${sales.overdue ? 'warn' : 'info'}">Tem ${money(sales.open)} por receber de clientes${sales.overdue ? `, dos quais <b>${money(sales.overdue)} vencidos</b>` : ''}. <a href="#/${cpath('dividas')}">Ver dívidas de clientes</a></div>` : ''}
    ${rec.periods ? `<div class="alert warn">Há <b>${rec.periods} fatura(s) de avenças</b> por gerar (${rec.due} avença(s)). <a href="#/${cpath('avencas')}">Gerar as faturas das avenças</a></div>` : ''}
    ${rec.drafts ? `<div class="alert info">Há ${rec.drafts} documento(s) de avenças em rascunho por emitir. <a href="#/${cpath('avencas')}">Ver avenças</a></div>` : ''}
    ${rem.due ? `<div class="alert warn">${rem.due} cliente(s) com faturas vencidas (${money(rem.overdue_cents)}) não recebem um lembrete há mais de ${rem.after_days} dias. <a href="#/${cpath('dividas?overdue=1')}">Enviar lembretes de cobrança</a></div>` : ''}
    ${buys.overdue || buys.week ? `<div class="alert ${buys.overdue ? 'warn' : 'info'}">${buys.overdue ? `Tem <b>${money(buys.overdue)}</b> de faturas de fornecedores vencidas` : ''}${buys.overdue && buys.week ? ' e ' : ''}${buys.week ? `${buys.overdue ? '' : 'Tem '}${money(buys.week)} a pagar nos próximos 7 dias` : ''}. <a href="#/${cpath('pagamentos')}">Ver mapa de pagamentos</a></div>` : ''}
    ${(d.negative_cash || []).map((c) => `<div class="alert warn">A conta <b>${esc(c.account)}${c.name ? ' · ' + esc(c.name) : ''}</b> tem saldo credor de <b>${money(-c.balance)}</b>: saiu mais dinheiro do que entrou. Verifique se algum pagamento foi registado na conta errada (por exemplo, em numerário em vez de transferência). <a href="#/${cpath('relatorios/razao?account=' + encodeURIComponent(c.account))}">Ver extrato da conta</a></div>`).join('')}
    ${d.inventory_pending > 0 ? `<div class="alert warn">Há <b>${money(d.inventory_pending)}</b> de compras de mercadorias ou matérias por passar ao inventário: a margem bruta ainda não desconta o custo do que foi vendido. <a href="#/${cpath('exercicios')}">Fazer o apuramento do inventário</a></div>` : ''}
    ${info.drafts ? `<div class="alert warn">Há ${info.drafts} lançamento(s) em rascunho que não entram nos relatórios. <a href="#/${cpath('lancamentos?status=rascunho')}">Ver rascunhos</a></div>` : ''}
    <div class="empty" id="pn-none" hidden>Sem avisos: não há nada por fazer.</div>
    </div>
    <div role="tabpanel" id="pp-resumo" aria-labelledby="pt-resumo">
    ${noData ? `<div class="alert info">Ainda não há lançamentos validados em ${y}. Comece por <a href="#/${cpath('lancamento/novo')}">criar um lançamento</a> ou <a href="#/${cpath('importar')}">importar o histórico</a>.</div>` : ''}
    <div class="kpis">${d.kpis.map((k) => `<div class="kpi" data-href="${LINKS[k.key] || ''}" title="${esc(k.hint)}">
        <div class="label">${esc(k.label)}</div>
        <div class="value ${signClass(k.value)}">${money(k.value)}</div>
        <div class="delta muted">${k.change !== null ? `<span class="${k.change >= 0 ? 'pos' : 'neg'}">${k.change >= 0 ? '▲' : '▼'} ${pct(Math.abs(k.change))}</span> vs ${y - 1}` : esc(k.hint)}${vat[k.key] ? `${k.change !== null || k.hint ? ' · ' : ''}${note(k.key)}` : ''}</div></div>`).join('')}</div>
    <div class="grid cols-2">
      <div class="card"><h2>${title('Dívidas em aberto', 'debts')} <span class="muted small">saldos das contas 21 e 22 ${carried.length ? `até ${y}` : `em ${y}`}</span></h2>${debtTiles(debts, sales, buys)}</div>
      <div class="card"><h2>${title('Produtos e serviços mais vendidos', 'sold')} <a class="small" href="#/${cpath('estatisticas/vendas')}">detalhe</a></h2><div id="sold"></div></div>
    </div>
    ${panel ? `<div class="grid cols-2">
      <div class="card" id="pn-month"><h2>${title('Vendas do mês', 'month')} <span class="muted small">contas 71 e 72</span></h2>${monthSalesCard(panel.month_sales)}</div>
      <div class="card" id="pn-overdue"><h2>${title('Dívidas vencidas de clientes', 'overdue')} <a class="small" href="#/${cpath('dividas?overdue=1')}">detalhe</a></h2>${overdueCard(panel.overdue)}</div>
    </div>
    ${SHOW_QUOTES_AND_TERMS ? `<div class="grid cols-2">
      <div class="card" id="pn-quotes"><h2>Orçamentos de ${y} <a class="small" href="#/${cpath('vendas?type=OR')}">ver orçamentos</a></h2>${quotesCard(panel.quotes, y)}</div>
      <div class="card" id="pn-terms"><h2>Prazos médios <a class="small" href="#/${cpath('estatisticas/prazos')}">detalhe</a></h2>${termsCard(panel.terms, y)}</div>
    </div>` : ''}` : ''}
    <div class="grid cols-2">
      <div class="card"><h2>${title('Vendas e gastos por mês', 'flow')} <span class="muted small">clique para ver os lançamentos</span></h2><div id="ch-sales"></div></div>
      <div class="card"><h2>${title('Meios financeiros no fim do mês', 'mfl')} <span class="muted small">saldo em caixa e bancos</span></h2><div id="ch-cash"></div></div>
    </div>
    <div class="grid cols-2">
      <div class="card"><h2>${title('Estrutura de gastos', 'costs')} <a class="small" href="#/${cpath('estatisticas/gastos')}">detalhe</a></h2><div id="costs"></div></div>
      <div class="card"><h2>${title('Maiores clientes', 'top')} <a class="small" href="#/${cpath('estatisticas/terceiros')}">detalhe</a></h2><div id="top"></div></div>
    </div>
    ${d.assets ? `<div class="card"><h2>${title('Imobilizado', 'assets')} <a class="small" href="#/${cpath('imobilizado')}">ver bens</a></h2><div class="kpis">
      <div class="kpi"><div class="label">Investimento em ${y}</div><div class="value">${money(d.assets.investment)}</div><div class="small muted">${d.assets.acquired} bem(ns) adquirido(s)</div></div>
      <div class="kpi"><div class="label">Depreciações de ${y}</div><div class="value">${money(d.assets.depreciation)}</div><div class="small muted">${d.assets.depreciation_pct_costs !== null ? pct(d.assets.depreciation_pct_costs) + ' dos gastos' : ''}${d.assets.pending ? ` · <a class="underline" href="#/${cpath('imobilizado')}">${d.assets.pending} por lançar</a>` : ''}</div></div>
      <div class="kpi"><div class="label">Valor líquido dos bens</div><div class="value">${money(d.assets.net)}</div><div class="small muted">custo ${money(d.assets.cost)}</div></div>
    </div></div>` : ''}
    <div class="card small muted">Margem bruta: <b>${pct(d.margin_pct)}</b> · Margem líquida: <b>${pct(d.net_margin_pct)}</b> · Indicadores calculados neste computador a partir dos lançamentos validados.${carried.length ? `<p class="mt-10" id="pn-carried">${esc(carriedText(carried, y))}</p>` : ''}</div>
    </div>`;

  view.querySelector('#shared-notice-ok')?.addEventListener('click', () => { dismissNotice(); view.querySelector('#shared-notice').remove(); countNotices(view); });
  view.querySelectorAll('.kpi[data-href]').forEach((k) => { if (k.dataset.href) k.onclick = () => go(cpath(k.dataset.href)); });
  const cut = (arr) => arr.map((v, i) => (i < d.to ? v : null));
  const series = [
    { name: `Vendas ${y}`, values: cut(d.monthly.vendas), color: 'var(--series-1)' },
    { name: `Gastos ${y}`, values: cut(d.monthly.gastos), color: 'var(--series-3)' },
  ];
  if (d.monthly_previous) series.splice(1, 0, { name: `Vendas ${y - 1}`, values: d.monthly_previous.vendas, color: 'var(--series-2)' });
  barChart(view.querySelector('#ch-sales'), {
    title: 'Vendas e gastos por mês', labels: MONTHS, series,
    line: { name: 'Resultado', values: cut(d.monthly.resultado), color: 'var(--good)' },
    onClick: (i, s) => {
      const acc = series[s]?.name.startsWith('Gastos') ? '6' : '7';
      const last = new Date(y, i + 1, 0).getDate();
      go(cpath(`lancamentos?account=${acc}&from=${y}-${String(i + 1).padStart(2, '0')}-01&to=${y}-${String(i + 1).padStart(2, '0')}-${last}`));
    },
  });
  barChart(view.querySelector('#ch-cash'), {
    title: 'Meios financeiros', labels: MONTHS,
    series: [{ name: `Meios financeiros ${y}`, values: cut(d.monthly.tesouraria), color: 'var(--series-1)' }],
    onClick: (i) => go(cpath(`relatorios/razao?account=1&to=${i + 1}`)),
  });
  hbars(view.querySelector('#costs'), costs.groups.slice(0, 6).map((g) => ({ label: `${g.code} ${g.name}`, value: g.value, sub: pct(g.pct), code: g.code })),
    { onClick: (it) => go(cpath(`relatorios/razao?account=${it.code}`)) });
  hbars(view.querySelector('#top'), top.rows.map((r) => ({ label: r.name, value: r.value, sub: pct(r.pct) })));
  const ag = view.querySelector('#pn-aging');
  if (ag) hbars(ag, panel.overdue.buckets.map((b) => ({ label: b.label, value: b.value, sub: panel.overdue.total ? pct(b.value / panel.overdue.total * 100) : '' })), { onClick: () => go(cpath('dividas?overdue=1')) });
  const soldEl = view.querySelector('#sold');
  const slices = topSold(sold.items);
  if (slices.length) {
    pieChart(soldEl, slices, { title: 'Produtos e serviços mais vendidos', centerLabel: `vendido em ${y}`, onClick: () => go(cpath('estatisticas/vendas')) });
  } else {
    soldEl.innerHTML = `<div class="empty">Ainda não há faturas emitidas em ${y}. <a href="#/${cpath('vendas/novo?type=FT')}">Emitir uma fatura</a></div>`;
  }
  // só no fim: os gráficos medem a largura disponível, que é zero num separador escondido
  countNotices(view);
  bindTabs(view, query.tab === 'notificacoes' ? 'notificacoes' : 'resumo');
}

/** Número de avisos no separador (amarelo quando algum é urgente); sem avisos, mostra a mensagem de lista vazia. */
function countNotices(view) {
  const notices = view.querySelectorAll('#pp-notificacoes > .alert, #pp-notificacoes > .card');
  const badge = view.querySelector('#pt-count');
  badge.textContent = notices.length;
  badge.hidden = !notices.length;
  badge.classList.toggle('warn', [...notices].some((n) => n.classList.contains('warn')));
  view.querySelector('#pn-none').hidden = notices.length > 0;
}

/** Troca de separador sem voltar a pedir os dados; o endereço acompanha: recarregar mantém o separador e "Voltar" regressa ao anterior, como nos outros ecrãs. */
function bindTabs(view, initial) {
  const tabs = [...view.querySelectorAll('[role="tab"]')];
  const show = (key) => tabs.forEach((t) => {
    const on = t.dataset.tab === key;
    t.setAttribute('aria-selected', String(on));
    t.tabIndex = on ? 0 : -1;
    view.querySelector(`#pp-${t.dataset.tab}`).hidden = !on;
  });
  const open = (t) => {
    if (t.getAttribute('aria-selected') === 'true') return;
    show(t.dataset.tab);
    history.pushState(null, '', `#/${cpath('painel')}${t.dataset.tab === 'resumo' ? '' : `?tab=${t.dataset.tab}`}`);
  };
  tabs.forEach((t, i) => {
    t.onclick = () => open(t);
    t.onkeydown = (e) => {
      if (e.key !== 'ArrowLeft' && e.key !== 'ArrowRight') return;
      e.preventDefault();
      const next = tabs[(i + (e.key === 'ArrowRight' ? 1 : tabs.length - 1)) % tabs.length];
      next.focus();
      open(next);
    };
  });
  show(initial);
}

/** Dívida atual: o que os clientes devem, o que se deve a fornecedores e a diferença (lançamentos validados). */
function debtTiles(debts, sales, buys) {
  const c = debts.clients, f = debts.suppliers;
  const tile = (href, label, value, sub, hint, cls = '') => `<a class="debt-row" href="#/${cpath(href)}" title="${esc(hint)}">
      <span><b>${label}</b><br><span class="small muted">${sub}</span></span><span class="value ${cls}">${money(value)}</span></a>`;
  const clientSub = sales.overdue ? `<span class="neg">${money(sales.overdue)} vencidos</span>` : `${c.parties} cliente(s) com saldo`;
  const supSub = buys.overdue ? `<span class="neg">${money(buys.overdue)} vencidos</span>` : (buys.week ? `${money(buys.week)} vencem em 7 dias` : `${f.parties} fornecedor(es) com saldo`);
  const adv = (a, who) => (a ? ` Há ainda ${money(a)} de adiantamentos ${who}.` : '');
  return `<div class="debts">
    ${tile('dividas', 'Clientes devem à empresa', c.owed, clientSub, 'Soma dos saldos devedores dos clientes (conta 21).' + adv(c.advances, 'de clientes'))}
    ${tile('dividas-fornecedores', 'A empresa deve a fornecedores', f.owed, supSub, 'Soma dos saldos credores dos fornecedores (conta 22).' + adv(f.advances, 'a fornecedores'))}
    ${tile('relatorios/balancete', 'Diferença (receber − pagar)', debts.net, debts.net >= 0 ? 'a favor da empresa' : 'deve mais do que tem a receber', 'Dívida de clientes menos dívida a fornecedores.', signClass(debts.net))}
  </div>`;
}

/** As 6 linhas de artigo com mais vendas (sem IVA) e o resto agrupado em "Outros", com cor fixa por posição. */
function topSold(rows) {
  const pos = rows.filter((r) => r.net > 0);
  const kind = { P: 'produto', S: 'serviço' };
  const out = pos.slice(0, 6).map((r, i) => ({ label: r.name, value: r.net, sub: kind[r.kind] || '', color: `var(--pie-${i + 1})` }));
  const rest = pos.slice(6);
  if (rest.length) out.push({ label: `Outros (${rest.length})`, value: rest.reduce((s, r) => s + r.net, 0), color: 'var(--pie-other)' });
  return out;
}

/** Variação percentual com seta; null quando não há base de comparação. */
function delta(change, label) {
  if (change === null || change === undefined) return `<span class="muted">sem vendas em ${esc(label)}</span>`;
  return `<span class="${change >= 0 ? 'pos' : 'neg'}">${change >= 0 ? '▲' : '▼'} ${pct(Math.abs(change))}</span> <span class="muted">vs ${esc(label)}</span>`;
}

/** Vendas do mês de referência comparadas com o mês anterior e com o mesmo mês do ano anterior. */
function monthSalesCard(m) {
  const name = (mo, yr) => `${MONTHS[mo - 1].toLowerCase()} ${yr}`;
  const pm = m.previous_month, py = m.previous_year;
  const upTo = m.partial ? ` (1 a ${m.until_day})` : '';
  const row = (label, value, sub) => `<div class="debt-row"><span><b>${label}</b><br><span class="small muted">${sub}</span></span><span class="value">${money(value)}</span></div>`;
  const deltas = [delta(pm.change, name(pm.month, pm.year)), py ? delta(py.change, name(py.month, py.year)) : ''].filter(Boolean).join(' · ');
  return `<div class="debts">
    <div class="debt-row"><span><b>${esc(MONTHS[m.month - 1])} ${m.year}</b>${m.partial ? ` <span class="small muted">até dia ${m.until_day}, comparado com os mesmos dias</span>` : ''}<br><span class="small">${deltas}</span></span><span class="value">${money(m.value)}</span></div>
    ${row(`${esc(MONTHS[pm.month - 1])} ${pm.year}${upTo}`, pm.value, 'mês anterior')}
    ${py ? row(`${esc(MONTHS[py.month - 1])} ${py.year}${upTo}`, py.value, 'mesmo mês do ano anterior') : `<div class="small muted">Sem exercício de ${m.year - 1} para comparar com o mesmo mês do ano anterior.</div>`}
  </div>`;
}

/** Antiguidade das faturas vencidas e os 3 clientes que mais devem em atraso. */
function overdueCard(o) {
  if (!o.total) return '<div class="empty">Não há faturas de clientes vencidas por receber.</div>';
  const who = (r) => (r.third_party ? `<a href="#/${cpath('cliente/' + r.third_party)}">${esc(r.name)}</a>` : esc(r.name));
  return `<p><b class="neg">${money(o.total)}</b> vencidos em ${o.customers} cliente(s).</p>
    <div id="pn-aging"></div>
    <h3 class="small sub-head">Maiores devedores${o.top_pct !== null ? ` <span class="muted">${pct(o.top_pct)} do vencido</span>` : ''}</h3>
    <table><tbody>${o.top.map((r, i) => `<tr><td>${i + 1}.</td><td>${who(r)}<div class="small muted">${r.docs} documento(s), o mais antigo vencido há ${r.max_days} dia(s)</div></td><td class="num neg">${money(r.overdue)}</td></tr>`).join('')}</tbody></table>`;
}

/** Orçamentos do ano: em aberto, convertidos, caducados e taxa de conversão. */
function quotesCard(q, y) {
  if (!q.issued.count) return `<div class="empty">Ainda não há orçamentos emitidos em ${y}. <a href="#/${cpath('vendas/novo?type=OR')}">Fazer um orçamento</a></div>`;
  const n = (g) => `${g.count} · ${money(g.value)}`;
  return `<div class="kpis">
      <div class="kpi" data-href="vendas?type=OR&status=emitido" title="Válidos e ainda não convertidos em fatura"><div class="label">Em aberto</div><div class="value">${q.open.count}</div><div class="small muted">${money(q.open.value)}</div></div>
      <div class="kpi" title="Convertidos ÷ (convertidos + caducados). Os que ainda estão em aberto não contam, porque podem vir a ser aceites."><div class="label">Taxa de conversão</div><div class="value">${pct(q.rate_count)}</div><div class="small muted">${q.rate_count !== null ? `${q.converted.count} de ${q.converted.count + q.expired.count} decidido(s) · ${pct(q.rate_value)} em valor` : 'nenhum decidido ainda'}</div></div>
    </div>
    <p class="small muted mt-10">Emitidos: ${n(q.issued)}. Convertidos em venda: ${n(q.converted)}. Caducados sem resposta: ${n(q.expired)}.</p>`;
}

/** Prazo médio de recebimento (clientes) e de pagamento (fornecedores) pelos documentos, com o ano anterior. */
function termsCard(t, y) {
  const one = (label, x, who) => {
    if (x.avg_days === null) return `<div class="kpi"><div class="label">${label}</div><div class="value">—</div><div class="small muted">sem ${who} liquidados em ${y}</div></div>`;
    const prev = x.previous_avg_days !== null ? ` · ${x.previous_avg_days} em ${y - 1}` : '';
    return `<div class="kpi" title="Dias entre a fatura e o recibo ou pagamento, ponderados pelo valor"><div class="label">${label}</div><div class="value">${x.avg_days} dias</div>
      <div class="small muted">${x.on_time_pct !== null ? `${pct(x.on_time_pct)} a tempo, atraso médio ${x.avg_late} dia(s)` : ''}${prev}</div></div>`;
  };
  const gap = t.receivable.avg_days !== null && t.payable.avg_days !== null ? t.receivable.avg_days - t.payable.avg_days : null;
  return `<div class="kpis">${one('Recebimento (PMR)', t.receivable, 'recebimentos')}${one('Pagamento (PMP)', t.payable, 'pagamentos')}</div>
    ${gap !== null ? `<p class="small muted mt-10">${gap > 0 ? `Recebe ${gap} dia(s) depois de pagar: a empresa financia os clientes nesse intervalo.` : gap < 0 ? `Recebe ${-gap} dia(s) antes de pagar: os fornecedores financiam a atividade.` : 'Recebe e paga no mesmo prazo médio.'}</p>` : ''}`;
}
