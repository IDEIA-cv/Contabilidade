// Exercícios (criar, bloquear, fechar, abrir seguinte) e Empresa (dados, cópias de segurança, integridade, auditoria com filtros: activity.js).
import { api } from '../api.js';
import { state, setCrumbs, refreshInfo, rerender, cpath } from '../main.js';
import { esc, toast, confirmDialog, formData, fmtDate, modal, money, toCents, today } from '../util.js';
import { accessCard } from './users.js';
import { irpsTableEditor, fiscalFormData, fillPublished } from '../fiscal-form.js';
import { activityPanel } from './activity.js';
import { resetMeta as resetSalesMeta } from './sales.js';
import { resetMeta as resetPurchasesMeta } from './purchases.js';

export async function render(ctx) {
  return ctx.section === 'exercicios' ? years(ctx) : company(ctx);
}

/** Estado das contas anuais de um exercício: aprovação (até 3 meses depois do fim) e depósito na conservatória. */
function accountsCell(info, y) {
  const a = (info.annual_accounts || {})[y.year] || {};
  const ended = `${y.year}-12-31` < today();
  const badge = a.deposited ? `<span class="badge good">Depositadas ${fmtDate(a.deposited)}</span>`
    : a.approved ? `<span class="badge">Aprovadas ${fmtDate(a.approved)}</span>`
      : ended ? `<span class="badge warn">Aprovar até ${fmtDate(`${Number(y.year) + 1}-03-31`)}</span>` : '<span class="muted small">—</span>';
  return `${badge}${ended ? ` <a class="link-btn" href="#/${cpath('prestacao-contas')}?ano=${y.year}">Preparar</a> <button class="link-btn" data-admin data-accounts="${y.year}">Registar</button>` : ''}`;
}

/**
 * Registo da aprovação e do depósito das contas (arts. 71.º e 76.º do Código das Sociedades Comerciais): tira o prazo do
 * Calendário. A ata fica como referência; as contas são assinadas por todos os gerentes ou administradores.
 */
function accountsDialog(info, year, after) {
  const a = (info.annual_accounts || {})[year] || {};
  modal({
    title: `Contas anuais de ${year}`,
    body: `<p class="small muted">As contas (relatório de gestão, balanço, demonstração dos resultados e anexo) são aprovadas nos 3 meses seguintes ao fim do exercício, assinadas por todos os gerentes ou administradores, e depois depositadas na conservatória do registo comercial. Registe aqui as datas para o prazo sair do Calendário.</p>
      <div class="form"><label>Aprovadas em<input type="date" name="approved" value="${esc(a.approved || '')}"></label>
      <label>Ata (n.º ou referência)<input name="minutes" value="${esc(a.minutes || '')}" maxlength="120"></label>
      <label>Depositadas na conservatória em<input type="date" name="deposited" value="${esc(a.deposited || '')}"></label></div>`,
    actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => { await api.post('years.accounts', { year, ...formData(el) }); toast('Contas anuais registadas.', 'good'); await refreshInfo(); await after(); } }],
  });
}

async function years({ view }) {
  setCrumbs('Exercícios e fecho');
  const info = await refreshInfo();
  view.innerHTML = `
    <div class="page-head"><div><h1>Exercícios e fecho</h1><p class="muted">O fecho gera o apuramento de resultados (classes 6 e 7 → 811 → 818) e bloqueia o exercício. A abertura do seguinte transporta os saldos do balanço e passa o resultado para 56.</p></div>
      <div class="toolbar"><button id="new" data-admin>Novo exercício</button></div></div>
    <div class="card"><div class="table-wrap" tabindex="0" role="region" aria-label="Exercícios"><table><thead><tr><th>Exercício</th><th>Período</th><th>Estado</th><th>Bloqueado até</th><th class="num">Lançamentos</th><th>Contas anuais</th><th><span class="sr-only">Ações</span></th></tr></thead><tbody>
      ${info.years.map((y) => `<tr><td><b>${y.year}</b></td><td>${fmtDate(y.start_date)} a ${fmtDate(y.end_date)}</td>
        <td>${y.status === 'aberto' ? '<span class="badge good">Aberto</span>' : '<span class="badge">Fechado</span>'}</td>
        <td>${y.locked_until ? fmtDate(y.locked_until) : '—'}</td><td class="num">${y.entries}</td>
        <td>${accountsCell(info, y)}</td>
        <td class="num">${y.status === 'aberto' ? `<button data-admin data-lock="${y.year}">Bloquear período</button> <button data-admin data-close="${y.year}" class="primary">Fechar exercício</button>` : `<button data-admin data-open="${y.year}">Abrir ${Number(y.year) + 1}</button>`}</td></tr>`).join('')}
    </tbody></table></div></div>
    <div class="card" id="inv"><div class="loading">A carregar…</div></div>
    <div class="card" id="irpc"><div class="loading">A carregar…</div></div>`;
  inventoryCard(view.querySelector('#inv'), info.years.find((y) => Number(y.year) === Number(state.year)));
  view.querySelectorAll('[data-accounts]').forEach((b) => { b.onclick = () => accountsDialog(info, b.dataset.accounts, rerender); });
  irpcCard(view.querySelector('#irpc'), info.years.find((y) => Number(y.year) === Number(state.year)));
  const act = (sel, fn) => view.querySelectorAll(sel).forEach((b) => { b.onclick = async () => { try { await fn(b); } catch (err) { toast(err, 'bad'); } }; });
  view.querySelector('#new').onclick = () => modal({
    title: 'Novo exercício', body: '<div class="form"><label>Ano<input name="year" type="number" value="' + (Math.max(...info.years.map((y) => Number(y.year))) + 1) + '"></label></div>',
    actions: [{ label: 'Cancelar' }, { label: 'Criar', primary: true, onClick: async (el) => { await api.post('years.create', formData(el)); toast('Exercício criado.', 'good'); await rerender(); } }],
  });
  act('[data-lock]', async (b) => modal({
    title: `Bloquear período de ${b.dataset.lock}`,
    body: '<p class="muted">Depois de entregar uma declaração, bloqueie o período para impedir novos lançamentos nessas datas.</p><div class="form"><label>Bloquear até (inclusive)<input type="date" name="until"></label></div>',
    actions: [{ label: 'Cancelar' }, { label: 'Bloquear', primary: true, onClick: async (el) => { await api.post('years.lock', { year: b.dataset.lock, ...formData(el) }); toast('Período bloqueado.', 'good'); await rerender(); } }],
  }));
  act('[data-close]', async (b) => {
    if (!(await confirmDialog(`Fechar o exercício ${b.dataset.close}`, 'São criados os lançamentos de apuramento e o exercício fica fechado. Esta operação não se desfaz. Faça antes uma cópia de segurança.', 'Fechar exercício'))) return;
    await api.post('years.close', { year: b.dataset.close });
    toast('Exercício fechado.', 'good');
    await rerender();
  });
  act('[data-open]', async (b) => {
    const r = await api.post('years.open_next', { year: b.dataset.open });
    toast(`Exercício ${r.year} aberto${r.entry ? ' com lançamento de abertura' : ''}.`, 'good');
    state.year = r.year;
    localStorage.setItem('ideia.year.' + state.company, r.year);
    await refreshInfo();
    await rerender();
  });
}

