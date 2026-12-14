// Pesquisa global (v0.26): botão na barra do topo e Ctrl+K (⌘K no Mac). Procura na empresa aberta (search.global) e
// nos ecrãs do menu e (v0.28) nos textos da Ajuda. Teclado: ↑ ↓ escolhem, Enter abre, Esc fecha. Padrão "combobox" com lista (WAI-ARIA).
import { api } from './api.js';
import { esc, modal, debounce } from './util.js';

const norm = (s) => String(s || '').toLowerCase().normalize('NFD').replace(/[̀-ͯ]/g, '').replace(/\s+/g, ' ').trim();
const isMac = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent);

let ctx = null; // { state, go, cpath, screens: () => [[path, label, section]], help: (q) => [{ href, label, sub }] }
let open = null;

/** Liga a pesquisa: botão em #topbar-search (só com uma empresa aberta) e o atalho de teclado. */
export function initSearch(options) {
  ctx = options;
  document.addEventListener('keydown', (e) => {
    if ((e.ctrlKey || e.metaKey) && !e.altKey && e.key.toLowerCase() === 'k') {
      if (!ctx.state.company || document.body.classList.contains('locked')) return;
      e.preventDefault();
      openSearch();
    }
  });
}

/** Mostra ou esconde o botão conforme haja empresa aberta (chamado a cada desenho da barra do topo). */
export function renderSearchButton() {
  const box = document.getElementById('topbar-search');
  if (!box) return;
  if (!ctx?.state.company) { box.innerHTML = ''; return; }
  if (box.querySelector('button')) return;
  box.innerHTML = `<button type="button" class="search-btn" id="search-open" aria-keyshortcuts="${isMac ? 'Meta+K' : 'Control+K'}">
    <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="11" cy="11" r="7"/><path d="M20 20l-4-4"/></svg><span class="search-label">Pesquisar</span>
    <kbd class="search-kbd">${isMac ? '⌘K' : 'Ctrl K'}</kbd></button>`;
  box.querySelector('button').onclick = openSearch;
}

