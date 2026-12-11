// Notificações (sino à esquerda do avatar), faixa de aviso de atualização, ecrã de espera durante a atualização e
// termos de utilização. O sino conta as notificações por ler da empresa aberta e do sistema; ao clicar abre um painel
// lateral (não tapa o trabalho) com Empresa e Sistema, marcar como lida, apagar e "Ver todas".
import { api } from './api.js';
import { esc, toast } from './util.js';

const BELL = '<svg viewBox="0 0 24 24" width="20" height="20" aria-hidden="true" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M18 8a6 6 0 1 0-12 0c0 7-3 9-3 9h18s-3-2-3-9"/><path d="M13.7 21a2 2 0 0 1-3.4 0"/></svg>';
const POLL = 60000;
const SEV = { urgente: 'Urgente', atencao: 'Atenção', info: 'Informação' };

let ctx = { go: () => {}, state: {} };
let timer = null;
let last = null;
let panel = null;
let waiting = false;
let listening = false;
let termsOpen = null;

/** Rota de uma notificação: as de sistema vão para vistas globais; as da empresa, para a empresa aberta. */
export function notifHref(n) {
  if (!n.link) return null;
  if (n.link === 'atualizacoes' || n.link === 'notificacoes') return `#/${n.link}`;
  return ctx.state.company ? `#/c/${ctx.state.company}/${n.link}` : null;
}

export function relTime(ts) {
  if (!ts) return '';
  const d = new Date(ts.replace(' ', 'T'));
  const s = (Date.now() - d.getTime()) / 1000;
  if (s < 60) return 'agora';
  if (s < 3600) return `há ${Math.floor(s / 60)} min`;
  if (s < 86400) return `há ${Math.floor(s / 3600)} h`;
  if (s < 86400 * 7) return `há ${Math.floor(s / 86400)} dia(s)`;
  return `${ts.slice(8, 10)}/${ts.slice(5, 7)}/${ts.slice(0, 4)}`;
}

export function initNotifications(hooks) {
  ctx = hooks;
  const box = document.getElementById('topbar-bell');
  if (!box) return;
  box.hidden = false;
  box.innerHTML = `<button type="button" class="bell-btn" id="bell-btn" aria-haspopup="dialog" aria-expanded="false" aria-controls="notif-panel" title="Notificações">
      ${BELL}<span class="bell-count" id="bell-count" hidden></span><span class="sr-only" id="bell-label">Notificações</span></button>`;
  box.querySelector('#bell-btn').onclick = () => (panel ? closePanel(true) : openPanel());
  if (!listening) {
    listening = true;
    window.addEventListener('ideia:updating', () => startWaiting());
    document.addEventListener('visibilitychange', () => { if (!document.hidden && timer) refreshBell(); });
  }
  clearInterval(timer);
  timer = setInterval(() => { if (!document.hidden) refreshBell(); }, POLL);
  refreshBell();
  // verificação de versões em segundo plano (no máximo uma vez por dia, no servidor), sem atrasar o arranque
  setTimeout(() => api.get('updates.check').then(() => refreshBell()).catch(() => {}), 4000);
}

export function hideBell() {
  const box = document.getElementById('topbar-bell');
  if (box) { box.hidden = true; box.innerHTML = ''; }
  clearInterval(timer);
  timer = null;
  closePanel();
}

export async function refreshBell() {
  if (!document.getElementById('bell-btn')) return null; // ainda sem sessão (ou depois de sair)
  try {
    last = await api.get('notifications.count');
  } catch (err) {
    if (err.updating) startWaiting();
    return null;
  }
  const n = last.unread;
  const el = document.getElementById('bell-count');
  if (el) {
    el.hidden = !n;
    el.textContent = n > 99 ? '99+' : String(n);
    el.classList.toggle('urgent', last.urgent > 0);
    document.getElementById('bell-label').textContent = n ? `Notificações: ${n} por ler${last.urgent ? `, ${last.urgent} urgente(s)` : ''}` : 'Notificações: nenhuma por ler';
  }
  renderBanner(last.update);
  if (last.update.locked || last.update.interrupted) startWaiting();
  if (panel) loadPanel();
  return last;
}

