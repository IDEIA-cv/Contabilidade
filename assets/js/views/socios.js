// Sócios, capital e lucros (v0.19, Código das Sociedades Comerciais): registo de sócios com os avisos legais, capital pela
// contabilidade e operações de capital, aplicação de resultados (reserva legal, art. 40.º, dividendo mínimo) e
// movimentos com sócios e partes relacionadas.
import { api } from '../api.js';
import { state, setCrumbs, refreshInfo, cpath } from '../main.js';
import { esc, money, today, fmtDate, toast, modal, confirmDialog, formData } from '../util.js';

const isSociety = (f) => ['lda', 'unipessoal', 'sa'].includes(f);
const amount = (v) => (v === null || v === undefined ? '' : money(v));

export async function render({ view, query }) {
  setCrumbs('Sócios, capital e lucros');
  const info = await refreshInfo();
  const form = info.legal?.legal_form || '';
  const closed = (info.years || []).filter((y) => y.status === 'fechado').map((y) => Number(y.year)).sort((a, b) => b - a);
  const head = `<div class="page-head"><div><h1>Sócios, capital e lucros</h1><p class="muted">Sócios e quotas ou ações, capital subscrito e realizado, aplicação de resultados com a reserva legal e os dividendos, e movimentos com sócios (Código das Sociedades Comerciais).</p></div></div>`;
  if (!isSociety(form)) {
    view.innerHTML = `${head}<div class="card"><div class="alert info">Este ecrã é para sociedades comerciais (por quotas, unipessoais ou anónimas). ${form ? 'A forma jurídica indicada não é uma sociedade.' : 'Ainda não indicou a forma jurídica da empresa.'}
      <a href="#/${cpath('empresa')}">Indicar em Empresa e cópias → Dados legais</a>.</div></div>`;
    return;
  }
  const year = Number(query.ano || state.year);
  const d = await api.get('partners.list', { year });
  const pyear = Number(query.resultado || closed[0] || 0);
  const sa = form === 'sa';
  view.innerHTML = `${head}
    <div class="card"><div class="card-head"><h2>Sócios ${sa ? 'e ações' : 'e quotas'}</h2><button class="primary" id="new-partner" data-admin>Novo sócio</button></div>
      ${d.warnings.map((w) => `<div class="alert warn small">${esc(w)}</div>`).join('')}
      ${d.partners.length ? `<div class="table-wrap" tabindex="0" role="region" aria-label="Sócios"><table><thead><tr><th>Sócio</th><th>NIF</th>${sa ? '<th class="num">Ações</th>' : ''}<th class="num">Valor nominal</th><th class="num">%</th><th class="num">Realizado</th><th>Desde</th><th>Saída</th><th><span class="sr-only">Ações</span></th></tr></thead><tbody>
        ${d.partners.map((p) => `<tr class="${p.current ? '' : 'muted'}"><td><b>${esc(p.name)}</b>${p.notes ? `<div class="small muted">${esc(p.notes)}</div>` : ''}</td><td class="mono">${esc(p.nif || '')}</td>
          ${sa ? `<td class="num">${p.shares ?? ''}</td>` : ''}<td class="num">${money(p.nominal_cents)}</td><td class="num">${p.share_bp !== null ? (p.share_bp / 100).toLocaleString('pt-PT') + '%' : ''}</td>
          <td class="num">${money(p.paid_cents)}${p.paid_cents < p.nominal_cents ? ' <span class="badge warn">por realizar</span>' : ''}</td><td>${p.since ? fmtDate(p.since) : ''}</td><td>${p.until ? fmtDate(p.until) : ''}</td>
          <td class="num"><button class="link-btn" data-admin data-edit="${p.id}">Editar</button> <button class="link-btn" data-admin data-del="${p.id}">Apagar</button></td></tr>`).join('')}
      </tbody></table></div>` : `<p class="muted">Ainda não há sócios registados. O registo serve para os dividendos por sócio, a lista de presenças das atas e os avisos dos mínimos legais${sa ? '; não substitui o livro de registo de ações (art. 261.º)' : ''}.</p>`}
    </div>
    <div class="card" id="capital"></div>
    <div class="card" id="results"></div>
    <div class="card" id="related"></div>`;
  const reload = () => render({ view, query });
  view.querySelector('#new-partner').onclick = () => partnerDialog({}, sa, reload);
  view.querySelectorAll('[data-edit]').forEach((b) => { b.onclick = () => partnerDialog(d.partners.find((p) => String(p.id) === b.dataset.edit), sa, reload); });
  view.querySelectorAll('[data-del]').forEach((b) => {
    b.onclick = async () => {
      const p = d.partners.find((x) => String(x.id) === b.dataset.del);
      if (!(await confirmDialog(`Apagar ${p.name}?`, 'Apaga o sócio do registo. Os lançamentos com o terceiro ficam como estão. Se o sócio saiu da sociedade, indique antes a data de saída.', 'Apagar', { danger: true }))) return;
      try { await api.post('partners.delete', { id: p.id }); toast('Sócio apagado.'); reload(); } catch (err) { toast(err, 'bad'); }
    };
  });
  capitalCard(view.querySelector('#capital'), d, year, info, reload);
  resultsCard(view.querySelector('#results'), closed, pyear, (y) => render({ view, query: { ...query, resultado: y } }), reload);
  relatedCard(view.querySelector('#related'), year);
}

