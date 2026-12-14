// DPR (Declaração Periódica de Rendimentos) em XML para o Porton di Nos Ilha (v0.27): anexo de salários e folha de rosto
// de um mês, a partir do processamento lançado (especificação DCI V07 e FAQ da DPR v6). Pré-visualização das linhas e dos
// totais, erros que impedem a exportação, avisos, tipo de entrega, data de emissão e exportações anteriores do mês.
import { api } from '../api.js';
import { setCrumbs, cpath, go, state } from '../main.js';
import { esc, fmtDate, toast, formData, MONTHS_FULL } from '../util.js';

const DEC = { 1: 'No prazo', 2: 'Fora do prazo', 4: 'Substituição' };
const int = (v) => Number(v || 0).toLocaleString('pt-PT').replace(/\u00a0|\u202f/g, ' ');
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
  view.innerHTML = `
    <div class="page-head"><div><h1>DPR de ${MONTHS_FULL[month - 1]} ${year}</h1>
      <p class="muted">Declaração Periódica de Rendimentos: anexo de salários e folha de rosto em XML, para carregar no portal Porton di Nos Ilha. Valores em escudos, sem casas decimais; o Natal, o prémio de produtividade e as férias vão em linhas próprias (períodos 13, 14 e 15).</p></div>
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
          <tr><th>Período</th><td>${year}-${p.period} · anexo de salários</td></tr>
          <tr><th>G1 · Categoria A</th><td class="num"><b>${int(p.g1)}</b> ECV</td></tr>
          <tr><th>G2 a G7</th><td class="num">0 <span class="small muted">(anexo de fornecedores por gerar)</span></td></tr>
          <tr><th>Total a pagar</th><td class="num"><b>${int(p.total)}</b> ECV</td></tr>
          <tr><th>Prazo do IRPS</th><td>${fmtDate(p.due_date)}</td></tr>
        </tbody></table></div></div>
      <div class="card"><h2>Exportar</h2>
        <div class="form" id="dpr-form">
          <label>Tipo de declaração<select name="dec">${Object.entries(DEC).map(([k, v]) => `<option value="${k}" ${Number(k) === p.suggested_dec ? 'selected' : ''} ${k === '4' && !p.history.length ? 'disabled' : ''}>${v}</option>`).join('')}</select>
            <span class="small muted">${p.history.length ? 'Já exportou este mês: uma substituição reenvia a declaração completa (folha de rosto e anexos), dentro do prazo e antes de pagar o DUC.' : 'Sugerido pela data de hoje e o prazo do IRPS.'}</span></label>
          <label>Data de emissão<input type="date" name="issued_on" value="${esc(p.issued_on)}" min="${esc(p.period_end)}"><span class="small muted">depois do fim do mês declarado</span></label>
          <label class="wide">Observações<input name="notes" maxlength="500" placeholder="opcional"></label></div>
        <div class="toolbar mt-12"><button class="primary" id="export" data-edit ${ok ? '' : 'disabled'}>Exportar a DPR (XML)</button></div>
        <p class="small muted">São gerados dois ficheiros, <span class="mono">dpr_mod.xml</span> (folha de rosto) e <span class="mono">dpr_sal.xml</span> (anexo de salários), num zip, depois de validados com a estrutura da especificação técnica da DNRE (V07). Cada exportação fica guardada abaixo. Confirme os valores com o contabilista antes da entrega.</p></div>
    </div>
    <div class="card"><h2>Anexo de salários <span class="muted small">${p.lines.length} linha${p.lines.length === 1 ? '' : 's'}</span></h2><div class="table-wrap" tabindex="0" role="region" aria-label="Anexo de salários"><table id="dpr-lines">
      <thead><tr><th>NIF</th><th>Trabalhador</th><th>Período</th><th>Tipologia</th>${COLS.map(([, l]) => `<th class="num">${l}</th>`).join('')}</tr></thead>
      <tbody>${p.lines.map((l) => `<tr><td class="mono">${esc(l.nif || '—')}</td><td>${esc(l.designacao)}</td><td>${esc(l.periodo)} <span class="small muted">${esc(l.kind)}</span></td><td>${esc(l.tipologia)}</td>${COLS.map(([k]) => `<td class="num">${int(l[k])}</td>`).join('')}</tr>`).join('')
        || `<tr><td colspan="${COLS.length + 4}" class="empty">Sem linhas: o processamento do mês tem de estar lançado.</td></tr>`}</tbody>
      ${p.lines.length ? `<tfoot><tr class="total"><td colspan="4">Totais</td>${COLS.map(([k]) => `<td class="num">${int(p.totals[k])}</td>`).join('')}</tr></tfoot>` : ''}</table></div>
      <p class="small muted">Base = vencimento menos faltas; acessórios = abonos que contam para o IRPS (horas extra, subsídios); isentos = abonos fora do IRPS; tributável = base + acessórios; outras retenções = quotas sindicais, seguros e penhoras. Nas linhas 13, 14 e 15 a retenção é a do próprio subsídio (art. 70.º do CIRPS).</p></div>
    <div class="card"><h2>Exportações deste mês</h2><div class="table-wrap"><table id="dpr-history">
      <thead><tr><th>Data de emissão</th><th>Tipo</th><th class="num">G1</th><th class="num">Linhas</th><th>Exportada</th><th>Por</th><th><span class="sr-only">Ficheiros</span></th></tr></thead>
      <tbody>${p.history.map((h) => `<tr><td>${fmtDate(h.issued_on)}</td><td>${DEC[h.dec] || h.dec}</td><td class="num">${int(h.g1)}</td><td class="num">${h.lines}</td><td class="nowrap">${fmtDate(h.created_at)} ${esc(String(h.created_at).slice(11, 16))}</td><td>${esc(h.created_by || '')}</td>
        <td class="nowrap"><a href="${api.href('payroll.dpr_file', { id: h.id })}">zip</a> · <a href="${api.href('payroll.dpr_file', { id: h.id, file: 'mod' })}">folha de rosto</a> · <a href="${api.href('payroll.dpr_file', { id: h.id, file: 'sal' })}">anexo de salários</a></td></tr>`).join('')
        || '<tr><td colspan="7" class="empty">Ainda não exportou a DPR deste mês.</td></tr>'}</tbody></table></div></div>`;

  const change = () => reload(Number(view.querySelector('#y').value) || year, Number(view.querySelector('#m').value));
  view.querySelector('#m').onchange = change;
  view.querySelector('#y').onchange = change;
  view.querySelector('#export').onclick = async () => {
    try {
      const r = await api.post('payroll.dpr_export', { year, month, ...formData(view.querySelector('#dpr-form')) });
      toast(`DPR exportada e validada: ${r.lines} linhas, G1 ${int(r.g1)} ECV.`, 'good');
      window.location.href = api.href('payroll.dpr_file', { id: r.id });
      render({ view, query: { ano: year, mes: month } });
    } catch (err) { toast(err, 'bad'); }
  };
}