// ---------------------------------------------------------------- faixa de aviso de atualização

function renderBanner(u) {
  let el = document.getElementById('update-banner');
  const ctxNav = document.getElementById('ctx-nav');
  if (!el && ctxNav) {
    el = document.createElement('div');
    el.id = 'update-banner';
    el.className = 'update-banner no-print';
    el.setAttribute('role', 'status');
    ctxNav.parentNode.insertBefore(el, ctxNav);
  }
  if (!el) return;
  const dmy = (d) => (d ? `${d.slice(8, 10)}/${d.slice(5, 7)}/${d.slice(0, 4)}` : '');
  let html = '';
  let kind = '';
  if (u.available && u.level === 'fiscal-vencido') {
    kind = 'bad';
    html = `<b>Versão desatualizada.</b> As regras fiscais mudaram a ${dmy(u.vigencia)} e esta versão (${esc(u.current)}) ainda não as conhece. Atualize para a versão ${esc(u.version)}.`;
  } else if (u.available && u.level === 'fiscal') {
    kind = 'warn';
    const days = u.vigencia ? Math.ceil((new Date(u.vigencia) - new Date(new Date().toISOString().slice(0, 10))) / 86400000) : null;
    html = `<b>Atualização fiscal ${esc(u.version)}.</b> ${esc(u.resumo || '')} ${u.vigencia ? `Instale antes de ${dmy(u.vigencia)}${days !== null && days >= 0 ? ` (faltam ${days} dia${days === 1 ? '' : 's'})` : ''}.` : ''}`;
  } else if (u.available && u.level === 'seguranca') {
    const key = 'ideia.banner.seg.' + u.version;
    let hidden = false;
    try { hidden = Number(localStorage.getItem(key) || 0) > Date.now(); } catch { /* sem armazenamento */ }
    if (!hidden) { kind = 'info'; html = `<b>Correção de segurança ${esc(u.version)}.</b> ${esc(u.resumo || '')}`; }
  }
  if (!html) { el.hidden = true; el.innerHTML = ''; return; }
  el.hidden = false;
  el.className = `update-banner no-print ${kind}`;
  el.innerHTML = `<span>${html}</span><a class="btn small" href="#/atualizacoes">${u.can_update ? 'Atualizar' : 'Ver'}</a>
    ${u.level === 'seguranca' ? '<button type="button" class="icon-btn" data-dismiss aria-label="Esconder por 7 dias">✕</button>' : ''}`;
  el.querySelector('[data-dismiss]')?.addEventListener('click', () => {
    try { localStorage.setItem('ideia.banner.seg.' + u.version, String(Date.now() + 7 * 86400000)); } catch { /* sem armazenamento */ }
    el.hidden = true;
  });
}

// ---------------------------------------------------------------- painel lateral

let tab = 'empresa';
let onlyUnread = true;

