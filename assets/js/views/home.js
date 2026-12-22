// Página inicial: carteira de empresas (vista de gabinete), criar e restaurar empresas.
import { api } from '../api.js';
import { go } from '../main.js';
import { esc, money, modal, formData, toast, signClass } from '../util.js';

export async function render({ view }) {
  view.innerHTML = '<div class="loading">A carregar empresas…</div>';
  // o diagnóstico vem primeiro: se a pasta de dados não tiver permissões, a carteira falharia sem explicação útil
  const [ping, sys, ext] = await Promise.all([api.get('ping'), api.get('system.check'), api.get('backup.external_status').catch(() => null)]);
  const problems = sys.checks.filter((c) => !c.ok && !c.warn);
  const warnings = sys.checks.filter((c) => !c.ok && c.warn);
  let list = [];
  try { list = await api.get('portfolio'); } catch (e) { if (!problems.length) throw e; }
  view.innerHTML = `
    <div class="page-head">
      <div><h1>Empresas</h1><p class="muted">Cada empresa é um ficheiro <span class="mono">.ideia</span> ${ping.data_dir ? `guardado neste computador, em <span class="mono">${esc(ping.data_dir)}</span>` : ping.mode === 'servidor' ? 'guardado no servidor' : 'guardado no computador onde o programa está instalado'}.</p></div>
      <div class="toolbar">
        <button id="restore" data-admin>Abrir cópia (.ideia)</button>
        <button class="primary" id="create" data-admin>Nova empresa</button>
      </div>
    </div>
    ${problems.length ? `<div class="alert bad"><b>A instalação precisa de atenção:</b><ul>${problems.map((c) => `<li><b>${esc(c.label)}</b>: ${esc(c.fix)}</li>`).join('')}</ul>Depois de corrigir, recarregue a página.</div>` : ''}
    ${warnings.length ? `<div class="alert warn small">${warnings.map((c) => `<b>${esc(c.label)}</b>: ${esc(c.fix)}`).join('<br>')}</div>` : ''}
    ${list.length && ext ? backupLine(ext, list[0].id) : ''}
    ${list.length ? `<div class="card"><h2>Carteira <span class="muted small">${list.length} empresa(s)</span></h2>
      <div class="table-wrap"><table>
        <thead><tr><th>Empresa</th><th>NIF</th><th>Exercício</th><th class="num">Volume de negócios</th><th class="num">Resultado</th><th>Último lançamento</th><th>Alertas</th></tr></thead>
        <tbody>${list.map((c) => `<tr class="clickable" data-id="${esc(c.id)}">
          <td><b>${esc(c.name)}</b></td><td>${esc(c.nif || '')}</td>
          <td>${c.year ? `${c.year}${c.to ? ` <span class="muted small">até mês ${c.to}</span>` : ''}` : ''}</td>
          <td class="num">${c.vn !== undefined ? money(c.vn) : ''}</td>
          <td class="num ${signClass(c.rl)}">${c.rl !== undefined ? money(c.rl) : ''}</td>
          <td>${esc(c.last_entry || '—')}</td>
          <td>${(c.alerts || []).map((a) => `<span class="badge warn">${esc(a)}</span>`).join(' ') || '<span class="badge good">Em dia</span>'}</td>
        </tr>`).join('')}</tbody></table></div></div>`
      : `<div class="card empty"><h2>Ainda não há empresas</h2><p>Crie a primeira empresa ou abra um ficheiro .ideia de outro computador.</p></div>`}
    <div class="card"><h2>Como funciona</h2>
      <div class="grid cols-3 small">
        <div><h3>Sem cloud</h3><p class="muted">Os dados ficam no ficheiro da empresa. A internet só será usada para comunicar faturas à e-Fatura.</p></div>
        <div><h3>Portável</h3><p class="muted">Para mudar de computador, faça uma cópia em "Empresa e cópias" e abra-a no outro computador.</p></div>
        <div><h3>Migração</h3><p class="muted">Importe o histórico por SAF-T (Primavera, PHC, Sage…) ou por folhas Excel/CSV. Do Vendus, traga a faturação e confira os totais mês a mês: <a href="#/ajuda/importar/vendus">ver o guia</a>.</p></div>
      </div></div>`;
  probeExposure(view);
  view.querySelectorAll('tr[data-id]').forEach((tr) => { tr.onclick = () => go(`c/${tr.dataset.id}/painel`); });
  view.querySelector('#create').onclick = createDialog;
  view.querySelector('#restore').onclick = restoreDialog;
}

/** Última cópia fora deste computador (pen, disco externo, nuvem ou descarga): as cópias são da responsabilidade do cliente. */
function backupLine(st, firstId) {
  const kind = { ok: 'good', aviso: 'warn', alerta: 'bad', nunca: 'warn' }[st.level];
  const when = st.last ? (st.days ? `há ${st.days} dia${st.days === 1 ? '' : 's'}` : 'hoje') : 'nunca';
  return `<div class="alert ${kind} small backup-line">Última cópia fora deste computador: <b>${when}</b>.
    ${st.level === 'ok' ? '' : `${st.configured ? '' : 'Escolha uma pen, disco externo ou pasta da nuvem para as cópias automáticas.'} <a href="#/c/${esc(firstId)}/empresa">Configurar cópias</a>`}</div>`;
}

