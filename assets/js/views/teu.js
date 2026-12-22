// Tributo Especial Unificado (TEU) das empresas no REMPE: apuramento por trimestre, lançamento, pagamento e dados do REMPE (v0.18).
import { api } from '../api.js';
import { state, go, cpath, setCrumbs } from '../main.js';
import { esc, money, today, fmtDate, toast, modal, confirmDialog, formData, cashSelect, bindCashSelect, tableToCsv } from '../util.js';
import { tableToXlsx } from '../xlsx.js';

const STATUS = {
  fora: '<span class="badge">Fora do REMPE</span>',
  em_curso: '<span class="badge">Trimestre em curso</span>',
  sem_valor: '<span class="badge">Sem vendas</span>',
  isento: '<span class="badge good">Isento (micro)</span>',
  por_lancar: '<span class="badge warn">Por lançar</span>',
  por_pagar: '<span class="badge warn">Por pagar</span>',
  atraso: '<span class="badge bad">Em atraso</span>',
  alterado: '<span class="badge bad">Valor mudou</span>',
  pago: '<span class="badge good">Pago</span>',
  pago_alterado: '<span class="badge bad">Pago, mas o valor mudou</span>',
};
const pctTxt = (bp) => `${(Number(bp) / 100).toLocaleString('pt-PT')}%`;

