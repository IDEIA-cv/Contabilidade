// Apuramento do IVA por período e lançamento automático do apuramento.
import { api } from '../api.js';
import { state, go, cpath, setCrumbs, refreshInfo } from '../main.js';
import { esc, money, monthOptions, tableToCsv, confirmDialog, toast, modal, formData, MONTHS_FULL } from '../util.js';
import { tableToXlsx } from '../xlsx.js';

export async function render({ view, query, params }) {
  if (params?.[0] === 'codigos') return renderCodes(view);
  setCrumbs('Apuramento do IVA');
  const now = new Date();
  const defTo = String(state.year) === String(now.getFullYear()) ? Math.max(now.getMonth(), 1) : 12;
  const q = { from: Number(query.from || defTo), to: Number(query.to || defTo) };
  const r = await api.get('vat.settlement', { year: state.year, from: q.from, to: q.to });
  const label = r.situacao === 'a_pagar' ? '<span class="badge bad">IVA a pagar</span>' : r.situacao === 'a_recuperar' ? '<span class="badge good">IVA a recuperar</span>' : '<span class="badge">Sem imposto</span>';
  view.innerHTML = `
    <div class="page-head"><div><h1>Apuramento do IVA</h1><p class="muted">${MONTHS_FULL[q.from - 1]}${q.from !== q.to ? ' a ' + MONTHS_FULL[q.to - 1] : ''} de ${state.year}. Base: contas 2432 (dedutível), 2433 (liquidado) e 2434 (regularizações).</p></div>
      <div class="toolbar no-print" id="tb"><label>De<select name="from">${monthOptions(q.from)}</select></label><label>Até<select name="to">${monthOptions(q.to)}</select></label>
        ${r.posted.length ? '' : '<button id="post" class="primary" data-admin>Gerar lançamento de apuramento</button>'}<button data-print>Imprimir</button></div></div>
    ${r.posted.length ? `<div class="alert good">Este período já foi apurado: ${r.posted.map(([f, t, id]) => `<a href="#/${cpath('lancamento/' + id)}">${MONTHS_FULL[f - 1]}${f !== t ? ' a ' + MONTHS_FULL[t - 1] : ''}</a>`).join(', ')}. Para refazer, estorne esse lançamento.</div>` : ''}
    <div class="kpis">
      <div class="kpi"><div class="label">IVA liquidado (vendas)</div><div class="value">${money(r.liquidado)}</div></div>
      <div class="kpi"><div class="label">IVA dedutível (compras)</div><div class="value">${money(r.dedutivel)}</div></div>
      <div class="kpi"><div class="label">Regularizações a favor</div><div class="value">${money(r.regularizacoes)}</div></div>
      <div class="kpi"><div class="label">Resultado do período ${label}</div><div class="value">${money(Math.abs(r.resultado))}</div></div>
    </div>
    ${r.credito_anterior ? `<div class="kpis">
      <div class="kpi" title="Saldo da conta 2437 antes deste período"><div class="label">Crédito do período anterior</div><div class="value">${money(r.credito_anterior)}</div><div class="small muted">excesso reportado (conta 2437)</div></div>
      ${r.a_entregar ? `<div class="kpi"><div class="label"><span class="badge bad">IVA a entregar</span></div><div class="value">${money(r.a_entregar)}</div><div class="small muted">resultado menos o crédito anterior</div></div>`
        : `<div class="kpi"><div class="label"><span class="badge good">Excesso a reportar</span></div><div class="value">${money(r.a_reportar)}</div><div class="small muted">passa para o período seguinte</div></div>`}
    </div>` : ''}
    <div class="grid cols-2">
      <div class="card"><h2>Por código de IVA <span><button class="icon-btn small" data-xlsx="t1">Excel</button> <button class="icon-btn small" data-csv="t1">CSV</button></span></h2><div class="table-wrap" tabindex="0" role="region" aria-label="IVA por código"><table id="t1">
        <thead><tr><th>Código</th><th>Descrição</th><th class="num">Taxa</th><th class="num">Base</th><th class="num">IVA liquidado</th><th class="num">IVA dedutível</th></tr></thead>
        <tbody>${r.by_code.map((c) => `<tr><td class="mono">${esc(c.vat_code)}</td><td>${esc(c.name)}${Number(c.reverse_charge) ? ' <span class="badge">autoliquidação</span>' : ''}${c.kind === 'dedutivel' && Number(c.deductible_bp) < 10000 ? ` <span class="badge">${Number(c.deductible_bp) / 100}% dedutível</span>` : ''}</td><td class="num">${(c.rate_bp / 100).toLocaleString('pt-PT')}%</td><td class="num">${money(c.base)}</td><td class="num">${money(c.vat_liq)}</td><td class="num">${money(c.vat_ded)}</td></tr>`).join('') || '<tr><td colspan="6" class="empty">Sem linhas com código de IVA.</td></tr>'}</tbody></table></div>
        <p class="muted small">A base vem do campo "Base IVA" das linhas. Preencha-o nos lançamentos para obter este mapa.</p></div>
      <div class="card"><h2>Por cliente / fornecedor <span><button class="icon-btn small" data-xlsx="t2">Excel</button> <button class="icon-btn small" data-csv="t2">CSV</button></span></h2><div class="table-wrap" tabindex="0" role="region" aria-label="IVA por cliente e fornecedor"><table id="t2">
        <thead><tr><th>NIF</th><th>Nome</th><th>Tipo</th><th class="num">Base</th><th class="num">IVA</th></tr></thead>
        <tbody>${r.by_party.map((p) => `<tr><td class="mono">${esc(p.nif || '')}</td><td>${esc(p.name)}</td><td>${p.kind === 'liquidado' ? 'Vendas' : 'Compras'}</td><td class="num">${money(p.base)}</td><td class="num">${money(p.vat)}</td></tr>`).join('') || '<tr><td colspan="5" class="empty">Sem dados por terceiro.</td></tr>'}</tbody></table></div></div>
    </div>
    <div class="alert info">Confirme os valores com a declaração no portal da DNRE antes de submeter. O lançamento de apuramento salda as contas de IVA contra 2436 (a pagar) ou 2437 (a recuperar); o crédito que já estava na 2437 abate primeiro ao imposto a pagar.</div>`;
  view.querySelectorAll('#tb select').forEach((s) => { s.onchange = () => { const f = view.querySelector('[name=from]').value, t = view.querySelector('[name=to]').value; go(cpath(`iva?from=${f}&to=${t}`)); }; });
  view.querySelectorAll('[data-xlsx]').forEach((b) => { b.onclick = () => tableToXlsx(view.querySelector('#' + b.dataset.xlsx), `iva_${b.dataset.xlsx}_${state.year}.xlsx`, { sheet: 'IVA', title: `${state.info.name} · Apuramento do IVA ${state.year}` }); });
  view.querySelectorAll('[data-csv]').forEach((b) => { b.onclick = () => tableToCsv(view.querySelector('#' + b.dataset.csv), `iva_${b.dataset.csv}_${state.year}.csv`); });
  view.querySelector('#post')?.addEventListener('click', async () => {
    if (!(await confirmDialog('Gerar apuramento do IVA', `Será criado e validado um lançamento no último dia de ${MONTHS_FULL[q.to - 1]} com o resultado de ${money(r.resultado)}${r.credito_anterior && r.resultado > 0 ? `, abatendo ${money(Math.min(r.credito_anterior, r.resultado))} de crédito do período anterior` : ''}.`, 'Gerar'))) return;
    try {
      const e = await api.post('vat.post', { year: state.year, from: q.from, to: q.to });
      toast(`Apuramento lançado: ${e.journal} / ${e.number}`, 'good');
      await refreshInfo();
      go(cpath('lancamento/' + e.id));
    } catch (err) { toast(err, 'bad'); }
  });
}