function openSearch() {
  if (open) { open.el.querySelector('#gs-input').focus(); return; }
  const m = modal({
    title: 'Pesquisar',
    body: `<div class="gs">
      <input id="gs-input" type="search" role="combobox" aria-expanded="false" aria-controls="gs-list" aria-autocomplete="list" autocomplete="off"
        aria-label="Pesquisar na empresa" placeholder="Clientes, faturas, artigos, contas, ecrãs, ajuda…">
      <div id="gs-list" role="listbox" aria-label="Resultados"></div>
      <p class="gs-status small muted" id="gs-status" role="status" aria-live="polite"></p>
      <p class="gs-foot small muted"><kbd>↑</kbd> <kbd>↓</kbd> escolher · <kbd>Enter</kbd> abrir · <kbd>Esc</kbd> fechar · Um valor (ex.: 115 000) procura documentos com esse total.</p></div>`,
  });
  open = m;
  const el = m.el;
  el.querySelector('.modal').classList.add('gs-modal');
  const input = el.querySelector('#gs-input');
  const list = el.querySelector('#gs-list');
  const status = el.querySelector('#gs-status');
  let options = [];
  let active = -1;
  let seq = 0;
  // o diálogo fecha sozinho ao mudar de ecrã (util.modal): limpa a referência
  new MutationObserver((_, obs) => { if (!el.isConnected) { open = null; obs.disconnect(); } }).observe(document.getElementById('modal-root'), { childList: true });

  const setActive = (i) => {
    options.forEach((o, n) => o.setAttribute('aria-selected', String(n === i)));
    active = i;
    if (i >= 0) {
      input.setAttribute('aria-activedescendant', options[i].id);
      options[i].scrollIntoView({ block: 'nearest' });
    } else input.removeAttribute('aria-activedescendant');
  };
  const choose = (o) => { if (!o) return; m.close(); ctx.go(ctx.cpath(o.dataset.href)); };

  const draw = (groups, q) => {
    let n = 0;
    list.innerHTML = groups.map((g, gi) => `<div role="group" aria-labelledby="gs-g${gi}"><div class="gs-head" id="gs-g${gi}" role="presentation">${esc(g.label)}</div>
      ${g.items.map((it) => `<div class="gs-opt" role="option" id="gs-o${n++}" aria-selected="false" data-href="${esc(it.href)}">
        <span class="gs-label">${mark(it.label, q)}</span>${it.sub ? `<span class="gs-sub">${esc(it.sub)}</span>` : ''}</div>`).join('')}</div>`).join('');
    options = [...list.querySelectorAll('[role=option]')];
    input.setAttribute('aria-expanded', String(options.length > 0));
    options.forEach((o, i) => {
      o.onmousedown = (e) => e.preventDefault(); // não tira o foco do campo
      o.onclick = () => choose(o);
      o.onmousemove = () => { if (active !== i) setActive(i); };
    });
    setActive(options.length ? 0 : -1);
  };

  const screens = (q) => {
    const nq = norm(q);
    return ctx.screens().filter(([, label, section]) => norm(label).includes(nq) || norm(section).includes(nq)).slice(0, 6)
      .map(([href, label, section]) => ({ href, label, sub: section }));
  };

  const run = debounce(async () => {
    const q = input.value.trim();
    const my = ++seq;
    if (q.length < 2) {
      draw([], q);
      status.textContent = q ? 'Escreva pelo menos 2 letras.' : '';
      return;
    }
    const local = screens(q);
    // a ajuda fica no fim: os dados da empresa vêm primeiro
    const help = (ctx.help?.(q) || []).map((x) => ({ ...x, sub: x.sub.length > 90 ? x.sub.slice(0, 88).trimEnd() + '…' : x.sub }));
    const helpGroup = help.length ? [{ label: 'Ajuda', items: help }] : [];
    draw([...(local.length ? [{ label: 'Ecrãs', items: local }] : []), ...helpGroup], q);
    status.textContent = 'A pesquisar…';
    try {
      const r = await api.get('search.global', { q });
      if (my !== seq || !el.isConnected) return;
      const groups = [...(local.length ? [{ label: 'Ecrãs', items: local }] : []), ...r.groups, ...helpGroup];
      draw(groups, q);
      const total = groups.reduce((s, g) => s + g.items.length, 0);
      status.textContent = total ? `${total} resultado${total === 1 ? '' : 's'}.` : `Nada encontrado para "${q}".`;
    } catch (err) {
      if (my === seq) status.textContent = err.message;
    }
  }, 180);

  input.addEventListener('input', run);
  input.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown' && options.length) { e.preventDefault(); setActive((active + 1) % options.length); }
    else if (e.key === 'ArrowUp' && options.length) { e.preventDefault(); setActive((active - 1 + options.length) % options.length); }
    else if (e.key === 'Enter') { e.preventDefault(); choose(options[active]); }
  });
  input.focus();
}

/** Realça (sem HTML do utilizador) a parte do texto que corresponde à pesquisa, ignorando acentos. */
function mark(text, q) {
  const t = String(text || '');
  const nq = norm(q);
  if (!nq) return esc(t);
  // posição no texto normalizado = posição no original (a normalização tira só os acentos combinados, um a um)
  const flat = t.normalize('NFD');
  const map = [];
  let plain = '';
  for (let i = 0; i < flat.length; i++) {
    if (/[̀-ͯ]/.test(flat[i])) continue;
    map.push(i);
    plain += flat[i].toLowerCase();
  }
  const at = plain.replace(/\s/g, ' ').indexOf(nq);
  if (at < 0) return esc(t);
  const start = map[at];
  const end = at + nq.length < map.length ? map[at + nq.length] : flat.length;
  return `${esc(flat.slice(0, start).normalize('NFC'))}<mark>${esc(flat.slice(start, end).normalize('NFC'))}</mark>${esc(flat.slice(end).normalize('NFC'))}`;
}
