// Área de Ajuda (v0.28): índice de todos os temas por área do programa, pesquisa nos textos, primeiros passos, glossário,
// guia do utilizador em PDF, versão instalada e "Comunicar um problema". Abre com ou sem empresa (#/ajuda ou
// #/c/<empresa>/ajuda); os textos são os mesmos do botão "?" de cada ecrã (assets/js/help.js).
import { api } from '../api.js';
import { setCrumbs } from '../main.js';
import { esc, toast, debounce } from '../util.js';
import { HELP, HELP_INDEX, helpGroup, helpScreen, glossary, searchHelp, normText, helpHref } from '../help.js';

const isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);

export async function render({ view, params = [], query = {}, state }) {
  const key = params.map(decodeURIComponent).join('/');
  if (key === 'glossario') return renderGlossary(view);
  if (key === 'contacto') return renderContact(view, state, query);
  if (key === 'imprimir') return renderPrint(view);
  if (key && HELP[key]) return renderTopic(view, key, state);
  return renderIndex(view, query, state, key);
}

const href = (sub = '') => helpHref(sub);
const backLink = () => `<a href="${href()}" class="help-back">← Ajuda</a>`;

/** Ligação para o ecrã de um tema: dentro da empresa aberta, ou só o texto quando não há empresa. */
function screenLink(key, state, label = 'Ir para o ecrã') {
  const s = helpScreen(key);
  if (!s) return '';
  if (s.startsWith('#/')) return `<a class="btn" href="${esc(s)}">${esc(label)}</a>`;
  if (!state.company) return '<span class="small muted">Abra uma empresa para ir para este ecrã.</span>';
  return `<a class="btn" href="#/c/${esc(state.company)}/${esc(s)}">${esc(label)}</a>`;
}

function topicBody(h) {
  return `<p class="help-what">${h.what}</p>
    ${h.steps.length ? `<h2>Como fazer</h2><ol class="help-steps">${h.steps.map((s) => `<li>${s}</li>`).join('')}</ol>` : ''}
    ${h.img ? `<figure class="help-img"><img src="${h.img[0]}" alt="${esc(h.img[1])}" loading="lazy"><figcaption class="small muted">${esc(h.img[1])}</figcaption></figure>` : ''}
    ${h.terms.length ? `<h2>Termos</h2><dl class="help-terms">${h.terms.map(([t, d]) => `<dt>${t}</dt><dd>${d}</dd>`).join('')}</dl>` : ''}`;
}

// ---------------------------------------------------------------- índice e pesquisa
async function renderIndex(view, query, state, unknown) {
  setCrumbs('Ajuda');
  const groups = HELP_INDEX.map((g) => `<section class="card help-group" aria-labelledby="hg-${g.key}">
      <h2 id="hg-${g.key}">${esc(g.label)}</h2>
      <ul>${g.topics.map(([k]) => `<li><a href="${href(k)}">${esc(HELP[k].title)}</a></li>`).join('')}</ul></section>`).join('');
  view.innerHTML = `<div class="page-head"><div><h1>Ajuda</h1>
      <p class="muted">Como usar o programa, explicado passo a passo. Os mesmos textos abrem no botão "?" ao lado do título de cada ecrã.</p></div></div>
    ${unknown ? `<div class="alert info">Não há nenhum tema "${esc(unknown)}". Veja o índice abaixo ou pesquise.</div>` : ''}
    <div class="help-search card">
      <label for="help-q" class="help-search-label">O que procura?</label>
      <input id="help-q" type="search" autocomplete="off" placeholder="Ex.: estorno, IVA, DPR, férias, cópia de segurança" value="${esc(query.q || '')}" aria-describedby="help-q-status">
      <p class="small muted" id="help-q-status" role="status" aria-live="polite"></p>
      <div id="help-results"></div>
    </div>
    <div class="help-quick">
      <a class="card help-tile" href="${href('comecar')}"><b>Primeiros passos</b><span>Abrir o programa, criar a empresa e começar a faturar.</span></a>
      <a class="card help-tile" href="${href('importar/vendus')}"><b>Usa o Vendus?</b><span>Traga a faturação e confira os totais, mês a mês.</span></a>
      <a class="card help-tile" href="${href('glossario')}"><b>Glossário</b><span>Os termos da contabilidade explicados em linguagem corrente.</span></a>
      <a class="card help-tile" href="${href('contacto')}?parte=guia"><b>Guia em PDF</b><span>O guia do utilizador completo, com imagens, para ler ou imprimir.</span></a>
      <a class="card help-tile" href="${href('contacto')}"><b>Comunicar um problema</b><span>Contacto, versão instalada e envio de uma descrição do problema.</span></a>
    </div>
    <div id="help-index" class="help-index">${groups}</div>
    <p class="small muted help-foot">Dica: ${isMac ? '⌘K' : 'Ctrl+K'} pesquisa em todo o programa, incluindo nesta ajuda. F1 abre esta página a partir de qualquer ecrã.
      <a href="${href('imprimir')}">Imprimir a ajuda toda</a></p>`;

  const input = view.querySelector('#help-q');
  const out = view.querySelector('#help-results');
  const status = view.querySelector('#help-q-status');
  const index = view.querySelector('#help-index');
  const run = () => {
    const q = input.value.trim();
    // o endereço guarda a pesquisa (voltar atrás repõe-na), sem criar uma entrada no histórico por cada letra
    const base = location.hash.split('?')[0];
    history.replaceState(null, '', q ? `${base}?q=${encodeURIComponent(q)}` : base);
    if (q.length < 2) { out.innerHTML = ''; status.textContent = q ? 'Escreva pelo menos 2 letras.' : ''; index.hidden = false; return; }
    const r = searchHelp(q);
    index.hidden = r.length > 0;
    status.textContent = r.length ? `${r.length} tema${r.length === 1 ? '' : 's'} encontrado${r.length === 1 ? '' : 's'}.` : `Nada encontrado para "${q}". Experimente outra palavra ou veja o índice.`;
    out.innerHTML = r.length ? `<ul class="help-hits">${r.map((x) => `<li><a href="${href(x.key)}"><b>${mark(x.title, q)}</b></a>
        <span class="small muted">${esc(helpGroup(x.key)?.label || '')}</span><p class="small">${mark(x.snippet, q)}</p></li>`).join('')}</ul>` : '';
  };
  input.addEventListener('input', debounce(run, 120));
  input.addEventListener('keydown', (e) => {
    if (e.key === 'Enter') { const a = out.querySelector('a'); if (a) { e.preventDefault(); location.hash = a.getAttribute('href'); } }
  });
  if (input.value) run();
  input.focus();
}