function createDialog() {
  const { el: dlg } = modal({
    title: 'Nova empresa',
    body: `<div class="form">
      <label class="wide">Nome da empresa<input name="name" required placeholder="Ex.: Empresa Exemplo, Lda"></label>
      <label>NIF<input name="nif" inputmode="numeric" maxlength="9" placeholder="9 dígitos"></label>
      <label>Primeiro exercício<input name="year" type="number" value="${new Date().getFullYear()}"></label>
      <label>Morada<input name="address"></label>
      <label>Cidade<input name="city" placeholder="Praia"></label>
      <label>Regime<select name="regime"><option value="contabilidade_organizada">Contabilidade organizada</option><option value="rempe">REMPE (micro e pequenas empresas)</option></select></label>
      <label class="rempe-only" hidden>Categoria no REMPE<select name="rempe_category"><option value="micro">Micro empresa (até 5 trabalhadores e 5.000.000$)</option><option value="pequena">Pequena empresa (até 10 trabalhadores e 10.000.000$)</option></select></label>
      <p class="wide muted small rempe-only" hidden>No REMPE as faturas não levam IVA (Tributo Especial Unificado), o IVA das compras vai para o gasto e os salários não calculam o INPS da entidade.</p>
      <p class="wide muted small">É criado o plano de contas base SNCRF, os diários e os códigos de IVA (15%). Pode alterá-los depois.</p></div>`,
    actions: [
      { label: 'Cancelar' },
      { label: 'Criar empresa', primary: true, onClick: async (el) => {
        const r = await api.post('companies.create', formData(el));
        toast('Empresa criada.', 'good');
        go(`c/${r.id}/arranque`); // assistente de arranque: dados, regime, parâmetros, saldos e faturação
      } },
    ],
  });
  const sel = dlg.querySelector('[name=regime]');
  sel.onchange = () => dlg.querySelectorAll('.rempe-only').forEach((x) => { x.hidden = sel.value !== 'rempe'; });
}

function restoreDialog() {
  const { el } = modal({
    title: 'Abrir cópia de uma empresa',
    body: `<p class="muted">Escolha um ficheiro <span class="mono">.ideia</span> (por exemplo, uma cópia trazida de outro computador). É adicionado como uma nova empresa; nada é substituído.</p>
      <input type="file" name="file" accept=".ideia" aria-label="Ficheiro da cópia">
      <div class="form" id="enc-pw" hidden style="margin-top:12px"><p class="alert info small wide">Esta cópia está encriptada. Indique a palavra-passe escolhida quando a cópia foi feita.</p>
        <label class="wide">Palavra-passe da cópia<input type="password" name="password" autocomplete="off"></label></div>`,
    actions: [
      { label: 'Cancelar' },
      { label: 'Abrir', primary: true, onClick: async (el) => {
        const f = el.querySelector('input[type=file]').files[0];
        if (!f) throw Object.assign(new Error('Escolha um ficheiro.'), { user: true }); // aviso ao utilizador, não é erro da aplicação
        const pw = el.querySelector('[name=password]').value;
        if (!el.querySelector('#enc-pw').hidden && !pw) throw Object.assign(new Error('Indique a palavra-passe da cópia.'), { user: true }); // aviso ao utilizador, não é erro da aplicação
        const r = await api.upload('companies.restore', f, pw ? { password: pw } : {});
        if (r.chain_ok === false) toast(`Empresa "${r.name}" aberta, mas a cadeia de integridade está quebrada: algum lançamento foi alterado fora da aplicação. Confirme os dados antes de trabalhar nesta cópia.`, 'bad');
        else toast(`Empresa "${r.name}" aberta.${r.renamed ? ' Já tinha uma empresa com o mesmo nome e NIF, por isso a cópia ficou com a data no nome.' : ''}`, 'good');
        go(`c/${r.id}/painel`);
      } },
    ],
  });
  // as cópias encriptadas começam por "IDEIAENC": pede a palavra-passe só quando é preciso
  el.querySelector('input[type=file]').onchange = async (e) => {
    const f = e.target.files[0];
    const head = f ? new TextDecoder().decode(await f.slice(0, 8).arrayBuffer()) : '';
    const box = el.querySelector('#enc-pw');
    box.hidden = head !== 'IDEIAENC';
    if (!box.hidden) box.querySelector('input').focus();
  };
}

/**
 * Confirma, a partir do browser, que as pastas internas não estão abertas (ex.: Apache sem AllowOverride, que ignora os
 * .htaccess, ou nginx sem as regras do guia). Qualquer resposta 200 é um alerta para o administrador.
 */
async function probeExposure(view) {
  // só no servidor (internet): cada recusa (403/404) fica na consola do browser, por isso uma vez por sessão
  if (document.body.dataset.role !== 'admin' || document.body.dataset.mode !== 'servidor') return;
  try { if (sessionStorage.getItem('ideia.probe')) return; } catch { /* sem armazenamento */ }
  const paths = ['data/index.html', 'src/Api.php', 'config.sample.php', '.git/HEAD', 'docs/21-servidor.md'];
  const open = [];
  await Promise.all(paths.map(async (p) => {
    try {
      const r = await fetch(p, { method: 'HEAD', cache: 'no-store', redirect: 'manual' });
      if (r.status === 200) open.push(p);
    } catch { /* sem resposta: não está exposto */ }
  }));
  if (!open.length) { try { sessionStorage.setItem('ideia.probe', 'ok'); } catch { /* sem armazenamento */ } return; }
  if (!view.isConnected) return;
  const box = document.createElement('div');
  box.className = 'alert bad';
  box.innerHTML = `<b>Ficheiros internos acessíveis pelo browser:</b> ${open.map((p) => `<span class="mono">${esc(p)}</span>`).join(', ')}.
    O servidor não está a aplicar as regras do ficheiro .htaccess (no Apache: AllowOverride All; no nginx: as regras do guia de instalação).
    Corrija antes de guardar dados reais.`;
  view.querySelector('.page-head')?.after(box);
}