function openPanel() {
  if (!ctx.state.company) tab = 'sistema';
  panel = document.createElement('aside');
  panel.className = 'notif-panel';
  panel.id = 'notif-panel';
  panel.setAttribute('role', 'dialog');
  panel.setAttribute('aria-label', 'Notificações');
  panel.innerHTML = `<header><h2>Notificações</h2><button type="button" class="icon-btn" data-close aria-label="Fechar">✕</button></header>
    <div class="notif-tabs" role="tablist">
      <button type="button" role="tab" data-tab="empresa" ${ctx.state.company ? '' : 'disabled'}>Empresa <span class="badge" data-n="empresa"></span></button>
      <button type="button" role="tab" data-tab="sistema">Sistema <span class="badge" data-n="sistema"></span></button></div>
    <div class="notif-tools"><label class="small"><input type="checkbox" id="notif-unread" ${onlyUnread ? 'checked' : ''}> Só por ler</label>
      <button type="button" class="link-btn small" id="notif-all-read">Marcar todas como lidas</button></div>
    <div class="notif-list" id="notif-list" aria-live="polite"><div class="loading">A carregar…</div></div>
    <footer><a href="#/${ctx.state.company ? `c/${esc(ctx.state.company)}/` : ''}notificacoes" id="notif-more">Ver todas e histórico</a></footer>`;
  document.body.appendChild(panel);
  document.getElementById('bell-btn').setAttribute('aria-expanded', 'true');
  panel.querySelector('[data-close]').onclick = () => closePanel(true);
  panel.querySelectorAll('[data-tab]').forEach((b) => { b.onclick = () => { tab = b.dataset.tab; loadPanel(); }; });
  panel.querySelector('#notif-unread').onchange = (e) => { onlyUnread = e.target.checked; loadPanel(); };
  panel.querySelector('#notif-all-read').onclick = async () => {
    try { await api.post('notifications.read', { all: 1, scope: tab }); await refreshBell(); } catch (err) { toast(err, 'bad'); }
  };
  panel.querySelector('#notif-more').onclick = () => closePanel();
  document.addEventListener('keydown', onKey);
  setTimeout(() => document.addEventListener('mousedown', onOutside), 0);
  window.addEventListener('hashchange', closePanelQuiet);
  loadPanel();
  panel.querySelector('[data-close]').focus();
}

function onKey(e) { if (e.key === 'Escape' && panel) closePanel(true); }
function onOutside(e) { if (panel && !panel.contains(e.target) && !e.target.closest('#bell-btn') && !e.target.closest('.modal-back')) closePanel(); }
function closePanelQuiet() { closePanel(false); }

export function closePanel(focusBell = false) {
  if (!panel) return;
  panel.remove();
  panel = null;
  document.removeEventListener('keydown', onKey);
  document.removeEventListener('mousedown', onOutside);
  window.removeEventListener('hashchange', closePanelQuiet);
  const b = document.getElementById('bell-btn');
  if (b) { b.setAttribute('aria-expanded', 'false'); if (focusBell) b.focus(); }
}

async function loadPanel() {
  if (!panel) return;
  panel.querySelectorAll('[data-tab]').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.tab === tab)));
  if (last) {
    for (const s of ['empresa', 'sistema']) {
      const el = panel.querySelector(`[data-n="${s}"]`);
      el.textContent = last[s].unread || '';
      el.className = 'badge' + (last[s].urgent ? ' bad' : last[s].unread ? ' info' : '');
      el.hidden = !last[s].unread;
    }
  }
  const list = panel.querySelector('#notif-list');
  try {
    const r = await api.get('notifications.list', { scope: tab, unread: onlyUnread ? 1 : 0, limit: 30 });
    if (!panel) return;
    list.innerHTML = r.rows.length ? r.rows.map(itemHtml).join('') : `<p class="empty small">${onlyUnread ? 'Nenhuma notificação por ler.' : 'Sem notificações.'}</p>`;
    bindItems(list, r.rows, () => refreshBell());
  } catch (err) {
    list.innerHTML = `<div class="alert bad small">${esc(err.message)}</div>`;
  }
}

/** Uma notificação (painel e vista). */
export function itemHtml(n) {
  const href = notifHref(n);
  const body = n.body ? `<div class="notif-body">${esc(n.body).replace(/\n/g, '<br>')}</div>` : '';
  const state = n.resolved ? '<span class="badge">Resolvida</span>' : n.archived ? '<span class="badge">Arquivada</span>' : n.pinned ? '<span class="badge bad">Até atualizar</span>' : '';
  return `<article class="notif ${n.read ? 'read' : 'unread'} sev-${esc(n.severity)}" data-id="${n.id}" data-scope="${n.scope}">
    <span class="notif-dot" title="${esc(SEV[n.severity] || '')}" aria-hidden="true"></span>
    <div class="notif-main">${href ? `<a href="${href}" class="notif-title" data-open>${esc(n.title)}</a>` : `<span class="notif-title">${esc(n.title)}</span>`}
      ${body}<div class="notif-meta small muted"><span class="sr-only">${esc(SEV[n.severity] || '')}. </span>${esc(relTime(n.created_at))} ${state}</div></div>
    <div class="notif-acts">
      ${n.read ? '' : '<button type="button" class="icon-btn" data-read title="Marcar como lida" aria-label="Marcar como lida">✓</button>'}
      ${n.pinned || n.archived ? '' : `<button type="button" class="icon-btn" data-del title="${n.scope === 'sistema' ? 'Arquivar' : 'Apagar'}" aria-label="${n.scope === 'sistema' ? 'Arquivar' : 'Apagar'}">${n.scope === 'sistema' ? '⤓' : '🗑'}</button>`}
    </div></article>`;
}