/** Realça as palavras pesquisadas (ignorando acentos), sem HTML vindo do texto. */
function mark(text, q) {
  const words = normText(q).split(' ').filter((w) => w.length >= 2);
  const t = String(text);
  const flat = t.normalize('NFD');
  const map = [];
  let plain = '';
  for (let i = 0; i < flat.length; i++) {
    if (/[̀-ͯ]/.test(flat[i])) continue;
    map.push(i);
    plain += flat[i].toLowerCase();
  }
  const marks = new Array(plain.length).fill(false);
  for (const w of words) {
    let at = plain.indexOf(w);
    while (at >= 0) { for (let i = at; i < at + w.length; i++) marks[i] = true; at = plain.indexOf(w, at + w.length); }
  }
  let html = '';
  let open = false;
  for (let i = 0; i < plain.length; i++) {
    const chunk = flat.slice(map[i], i + 1 < map.length ? map[i + 1] : flat.length).normalize('NFC');
    if (marks[i] && !open) { html += '<mark>'; open = true; }
    if (!marks[i] && open) { html += '</mark>'; open = false; }
    html += esc(chunk);
  }
  return html + (open ? '</mark>' : '');
}

// ---------------------------------------------------------------- um tema
function renderTopic(view, key, state) {
  const h = HELP[key];
  const g = helpGroup(key);
  setCrumbs('Ajuda', h.title);
  const others = g ? g.topics.filter(([k]) => k !== key) : [];
  view.innerHTML = `<div class="page-head"><div>${backLink()}<h1>${esc(h.title)}</h1>
      ${g ? `<p class="muted">${esc(g.label)}</p>` : ''}</div>
      <div class="toolbar no-print">${screenLink(key, state)}<button type="button" data-print>Imprimir / PDF</button></div></div>
    <article class="card help-topic">${topicBody(h)}</article>
    ${others.length ? `<nav class="card help-related no-print" aria-labelledby="help-rel"><h2 id="help-rel">Outros temas de ${esc(g.label)}</h2>
      <ul>${others.map(([k]) => `<li><a href="${href(k)}">${esc(HELP[k].title)}</a></li>`).join('')}</ul></nav>` : ''}`;
}

