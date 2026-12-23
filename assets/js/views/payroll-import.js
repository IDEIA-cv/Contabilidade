// Importar trabalhadores e saldos de férias de uma folha de cálculo (v0.22, Pessoal fase B2): .xlsx ou .csv, colunas
// reconhecidas pelo nome ou escolhidas à mão (a escolha fica guardada), pré-visualização por linha e gravação de tudo ou nada.
import { api } from '../api.js';
import { setCrumbs, go, cpath, state } from '../main.js';
import { esc, money, toast } from '../util.js';
import { downloadXlsx } from '../xlsx.js';

const ACTION = {
  novo: '<span class="badge good">Novo</span>',
  atualiza: '<span class="badge">Atualiza</span>',
  erro: '<span class="badge bad">Erro</span>',
};

/** Recibos de meses já lançados na contabilidade: pré-visualização por mês e por linha, sem escolha de colunas. */
function historyCard(card) {
  let file = null;
  const out = card.querySelector('#hist-out');
  const send = (commit) => api.upload(commit ? 'payroll.history_import' : 'payroll.history_preview', file, {});
  card.querySelector('#hist-model').onclick = async () => {
    try {
      const { columns } = await api.get('payroll.history_template');
      downloadXlsx([columns.map((t) => ({ text: t, bold: true }))], 'modelo_recibos.xlsx', { sheet: 'Recibos' });
    } catch (e) { toast(e, 'bad'); }
  };
  card.querySelector('#hist-file').onchange = (e) => { file = e.target.files[0] || null; out.innerHTML = ''; };
  const show = (r) => {
    const bad = r.rows.filter((x) => x.error);
    out.innerHTML = `
      ${bad.length ? `<div class="alert warn"><b>${bad.length} linha(s) com erro.</b> Nada é gravado enquanto houver erros.<br>${bad.map((x) => `Linha ${x.line}, ${esc(x.name)} ${esc(x.month)}: ${esc(x.error)}`).join('<br>')}</div>` : ''}
      <div class="table-wrap"><table id="hist-months"><thead><tr><th>Mês</th><th class="num">Trabalhadores</th><th class="num">Ilíquido dos recibos</th><th class="num">Na contabilidade</th><th class="num">Diferença</th><th>Resultado</th></tr></thead>
      <tbody>${r.months.map((m) => `<tr><td>${esc(m.month)}</td><td class="num">${m.employees}</td><td class="num">${money(m.gross)}</td><td class="num">${money(m.ledger)}</td>
        <td class="num">${m.gross - m.ledger ? `<b class="neg">${money(m.gross - m.ledger)}</b>` : '<span class="badge good">Bate</span>'}</td><td>${m.replaces ? 'Substitui' : 'Novo'}</td></tr>`).join('') || '<tr><td colspan="6" class="empty">Sem meses para importar.</td></tr>'}</tbody></table></div>
      <p class="small muted">Uma diferença não impede a importação: a contabilidade fica como está.</p>
      <div class="toolbar"><button class="primary" id="hist-commit" ${bad.length || !r.months.length ? 'disabled' : ''}>Importar ${r.months.length} mês(es)</button></div>`;
    out.querySelector('#hist-commit').onclick = async () => {
      try {
        const done = await send(true);
        if (!done.saved) { show(done); toast('Nada foi gravado: há linhas com erro.', 'bad'); return; }
        toast(`Recibos de ${done.months.length} mês(es) importados. A contabilidade não mudou.`, 'good');
        go(cpath('pessoal'));
      } catch (e) { toast(e, 'bad'); }
    };
  };
  card.querySelector('#hist-preview').onclick = async () => {
    if (!file) { toast('Escolha o ficheiro.', 'bad'); return; }
    try { show(await send(false)); } catch (e) { out.innerHTML = ''; toast(e, 'bad'); }
  };
}