function partnerDialog(p, sa, after) {
  modal({
    title: p.id ? `Editar ${p.name}` : 'Novo sócio',
    body: `<div class="form">
      <label class="wide">Nome<input name="name" value="${esc(p.name || '')}"></label>
      <label>NIF<input name="nif" class="mono" maxlength="9" value="${esc(p.nif || '')}"></label>
      ${sa ? `<label>N.º de ações<input name="shares" class="num" inputmode="numeric" value="${p.shares ?? ''}"></label>` : ''}
      <label>${sa ? 'Valor nominal das ações (total)' : 'Valor nominal da quota'} (ECV)<input name="nominal" class="num" inputmode="decimal" value="${amount(p.nominal_cents)}"></label>
      <label>Realizado (ECV)<input name="paid" class="num" inputmode="decimal" value="${amount(p.paid_cents)}" placeholder="igual ao valor nominal"></label>
      <label>Sócio desde<input name="since" type="date" value="${esc(p.since || '')}"></label>
      <label>Saiu em<input name="until" type="date" value="${esc(p.until || '')}"></label>
      <label class="wide">Notas<input name="notes" maxlength="300" value="${esc(p.notes || '')}"></label>
      <p class="small muted wide">O sócio fica também em Clientes e fornecedores, marcado como parte relacionada, para os dividendos (264) e os suprimentos (253) saírem por sócio.</p></div>`,
    actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => {
      const r = await api.post('partners.save', { ...formData(el), id: p.id || null });
      toast(r.warnings?.length ? `Sócio guardado. Atenção: ${r.warnings[0]}` : 'Sócio guardado.', r.warnings?.length ? '' : 'good');
      after();
    } }],
  });
}

/** Capital subscrito, por realizar e realizado (contabilidade) face aos dados legais, e as operações de capital. */
function capitalCard(box, d, year, info, after) {
  const c = d.capital;
  const differs = c.subscribed > 0 && (c.subscribed !== c.legal_capital || c.paid !== c.legal_paid);
  box.innerHTML = `<div class="card-head"><h2>Capital</h2><div class="toolbar">
      <button data-admin data-op="subscricao">Subscrição de capital</button><button data-admin data-op="realizacao">Realização de entradas</button><button data-admin data-op="incorporacao">Incorporação de reservas</button></div></div>
    <div class="grid cols-3">
      <div><span class="small muted">Capital subscrito (51)</span><div class="big">${money(c.subscribed)}</div></div>
      <div><span class="small muted">Por realizar (261 + 262)</span><div class="big">${money(c.unpaid)}</div></div>
      <div><span class="small muted">Realizado</span><div class="big">${money(c.paid)}</div></div></div>
    <p class="small muted">Saldos de ${year}. Nos dados legais (e nos documentos): capital social ${c.legal_capital !== null ? money(c.legal_capital) : '<b>por indicar</b>'}${c.legal_paid !== null && c.legal_paid !== c.legal_capital ? `, realizado ${money(c.legal_paid)}` : ''}.</p>
    ${differs ? `<div class="alert warn small">Os valores da contabilidade são diferentes dos dados legais que saem nos documentos (art. 169.º, b)). <button class="link-btn" id="sync" data-admin>Usar os valores da contabilidade</button></div>` : ''}`;
  box.querySelector('#sync')?.addEventListener('click', async () => {
    try { await api.post('capital.sync', { year }); toast('Dados legais atualizados.', 'good'); after(); } catch (err) { toast(err, 'bad'); }
  });
  box.querySelectorAll('[data-op]').forEach((b) => { b.onclick = () => capitalDialog(b.dataset.op, d.partners.filter((p) => p.current), info, after); });
}