// ---------------------------------------------------------------- glossário
function renderGlossary(view) {
  setCrumbs('Ajuda', 'Glossário');
  const all = glossary();
  const letter = (t) => normText(t).charAt(0).toUpperCase();
  const letters = [...new Set(all.map((x) => letter(x.term)))];
  view.innerHTML = `<div class="page-head"><div>${backLink()}<h1>Glossário</h1>
      <p class="muted">${all.length} termos usados no programa, explicados em linguagem corrente. Cada um leva ao tema onde aparece.</p></div>
      <div class="toolbar no-print"><button type="button" data-print>Imprimir / PDF</button></div></div>
    <div class="card help-search no-print"><label for="gl-q" class="help-search-label">Procurar um termo</label>
      <input id="gl-q" type="search" autocomplete="off" placeholder="Ex.: débito, retenção, REMPE"><p class="small muted" id="gl-status" role="status" aria-live="polite"></p>
      <nav class="help-letters" aria-label="Letras">${letters.map((l) => `<a href="#gl-${l}" data-letter="${l}">${l}</a>`).join('')}</nav></div>
    <div class="card help-glossary">${letters.map((l) => `<section data-letter="${l}"><h2 id="gl-${l}">${l}</h2><dl>${all.filter((x) => letter(x.term) === l)
      .map((x) => `<div class="gl-item" data-n="${esc(normText(x.term + ' ' + x.def))}"><dt>${esc(x.term)}</dt><dd>${esc(x.def)} <a class="small" href="${href(x.key)}">${esc(x.title)}</a></dd></div>`).join('')}</dl></section>`).join('')}</div>`;
  // as letras saltam dentro da página (o # do endereço é o do router)
  view.querySelectorAll('.help-letters a').forEach((a) => {
    a.onclick = (e) => { e.preventDefault(); view.querySelector('#gl-' + a.dataset.letter)?.scrollIntoView({ block: 'start' }); };
  });
  const input = view.querySelector('#gl-q');
  const status = view.querySelector('#gl-status');
  input.addEventListener('input', debounce(() => {
    const words = normText(input.value).split(' ').filter(Boolean);
    let n = 0;
    view.querySelectorAll('.gl-item').forEach((it) => { const on = words.every((w) => it.dataset.n.includes(w)); it.hidden = !on; if (on) n++; });
    view.querySelectorAll('.help-glossary section').forEach((s) => { s.hidden = !s.querySelector('.gl-item:not([hidden])'); });
    status.textContent = words.length ? (n ? `${n} termo${n === 1 ? '' : 's'}.` : 'Nenhum termo encontrado.') : '';
  }, 120));
}

// ---------------------------------------------------------------- imprimir tudo
function renderPrint(view) {
  setCrumbs('Ajuda', 'Imprimir');
  view.innerHTML = `<div class="page-head"><div>${backLink()}<h1>Ajuda do IDEIA Contabilidade</h1>
      <p class="muted">Todos os temas, pela ordem do menu. Use "Imprimir" e escolha "Guardar como PDF" para ter uma cópia em ficheiro.</p></div>
      <div class="toolbar no-print"><button type="button" class="primary ro-ok" data-print>Imprimir / PDF</button></div></div>
    ${HELP_INDEX.map((g) => `<section class="help-print-group"><h2 class="help-print-area">${esc(g.label)}</h2>
      ${g.topics.map(([k]) => `<article class="card help-topic"><h3>${esc(HELP[k].title)}</h3>${topicBody(HELP[k]).replace(/<h2>/g, '<h4>').replace(/<\/h2>/g, '</h4>')}</article>`).join('')}</section>`).join('')}`;
}