export function bindItems(root, rows, after) {
  const act = async (el, action) => {
    const ids = { [el.dataset.scope]: [Number(el.dataset.id)] };
    try { await api.post(action, { ids }); await after(); } catch (err) { toast(err, 'bad'); }
  };
  root.querySelectorAll('.notif').forEach((el) => {
    el.querySelector('[data-read]')?.addEventListener('click', () => act(el, 'notifications.read'));
    el.querySelector('[data-del]')?.addEventListener('click', () => act(el, 'notifications.delete'));
    el.querySelector('[data-open]')?.addEventListener('click', () => {
      const n = rows.find((r) => String(r.id) === el.dataset.id && r.scope === el.dataset.scope);
      if (n && !n.read) api.post('notifications.read', { ids: { [n.scope]: [n.id] } }).then(() => refreshBell()).catch(() => {});
    });
  });
}

// ---------------------------------------------------------------- ecrã de espera (atualização em curso)

let waitBox = null;

export function startWaiting() {
  if (waiting) return;
  waiting = true;
  document.body.classList.add('locked');
  waitBox = document.createElement('div');
  waitBox.className = 'login-screen update-wait';
  waitBox.innerHTML = `<div class="card login-card" role="alertdialog" aria-labelledby="wait-title" aria-describedby="wait-text">
      <img src="assets/img/icon.svg" alt="" width="40" height="40">
      <h1 id="wait-title">Atualização em curso</h1>
      <p id="wait-text" class="muted">O programa está a ser atualizado. As alterações estão bloqueadas até terminar, para não se perder nada. Não feche esta janela.</p>
      <div class="spinner" aria-hidden="true"></div>
      <p class="small muted" id="wait-step"></p>
      <div id="wait-actions"></div></div>`;
  document.body.appendChild(waitBox);
  pollWaiting();
}

const STEPS = { copias: 'A fazer as cópias de segurança de todas as empresas…', download: 'A descarregar e a verificar a versão nova…', 'a-reiniciar': 'A reiniciar o programa com a versão nova…',
  trocar: 'A trocar a versão do programa…', aplicar: 'A instalar a versão nova…', aplicada: 'A terminar: a atualizar as empresas…', autoteste: 'A verificar a instalação e os dados (autoteste)…', reverter: 'A voltar à versão anterior…' };