export async function render({ view, query }) {
  setCrumbs('Apuramento do TEU');
  // empresa que nunca esteve no REMPE (o menu não mostra o TEU, mas o endereço ou a pesquisa podem trazer aqui)
  if (!(state.info?.regime_info?.history || []).some((h) => h.regime === 'rempe')) {
    view.innerHTML = `<div class="page-head"><div><h1>Apuramento do TEU</h1></div></div>
      <div class="alert info" id="teu-na"><b>${esc(state.info?.name || 'Esta empresa')} não está no REMPE</b> (${esc(state.info?.regime_info?.name || 'contabilidade organizada')}): não paga o Tributo Especial Unificado.
        Os impostos desta empresa estão no <a href="#/${cpath('iva')}">Apuramento do IVA</a>. Se a empresa entrar no REMPE, mude o regime em <a href="#/${cpath('empresa')}">Empresa e cópias</a>.</div>`;
    return;
  }
  const year = Number(query.ano || state.year);
  const r = await api.get('teu.year', { year });
  const f = r.ficha;
  const years = [...new Set([...(state.info.years || []).map((y) => Number(y.year)), year])].sort();
  const row = (x) => {
    if (x.status === 'fora') return `<tr><td>${x.quarter}.º trimestre</td><td colspan="7" class="muted">A empresa não estava no REMPE.</td><td>${STATUS.fora}</td><td></td></tr>`;
    const red = [x.pos_reduction ? `POS −${money(x.pos_reduction)}` : '', x.start_reduction ? `início (${x.start_year}.º ano) −${money(x.start_reduction)}` : ''].filter(Boolean).join('<br>');
    const can = !['em_curso', 'isento', 'pago', 'pago_alterado', 'sem_valor'].includes(x.status) || (x.status === 'sem_valor' && x.entry);
    const action = x.status === 'por_pagar' || (x.status === 'atraso' && x.entry) ? `<button class="small primary" data-pay="${x.quarter}">Pagar</button>`
      : can ? `<button class="small ${x.entry ? '' : 'primary'}" data-post="${x.quarter}" data-admin>${x.entry ? 'Corrigir lançamento' : 'Lançar'}</button>` : '';
    return `<tr><td>${x.quarter}.º trimestre<div class="small muted">${fmtDate(x.from)} a ${fmtDate(x.to)}</div></td>
      <td class="num">${money(x.sales)}</td><td class="num">${x.credits ? '−' + money(x.credits) : ''}</td><td class="num">${money(x.turnover)}</td>
      <td class="num">${x.turnover ? pctTxt(x.card_share_bp) : ''}</td><td class="num small">${red || ''}</td>
      <td class="num">${x.rate_bp !== null && x.rate_bp !== undefined ? pctTxt(x.rate_bp) : '<span class="badge bad">por definir</span>'}</td>
      <td class="num"><b>${money(x.amount)}</b>${x.posted_amount !== null && x.posted_amount !== x.amount ? `<div class="small muted">lançado ${money(x.posted_amount)}</div>` : ''}</td>
      <td>${STATUS[x.status] || esc(x.status)}<div class="small muted">até ${fmtDate(x.due)}</div>
        ${x.entry ? `<div class="small"><a href="#/${cpath('lancamento/' + x.entry.id)}">lançamento ${esc(x.entry.journal)}/${x.entry.number}</a></div>` : ''}
        ${x.payment ? `<div class="small"><a href="#/${cpath('lancamento/' + x.payment.id)}">pagamento ${esc(x.payment.journal)}/${x.payment.number}</a></div>` : ''}
        ${(x.notes || []).map((n) => `<div class="small muted">${esc(n)}</div>`).join('')}</td>
      <td class="no-print">${action}</td></tr>`;
  };
  const exemptRef = [...r.quarters].reverse().find((x) => x.reference)?.reference;
  view.innerHTML = `
    <div class="page-head"><div><h1>Apuramento do TEU</h1><p class="muted">Tributo Especial Unificado do REMPE: ${pctTxt(r.quarters.find((x) => x.rate_bp)?.rate_bp || 400)} do volume de negócios de cada trimestre, sem deduzir descontos. Substitui o IRPC, o IVA e o INPS da entidade patronal (Lei n.º 70/VIII/2014, art. 24.º).</p></div>
      <div class="toolbar no-print"><label>Ano<select id="yr">${years.map((y) => `<option ${y === year ? 'selected' : ''}>${y}</option>`).join('')}</select></label>
        <button data-xlsx>Excel</button><button data-csv>CSV</button><button data-print>Imprimir / PDF</button></div></div>
    <div class="card"><div class="table-wrap" tabindex="0" role="region" aria-label="TEU por trimestre"><table id="teu-t">
      <thead><tr><th>Trimestre</th><th class="num">Vendas</th><th class="num">Notas de crédito</th><th class="num">Volume de negócios</th><th class="num">Por cartão</th><th class="num">Reduções</th><th class="num">Taxa</th><th class="num">TEU</th><th>Estado</th><th class="no-print"><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${r.quarters.map(row).join('')}</tbody></table></div>
      <p class="small muted">Contam as faturas, faturas-recibo, talões e notas de débito emitidos nos dias em que a empresa estava no REMPE, pelo valor antes de descontos e sem IVA; as notas de crédito abatem (a confirmar com a DNRE). Pagamento até ao último dia útil de abril, julho, outubro e janeiro, com a declaração Modelo 107. Lançamento: débito ${esc(r.accounts.cost || '681')} (Impostos), crédito ${esc(r.accounts.payable || '2441')} (TEU a pagar).</p>
      ${exemptRef ? `<p class="small muted">Isenção da micro empresa: volume de negócios de ${exemptRef.year}${exemptRef.provisional ? ' até ao fim do trimestre (provisório: sem vendas no ano anterior)' : ''} ${money(exemptRef.turnover)}, limite ${money(exemptRef.limit)} (art. 41.º, n.º 5).</p>` : ''}</div>
    ${r.declaration ? `<div class="card"><h2>Declaração anual do volume de negócios ${year}</h2>
      <p>Micro empresa isenta de TEU: entrega em janeiro a declaração anual do volume de negócios (art. 26.º, n.º 5). Volume de negócios de ${year}: <b>${money(r.declaration.turnover)}</b>. Prazo: ${fmtDate(r.declaration.due)}.</p>
      ${r.declaration.delivered ? `<div class="alert good">Entregue a ${fmtDate(r.declaration.delivered)}. <button class="link-btn" id="decl-undo" data-admin>Desfazer</button></div>`
        : `<div class="toolbar"><label>Entregue a<input type="date" id="decl-date" value="${today()}"></label><button id="decl" data-admin>Registar a entrega</button></div>`}</div>` : ''}
    <div class="card"><h2>Dados do REMPE</h2>
      <div class="form" id="ficha">
        <label>N.º da certidão (Pró-Empresa)<input name="certificate" class="mono" value="${esc(f.certificate)}" placeholder="número/código da ilha/ano"></label>
        <label>Data da certidão<input type="date" name="certificate_date" value="${esc(f.certificate_date)}"></label>
        <label>Data de constituição da empresa<input type="date" name="constitution" value="${esc(f.constitution)}"></label>
        <div><label class="check"><input type="checkbox" name="start_reduction" ${f.start_reduction ? 'checked' : ''}> Redução do início de atividade (art. 41.º, n.os 1 e 2)</label><span class="small muted">Só empresas constituídas depois de 27/08/2014, durante 2 anos a contar da constituição: micro −30%; pequena −30% no 1.º ano e −20% no 2.º.</span></div>
        <label>Adesão ao incentivo POS<input type="date" name="pos_from" value="${esc(f.pos_from)}"><span class="small muted">Durante 2 anos, o volume de negócios baixa 25% nos trimestres com mais de 80% recebido por cartão (art. 41.º, n.os 9 e 11). Em branco: não aderiu.</span></label>
      </div>
      <div class="toolbar mt-12"><button class="primary" id="ficha-save" data-admin>Guardar dados do REMPE</button><a class="btn" href="#/${cpath('empresa')}">Regime e taxas (Empresa e cópias)</a></div></div>
    <div class="alert info">Confirme os valores com a declaração no Portal da DNRE antes de submeter. A taxa, a isenção e as reduções vêm dos Parâmetros fiscais (regras com data, a confirmar pelo contabilista).</div>`;

  const reload = () => render({ view, query: { ano: year } });
  view.querySelector('#yr').onchange = (e) => go(cpath('teu?ano=' + e.target.value));
  view.querySelector('[data-xlsx]').onclick = () => tableToXlsx(view.querySelector('#teu-t'), `teu_${year}.xlsx`, { sheet: 'TEU', title: `${state.info.name} · TEU ${year}` });
  view.querySelector('[data-csv]').onclick = () => tableToCsv(view.querySelector('#teu-t'), `teu_${year}.csv`);
  view.querySelectorAll('[data-post]').forEach((b) => {
    const x = r.quarters[Number(b.dataset.post) - 1];
    b.onclick = async () => {
      const msg = x.entry ? `O lançamento de ${money(x.posted_amount)} será estornado e lançado o valor novo, ${money(x.amount)}.` : `Será criado e validado um lançamento a ${fmtDate(x.to)} com o TEU de ${money(x.amount)}.`;
      if (!(await confirmDialog(`${x.entry ? 'Corrigir' : 'Lançar'} o TEU do ${x.quarter}.º trimestre?`, msg, x.entry ? 'Corrigir' : 'Lançar'))) return;
      try { await api.post('teu.post', { year, quarter: x.quarter }); toast('TEU lançado.', 'good'); reload(); } catch (err) { toast(err, 'bad'); }
    };
  });
  view.querySelectorAll('[data-pay]').forEach((b) => {
    const x = r.quarters[Number(b.dataset.pay) - 1];
    b.onclick = async () => {
      const meta = await api.get('purchases.meta');
      const m = modal({
        title: `Pagamento do TEU do ${x.quarter}.º trimestre de ${year}`,
        body: `<p>Valor: <b>${money(x.amount)}</b> · data-limite ${fmtDate(x.due)}.</p><div class="form"><label>Data<input type="date" name="date" value="${today() < x.to ? x.to : today()}"></label>
          <label>Meio de pagamento<select name="payment_method">${Object.entries(meta.payment_methods).map(([k, v]) => `<option value="${k}" ${k === 'TB' ? 'selected' : ''}>${v}</option>`).join('')}</select></label>
          ${cashSelect(meta, 'TB')}</div>`,
        actions: [{ label: 'Cancelar' }, { label: 'Registar', primary: true, onClick: async (el) => { await api.post('teu.pay', { year, quarter: x.quarter, ...formData(el.querySelector('.form')) }); toast('Pagamento registado.', 'good'); reload(); } }],
      });
      bindCashSelect(m.el, meta);
    };
  });
  view.querySelector('#decl')?.addEventListener('click', async () => {
    try { await api.post('teu.declare', { year, date: view.querySelector('#decl-date').value }); toast('Entrega registada.', 'good'); reload(); } catch (err) { toast(err, 'bad'); }
  });
  view.querySelector('#decl-undo')?.addEventListener('click', async () => { await api.post('teu.declare', { year, date: '' }); reload(); });
  view.querySelector('#ficha-save').onclick = async () => {
    try {
      const res = await api.post('teu.ficha', formData(view.querySelector('#ficha')));
      toast(res.warnings.length ? `Dados do REMPE guardados. Atenção: ${res.warnings.join(' ')}` : 'Dados do REMPE guardados.', res.warnings.length ? '' : 'good');
      reload();
    } catch (err) { toast(err, 'bad'); }
  };
}
