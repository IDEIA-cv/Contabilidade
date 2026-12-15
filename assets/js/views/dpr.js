// DPR (Declaração Periódica de Rendimentos) em XML para o Porton di Nos Ilha: folha de rosto e anexos de salários (v0.27),
// de fornecedores e de clientes (v0.29) de um mês (especificação DCI V07 e FAQ da DPR v6). Pré-visualização das linhas e
// dos totais, tipologia de cada retenção a terceiros (escolhida aqui), erros que impedem a exportação, avisos, tipo de
// entrega, data de emissão e exportações anteriores do mês.
import { api } from '../api.js';
import { setCrumbs, cpath, go, state } from '../main.js';
import { esc, fmtDate, toast, formData, MONTHS_FULL } from '../util.js';

const DEC = { 1: 'No prazo', 2: 'Fora do prazo', 4: 'Substituição' };
const int = (v) => Number(v || 0).toLocaleString('pt-PT').replace(/\u00a0|\u202f/g, ' ');
const GROUPS = { 1: 'G1 · Categoria A (salários)', 2: 'G2 · Categoria B', 3: 'G3 · Categoria C', 4: 'G4 · Categoria D', 5: 'G5 · Categoria D (pessoas coletivas)', 6: 'G6 · Categoria E', 7: 'G7 · TEU' };
const FROM = { documento: 'deste documento', fornecedor: 'do fornecedor', empresa: 'por omissão da empresa', regime: 'REMPE' };
const COLS = [['base', 'Rend. base'], ['aces', 'Acessórios'], ['isento', 'Isentos'], ['trib', 'Tributável'], ['ir_teu', 'Retenção IR'], ['inps', 'INPS'], ['outros', 'Outras ret.']];