const KINDS = { liquidado: 'IVA liquidado (vendas)', dedutivel: 'IVA dedutível (compras)', isento: 'Isento / não sujeito' };

/** Códigos de IVA: criar, alterar, desativar. Um código usado só muda de descrição ou de estado. */
async function renderCodes(view) {
  setCrumbs('Códigos de IVA');
  const codes = await api.get('vat.codes');
  view.innerHTML = `
    <div class="page-head"><div><h1>Códigos de IVA</h1><p class="muted">Taxas usadas nas vendas, nas compras e nos lançamentos. O código vai para o SAF-T (até 10 letras ou algarismos). Confirme as taxas em vigor com o contabilista.</p></div>
      <div class="toolbar"><button class="primary" id="new" data-admin>Novo código</button></div></div>
    <div class="card"><div class="table-wrap"><table>
      <thead><tr><th>Código</th><th>Descrição</th><th>Tipo</th><th class="num">Taxa</th><th>Compras</th><th>Conta</th><th>Estado</th><th><span class="sr-only">Ações</span></th></tr></thead>
      <tbody>${codes.map((c) => `<tr><td class="mono">${esc(c.code)}</td><td>${esc(c.name)}</td><td>${KINDS[c.kind]}</td><td class="num">${(c.rate_bp / 100).toLocaleString('pt-PT')}%</td>
        <td class="small">${c.kind === 'dedutivel' ? [Number(c.reverse_charge) ? 'autoliquidação' : '', Number(c.deductible_bp) < 10000 ? (Number(c.deductible_bp) ? `${Number(c.deductible_bp) / 100}% dedutível` : 'não dedutível') : ''].filter(Boolean).join(' · ') || 'dedutível' : ''}</td>
        <td class="mono">${esc(c.account || '')}</td><td>${Number(c.active) ? '<span class="badge good">Ativo</span>' : '<span class="badge">Desativado</span>'}${Number(c.used) ? ' <span class="small muted">usado</span>' : ''}</td>
        <td><button class="link-btn" data-edit="${esc(c.code)}" data-admin>Alterar</button></td></tr>`).join('')}</tbody></table></div>
      <p class="small muted">Tipos especiais de compras: <b>% dedutível</b> abaixo de 100 (o resto do IVA vai para o gasto: IVA não dedutível ou pro rata) e <b>autoliquidação</b> (serviços adquiridos ao estrangeiro: o IVA não é pago ao fornecedor, é liquidado na 2433 e deduzido na 2432 no mesmo registo).</p></div>`;
  const form = (c = {}) => {
    const used = Number(c.used);
    modal({
      title: c.code ? `Código ${c.code}` : 'Novo código de IVA',
      body: `<div class="form" id="vf">
        <label>Código<input name="code" class="mono" maxlength="10" value="${esc(c.code || '')}" ${c.code ? 'readonly' : ''} placeholder="ex.: RED"></label>
        <label class="wide">Descrição<input name="name" value="${esc(c.name || '')}" placeholder="ex.: IVA liquidado — taxa reduzida"></label>
        <label>Tipo<select name="kind" ${used ? 'disabled' : ''}>${Object.entries(KINDS).map(([k, v]) => `<option value="${k}" ${c.kind === k ? 'selected' : ''}>${v}</option>`).join('')}</select></label>
        <label>Taxa (%)<input name="rate" class="num" inputmode="decimal" value="${c.rate_bp !== undefined ? String(c.rate_bp / 100).replace('.', ',') : ''}" ${used ? 'readonly' : ''}></label>
        <label>Conta<input name="account" class="mono" value="${esc(c.account || '')}" placeholder="2433 (liquidado) ou 2432 (dedutível)" ${used ? 'readonly' : ''}></label>
        <label>% dedutível (compras)<input name="deductible" class="num" inputmode="decimal" value="${c.deductible_bp !== undefined ? String(c.deductible_bp / 100).replace('.', ',') : '100'}" ${used ? 'readonly' : ''}><span class="small muted">0 = IVA não dedutível</span></label>
        <label class="check"><input type="checkbox" name="reverse_charge" ${Number(c.reverse_charge) ? 'checked' : ''} ${used ? 'disabled' : ''}> Autoliquidação (compras)</label>
        <label class="check"><input type="checkbox" name="active" ${c.code && !Number(c.active) ? '' : 'checked'}> Ativo</label>
        ${used ? '<p class="small muted wide">Este código já foi usado: só pode mudar a descrição ou desativá-lo.</p>' : ''}</div>`,
      actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => {
        const f = formData(el.querySelector('#vf'));
        if (used) Object.assign(f, { kind: c.kind, rate_bp: c.rate_bp, account: c.account, deductible_bp: c.deductible_bp, reverse_charge: Number(c.reverse_charge) ? 1 : 0 });
        await api.post('vat.code_save', { ...f, new: c.code ? '' : '1' });
        toast('Código de IVA guardado.', 'good');
        await refreshInfo();
        renderCodes(view);
      } }],
    });
  };
  view.querySelector('#new').onclick = () => form();
  view.querySelectorAll('[data-edit]').forEach((b) => { b.onclick = () => form(codes.find((x) => x.code === b.dataset.edit)); });
}
