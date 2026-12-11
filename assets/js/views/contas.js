// Prestação de contas (v0.21, Código Comercial e Código das Sociedades Comerciais): gerência / administração, textos do
// Anexo, do relatório de gestão (art. 72.º) e da ata (art. 63.º), local e data, e o pacote de contas para imprimir e assinar.
import { api } from '../api.js';
import { state, setCrumbs, refreshInfo, cpath } from '../main.js';
import { esc, toast, formData } from '../util.js';

const SECTIONS = {
  anexo: ['Anexo', 'Notas de texto do Anexo. Os quadros (ativos fixos, inventários, Estado, capital próprio, pessoal, partes relacionadas) são preenchidos pelo programa.'],
  relatorio: ['Relatório de gestão', 'Alíneas do art. 72.º do Código das Sociedades Comerciais. Os números, as quotas próprias, as partes relacionadas, a remuneração dos gerentes e a proposta de aplicação de resultados são preenchidos pelo programa.'],
  ata: ['Ata da assembleia', 'Conteúdo mínimo do art. 63.º, n.º 2. Os sócios presentes e as quotas saem do registo de sócios; a aplicação de resultados sai da deliberação registada.'],
};

export async function render({ view, query }) {
  setCrumbs('Prestação de contas');
  const info = await refreshInfo();
  const today = new Date().toISOString().slice(0, 10);
  const ended = (info.years || []).filter((y) => y.end_date < today).map((y) => Number(y.year)).sort((a, b) => b - a);
  const all = (info.years || []).map((y) => Number(y.year)).sort((a, b) => b - a);
  const year = Number(query.ano || ended[0] || state.year);
  const d = await api.get('contas.get', { year });
  const society = d.status.society;
  const t = d.texts;
  const field = (k) => {
    const l = d.labels[k];
    const date = k === 'date' || k === 'ata_data';
    if (date) return `<label>${esc(l.title)}<input type="date" name="${k}" value="${esc(t[k] || '')}"></label>`;
    if (k.startsWith('ata_') && k !== 'ata_votacao' && k !== 'ata_outros' || k === 'place') return `<label>${esc(l.title)}<input name="${k}" value="${esc(t[k] || '')}" maxlength="200"></label>`;
    return `<label class="wide">${esc(l.title)}<textarea name="${k}" rows="${l.default ? 3 : 4}">${esc(t[k] || '')}</textarea></label>`;
  };
  const group = (sec, keys) => `<fieldset class="wide"><legend>${esc(SECTIONS[sec][0])}</legend><p class="small muted">${esc(SECTIONS[sec][1])}</p><div class="form">${keys.map(field).join('')}</div></fieldset>`;
  const keys = (sec) => Object.entries(d.labels).filter(([, l]) => l.section === sec).map(([k]) => k);
  const relKeys = society ? keys('relatorio') : ['rel_evolucao', 'rel_riscos'];
  const signers = d.managers.filter((m) => (!m.since || m.since <= (t.date || today)) && (!m.until || m.until >= (t.date || today)));
  const roleOpts = (sel) => Object.entries(d.roles).map(([k, v]) => `<option value="${k}" ${k === sel ? 'selected' : ''}>${esc(v)}</option>`).join('');
  const empOpts = (sel) => `<option value="">—</option>${d.employees.map((x) => `<option value="${x.id}" ${Number(sel) === Number(x.id) ? 'selected' : ''}>${esc(x.name)}${x.end_date ? ' (saiu)' : ''}</option>`).join('')}`;
  const mrow = (m = {}) => `<tr data-m><td><input name="name" value="${esc(m.name || '')}" aria-label="Nome"></td><td><select name="role" aria-label="Qualidade">${roleOpts(m.role || (society ? 'gerente' : 'empresario'))}</select></td>
    <td><input type="date" name="since" value="${esc(m.since || '')}" aria-label="Desde"></td><td><input type="date" name="until" value="${esc(m.until || '')}" aria-label="Até"></td>
    <td><select name="employee_id" aria-label="Trabalhador no Pessoal">${empOpts(m.employee_id)}</select></td><td><button type="button" class="link-btn" data-rm aria-label="Retirar">Retirar</button></td></tr>`;

  view.innerHTML = `
    <div class="page-head"><div><h1>Prestação de contas</h1><p class="muted">Relatório de gestão, Balanço, Demonstração dos resultados e Anexo do exercício, com data e assinaturas de ${society ? 'todos os gerentes ou administradores (arts. 71.º e 72.º do Código das Sociedades Comerciais)' : 'quem responde pela empresa (arts. 57.º e 58.º do Código Comercial)'}. Aprovar nos 3 meses seguintes ao fim do exercício.</p></div>
      <div class="toolbar"><label class="inline">Exercício <select id="year">${all.map((y) => `<option ${y === year ? 'selected' : ''}>${y}</option>`).join('')}</select></label></div></div>
    <div class="card"><div class="card-head"><h2>Contas de ${year}</h2><div class="toolbar">
        <a class="btn primary" id="pack" href="${api.href('contas.print', { year })}" target="_blank" rel="noopener">Ver o pacote de contas</a>
        ${society ? `<a class="btn" id="minutes" href="${api.href('contas.minutes', { year })}" target="_blank" rel="noopener">Ver a ata</a>` : ''}</div></div>
      ${d.status.missing.length ? `<div class="alert warn small"><b>Para ficar completo:</b><ul>${d.status.missing.map((x) => `<li>${esc(x)}</li>`).join('')}</ul></div>` : '<div class="alert good small">Tudo preenchido. Imprima, assine e registe a aprovação em Exercícios e fecho.</div>'}
      <p class="small muted">${society ? `A aplicação de resultados regista-se em <a href="#/${cpath('socios')}">Sócios, capital e lucros</a>; ` : ''}a aprovação e o depósito registam-se em <a href="#/${cpath('exercicios')}">Exercícios e fecho</a>.</p></div>
    <div class="card"><div class="card-head"><h2>${society ? 'Gerência / administração' : 'Quem assina as contas'}</h2><button type="button" id="add-m" data-admin>Acrescentar</button></div>
      <p class="small muted">Assinam as contas com a indicação da qualidade (art. 220.º). Ligue o gerente ao trabalhador do Pessoal para a remuneração dos órgãos sociais sair no relatório de gestão (art. 72.º, n.º 3, g)).</p>
      <div class="table-wrap" tabindex="0" role="region" aria-label="Gerência"><table id="mt"><thead><tr><th>Nome</th><th>Qualidade</th><th>Desde</th><th>Até</th><th>Trabalhador no Pessoal</th><th><span class="sr-only">Ações</span></th></tr></thead>
        <tbody>${(d.managers.length ? d.managers : [{}]).map(mrow).join('')}</tbody></table></div>
      <div class="toolbar" style="margin-top:8px"><button class="primary" id="save-m" data-admin>Guardar</button></div></div>
    <div class="card"><h2>Textos de ${year}</h2>
      <div class="form" id="tf">
        ${group('anexo', keys('anexo'))}
        <fieldset class="wide"><legend>${society ? 'Relatório de gestão' : 'Relatório da atividade'}</legend><p class="small muted">${esc(SECTIONS.relatorio[1])}</p><div class="form">${relKeys.map(field).join('')}</div></fieldset>
        <fieldset class="wide"><legend>Local, data e assinaturas</legend><div class="form">${field('place')}${field('date')}
          ${signers.map((m) => `<label class="wide">Se ${esc(m.name)} não assinar, o motivo (fica escrito junto à assinatura, art. 71.º, n.º 3)<input data-absent="${esc(m.name)}" value="${esc(t.absent?.[m.name] || '')}" maxlength="200"></label>`).join('')}</div></fieldset>
        ${society ? group('ata', keys('ata')) : ''}
      </div>
      <div class="toolbar" style="margin-top:12px"><button class="primary" id="save-t" data-admin>Guardar textos</button></div></div>`;

  const reload = () => render({ view, query: { ...query, ano: year } });
  view.querySelector('#year').onchange = (e) => render({ view, query: { ...query, ano: e.target.value } });
  const mt = view.querySelector('#mt tbody');
  const bindRm = () => mt.querySelectorAll('[data-rm]').forEach((b) => { b.onclick = () => b.closest('tr').remove(); });
  bindRm();
  view.querySelector('#add-m').onclick = () => { mt.insertAdjacentHTML('beforeend', mrow()); bindRm(); };
  view.querySelector('#save-m').onclick = async () => {
    const managers = [...mt.querySelectorAll('[data-m]')].map((tr) => formData(tr));
    try { await api.post('company.managers', { managers }); toast('Gerência guardada.', 'good'); reload(); } catch (err) { toast(err, 'bad'); }
  };
  view.querySelector('#save-t').onclick = async () => {
    const f = view.querySelector('#tf');
    const body = formData(f);
    for (const k of Object.keys(body)) if (!(k in d.labels)) delete body[k];
    body.absent = Object.fromEntries([...f.querySelectorAll('[data-absent]')].map((i) => [i.dataset.absent, i.value]));
    try { await api.post('contas.save', { year, ...body }); toast('Textos guardados.', 'good'); reload(); } catch (err) { toast(err, 'bad'); }
  };
}