export async function render({ view, query = {} }) {
  const now = new Date();
  // por omissão, o mês anterior (a DPR de um mês entrega-se no mês seguinte)
  const prev = new Date(now.getFullYear(), now.getMonth() - 1, 1);
  const year = Number(query.ano) || (Number(state.year) && Number(state.year) !== prev.getFullYear() ? Number(state.year) : prev.getFullYear());
  const month = Number(query.mes) || (year === prev.getFullYear() ? prev.getMonth() + 1 : 12);
  setCrumbs('Pessoal', 'DPR');
  const p = await api.get('payroll.dpr', { year, month });
  const reload = (y, m) => go(cpath('pessoal/dpr') + `?ano=${y}&mes=${m}`);
  const ok = !p.errors.length;
  const annexes = [p.lines.length && 'anexo de salários', p.suppliers.lines.length && 'anexo de fornecedores', p.customers.lines.length && 'anexo de clientes'].filter(Boolean);
  const typeOpts = (sel) => `<option value="">— escolher —</option>${Object.entries(p.types).map(([k, t]) => `<option value="${k}" ${k === sel ? 'selected' : ''}>${esc(t.label)} (${esc(t.rate)} %)</option>`).join('')}`;
  const thirdTable = (id, title, annex, who) => `<div class="card"><h2>${title} <span class="muted small">${annex.lines.length} linha${annex.lines.length === 1 ? '' : 's'}</span></h2>
    ${who === 'clientes' ? `<div class="form"><label class="wide">Tipologia por omissão das retenções que os clientes lhe fazem<select id="cli-default" data-edit>${typeOpts(p.cli_default || '')}</select>
      <span class="small muted">A categoria do rendimento da empresa (ex.: B.4 pessoa coletiva, B.3 no TEU). Pode mudar documento a documento na tabela.</span></label></div>` : ''}
    <div class="table-wrap" tabindex="0" role="region" aria-label="${title}"><table id="${id}">
    <thead><tr><th>Documento</th><th>NIF</th><th>${who === 'clientes' ? 'Cliente' : 'Fornecedor'}</th><th>Tipo · série · n.º</th><th>${who === 'clientes' ? 'Recebido' : 'Pago'} em</th><th class="num">Valor sem IVA</th><th class="num">Taxa</th><th class="num">Retenção</th><th>Tipologia</th></tr></thead>
    <tbody>${annex.lines.map((l, i) => `<tr${l.tipologia ? '' : ' class="warn-row"'}><td class="small">${esc(l.doc_label)}</td><td class="mono">${esc(l.nif)}</td><td>${esc(l.designacao)} <span class="small muted">${esc(l.origem)}</span></td>
      <td class="nowrap">${esc(l.tp_doc)} · ${esc(l.serie || '—')} · ${esc(l.num_doc)}</td><td>${fmtDate(l.dt_recibo)}</td><td class="num">${int(l.vl_recibo)}</td><td class="num">${esc(String(l.tx_ret).replace('.', ','))} %</td><td class="num">${int(l.ir_teu)}</td>
      <td><select data-classify="${who}" data-i="${i}" data-edit aria-label="Tipologia da linha ${i + 1}" style="max-width:16em">${typeOpts(l.tipologia || '')}</select>
        <div class="small muted">${l.tipologia ? (FROM[l.tipologia_de] || '') + (l.grupo ? ` · G${l.grupo}` : '') : `<b>por indicar</b>${l.suggested ? ` · sugestão ${esc(l.suggested)}` : ''}`}</div></td></tr>`).join('')}</tbody>
    <tfoot><tr class="total"><td colspan="5">Totais</td><td class="num">${int(annex.totals.vl_recibo)}</td><td></td><td class="num">${int(annex.totals.ir_teu)}</td><td></td></tr></tfoot></table></div>
    <p class="small muted">${who === 'clientes'
    ? 'Recibos e faturas-recibo do mês com retenção feita pelo cliente; valor sem IVA da parte recebida (FAQ da DPR). Escolher a tipologia numa linha muda a de todo o documento.'
    : 'Pagamentos e despesas pagas no ato do mês com retenção na fonte; valor sem IVA da parte paga, pela data do pagamento (FAQ da DPR). Sem NIF, o fornecedor entra como 000000000. A tipologia escolhida numa linha fica nesse documento; para a usar em todas as faturas do fornecedor, indique-a na ficha do terceiro.'}</p></div>`;
  view.innerHTML = `
    <div class="page-head"><div><h1>DPR de ${MONTHS_FULL[month - 1]} ${year}</h1>
      <p class="muted">Declaração Periódica de Rendimentos: folha de rosto e anexos de salários, fornecedores e clientes em XML, para carregar no portal Porton di Nos Ilha. Valores em escudos, sem casas decimais; o Natal, o prémio de produtividade e as férias vão em linhas próprias (períodos 13, 14 e 15). Entrega até ao dia 15 do mês seguinte (prazo do IRPS: ${fmtDate(p.due_date)}).</p></div>
      <div class="toolbar"><a class="btn" href="#/${cpath('pessoal')}">Voltar</a>
        <label class="inline">Mês <select id="m">${MONTHS_FULL.map((n, i) => `<option value="${i + 1}" ${i + 1 === month ? 'selected' : ''}>${n}</option>`).join('')}</select></label>
        <label class="inline">Ano <input id="y" class="num" style="width:6em" value="${year}"></label></div></div>
    ${p.errors.length ? `<div class="alert warn" id="dpr-errors"><b>Ainda não pode exportar:</b><br>${p.errors.map(esc).join('<br>')}
      ${p.missing_nif?.length ? `<div class="mt-6" id="dpr-nif">Corrigir o NIF: ${p.missing_nif.map((e) => `<a href="#/${cpath('pessoal')}?trabalhador=${e.id}">${esc(e.name)}</a>`).join(' · ')}</div>` : ''}</div>` : ''}
    ${p.warnings.length ? `<div class="alert warn" id="dpr-warnings">${p.warnings.map(esc).join('<br>')}</div>` : ''}
    <div class="grid cols-2">
      <div class="card"><h2>Folha de rosto</h2>
        <div class="table-wrap"><table class="kv"><tbody>
          <tr><th>Contribuinte</th><td>${esc(p.company.name)} · NIF <span class="mono">${esc(p.company.nif || '—')}</span></td></tr>
          <tr><th>Repartição de finanças</th><td>${p.company.tax_office ? `${esc(p.company.tax_office_name)} (${esc(p.company.tax_office)})` : `<a href="#/${cpath('empresa')}">indicar em Dados da empresa</a>`}</td></tr>
          <tr><th>Período</th><td>${year}-${p.period} · ${annexes.length ? annexes.join(', ') : 'sem anexos'}</td></tr>
          ${Object.entries(GROUPS).map(([k, l]) => `<tr><th>${l}</th><td class="num">${Number(p.groups[k]) ? `<b>${int(p.groups[k])}</b>` : '0'} ECV</td></tr>`).join('')}
          <tr><th>Total a pagar</th><td class="num"><b>${int(p.total)}</b> ECV</td></tr>
          ${p.customers.lines.length ? `<tr><th>Retenções feitas pelos clientes</th><td class="num">${int(p.customers.totals.ir_teu)} ECV <span class="small muted">(anexo de clientes: não entram no total a pagar)</span></td></tr>` : ''}
          <tr><th>Prazo de entrega</th><td>${fmtDate(p.due_date)} ${p.history.length ? '<span class="badge good">Exportada</span>' : (new Date().toISOString().slice(0, 10) > p.due_date ? '<span class="badge bad">Em atraso</span>' : '<span class="badge warn">Por exportar</span>')}</td></tr>
        </tbody></table></div></div>
      <div class="card"><h2>Exportar</h2>
        <div class="form" id="dpr-form">
          <label>Tipo de declaração<select name="dec">${Object.entries(DEC).map(([k, v]) => `<option value="${k}" ${Number(k) === p.suggested_dec ? 'selected' : ''} ${k === '4' && !p.history.length ? 'disabled' : ''}>${v}</option>`).join('')}</select>
            <span class="small muted">${p.history.length ? 'Já exportou este mês: uma substituição reenvia a declaração completa (folha de rosto e anexos), dentro do prazo e antes de pagar o DUC.' : 'Sugerido pela data de hoje e o prazo do IRPS.'}</span></label>
          <label>Data de emissão<input type="date" name="issued_on" value="${esc(p.issued_on)}" min="${esc(p.period_end)}"><span class="small muted">depois do fim do mês declarado</span></label>
          <label class="wide">Observações<input name="notes" maxlength="500" placeholder="opcional"></label></div>
        <div class="toolbar mt-12"><button class="primary" id="export" data-edit ${ok ? '' : 'disabled'}>Exportar a DPR (XML)</button></div>
        <p class="small muted">É gerada a folha de rosto (<span class="mono">dpr_mod.xml</span>) e um ficheiro por anexo com linhas (<span class="mono">dpr_sal.xml</span>, <span class="mono">dpr_for.xml</span>, <span class="mono">dpr_cli.xml</span>), num zip, depois de validados com a estrutura da especificação técnica da DNRE (V07). Cada exportação fica guardada abaixo. Confirme os valores e as tipologias com o contabilista antes da entrega.</p></div>
    </div>
    <div class="card"${p.lines.length || p.run_id || !(p.suppliers.lines.length || p.customers.lines.length) ? '' : ' hidden'}><h2>Anexo de salários <span class="muted small">${p.lines.length} linha${p.lines.length === 1 ? '' : 's'}</span></h2><div class="table-wrap" tabindex="0" role="region" aria-label="Anexo de salários"><table id="dpr-lines">
      <thead><tr><th>NIF</th><th>Trabalhador</th><th>Período</th><th>Tipologia</th>${COLS.map(([, l]) => `<th class="num">${l}</th>`).join('')}</tr></thead>
      <tbody>${p.lines.map((l) => `<tr><td class="mono">${esc(l.nif || '—')}</td><td>${esc(l.designacao)}</td><td>${esc(l.periodo)} <span class="small muted">${esc(l.kind)}</span></td><td>${esc(l.tipologia)}</td>${COLS.map(([k]) => `<td class="num">${int(l[k])}</td>`).join('')}</tr>`).join('')
        || `<tr><td colspan="${COLS.length + 4}" class="empty">Sem linhas: o processamento do mês tem de estar lançado.</td></tr>`}</tbody>
      ${p.lines.length ? `<tfoot><tr class="total"><td colspan="4">Totais</td>${COLS.map(([k]) => `<td class="num">${int(p.totals[k])}</td>`).join('')}</tr></tfoot>` : ''}</table></div>
      <p class="small muted">Base = vencimento menos faltas; acessórios = abonos que contam para o IRPS (horas extra, subsídios); isentos = abonos fora do IRPS; tributável = base + acessórios; outras retenções = quotas sindicais, seguros e penhoras. Nas linhas 13, 14 e 15 a retenção é a do próprio subsídio (art. 70.º do CIRPS).</p></div>
    ${p.suppliers.lines.length ? thirdTable('dpr-for', 'Anexo de fornecedores', p.suppliers, 'fornecedores') : ''}
    ${p.customers.lines.length ? thirdTable('dpr-cli', 'Anexo de clientes', p.customers, 'clientes') : ''}
    <div class="card"><h2>Exportações deste mês</h2><div class="table-wrap"><table id="dpr-history">
      <thead><tr><th>Data de emissão</th><th>Tipo</th><th class="num">G1</th><th class="num">G2 a G7</th><th class="num">Total a pagar</th><th class="num">Linhas</th><th>Exportada</th><th>Por</th><th><span class="sr-only">Ficheiros</span></th></tr></thead>
      <tbody>${p.history.map((h) => `<tr><td>${fmtDate(h.issued_on)}</td><td>${DEC[h.dec] || h.dec}</td><td class="num">${int(h.g1)}</td><td class="num">${int([2, 3, 4, 5, 6, 7].reduce((s, k) => s + Number(h['g' + k] || 0), 0))}</td><td class="num">${int(h.total)}</td>
        <td class="num small">${[Number(h.has_sal) && `${h.lines} sal.`, Number(h.has_for) && `${h.for_lines} forn.`, Number(h.has_cli) && `${h.cli_lines} cli.`].filter(Boolean).join(' · ')}</td><td class="nowrap">${fmtDate(h.created_at)} ${esc(String(h.created_at).slice(11, 16))}</td><td>${esc(h.created_by || '')}</td>
        <td class="nowrap"><a href="${api.href('payroll.dpr_file', { id: h.id })}">zip</a> · <a href="${api.href('payroll.dpr_file', { id: h.id, file: 'mod' })}">folha de rosto</a>${Number(h.has_sal) ? ` · <a href="${api.href('payroll.dpr_file', { id: h.id, file: 'sal' })}">salários</a>` : ''}${Number(h.has_for) ? ` · <a href="${api.href('payroll.dpr_file', { id: h.id, file: 'for' })}">fornecedores</a>` : ''}${Number(h.has_cli) ? ` · <a href="${api.href('payroll.dpr_file', { id: h.id, file: 'cli' })}">clientes</a>` : ''}</td></tr>`).join('')
        || '<tr><td colspan="9" class="empty">Ainda não exportou a DPR deste mês.</td></tr>'}</tbody></table></div></div>`;

  view.querySelectorAll('[data-classify]').forEach((sel) => {
    sel.onchange = async () => {
      const annex = sel.dataset.classify === 'clientes' ? p.customers : p.suppliers;
      const l = annex.lines[Number(sel.dataset.i)];
      try {
        await api.post('payroll.dpr_classify', { kind: l.source, id: l.doc_id, dpr_type: sel.value });
        toast(sel.value ? `Tipologia ${sel.value} guardada no documento.` : 'Tipologia retirada do documento.', 'good');
        render({ view, query: { ano: year, mes: month } });
      } catch (err) { toast(err, 'bad'); }
    };
  });
  const cliDefault = view.querySelector('#cli-default');
  if (cliDefault) {
    cliDefault.onchange = async () => {
      try {
        await api.post('payroll.dpr_classify', { kind: 'clientes', dpr_type: cliDefault.value });
        toast('Tipologia por omissão guardada.', 'good');
        render({ view, query: { ano: year, mes: month } });
      } catch (err) { toast(err, 'bad'); }
    };
  }
  const change = () => reload(Number(view.querySelector('#y').value) || year, Number(view.querySelector('#m').value));
  view.querySelector('#m').onchange = change;
  view.querySelector('#y').onchange = change;
  view.querySelector('#export').onclick = async () => {
    try {
      const r = await api.post('payroll.dpr_export', { year, month, ...formData(view.querySelector('#dpr-form')) });
      toast(`DPR exportada e validada: total a pagar ${int(r.total)} ECV (${[r.lines && `${r.lines} linhas de salários`, r.for_lines && `${r.for_lines} de fornecedores`, r.cli_lines && `${r.cli_lines} de clientes`].filter(Boolean).join(', ') || 'sem linhas'}).`, 'good');
      window.location.href = api.href('payroll.dpr_file', { id: r.id });
      render({ view, query: { ano: year, mes: month } });
    } catch (err) { toast(err, 'bad'); }
  };
}