const OPS = {
  subscricao: ['Subscrição de capital', 'Constituição ou aumento de capital: 261 a débito, 51 a crédito. O capital social dos dados legais aumenta; as entradas realizam-se depois (Realização de entradas).'],
  realizacao: ['Realização de entradas', 'Entrada do dinheiro dos sócios: banco a débito, 261 a crédito. As entradas em dinheiro são depositadas numa conta em nome da sociedade (art. 177.º).'],
  incorporacao: ['Incorporação de reservas', 'Aumento de capital com reservas disponíveis (art. 98.º): 551, 552 ou 56 a débito, 51 a crédito. A reserva legal só pode ir para capital nos termos do art. 255.º, d).'],
};

function capitalDialog(kind, partners, info, after) {
  const [title, help] = OPS[kind];
  const banks = (info.cash_accounts || []).map((a) => `<option value="${esc(a.code)}" ${a.code === info.cash_defaults?.bank ? 'selected' : ''}>${esc(a.code)} · ${esc(a.name)}</option>`).join('');
  modal({
    title,
    body: `<p class="small muted">${esc(help)}</p><div class="form">
      <label>Data<input name="date" type="date" value="${today()}"></label>
      <label>Valor (ECV)<input name="amount" class="num" inputmode="decimal"></label>
      ${kind === 'realizacao' ? `<label class="wide">Conta onde entrou o dinheiro<select name="cash_account">${banks}</select></label>` : ''}
      ${kind === 'incorporacao' ? '<label class="wide">Reserva a incorporar<select name="from_account"><option value="552">552 · Outras reservas</option><option value="56">56 · Resultados transitados</option><option value="551">551 · Reserva legal</option></select></label>' : ''}
      <label class="wide">Sócio (opcional)<select name="partner_id"><option value="">Sem atualizar as quotas</option>${partners.map((p) => `<option value="${p.id}">${esc(p.name)}</option>`).join('')}</select><span class="small muted">Soma o valor à quota${kind === 'realizacao' ? ' realizada' : ''} deste sócio.</span></label>
      <label class="wide">Documento (escritura, ata, talão de depósito)<input name="document" maxlength="60"></label></div>`,
    actions: [{ label: 'Cancelar' }, { label: 'Lançar', primary: true, onClick: async (el) => {
      const r = await api.post('capital.operation', { kind, ...formData(el) });
      toast(`Lançado. Capital social ${money(r.capital)}${r.capital_paid !== r.capital ? `, realizado ${money(r.capital_paid)}` : ''}.`, 'good');
      after();
    } }],
  });
}