export async function render({ view }) {
  setCrumbs('Pessoal', 'Importar trabalhadores');
  const year = Number(state.year) || new Date().getFullYear();
  let file = null;
  let last = null;
  view.innerHTML = `
    <div class="page-head"><div><h1>Importar trabalhadores</h1><p class="muted">Traga os trabalhadores e os saldos de férias de uma folha de Excel (.xlsx) ou CSV, por exemplo exportada de outro programa. Primeiro vê o que vai acontecer a cada linha; só grava se não houver erros, e grava tudo de uma vez.</p></div>
      <div class="toolbar"><a class="btn" href="#/${cpath('pessoal')}">Voltar</a><button id="model">Descarregar modelo</button></div></div>
    <div class="card"><div class="form" id="imp-form">
      <label class="wide">Ficheiro (.xlsx ou .csv)<input type="file" id="imp-file" accept=".xlsx,.csv,.txt"></label>
      <label>Ano dos saldos de férias<input type="number" id="imp-year" min="2000" max="2100" value="${year}"><span class="small muted">as colunas de férias contam para este ano</span></label>
    </div>
    <p class="small muted">Um trabalhador que já existe (mesmo NIF ou, sem NIF, mesmo nome) é atualizado: só mudam os campos com valor no ficheiro. "Férias por gozar" entra como saldo inicial e "já gozadas" como dias gozados antes do programa; importar outra vez substitui-os.</p>
    <div class="toolbar"><button class="primary" id="preview">Pré-visualizar</button></div></div>
    <div id="imp-out"></div>
    <div class="card" id="history"><h2>Recibos de meses já lançados</h2>
      <p class="muted">Se os salários de meses anteriores já estão na contabilidade, traga aqui os recibos de cada trabalhador, uma linha por pessoa e mês. Ficam no Pessoal como histórico, para os recibos, o mapa anual e as declarações, sem criar nem alterar lançamentos.</p>
      <div class="form"><label class="wide">Ficheiro (.xlsx ou .csv)<input type="file" id="hist-file" accept=".xlsx,.csv,.txt"></label></div>
      <div class="toolbar"><button id="hist-model">Descarregar modelo</button><button class="primary" id="hist-preview">Pré-visualizar</button></div>
      <div id="hist-out"></div></div>`;
  historyCard(view.querySelector('#history'));

  view.querySelector('#model').onclick = () => {
    const fields = last?.fields;
    const labels = fields ? Object.values(fields).map((f) => f.label) : ['Nome', 'NIF', 'N.º INPS', 'Categoria profissional', 'Vencimento base', 'Admissão', 'Email', 'IBAN/NIB', 'IRPS (tabela ou taxa)', 'Taxa de IRPS (%)', 'Tipo de contrato', 'Fim do contrato', 'Horas semanais', 'Férias por gozar (transitadas)', 'Férias já gozadas no ano'];
    const example = ['Maria Exemplo', '123456789', '100200', 'Técnica administrativa', '45 000,00', '01/03/2022', 'maria@exemplo.cv', '', 'tabela', '', 'sem termo', '', '', '5', '0'];
    downloadXlsx([labels.map((t) => ({ text: t, bold: true })), example.map((t) => ({ text: t }))], 'modelo_trabalhadores.xlsx', { sheet: 'Trabalhadores' });
  };

  const out = view.querySelector('#imp-out');
  const send = async (commit, map) => {
    if (!file) { toast('Escolha o ficheiro.', 'bad'); return null; }
    const fields = { year: view.querySelector('#imp-year').value };
    if (map) fields.map = map;
    return api.upload(commit ? 'payroll.import' : 'payroll.import_preview', file, fields);
  };
  const show = (r) => {
    last = r;
    const ok = r.counts.novo + r.counts.atualiza;
    out.innerHTML = `
      <div class="card"><h2>Colunas</h2><p class="small muted">Escolha a coluna do ficheiro que corresponde a cada campo. A escolha fica guardada para a próxima importação.</p>
        <div class="table-wrap"><table id="imp-map"><thead><tr><th>Campo</th><th>Coluna do ficheiro</th><th>Formato</th></tr></thead>
        <tbody>${Object.entries(r.fields).map(([f, d]) => `<tr><td>${esc(d.label)}</td><td><select data-field="${f}" aria-label="Coluna para ${esc(d.label)}"><option value="">— não importar —</option>
          ${r.headers.map((h, i) => `<option value="${i}" ${r.map[f] === i ? 'selected' : ''}>${esc(h || `Coluna ${i + 1}`)}</option>`).join('')}</select></td><td class="small muted">${esc(d.help)}</td></tr>`).join('')}</tbody></table></div></div>
      <div class="card"><h2>Linhas</h2>
        <p>${r.counts.novo} novo(s) · ${r.counts.atualiza} a atualizar · <b class="${r.counts.erro ? 'neg' : ''}">${r.counts.erro} com erro</b></p>
        ${r.counts.erro ? '<div class="alert warn">Corrija as linhas com erro no ficheiro (ou a coluna escolhida) e pré-visualize outra vez. Nada é gravado enquanto houver erros.</div>' : ''}
        <div class="table-wrap"><table id="imp-rows"><thead><tr><th class="num">Linha</th><th>Nome</th><th>NIF</th><th>Resultado</th><th>Férias ${r.year}</th><th>Erro</th></tr></thead>
        <tbody>${r.rows.map((x) => `<tr><td class="num">${x.line}</td><td>${esc(x.name)}</td><td>${esc(x.nif || '')}</td><td>${ACTION[x.action]}</td>
          <td class="small">${x.leave ? [x.leave.inicial !== undefined ? `por gozar ${x.leave.inicial}` : '', x.leave.gozado !== undefined ? `gozadas ${x.leave.gozado}` : ''].filter(Boolean).join(' · ') : ''}</td><td class="small">${esc(x.errors.join(' '))}</td></tr>`).join('')
          || '<tr><td colspan="6" class="empty">O ficheiro não tem linhas.</td></tr>'}</tbody></table></div>
        <div class="toolbar"><button class="primary" id="commit" ${r.counts.erro || !ok ? 'disabled' : ''}>Importar ${ok} trabalhador(es)</button></div></div>`;
    const currentMap = () => Object.fromEntries([...out.querySelectorAll('[data-field]')].map((s) => [s.dataset.field, s.value]));
    out.querySelectorAll('[data-field]').forEach((s) => {
      s.onchange = async () => { try { show(await send(false, currentMap())); } catch (e) { toast(e, 'bad'); } };
    });
    out.querySelector('#commit').onclick = async () => {
      try {
        const done = await send(true, currentMap());
        if (!done.saved) { show(done); toast('Nada foi gravado: há linhas com erro.', 'bad'); return; }
        toast(`Importados: ${done.counts.novo} novo(s) e ${done.counts.atualiza} atualizado(s).`, 'good');
        go(cpath('pessoal'));
      } catch (e) { toast(e, 'bad'); }
    };
  };
  view.querySelector('#imp-file').onchange = (e) => { file = e.target.files[0] || null; };
  view.querySelector('#preview').onclick = async () => {
    try { const r = await send(false, null); if (r) show(r); } catch (e) { toast(e, 'bad'); }
  };
}