async function pollWaiting() {
  let fails = 0;
  let startVersion = last?.update?.current;
  while (waiting) {
    await new Promise((r) => setTimeout(r, 2000));
    let s;
    try {
      s = await api.get('updates.status');
      fails = 0;
      if (!startVersion) startVersion = s.lock?.de || s.current;
    } catch (err) {
      fails++;
      const step = waitBox?.querySelector('#wait-step');
      if (step) step.textContent = fails > 30 ? 'O programa não está a responder. Se fechou a janela "Abrir IDEIA", abra-a de novo.' : 'A reiniciar…';
      continue;
    }
    const step = waitBox.querySelector('#wait-step');
    const acts = waitBox.querySelector('#wait-actions');
    if (!s.locked) {
      waiting = false;
      // versão nova (ou anterior, depois de voltar atrás): recarrega a página com os ficheiros dessa versão
      if (startVersion && s.current !== startVersion) { location.reload(); return; }
      waitBox.remove(); waitBox = null; document.body.classList.remove('locked');
      refreshBell();
      return;
    }
    step.textContent = STEPS[s.lock?.etapa] || '';
    if (s.interrupted) {
      const failedTest = s.lock?.etapa === 'autoteste-falhou';
      waitBox.querySelector('#wait-title').textContent = failedTest ? 'O autoteste encontrou problemas' : 'Atualização interrompida';
      waitBox.querySelector('#wait-text').innerHTML = failedTest
        ? `Depois de atualizar para a versão ${esc(s.current)}, a verificação encontrou: <ul>${(s.lock.problems || []).map((p) => `<li>${esc(p)}</li>`).join('')}</ul>`
        : 'A atualização não terminou (por exemplo, o computador desligou-se a meio). Os dados estão protegidos pelas cópias feitas antes. Escolha como continuar.';
      waitBox.querySelector('.spinner')?.remove();
      if (ctx.state.auth?.role === 'admin' || !ctx.state.auth?.enabled) {
        if (!acts.innerHTML) {
          acts.innerHTML = `<div class="toolbar" style="justify-content:center">
            ${s.previous || s.lock?.backup ? '<button class="primary" data-rollback>Voltar à versão anterior</button>' : ''}
            <button data-resume>${failedTest ? 'Continuar mesmo assim' : 'Cancelar a atualização'}</button></div>`;
          acts.querySelector('[data-rollback]')?.addEventListener('click', async (e) => { e.target.disabled = true; try { await api.post('updates.rollback'); } catch (err) { toast(err, 'bad'); e.target.disabled = false; } });
          acts.querySelector('[data-resume]').onclick = async (e) => { e.target.disabled = true; try { await api.post('updates.resume'); } catch (err) { toast(err, 'bad'); e.target.disabled = false; } };
        }
      } else {
        acts.innerHTML = '<p class="small">Peça ao administrador (contabilista) para decidir.</p>';
      }
    }
  }
}

// ---------------------------------------------------------------- termos de utilização

/** Texto em markdown simples (títulos, parágrafos, listas). */
export function mdToHtml(md) {
  return md.split(/\n{2,}/).map((b) => {
    const t = b.trim();
    if (t.startsWith('## ')) return `<h3>${esc(t.slice(3))}</h3>`;
    if (t.startsWith('# ')) return `<h2>${esc(t.slice(2))}</h2>`;
    if (/^[-*] /.test(t)) return `<ul>${t.split('\n').map((l) => `<li>${esc(l.replace(/^[-*] /, ''))}</li>`).join('')}</ul>`;
    return `<p>${esc(t).replace(/\n/g, ' ')}</p>`;
  }).join('');
}

export function ensureTerms() {
  if (!termsOpen) termsOpen = askTerms().finally(() => { termsOpen = null; });
  return termsOpen;
}

async function askTerms() {
  let t;
  try { t = await api.get('terms.status'); } catch { return true; }
  if (t.accepted) return true;
  document.body.classList.add('locked');
  const box = document.createElement('div');
  box.className = 'login-screen';
  box.innerHTML = `<form class="card terms-card" aria-labelledby="terms-title">
      <h1 id="terms-title">Termos de utilização</h1>
      <div class="terms-text" tabindex="0">${mdToHtml(t.text)}</div>
      ${t.can_accept ? `<label class="terms-accept"><input type="checkbox" id="terms-ok" required> Li e aceito os termos de utilização, incluindo que as cópias de segurança fora deste computador são da minha responsabilidade.</label>
        <button class="primary" type="submit">Aceitar e continuar</button>`
        : '<div class="alert warn">O administrador (contabilista) tem de aceitar os termos antes de o programa poder ser usado.</div>'}
      <p class="small muted">Licença AGPL-3.0 · O texto fica também em <span class="mono">resources/termos/termos.md</span>.</p></form>`;
  document.body.appendChild(box);
  return new Promise((resolve) => {
    box.querySelector('form').onsubmit = async (e) => {
      e.preventDefault();
      try {
        await api.post('terms.accept', { version: t.version });
        box.remove();
        document.body.classList.remove('locked');
        resolve(true);
      } catch (err) { toast(err, 'bad'); }
    };
  });
}