/** Aplicação do resultado de um exercício fechado (com o seguinte já aberto). */
async function resultsCard(box, closed, year, pick, after) {
  const sel = closed.length ? `<label class="inline">Exercício <select id="ryear">${closed.map((y) => `<option ${y === year ? 'selected' : ''}>${y}</option>`).join('')}</select></label>` : '';
  box.innerHTML = `<div class="card-head"><h2>Aplicação de resultados</h2>${sel}</div><div id="rbody"><div class="loading">A carregar…</div></div>`;
  box.querySelector('#ryear')?.addEventListener('change', (e) => pick(e.target.value));
  const body = box.querySelector('#rbody');
  if (!closed.length) { body.innerHTML = '<p class="muted">Depois de fechar um exercício (Exercícios e fecho) e abrir o seguinte, a assembleia delibera aqui a aplicação do resultado.</p>'; return; }
  let p;
  try { p = await api.get('profits.preview', { year }); } catch (err) { body.innerHTML = `<div class="alert info">${esc(err.message || err)}</div>`; return; }
  const row = (l, v, cls = '') => `<tr class="${cls}"><td>${l}</td><td class="num">${v}</td></tr>`;
  const facts = `<table class="kv"><tbody>
    ${row(`Resultado líquido de ${p.year}`, money(p.profit))}
    ${p.covered ? row('Prejuízos transitados cobertos (art. 41.º, n.º 1)', '−' + money(p.covered)) : ''}
    ${p.nothing ? '' : row('Lucro a aplicar', `<b>${money(p.base)}</b>`)}
    ${p.nothing ? '' : row(`Reserva legal: tem ${money(p.reserve)}, tem de chegar a ${money(p.target)}`, p.reserve_full ? '<span class="badge good">preenchida</span>' : `mínimo agora ${money(p.reserve_min)}`)}
    ${p.nothing ? '' : row('Lucro distribuível', money(p.distributable))}
    ${p.nothing ? '' : row('Máximo de dividendos (arts. 40.º e 254.º, n.º 3)', money(p.max_dividends))}
    ${p.nothing ? '' : row('Dividendo mínimo (metade do distribuível)', money(p.min_dividends))}</tbody></table>`;
  if (p.posted) {
    const a = p.posted;
    body.innerHTML = `${facts}<div class="alert good small">Aplicação deliberada em ${fmtDate(a.date)} (ata ${esc(a.minutes || '')}): reserva legal ${money(a.legal_reserve_cents)}, outras reservas ${money(a.other_reserves_cents)}, dividendos ${money(a.dividends_cents)}, em resultados transitados ${money(a.retained_cents)}.
      ${a.entry_id ? `<a href="#/${cpath('lancamento/' + a.entry_id)}">Lançamento ${esc(a.journal)}/${a.number}</a>` : ''}${a.below_min_reason ? `<div>Dividendo abaixo do mínimo: ${esc(a.below_min_reason)}</div>` : ''}</div>
      <div class="toolbar"><button id="undo" data-admin>Anular a aplicação</button></div>`;
    body.querySelector('#undo').onclick = async () => {
      if (!(await confirmDialog(`Anular a aplicação do resultado de ${p.year}?`, 'O lançamento é estornado hoje e pode registar outra aplicação. Faça-o só se a deliberação foi corrigida em assembleia.', 'Anular', { danger: true }))) return;
      try { await api.post('profits.undo', { year: p.year }); toast('Aplicação anulada.'); after(); } catch (err) { toast(err, 'bad'); }
    };
    return;
  }
  if (p.nothing) { body.innerHTML = `${facts}<div class="alert info small">${esc(p.message)}</div>`; return; }
  const pr = p.proposal;
  const why = !p.reserve_full ? `<div class="alert info small">Enquanto a reserva legal não chegar a ${money(p.target)}, não se distribuem lucros (art. 254.º, n.º 3). Pode pôr na reserva legal mais do que o mínimo para a preencher mais depressa.</div>`
    : p.max_dividends < p.distributable ? `<div class="alert info small">Os dividendos estão limitados a ${money(p.max_dividends)} para a situação líquida não ficar abaixo do capital mais a reserva legal (art. 40.º).</div>` : '';
  body.innerHTML = `${facts}${why}
    <h3>Deliberação da assembleia</h3>
    <div class="form" id="rf">
      <label>Data da deliberação<input name="date" type="date" value="${today()}"></label>
      <label>Ata (n.º ou referência)<input name="minutes" maxlength="120"></label>
      <label>Reserva legal (551)<input name="legal_reserve" class="num" inputmode="decimal" value="${money(pr.legal_reserve)}"><span class="small muted">Mínimo ${money(p.reserve_min)}.</span></label>
      <label>Outras reservas (552)<input name="other_reserves" class="num" inputmode="decimal" value="${money(pr.other_reserves)}"></label>
      <label>Dividendos (264)<input name="dividends" class="num" inputmode="decimal" value="${money(pr.dividends)}"><span class="small muted">Entre ${money(p.min_dividends)} e ${money(p.max_dividends)}. Divididos pelos sócios na proporção das quotas ou ações.</span></label>
      <div><span class="small muted">Fica em resultados transitados (56)</span><div class="big" id="retained">${money(pr.retained)}</div></div>
      <label class="wide">Se os dividendos ficarem abaixo do mínimo: cláusula do contrato ou deliberação por 3/4 dos votos<input name="below_min_reason" maxlength="200" placeholder="Ex.: cláusula 12.ª do contrato de sociedade"></label></div>
    <p class="small muted">Confirme também que não há despesas de constituição por amortizar sem reservas livres que as cubram (art. 41.º, n.º 2). A retenção de IRPS sobre os dividendos não é calculada aqui. O prazo de pagamento dos dividendos (30 dias) vai para o Calendário.</p>
    <div class="toolbar"><button class="primary" id="post" data-admin>Registar a aplicação e lançar</button></div>`;
  const f = body.querySelector('#rf');
  const cents = (n) => { const v = String(f.querySelector(`[name=${n}]`).value || '').replace(/\s/g, '').replace(/\./g, '').replace(',', '.'); return Math.round(Number(v || 0) * 100) || 0; };
  f.oninput = () => { body.querySelector('#retained').textContent = money(p.base - cents('legal_reserve') - cents('other_reserves') - cents('dividends')); };
  body.querySelector('#post').onclick = async () => {
    try { await api.post('profits.post', { year: p.year, ...formData(f) }); toast(`Aplicação do resultado de ${p.year} registada.`, 'good'); after(); } catch (err) { toast(err, 'bad'); }
  };
}