/**
 * Dados legais da empresa (v0.16): forma jurídica, capital, matrícula e conservatória. Saem em todos os documentos
 * (art. 169.º do Código das Sociedades Comerciais; art. 15.º do Código Comercial para o empresário em nome individual).
 */
function legalFields(info) {
  const l = info.legal || {};
  const forms = info.legal_forms || {};
  const isSociety = ['lda', 'unipessoal', 'sa'].includes(l.legal_form);
  const amount = (v) => (v === null || v === undefined ? '' : money(v));
  return `<label>Forma jurídica<select name="legal_form"><option value="">Escolha…</option>${Object.entries(forms).map(([k, v]) => `<option value="${esc(k)}" ${l.legal_form === k ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></label>
    <label>N.º de matrícula<input name="registry_no" value="${esc(l.registry_no || '')}" maxlength="40"></label>
    <label class="wide">Conservatória do registo comercial<input name="registry_office" value="${esc(l.registry_office || '')}" maxlength="120" placeholder="Ex.: Praia (fica &quot;Conservatória do Registo Comercial da Praia&quot;)"></label>
    <label>Capital social (ECV)<input name="capital" class="num" inputmode="decimal" value="${amount(l.capital)}" placeholder="${isSociety ? 'obrigatório' : ''}"></label>
    <label>Capital realizado (ECV)<input name="capital_paid" class="num" inputmode="decimal" value="${amount(l.capital_paid)}" placeholder="igual ao capital social"><span class="small muted">Só se ainda houver entradas por realizar.</span></label>
    <label class="wide">Nome do estabelecimento (empresário em nome individual)<input name="establishment" value="${esc(l.establishment || '')}" maxlength="120"></label>
    <label>Em liquidação desde<input name="liquidation" type="date" value="${esc(l.liquidation || '')}"><span class="small muted">Acrescenta "Em liquidação" à firma em todos os documentos.</span></label>
    <label class="row-center"><input type="checkbox" name="supervision" value="1" ${l.supervision ? 'checked' : ''}> Tem conselho fiscal, fiscal único ou auditor certificado</label>
    ${(info.firma_warnings || []).map((w) => `<div class="alert warn small wide">${esc(w)}</div>`).join('')}
    ${info.legal_missing?.length ? `<div class="alert warn small wide">Faltam nos documentos: ${esc(info.legal_missing.join(', '))}.</div>` : ''}
    <div class="wide small muted">Nos documentos sai assim: <span id="identity-preview">${esc(info.identity || '')}</span></div>`;
}

/**
 * Integridade dos dados (DL 79/2020, art. 9.º, n.º 2, c)): estado das cadeias e dos XML guardados; com a empresa bloqueada,
 * o relatório técnico para enviar ao produtor e o registo do relato técnico que desbloqueia.
 */
function integrityCard(el, integ, reload) {
  const inc = integ.incident;
  const parts = [
    `${integ.ledger.count} lançamento(s) validado(s)`,
    `${integ.sales.documents} documento(s) de venda emitido(s)`,
    `${integ.files.count} ficheiro(s) XML da e-Fatura guardado(s)`,
  ];
  el.innerHTML = `<h2>Integridade dos dados</h2>
    ${inc ? `<div class="alert bad"><b>Empresa bloqueada desde ${fmtDate(inc.detected_at.slice(0, 10))} ${esc(inc.detected_at.slice(11, 16))}: só leitura.</b>
        A verificação encontrou dados alterados fora do programa. A lei (DL 79/2020, art. 9.º, n.º 2, c)) obriga a parar de usar o programa até haver um relato técnico do produtor.</div>
      <h3>O que falhou</h3><ul>${inc.failures.map((f) => `<li>${esc(f.message)} <span class="small muted mono">${esc(f.record || '')}</span></li>`).join('')}</ul>
      <h3>Como desbloquear</h3>
      <ol class="small"><li>Descarregue o relatório técnico e envie-o à IDEIA (produtor do programa).</li><li>A IDEIA analisa e responde com o relato técnico.</li><li>Registe aqui a referência e as conclusões do relato (e o ficheiro, se o tiver).</li></ol>
      <div class="toolbar"><button class="primary ro-ok" id="integ-report" data-admin>Descarregar relatório técnico</button>
        ${inc.report_at ? `<span class="small muted">Último relatório: ${fmtDate(inc.report_at.slice(0, 10))} ${esc(inc.report_at.slice(11, 16))}</span>` : ''}</div>
      <div class="form" id="integ-form" style="margin-top:12px" data-admin>
        <label>Referência do relato técnico<input name="producer_ref" placeholder="Ex.: RT-2026-014"></label>
        <label class="wide">Conclusões do relato<textarea name="producer_text" rows="3" placeholder="O que aconteceu e o que foi feito"></textarea></label>
        <label class="wide">Ficheiro do relato (opcional)<input type="file" name="file" id="integ-file" accept=".pdf,.txt,.json,.zip,.png,.jpg"></label>
      </div>
      <div class="toolbar" data-admin><button class="primary ro-ok" id="integ-resolve" ${inc.report_at ? '' : 'disabled title="Descarregue primeiro o relatório técnico"'}>Desbloquear com o relato técnico</button></div>
      <p class="small muted">Só o administrador pode desbloquear. Fica tudo registado no histórico abaixo e no registo de auditoria.</p>`
    : `<div class="alert good">Os dados conferem: ${parts.join(', ')}.${integ.accepted ? ` ${integ.accepted} falha(s) antiga(s) já analisadas num relato técnico.` : ''}</div>
      <p class="small muted">A verificação corre antes de gravar (no máximo de hora a hora), ao restaurar uma cópia e ao atualizar o programa. Se os dados forem alterados fora do programa, a empresa fica só de leitura até haver um relato técnico do produtor (DL 79/2020, art. 9.º).</p>
      <div class="toolbar"><button class="ro-ok" id="integ-check">Verificar agora</button></div>`}
    ${integ.history.length ? `<h3>Histórico</h3><div class="table-wrap"><table><thead><tr><th>Detetado</th><th>Relato</th><th>Conclusões</th><th>Desbloqueado</th></tr></thead><tbody>
      ${integ.history.map((h) => `<tr><td>${fmtDate(h.detected_at.slice(0, 10))}</td><td>${esc(h.producer_ref || '')}${h.producer_file_name ? `<br><a class="small" href="${api.href('integrity.file', { id: h.id })}">${esc(h.producer_file_name)}</a>` : ''}</td>
        <td class="small">${esc(h.producer_text || '')}</td><td>${fmtDate(h.resolved_at.slice(0, 10))} ${esc(h.resolved_by || '')}</td></tr>`).join('')}</tbody></table></div>` : ''}`;
  el.querySelector('#integ-check')?.addEventListener('click', async () => {
    try { const r = await api.post('integrity.check'); toast(r.ok ? 'Os dados conferem.' : 'A verificação encontrou falhas: a empresa ficou bloqueada.', r.ok ? 'good' : 'bad'); reload(); } catch (err) { toast(err, 'bad'); }
  });
  el.querySelector('#integ-report')?.addEventListener('click', async () => {
    try { await api.downloadPost('integrity.report', {}, 'relatorio-integridade.json'); toast('Relatório descarregado. Envie-o à IDEIA.', 'good'); reload(); } catch (err) { toast(err, 'bad'); }
  });
  el.querySelector('#integ-resolve')?.addEventListener('click', async () => {
    const f = formData(el.querySelector('#integ-form'));
    const file = el.querySelector('#integ-file').files[0];
    if (!await confirmDialog('Desbloquear a empresa?', 'As falhas descritas ficam aceites com base no relato técnico. Uma falha nova volta a bloquear.', 'Desbloquear')) return;
    try {
      const r = file ? await api.upload('integrity.resolve', file, f) : await api.post('integrity.resolve', f);
      toast(r.locked ? 'Relato registado, mas há falhas novas: a empresa continua bloqueada.' : 'Empresa desbloqueada.', r.locked ? 'bad' : 'good');
      await refreshInfo();
      reload();
    } catch (err) { toast(err, 'bad'); }
  });
}

async function company({ view, query = {} }) {
  setCrumbs('Empresa e cópias');
  const info = await refreshInfo();
  const [integ, series, fp] = await Promise.all([api.get('integrity.status'), api.get('sales.series'), api.get('fiscal.params')]);
  const salesChain = integ.sales;
  view.innerHTML = `
    <div class="page-head"><div><h1>Empresa e cópias</h1>${info.path ? `<p class="muted">Ficheiro: <span class="mono">${esc(info.path)}</span></p>` : ''}</div></div>
    ${integ.incident ? '<div class="card" id="integrity"></div>' : ''}
    <div class="grid cols-2">
      <div class="card"><h2>Dados da empresa</h2><div class="form" id="f">
        <label class="wide">Nome<input name="name" value="${esc(info.name || '')}"></label>
        <label>NIF<input name="nif" class="mono" maxlength="9" value="${esc(info.nif || '')}"></label>
        <div><span class="small muted">Regime fiscal</span><div><b>${esc(info.regime_info?.name || '')}</b>${info.regime_info?.category ? ` · ${esc(info.regime_info.categories[info.regime_info.category])}` : ''}${info.regime_info?.since ? ` <span class="small muted">desde ${fmtDate(info.regime_info.since)}</span>` : ''}</div>
          <button type="button" class="link-btn" id="regime-btn" data-admin>Mudar de regime</button>${(info.regime_info?.history || []).some((h) => h.regime === 'rempe') ? ` · <a class="small" href="#/${cpath('teu')}">TEU e dados do REMPE</a>` : ''}</div>
        <label class="wide">Morada<input name="address" value="${esc(info.address || '')}"></label>
        <label>Cidade<input name="city" value="${esc(info.city || '')}"></label>
        <label>Repartição de finanças<select name="tax_office"><option value="">Escolha…</option>${Object.entries(info.tax_offices || {}).sort((a, b) => a[1].localeCompare(b[1], 'pt')).map(([c, n]) => `<option value="${c}" ${info.tax_office === c ? 'selected' : ''}>${esc(n)} (${c})</option>`).join('')}</select><span class="small muted">Código da repartição na DPR (Pessoal → DPR).</span></label>
        <label>Telefone<input name="phone" value="${esc(info.phone || '')}"></label>
        <label>Email<input name="email" type="email" value="${esc(info.email || '')}"></label>
        <label class="wide">IBAN / NIB (aparece nas faturas)<input name="bank" value="${esc(info.bank || '')}"></label>
        <label class="wide">Rodapé dos documentos de venda<input name="sales_footer" value="${esc(info.sales_footer || '')}" placeholder="Ex.: horário, condições de venda, site"><span class="small muted">Texto livre. Os dados legais (capital, matrícula, conservatória) saem sozinhos, a partir de "Dados legais" abaixo.</span></label>
        <h3 class="wide" style="margin:8px 0 0">Dados legais <span class="small muted">obrigatórios em faturas, cartas, recibos e emails</span></h3>
        ${legalFields(info)}
        ${[['cash_account_default', 'Conta de caixa por omissão (numerário)', info.cash_defaults?.cash], ['bank_account_default', 'Conta bancária por omissão (transferências, cartões, cheques)', info.cash_defaults?.bank]].map(([n, l, v]) => {
          const ok = (info.cash_accounts || []).some((a) => a.code === v);
          return `<label>${l}<select name="${n}">${ok ? '' : `<option value="" selected>Escolha (${esc(v || '')} não é de movimento)</option>`}${(info.cash_accounts || []).map((a) => `<option value="${esc(a.code)}" ${a.code === v ? 'selected' : ''}>${esc(a.code)} · ${esc(a.name)}</option>`).join('')}</select><span class="small muted">Proposta nos recebimentos e pagamentos; pode escolher outra em cada documento.</span></label>`;
        }).join('')}</div>
        <div class="toolbar mt-12"><button class="primary" id="save" data-admin>Guardar</button></div>
        <h3 class="mt-16">Logótipo nas faturas</h3>
        <div class="toolbar">${info.logo ? `<img src="${esc(info.logo)}" alt="Logótipo atual" style="max-height:48px;max-width:160px;border:1px solid var(--border);border-radius:6px;padding:4px;background:#fff">` : '<span class="muted small">Sem logótipo.</span>'}
          <label class="btn">Escolher imagem<input type="file" id="logo" accept="image/png,image/jpeg,image/webp" hidden></label>
          ${info.logo ? '<button id="logo-rm" data-admin>Retirar</button>' : ''}<span class="muted small">PNG ou JPG, até 300 KB</span></div></div>
      <div class="card"><h2>Parâmetros fiscais</h2>
        <p class="small muted">Taxas legais e contas usadas nos lançamentos automáticos (retenções, câmbio, salários, IRPC). As taxas ficam em branco até as confirmar: a aplicação só as grava quando carrega em "Guardar parâmetros".</p>
        <div class="toolbar"><button id="fp-fill" data-admin title="Preenche os campos em branco com os valores publicados; reveja e guarde">Preencher com os valores publicados</button></div>
        <p class="small muted" id="fp-source" hidden></p>
        <div class="form" id="fp">${Object.entries(fp).filter(([k]) => !/^(teu_|acc_teu)/.test(k) || (info.regime_info?.history || []).some((h) => h.regime === 'rempe')).map(([k, p]) => {
          if (p.type === 'rate') return `<label>${esc(p.label)} (%)<input name="${k}" class="num" inputmode="decimal" value="${p.value !== null ? String(p.value / 100).replace('.', ',') : ''}" placeholder="por definir"></label>`;
          if (p.type === 'money') return `<label>${esc(p.label)}<input name="${k}" class="num" inputmode="decimal" value="${p.value !== null ? money(p.value) : ''}" placeholder="por definir"></label>`;
          if (p.type === 'count') return `<label>${esc(p.label)}<input name="${k}" class="num" inputmode="numeric" value="${p.value !== null ? p.value : ''}" placeholder="por definir"></label>`;
          if (p.type === 'table') return irpsTableEditor(k, p);
          return `<label>${esc(p.label)}<input name="${k}" class="mono" value="${esc(p.value || '')}" placeholder="${esc(p.default || '')}"></label>`;
        }).join('')}
          <label>Em vigor a partir de<input name="valid_from" type="date"><span class="small muted">Para uma mudança da lei (ex.: nova taxa a 1 de janeiro). Em branco: corrige os valores em vigor hoje. Os documentos e salários de cada período usam a taxa em vigor nessa data.</span></label></div>
        <div class="toolbar mt-12"><button class="primary" id="fp-save" data-admin>Guardar parâmetros</button></div></div>
      <div class="card"><h2>Cópias de segurança e mudança de computador</h2>
        <p class="muted">A cópia é um ficheiro <span class="mono">.ideia</span> completo e verificado. Para usar noutro computador (PC ou Mac), instale a aplicação, vá a Empresas → "Abrir cópia" e escolha o ficheiro.</p>
        <div class="toolbar"><a class="btn primary" href="${api.href('backup.download')}">Descarregar cópia (.ideia)</a><button id="backup-enc">Descarregar cópia encriptada</button><button id="backup">Guardar cópia na pasta de cópias</button></div>
        <p class="small muted mt-6">Use a cópia encriptada quando a cópia sai do escritório (email, nuvem, disco externo): só abre com a palavra-passe que escolher.</p>
        <div class="alert info small mt-12">Não trabalhe com o ficheiro dentro de pastas sincronizadas (Google Drive, OneDrive, Dropbox): guarde lá apenas as cópias.</div>
      </div>
    </div>
    ${integ.incident ? '' : '<div class="card" id="integrity"></div>'}
    <div class="card" id="fiscal-rules"></div>
    <div class="card" id="external-backup"></div>
    <div class="card" id="access"></div>
    <div class="card" id="bugs"></div>
    <div class="card"><h2>Numeração dos documentos de venda</h2>
      <p class="muted small">Cada tipo de documento tem a sua numeração, que recomeça em cada ano (série). Os números são atribuídos na emissão, por ordem, sem saltos.</p>
      ${series.length ? `<div class="table-wrap"><table><thead><tr><th>Documento</th><th>Série</th><th class="num">Último número</th><th>Última data</th></tr></thead><tbody>
        ${series.map((s) => `<tr><td>${esc(s.name)} (${esc(s.type)})</td><td>${esc(s.series)}</td><td class="num">${s.last_number}</td><td>${esc(s.last_date || '')}</td></tr>`).join('')}</tbody></table></div>` : '<p class="muted">Ainda não foi emitido nenhum documento de venda.</p>'}
      ${salesChain.documents ? (salesChain.ok ? `<div class="alert good small">Numeração e assinaturas dos ${salesChain.documents} documentos emitidos estão corretas.</div>` : `<div class="alert bad small">${salesChain.errors.map(esc).join('<br>')}</div>`) : ''}
    </div>
    <div class="card"><h2>Registo de auditoria <span class="muted small">quem fez o quê nesta empresa</span></h2><div id="audit"><div class="loading">A carregar…</div></div></div>`;
  activityPanel(view.querySelector('#audit'), { compact: true }).catch((err) => toast(err, 'bad'));
  integrityCard(view.querySelector('#integrity'), integ, () => company({ view }));
  if (query.integridade) view.querySelector('#integrity').scrollIntoView({ block: 'start' });
  view.querySelector('#save').onclick = async () => {
    try {
      const r = await api.post('company.update', formData(view.querySelector('#f')));
      resetSalesMeta(); resetPurchasesMeta();
      toast(r.warnings?.length ? `Dados guardados. Atenção: ${r.warnings.join(' ')}` : 'Dados guardados.', r.warnings?.length ? '' : 'good');
      await refreshInfo();
      company({ view });
    } catch (err) { toast(err, 'bad'); }
  };
  view.querySelector('#regime-btn').onclick = () => regimeDialog(info.regime_info, () => company({ view }));
  view.querySelector('#fp-save').onclick = async () => {
    try { await api.post('fiscal.save', fiscalFormData(view.querySelector('#fp'))); toast('Parâmetros fiscais guardados.', 'good'); company({ view }); } catch (err) { toast(err, 'bad'); }
  };
  view.querySelector('#fp-fill').onclick = async () => {
    const pub = await api.get('fiscal.published');
    fillPublished(view.querySelector('#fp'), pub);
    const src = view.querySelector('#fp-source');
    src.hidden = false;
    src.textContent = `Valores preenchidos (ainda não gravados): ${pub.source}`;
    toast('Reveja os valores e carregue em "Guardar parâmetros".');
  };
  fiscalRulesCard(view.querySelector('#fiscal-rules'), () => company({ view }));
  externalBackupCard(view.querySelector('#external-backup'));
  accessCard(view.querySelector('#access'), () => company({ view }));
  bugsCard(view.querySelector('#bugs'));
  view.querySelector('#logo').onchange = async (e) => {
    const f = e.target.files[0];
    if (!f) return;
    try { await api.upload('company.logo', f); toast('Logótipo guardado.', 'good'); company({ view }); } catch (err) { toast(err, 'bad'); }
  };
  view.querySelector('#logo-rm')?.addEventListener('click', async () => { await api.post('company.logo', { remove: true }); toast('Logótipo retirado.'); company({ view }); });
  view.querySelector('#backup-enc').onclick = encryptedBackupDialog;
  view.querySelector('#backup').onclick = async () => {
    try { const r = await api.post('backup.create'); toast('Cópia guardada em ' + r.file, 'good'); } catch (err) { toast(err, 'bad'); }
  };
}

/**
 * Segundo destino das cópias (pen, disco externo, pasta da nuvem): a cópia automática diária vai também para lá.
 * As cópias são da responsabilidade do cliente (termos de utilização): aqui vê-se quando foi a última fora deste computador.
 */
export async function externalBackupCard(box) {
  let st;
  try { st = await api.get('backup.external_status'); } catch (err) { box.innerHTML = `<div class="alert bad">${esc(err.message)}</div>`; return; }
  const lvl = { ok: 'good', aviso: 'warn', alerta: 'bad', nunca: 'warn' }[st.level];
  const when = st.last ? `${st.last.ts.slice(8, 10)}/${st.last.ts.slice(5, 7)}/${st.last.ts.slice(0, 4)}${st.days ? ` (há ${st.days} dia${st.days === 1 ? '' : 's'})` : ' (hoje)'}${st.last.how ? ` · ${esc(st.last.how)}` : ''}` : 'nunca';
  box.innerHTML = `<h2>Cópias fora deste computador</h2>
    <p class="muted">Se o computador avariar ou for roubado, as cópias guardadas nele perdem-se com ele. Escolha uma pasta noutro disco: uma pen, um disco externo ou a pasta do OneDrive/Google Drive.
      A cópia automática diária de cada empresa passa a ir também para lá (ficam as últimas 14).</p>
    <div class="alert ${lvl}">Última cópia fora deste computador: <b>${when}</b>.${st.level === 'alerta' || st.level === 'nunca' ? ' Faça uma agora: as cópias são da sua responsabilidade.' : ''}</div>
    ${st.server ? '<p class="small muted">Nesta instalação em servidor, a pasta indicada é do servidor (por exemplo, um segundo disco ou uma pasta sincronizada com outro local).</p>' : ''}
    <form class="toolbar" id="ext-form" style="margin-top:8px">
      <label style="flex:1;min-width:260px">Pasta para as cópias <input id="ext-dir" class="mono" value="${esc(st.dir || '')}" placeholder="Ex.: D:\\Cópias IDEIA ou /Volumes/PEN/IDEIA" data-admin></label>
      <button type="submit" data-admin>Guardar pasta</button>
      ${st.configured ? '<button type="button" id="ext-remove" data-admin>Deixar de usar</button>' : ''}
    </form>
    ${st.configured && !st.reachable ? '<div class="alert warn small">A pasta não está disponível neste momento (a pen ou o disco estão desligados?). As cópias automáticas continuam na pasta de dados.</div>' : ''}
    ${st.configured ? '<div class="toolbar mt-8"><button type="button" class="primary" id="ext-now">Copiar todas as empresas agora</button></div>' : ''}`;
  const reload = () => externalBackupCard(box);
  box.querySelector('#ext-form').onsubmit = async (e) => {
    e.preventDefault();
    try { await api.post('backup.external_save', { dir: box.querySelector('#ext-dir').value }); toast('Pasta guardada.', 'good'); reload(); } catch (err) { toast(err, 'bad'); }
  };
  box.querySelector('#ext-remove')?.addEventListener('click', async () => {
    try { await api.post('backup.external_save', { dir: '' }); toast('As cópias deixam de ir para essa pasta.'); reload(); } catch (err) { toast(err, 'bad'); }
  });
  box.querySelector('#ext-now')?.addEventListener('click', async (e) => {
    e.target.disabled = true;
    e.target.textContent = 'A copiar…';
    try { const r = await api.post('backup.external_now'); toast(`Copiadas ${r.copied.length} empresa(s) para ${r.dir}.`, 'good'); reload(); } catch (err) { toast(err, 'bad'); e.target.disabled = false; e.target.textContent = 'Copiar todas as empresas agora'; }
  });
}

/** Inventário periódico: compras (31) → inventário (32/33) → custo das mercadorias vendidas (611/612). */
async function inventoryCard(box, fy, date = '') {
  if (!fy) { box.remove(); return; }
  const y = Number(fy.year);
  let st;
  try { st = await api.get('inventory.status', { year: y, date }); } catch (err) { window.IdeiaBug?.notify(err); box.innerHTML = `<div class="alert bad">${esc(err.message)}</div>`; return; }
  const kinds = Object.values(st.kinds).filter((k) => k.purchases || k.stock || k.cost_ytd);
  const open = fy.status === 'aberto';
  const last = st.postings[st.postings.length - 1];
  box.innerHTML = `<h2>Inventário e custo das mercadorias vendidas · ${y}</h2>
    <p class="muted">As faturas de fornecedor de mercadorias e matérias ficam na conta 31 (Compras). Para a margem bruta e a demonstração dos resultados ficarem certas, conte o inventário e lance o apuramento: as compras passam para o inventário (32/33) e o que foi vendido ou consumido passa para gasto (611/612), com a fórmula <b>inventário inicial + compras − inventário final</b>. Pode fazê-lo todos os meses ou só no fim do ano; é obrigatório antes de fechar o exercício.</p>
    ${kinds.length ? `${open ? `<div class="form" style="max-width:320px"><label>Data da contagem<input type="date" name="date" value="${esc(st.date)}" min="${esc(fy.start_date)}" max="${esc(fy.end_date)}"></label></div>` : ''}
      <div class="table-wrap" tabindex="0" role="region" aria-label="Apuramento do CMVMC"><table><thead><tr><th>Natureza</th><th class="num">Inventário na contabilidade</th><th class="num">Compras por passar ao inventário</th>${open ? '<th class="num">Inventário final contado</th><th class="num">Custo a lançar</th>' : ''}<th class="num">Custo já lançado no ano</th></tr></thead><tbody>
      ${kinds.map((k) => `<tr data-k="${k.key}" data-stock="${k.stock}" data-purchases="${k.purchases}"><td>${esc(k.label)}<div class="small muted mono">${k.accounts.purchases} → ${k.accounts.stock} → ${k.accounts.cost}</div></td>
        <td class="num">${money(k.stock)}</td><td class="num">${money(k.purchases)}</td>
        ${open ? `<td class="num"><input name="final_${k.key}" class="num" inputmode="decimal" aria-label="Inventário final de ${esc(k.label)}" placeholder="0,00" style="max-width:140px"></td><td class="num cost"><span class="muted">—</span></td>` : ''}
        <td class="num">${money(k.cost_ytd)}</td></tr>`).join('')}</tbody></table></div>
      ${open ? `<div class="toolbar mt-10"><button class="primary" id="inv-post" data-admin>Lançar apuramento</button><span class="small muted">Indique o valor contado de cada natureza (vazio = nada em armazém). Lançamento validado no diário de operações diversas, com a data da contagem.</span></div>` : ''}`
      : '<p class="empty">Sem compras de mercadorias ou matérias (contas 311 e 312) neste exercício. Se só presta serviços, não precisa de fazer nada aqui.</p>'}
    ${st.postings.length ? `<h3 style="margin-top:14px">Apuramentos de ${y}</h3><table><tbody>${st.postings.map((p) => `<tr><td>${fmtDate(p.date)}</td><td><a href="#/${cpath('lancamento/' + p.id)}">${esc(p.journal)} / ${p.number}</a></td><td class="num">custo ${money(p.cost_cents)}</td>
      <td class="num">${open && p === last ? `<button data-admin data-inv-undo="${p.id}">Anular</button>` : ''}</td></tr>`).join('')}</tbody></table>` : ''}`;
  box.querySelector('[name=date]')?.addEventListener('change', (e) => inventoryCard(box, fy, e.target.value));
  const recalc = () => box.querySelectorAll('tr[data-k]').forEach((tr) => {
    const v = tr.querySelector('input')?.value || '';
    const c = v ? toCents(v) : 0;
    const cell = tr.querySelector('.cost');
    if (!cell) return;
    if (!v) { cell.innerHTML = '<span class="muted">—</span>'; return; }
    const cost = Number(tr.dataset.stock) + Number(tr.dataset.purchases) - c;
    cell.innerHTML = Number.isNaN(c) ? '<span class="neg">valor inválido</span>' : `<span class="${cost < 0 ? 'neg' : ''}">${money(cost)}</span>`;
  });
  box.querySelectorAll('tr[data-k] input').forEach((i) => i.addEventListener('input', recalc));
  box.querySelector('#inv-post')?.addEventListener('click', async () => {
    const body = { year: y, date: box.querySelector('[name=date]').value };
    box.querySelectorAll('tr[data-k] input').forEach((i) => { body[i.name] = i.value; });
    try {
      const p = await api.get('inventory.preview', body);
      if (!(await confirmDialog('Lançar apuramento do CMVMC', `Em ${fmtDate(p.date)}: ${p.rows.map((r) => `${r.label.toLowerCase()} — custo ${money(r.cost)} (inventário final ${money(r.final)})`).join('; ')}.`, 'Lançar'))) return;
      await api.post('inventory.post', body);
      toast('Apuramento lançado.', 'good');
      await refreshInfo();
      inventoryCard(box, fy);
    } catch (err) { toast(err, 'bad'); }
  });
  box.querySelector('[data-inv-undo]')?.addEventListener('click', async (e) => {
    if (!(await confirmDialog('Anular o apuramento?', 'O lançamento é estornado e as compras voltam a ficar por passar ao inventário.', 'Anular'))) return;
    try { await api.post('inventory.unpost', { year: y, entry: e.target.dataset.invUndo }); toast('Apuramento anulado.'); inventoryCard(box, fy); } catch (err) { toast(err, 'bad'); }
  });
}


/** Cópia encriptada (AES-256): a palavra-passe vai no corpo do pedido (POST), nunca no endereço. */
function encryptedBackupDialog() {
  modal({
    title: 'Descarregar cópia encriptada',
    body: `<p class="muted">A cópia fica protegida com a palavra-passe que escolher (AES-256). Guarde-a num local seguro: <b>sem a palavra-passe, a cópia não pode ser aberta por ninguém, nem pela IDEIA</b>.</p>
      <div class="form"><label class="wide">Palavra-passe (mínimo 8 caracteres)<input type="password" name="password" autocomplete="new-password" minlength="8"></label>
      <label class="wide">Repita a palavra-passe<input type="password" name="password2" autocomplete="new-password"></label></div>`,
    actions: [
      { label: 'Cancelar' },
      { label: 'Descarregar', primary: true, onClick: async (el) => {
        const pw = el.querySelector('[name=password]').value;
        if (pw.length < 8) throw Object.assign(new Error('A palavra-passe deve ter pelo menos 8 caracteres.'), { user: true }); // aviso ao utilizador, não é erro da aplicação
        if (pw !== el.querySelector('[name=password2]').value) throw Object.assign(new Error('As duas palavras-passe não são iguais.'), { user: true }); // aviso ao utilizador, não é erro da aplicação
        const name = await api.downloadPost('backup.encrypted', { password: pw }, 'copia-encriptada.ideia');
        toast('Cópia encriptada descarregada: ' + name, 'good');
      } },
    ],
  });
}

/** Estimativa do IRPC do exercício (antes do fecho): RAI ± acréscimos/deduções × taxa dos Parâmetros fiscais. */
async function irpcCard(box, fy, q = {}) {
  const y = state.year;
  let p;
  try { p = await api.get('irpc.preview', { year: y, ...q }); } catch (err) { window.IdeiaBug?.notify(err); box.innerHTML = `<div class="alert bad">${esc(err.message)}</div>`; return; }
  const open = fy && fy.status === 'aberto';
  if (p.rempe) {
    box.innerHTML = `<h2>Estimativa de IRPC · ${y}</h2><p class="muted">Em ${y} a empresa está no REMPE: não há IRPC. O Tributo Especial Unificado substitui o IRPC, o IVA e o INPS da entidade (art. 24.º da Lei n.º 70/VIII/2014).</p>`;
    return;
  }
  box.innerHTML = `<h2>Estimativa de IRPC · ${y}</h2>
    <p class="small muted">Resultado antes de impostos, mais acréscimos e menos deduções fiscais que indicar, multiplicado pela taxa definida em Parâmetros fiscais. Não calcula derrama, tributações autónomas, benefícios nem reporte de prejuízos: confirme com o contabilista.</p>
    ${p.posted ? `<div class="alert good">Estimativa lançada: <a href="#/${cpath('lancamento/' + p.posted.id)}">${esc(p.posted.journal)}/${p.posted.number}</a>. Para a refazer, estorne esse lançamento.</div>` : ''}
    ${p.rate_bp === null ? `<div class="alert warn">Defina a taxa de IRPC em <a href="#/${cpath('empresa')}">Empresa e cópias → Parâmetros fiscais</a>.</div>` : ''}
    <div class="form" id="irpc-f">
      <label>Acréscimos (gastos não aceites)<input name="additions" class="num" inputmode="decimal" value="${p.additions ? money(p.additions) : ''}"></label>
      <label>Deduções<input name="deductions" class="num" inputmode="decimal" value="${p.deductions ? money(p.deductions) : ''}"></label></div>
    <table class="sales-totals mt-8"><tbody>
      <tr><td>Resultado antes de impostos</td><td class="num">${money(p.rai)}</td></tr>
      <tr><td>Matéria coletável estimada</td><td class="num">${money(p.base)}</td></tr>
      <tr><td>Taxa</td><td class="num">${p.rate_bp === null ? '—' : (p.rate_bp / 100).toLocaleString('pt-PT') + '%'}</td></tr>
      <tr class="grand"><td>IRPC estimado</td><td class="num">${p.tax === null ? '—' : money(p.tax)}</td></tr>
      <tr><td>Retenções e pagamentos por conta (conta ${esc(p.account)})</td><td class="num">${money(p.prepaid)}</td></tr>
      ${p.to_pay === null ? '' : `<tr><td>${p.to_pay >= 0 ? 'A pagar (estimativa)' : 'A recuperar (estimativa)'}</td><td class="num">${money(Math.abs(p.to_pay))}</td></tr>`}</tbody></table>
    <div class="toolbar mt-8"><button id="irpc-calc">Recalcular</button>${open && !p.posted && p.rate_bp !== null ? '<button class="primary" id="irpc-post" data-admin>Lançar estimativa a 31/12</button>' : ''}</div>`;
  const vals = () => formData(box.querySelector('#irpc-f'));
  box.querySelector('#irpc-calc').onclick = () => irpcCard(box, fy, vals());
  box.querySelector('#irpc-post')?.addEventListener('click', async () => {
    if (!(await confirmDialog('Lançar estimativa de IRPC', `É lançado a 31/12/${y}: débito 812 e crédito ${p.account} pelo imposto estimado.`, 'Lançar'))) return;
    try { await api.post('irpc.post', { year: y, ...vals() }); toast('Estimativa de IRPC lançada.', 'good'); irpcCard(box, fy); } catch (err) { toast(err, 'bad'); }
  });
}

// ---------------------------------------------------------------- envio de erros (IdeiaBugCatcher)
const BUG_ORIGIN = { php: 'servidor', browser: 'ecrã' };
async function bugsCard(box) {
  let st;
  try { st = await api.get('bugs.status'); } catch (err) { box.innerHTML = `<h2>Envio de erros</h2><div class="alert bad">${esc(err.message)}</div>`; return; }
  const admin = (state.auth?.role || 'admin') === 'admin';
  box.innerHTML = `<h2>Envio de erros <span class="badge ${st.enabled ? 'good' : ''}">${st.enabled ? 'Ligado' : 'Desligado'}</span></h2>
    <p class="muted small">Quando algo corre mal na aplicação, o erro técnico fica guardado neste computador e é enviado à equipa do IDEIA quando houver internet, para ser corrigido.
      Não são enviados dados da contabilidade: nem nomes, NIF, montantes ou documentos. Só a descrição técnica do erro (números e textos ocultados), o ecrã onde aconteceu e a versão.
      Sem internet a aplicação funciona normalmente.</p>
    ${st.forced_off ? '<div class="alert info small">Desligado em config.php (bugcatcher_enabled).</div>' : ''}
    ${st.enabled && !st.configured ? '<div class="alert info small">Esta cópia da aplicação não tem chave de envio: os erros ficam só guardados neste computador.</div>' : ''}
    <p class="small">${st.pending ? `<b>${st.pending}</b> erro(s) por enviar.` : 'Nenhum erro por enviar.'}${st.last_sent ? ` Último envio: ${esc(st.last_sent)}.` : ''}${st.last_error ? ` <span class="muted">${esc(st.last_error)}</span>` : ''}</p>
    ${st.recent.length ? `<details><summary class="small">Ver o que vai ser enviado</summary><div class="table-wrap"><table><thead><tr><th>Quando</th><th>Origem</th><th>Erro</th><th>Onde</th></tr></thead><tbody>
      ${st.recent.map((e) => `<tr><td class="small">${esc(fmtDate((e.occurred_at || '').slice(0, 10)))}</td><td class="small">${esc(BUG_ORIGIN[e.origin] || e.origin)}</td><td class="small"><b>${esc(e.class)}</b> ${esc(e.message)}</td><td class="small mono">${esc(e.context || '')}</td></tr>`).join('')}</tbody></table></div></details>` : ''}
    ${admin && !st.forced_off ? `<div class="toolbar mt-10">
      <button id="bugs-toggle" class="${st.enabled ? '' : 'primary'}">${st.enabled ? 'Desligar o envio de erros' : 'Ligar o envio de erros'}</button>
      ${st.enabled && st.configured ? `<button id="bugs-send">Enviar agora</button><button id="bugs-test">Enviar um erro de teste</button>` : ''}</div>` : ''}`;
  const t = box.querySelector('#bugs-toggle');
  if (t) t.onclick = async () => {
    if (st.enabled && !(await confirmDialog('Desligar o envio de erros', 'Os erros por enviar são apagados e deixam de ser guardados neste computador.', 'Desligar'))) return;
    try { await api.post('bugs.save', { enabled: !st.enabled }); toast(st.enabled ? 'Envio de erros desligado.' : 'Envio de erros ligado.', 'good'); bugsCard(box); } catch (err) { toast(err, 'bad'); }
  };
  const send = async (action) => {
    try { const r = await api.post(action); toast(r.message, r.sent ? 'good' : ''); bugsCard(box); } catch (err) { toast(err, 'bad'); }
  };
  box.querySelector('#bugs-send')?.addEventListener('click', () => send('bugs.flush'));
  box.querySelector('#bugs-test')?.addEventListener('click', () => send('bugs.test'));
}

/** Valor de uma regra fiscal em texto (taxa, valor em CVE ou tabela de IRPS resumida). */
function ruleValue(r) {
  if (r.value === null || r.value === undefined) return '—';
  if (r.type === 'rate') return String(r.value / 100).replace('.', ',') + '%';
  if (r.type === 'money') return money(r.value) + ' CVE';
  if (r.type === 'count') return String(r.value);
  if (r.type === 'table') return (r.value.brackets || []).map((b) => `${String(b.rate_bp / 100).replace('.', ',')}%${b.upto_cents === null ? '' : ' até ' + money(b.upto_cents)}`).join(' · ');
  return String(r.value);
}

/**
 * Regras fiscais com data de vigência: novas regras publicadas pela IDEIA por confirmar (o programa nunca as aplica
 * sozinho) e o histórico de cada taxa (de/até), com a origem.
 */
async function fiscalRulesCard(box, reload) {
  if (!box) return;
  let data;
  try { data = await api.get('fiscal.rules'); } catch (err) { box.innerHTML = `<div class="alert bad">${esc(err.message || err)}</div>`; return; }
  const origin = (o) => (o || '').startsWith('pacote:') ? 'publicada pela IDEIA, confirmada' : 'introduzida na empresa';
  box.innerHTML = `<h2>Regras fiscais por data <span class="muted small">histórico das taxas legais</span></h2>
    ${data.pending.length ? `<div class="alert warn"><b>${data.pending.length} regra(s) nova(s) publicada(s) por confirmar.</b> Confirme depois de verificar a fonte; ignore se não se aplicar a esta empresa.</div>
      <div class="table-wrap"><table><thead><tr><th>Parâmetro</th><th>A partir de</th><th>Valor atual nessa data</th><th>Novo valor</th><th>Fonte</th><th><span class="sr-only">Ações</span></th></tr></thead><tbody>
      ${data.pending.map((r) => `<tr><td>${esc(r.label)}</td><td>${fmtDate(r.valid_from)}</td><td>${esc(ruleValue({ ...r, value: r.current }))}</td><td><b>${esc(ruleValue(r))}</b></td><td class="small">${esc(r.source || r.pack_title)}</td>
        <td class="nowrap"><button class="primary" data-admin data-accept="${esc(r.id)}">Confirmar</button> <button data-admin data-ignore="${esc(r.id)}">Ignorar</button></td></tr>`).join('')}</tbody></table></div>` : ''}
    ${data.rules.length ? `<div class="table-wrap"><table><thead><tr><th>Parâmetro</th><th>De</th><th>Até</th><th>Valor</th><th>Origem</th><th><span class="sr-only">Ações</span></th></tr></thead><tbody>
      ${data.rules.map((r) => `<tr><td>${esc(r.label)}</td><td>${r.valid_from ? fmtDate(r.valid_from) : 'sempre'}</td><td>${r.valid_to ? fmtDate(r.valid_to) : '—'}</td><td>${esc(ruleValue(r))}</td>
        <td class="small muted" title="${esc(r.source || '')}">${esc(origin(r.origin))}${r.created_by ? ' · ' + esc(r.created_by) : ''}</td>
        <td><button data-admin data-del="${r.id}" title="Apagar: a regra anterior passa a valer também neste período">Apagar</button></td></tr>`).join('')}</tbody></table></div>`
      : '<p class="muted">Ainda não há taxas gravadas. Preencha os Parâmetros fiscais acima.</p>'}`;
  const decide = async (id, accept) => {
    try { await api.post('fiscal.rule_decide', { id, accept: accept ? 1 : 0 }); toast(accept ? 'Regra confirmada.' : 'Regra ignorada.', 'good'); reload(); } catch (err) { toast(err, 'bad'); }
  };
  box.querySelectorAll('[data-accept]').forEach((b) => { b.onclick = () => decide(b.dataset.accept, true); });
  box.querySelectorAll('[data-ignore]').forEach((b) => { b.onclick = () => decide(b.dataset.ignore, false); });
  box.querySelectorAll('[data-del]').forEach((b) => {
    b.onclick = async () => {
      if (!(await confirmDialog('Apagar esta regra?', 'A regra anterior passa a valer também neste período. Os salários já processados não mudam.', 'Apagar'))) return;
      try { await api.post('fiscal.rule_delete', { id: Number(b.dataset.del) }); toast('Regra apagada.'); reload(); } catch (err) { toast(err, 'bad'); }
    };
  });
}



/** Mudar de regime fiscal a partir de uma data (v0.17): contabilidade organizada ou REMPE. */
function regimeDialog(ri, done) {
  const hist = ri.history || [];
  const exclusions = [
    'capital do Estado ou de outras entidades públicas',
    'capital de empresas que não são micro ou pequenas empresas, ou participação no capital dessas empresas',
    'filial ou sucursal de empresa com sede no estrangeiro',
    'atividade financeira, bancária ou parabancária',
    'sócio com mais de 10% de outra empresa fora do REMPE, ou administrador de outra empresa com fins lucrativos',
    'cooperativa, ou empresa licenciada no Centro Internacional de Negócios',
  ];
  const { el } = modal({
    title: 'Regime fiscal',
    body: `<p class="small muted">Os documentos, salários e apuramentos de cada data usam o regime em vigor nessa data. Mudar de regime não altera nada do que já foi feito.</p>
      ${hist.length ? `<table class="small"><thead><tr><th>Desde</th><th>Regime</th></tr></thead><tbody>${hist.map((h) => `<tr><td>${h.since ? fmtDate(h.since) : 'o início'}</td><td>${esc(h.name)}${h.category ? ' · ' + esc(ri.categories[h.category]) : ''}</td></tr>`).join('')}</tbody></table>` : ''}
      <div class="form mt-10">
        <label>Novo regime<select name="regime">${Object.entries(ri.names).map(([k, v]) => `<option value="${k}" ${k !== ri.regime ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></label>
        <label>A partir de<input type="date" name="from" value="${new Date().getFullYear()}-01-01"></label>
        <label class="rempe-only">Categoria<select name="category">${Object.entries(ri.categories).map(([k, v]) => `<option value="${k}" ${k === ri.category ? 'selected' : ''}>${esc(v)}</option>`).join('')}</select></label>
        <div class="wide rempe-only small"><p>No REMPE (Lei n.º 70/VIII/2014) as faturas não levam IVA e indicam "Tributo Especial Unificado", o IVA das compras não é dedutível e os salários não calculam o INPS da entidade. A empresa tem de estar certificada pela Pró-Empresa.</p>
          <p class="muted">Ficam de fora do REMPE (art. 2.º, n.º 2) as empresas com:</p><ul>${exclusions.map((x) => `<li>${esc(x)}</li>`).join('')}</ul>
          <label class="row-center"><input type="checkbox" name="confirm" value="1"> Confirmo que nenhuma destas situações se aplica à empresa</label></div>
        <p class="wide small muted organizada-only">Ao sair do REMPE a empresa fica pelo menos 5 anos em contabilidade organizada (art. 34.º). Reveja os códigos de IVA dos artigos e as taxas de INPS da entidade em Parâmetros fiscais.</p>
      </div>`,
    actions: [
      { label: 'Cancelar' },
      ...(hist.length > 1 ? [{ label: 'Desfazer a última mudança', onClick: async () => {
        if (!(await confirmDialog('Desfazer a última mudança de regime?', 'A empresa volta ao regime anterior a partir dessa data.', 'Desfazer'))) return false;
        await api.post('regime.undo', {}); toast('Mudança desfeita.', 'good'); await refreshInfo(); done();
      } }] : []),
      { label: 'Mudar de regime', primary: true, onClick: async (box) => {
        const f = formData(box);
        if (f.regime === 'rempe' && !f.confirm) throw new Error('Confirme que nenhuma das exclusões do REMPE se aplica à empresa.');
        await api.post('regime.change', f);
        resetSalesMeta(); resetPurchasesMeta();
        toast('Regime alterado.', 'good');
        await refreshInfo();
        done();
      } },
    ],
  });
  const sel = el.querySelector('[name=regime]');
  const show = () => {
    el.querySelectorAll('.rempe-only').forEach((x) => { x.hidden = sel.value !== 'rempe'; });
    el.querySelectorAll('.organizada-only').forEach((x) => { x.hidden = sel.value === 'rempe'; });
  };
  sel.onchange = show;
  show();
}