// ---------------------------------------------------------------- contacto, versão, guia em PDF e comunicar um problema
async function renderContact(view, state, query = {}) {
  setCrumbs('Ajuda', 'Contacto e versão');
  view.innerHTML = `<div class="page-head"><div>${backLink()}<h1>Contacto, guia e versão</h1>
      <p class="muted">Onde encontrar mais ajuda e como nos dizer que algo não funciona.</p></div></div>
    <div class="grid help-contact">
      <section class="card help-report" aria-labelledby="h-problema"><h2 id="h-problema">Comunicar um problema</h2><div id="report-box"><div class="loading">A carregar…</div></div></section>
      <section class="card" id="guia" aria-labelledby="h-guia"><h2 id="h-guia">Guia do utilizador em PDF</h2><div id="guide-box"><div class="loading">A procurar o guia…</div></div></section>
      <section class="card" aria-labelledby="h-versao"><h2 id="h-versao">Versão instalada</h2><div id="version-box"><div class="loading">A carregar…</div></div></section>
      <section class="card" aria-labelledby="h-contacto"><h2 id="h-contacto">Contacto</h2>
        <p>O IDEIA Contabilidade é feito pela <b>IDEIA, Lda</b>, em Cabo Verde.</p>
        <p><a href="https://www.ideia.cv" target="_blank" rel="noopener noreferrer">www.ideia.cv</a> <span class="small muted">(abre na internet)</span></p>
        <p class="small muted">Antes de contactar, veja se a resposta está nesta ajuda: use a pesquisa no topo da página de Ajuda.</p></section>
    </div>`;

  // guia em PDF que vem com o programa (assets/guias/guias.js; uma instalação sem a pasta mostra só a impressão)
  const guideBox = view.querySelector('#guide-box');
  try {
    const g = (await import('../../guias/guias.js')).GUIAS.utilizador;
    const mb = (Number(g.bytes) / 1048576).toLocaleString('pt-PT', { maximumFractionDigits: 1 });
    const v = state.version || '';
    guideBox.innerHTML = `<p>${esc(g.paginas)} páginas, com imagens de todos os ecrãs. Guia da versão ${esc(g.versao)}${v && v !== g.versao ? ' (o programa tem novidades depois desta versão; a ajuda de cada ecrã está sempre atualizada)' : ''}.</p>
      <div class="toolbar"><a class="btn primary" href="assets/guias/${esc(g.ficheiro)}" target="_blank" rel="noopener">Abrir o guia (PDF, ${mb} MB)</a>
        <a class="btn" href="assets/guias/${esc(g.ficheiro)}" download>Descarregar</a></div>
      <p class="small muted">Prefere sem imagens? <a href="${href('imprimir')}">Imprima a ajuda toda</a> a partir do programa.</p>`;
  } catch {
    guideBox.innerHTML = `<p>Esta instalação não tem o guia em PDF. Pode <a href="${href('imprimir')}">imprimir a ajuda toda</a> a partir do programa e escolher "Guardar como PDF".</p>`;
  }

  if (query.parte === 'guia') view.querySelector('#guia').scrollIntoView({ block: 'start' });

  // versão
  const versionBox = view.querySelector('#version-box');
  try {
    const p = await api.get('ping');
    state.version = p.version;
    const mode = { local: 'Neste computador (portátil)', servidor: 'Servidor (vários computadores)', rede: 'Rede local' }[p.mode] || p.mode;
    versionBox.innerHTML = `<dl class="help-facts"><dt>Versão</dt><dd><b>${esc(p.version)}</b></dd><dt>Modo</dt><dd>${esc(mode)}</dd>
        ${p.data_dir ? `<dt>Pasta de dados</dt><dd class="mono small">${esc(p.data_dir)}</dd>` : ''}
        ${p.php ? `<dt>PHP</dt><dd>${esc(p.php)}${p.sqlite ? ` · SQLite ${esc(p.sqlite)}` : ''}</dd>` : ''}</dl>
      <p><a href="#/atualizacoes">Ver se há atualizações</a></p>`;
  } catch (err) {
    versionBox.innerHTML = `<div class="alert bad">${esc(err.message)}</div>`;
  }

  // comunicar um problema (vai pelo envio de erros, com números, e-mails e textos entre aspas ocultados)
  const box = view.querySelector('#report-box');
  let st = null;
  try { st = await api.get('bugs.status'); } catch { /* sem acesso ao estado: mostra só o contacto */ }
  if (!st?.enabled) {
    box.innerHTML = `<p>O envio de erros está desligado nesta instalação, por isso não é possível enviar a descrição a partir daqui.</p>
      <p class="small muted">${state.auth?.role === 'admin' || !state.auth?.role ? 'Pode ligá-lo em Empresa e cópias → Envio de erros.' : 'O administrador pode ligá-lo em Empresa e cópias → Envio de erros.'}
      Entretanto, use o contacto ao lado.</p>`;
    return;
  }
  box.innerHTML = `<form class="form" id="report-form">
      <label for="report-text">O que estava a fazer e o que aconteceu?</label>
      <textarea id="report-text" rows="5" maxlength="2000" required placeholder="Ex.: Ao emitir uma fatura-recibo e carregar em Imprimir, a página ficou em branco."></textarea>
      <p class="small muted">Não escreva nomes, NIF, montantes nem palavras-passe. Por segurança, os números com 4 ou mais algarismos, os e-mails e os textos entre aspas são ocultados antes de sair do computador.
        Junta-se a versão do programa e o ecrã onde está. Sem internet, a mensagem fica guardada e segue quando houver ligação.</p>
      <div class="toolbar"><button class="primary ro-ok" type="submit">Enviar</button></div>
      <p class="small" id="report-result" role="status" aria-live="polite"></p></form>`;
  const form = box.querySelector('#report-form');
  form.onsubmit = async (e) => {
    e.preventDefault();
    const btn = form.querySelector('button');
    const result = form.querySelector('#report-result');
    btn.disabled = true;
    try {
      const prev = (sessionStorage.getItem('ideia.help.from') || '').replace(/^#\/c\/[^/]+/, '#/c/:empresa').replace(/\/\d+(?=\/|$|\?)/g, '/:id').split('?')[0];
      const r = await api.post('bugs.feedback', { message: form.querySelector('#report-text').value, route: prev });
      form.querySelector('#report-text').value = '';
      result.textContent = r.sent ? 'Obrigado! A mensagem foi enviada.' : 'Obrigado! A mensagem ficou guardada neste computador e segue quando houver internet.';
      toast('Mensagem registada.', 'good');
    } catch (err) {
      result.textContent = err.message;
    } finally { btn.disabled = false; }
  };
}