/** Movimentos do exercício com sócios e partes relacionadas (art. 72.º, n.º 3, f); art. 230.º na unipessoal). */
async function relatedCard(box, year) {
  const r = await api.get('partners.related', { year });
  box.innerHTML = `<h2>Movimentos com sócios e partes relacionadas em ${year}</h2>
    <p class="small muted">Lançamentos com terceiros marcados como sócio ou parte relacionada (na ficha do terceiro, em Clientes e fornecedores). Entram no relatório de gestão.${r.unipessoal ? ' Numa sociedade unipessoal, os negócios com o sócio único têm de constar de documento escrito, sob pena de nulidade (art. 230.º): anexe-o ao lançamento.' : ''}</p>
    ${r.missing ? `<div class="alert warn small">${r.missing} lançamento(s) com o sócio único sem documento anexado.</div>` : ''}
    ${r.rows.length ? `<div class="table-wrap" tabindex="0" role="region" aria-label="Movimentos com sócios"><table><thead><tr><th>Data</th><th>Lançamento</th><th>Descrição</th><th>Terceiro</th><th class="num">Débito</th><th class="num">Crédito</th><th>Documento</th></tr></thead><tbody>
      ${r.rows.map((x) => `<tr><td>${fmtDate(x.date)}</td><td><a href="#/${cpath('lancamento/' + x.id)}">${esc(x.journal)}/${x.number}</a></td><td>${esc(x.description)}</td><td>${esc(x.party)}</td>
        <td class="num">${money(x.debit_cents, { blankZero: true })}</td><td class="num">${money(x.credit_cents, { blankZero: true })}</td>
        <td>${x.attachments > 0 ? `<span class="badge good">${x.attachments} anexo(s)</span>` : x.missing_document ? '<span class="badge bad">Falta documento escrito</span>' : '<span class="muted small">—</span>'}</td></tr>`).join('')}
    </tbody></table></div>` : '<p class="muted">Sem movimentos neste exercício.</p>'}`;
}
