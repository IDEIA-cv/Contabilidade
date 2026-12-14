// Avatar no canto superior direito: quem está ligado, a sua conta (nome e palavra-passe), utilizadores e acessos
// (administrador) e Sair. Sem utilizadores (modo local), mostra um ícone neutro e o caminho para ativar os acessos.
// O lugar à esquerda do avatar (#topbar-bell) fica reservado ao sino das notificações.
import { api } from './api.js';
import { esc, modal, toast, formData } from './util.js';
import { helpHref } from './help.js';

const ICON_PERSON = '<svg viewBox="0 0 24 24" width="18" height="18" aria-hidden="true" fill="currentColor"><path d="M12 12a4.5 4.5 0 1 0 0-9 4.5 4.5 0 0 0 0 9Zm0 2c-4.4 0-8 2.2-8 5v2h16v-2c0-2.8-3.6-5-8-5Z"/></svg>';

/** Iniciais: primeira letra do primeiro e do último nome ("Ana Maria Lopes" → "AL"). */
export function initials(name) {
  const p = String(name || '').trim().split(/\s+/).filter(Boolean);
  if (!p.length) return '?';
  return ((p[0][0] || '') + (p.length > 1 ? p[p.length - 1][0] : '')).toUpperCase();
}

/** Cor estável por utilizador (o mesmo nome tem sempre a mesma cor); escura o bastante para texto branco (contraste ≥ 4,5:1). */
export function avatarHue(username) {
  let h = 0;
  for (const ch of String(username || '')) h = (h * 31 + ch.codePointAt(0)) % 360;
  return h;
}

const fmtDate = (d) => (d && /^\d{4}-\d{2}-\d{2}/.test(d) ? `${d.slice(8, 10)}/${d.slice(5, 7)}/${d.slice(0, 4)}${d.length > 10 ? ' ' + d.slice(11, 16) : ''}` : '');

let docClick = null;

/**
 * Desenha o avatar e o menu. a = auth.status; hooks = { logout, refresh } (main.js passa logout e applyAuth para evitar
 * importações circulares).
 */
export function renderUserMenu(a, hooks) {
  const box = document.getElementById('user-menu');
  if (!box) return;
  if (!a || !a.logged) { box.innerHTML = ''; return; }
  const u = a.user;
  const isAdmin = a.role === 'admin';
  const label = u ? `${u.name} (${u.role_name})` : 'Sem utilizadores';
  const avatar = (big) => u
    ? `<span class="avatar${big ? ' big' : ''}" style="--avatar-h:${avatarHue(u.username)}" aria-hidden="true">${esc(initials(u.name))}</span>`
    : `<span class="avatar neutral${big ? ' big' : ''}" aria-hidden="true">${ICON_PERSON}</span>`;
  box.innerHTML = `
    <button type="button" class="avatar-btn" id="avatar-btn" aria-haspopup="true" aria-expanded="false" aria-controls="user-pop" title="${esc(label)}">
      ${avatar(false)}<span class="sr-only">Conta: ${esc(label)}</span></button>
    <div class="user-pop" id="user-pop" hidden>
      <div class="user-head">${avatar(true)}
        <div>${u ? `<b>${esc(u.name)}</b><div class="small muted mono">${esc(u.username)}</div><span class="badge">${esc(u.role_name)}</span>`
          : '<b>Sem utilizadores</b><div class="small muted">O programa abre sem palavra-passe neste computador.</div>'}</div></div>
      ${u?.last_login ? `<p class="small muted user-meta">Entrada: ${esc(fmtDate(u.last_login))}${a.mode === 'servidor' ? ' · servidor' : ''}</p>` : ''}
      <div class="user-actions">
        ${u ? '<button type="button" data-act="account">A minha conta</button><button type="button" data-act="activity">A minha atividade</button>' : ''}
        ${isAdmin ? `<button type="button" data-act="access">${u ? 'Utilizadores e acessos' : 'Ativar utilizadores e palavra-passe'}</button>` : ''}
        ${u && isAdmin ? '<button type="button" data-act="log">Registo de acessos</button>' : ''}
        <button type="button" data-act="help">Ajuda</button>
        <button type="button" data-act="updates">Atualizações</button>
        ${a.enabled ? '<button type="button" id="logout" data-act="logout" class="danger-text">Sair</button>' : ''}
      </div>
    </div>`;
  const btn = box.querySelector('#avatar-btn');
  const pop = box.querySelector('#user-pop');
  const close = (focusBtn) => {
    pop.hidden = true; btn.setAttribute('aria-expanded', 'false');
    if (focusBtn) btn.focus();
  };
  const open = () => {
    pop.hidden = false; btn.setAttribute('aria-expanded', 'true');
    pop.querySelector('button')?.focus();
  };
  btn.onclick = () => (pop.hidden ? open() : close(false));
  pop.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') { e.preventDefault(); close(true); return; }
    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp') return;
    const items = [...pop.querySelectorAll('button')];
    const i = items.indexOf(document.activeElement);
    e.preventDefault();
    items[(i + (e.key === 'ArrowDown' ? 1 : items.length - 1)) % items.length]?.focus();
  });
  if (docClick) document.removeEventListener('mousedown', docClick);
  docClick = (e) => { if (!pop.hidden && !box.contains(e.target)) close(false); };
  document.addEventListener('mousedown', docClick);
  window.addEventListener('hashchange', () => close(false), { once: true });

  pop.querySelectorAll('[data-act]').forEach((b) => {
    b.onclick = async () => {
      close(false);
      const act = b.dataset.act;
      if (act === 'logout') return hooks.logout();
      if (act === 'account') return accountDialog(a, hooks);
      if (act === 'access') return accessDialog(hooks);
      if (act === 'log') return accessDialog(hooks, true);
      if (act === 'updates') { location.hash = '#/atualizacoes'; return; }
      if (act === 'help') { location.hash = helpHref(); return; }
      if (act === 'activity') {
        const c = location.hash.match(/^#\/c\/([^/?]+)/);
        if (c) { location.hash = `#/c/${c[1]}/atividade?mine=1`; return; }
        toast('Abra uma empresa para ver a sua atividade nela.');
      }
    };
  });
}

/** A minha conta: dados da conta, mudar o nome e a palavra-passe. */
function accountDialog(a, hooks) {
  const u = a.user;
  modal({
    title: 'A minha conta',
    body: `<div class="user-head">${`<span class="avatar big" style="--avatar-h:${avatarHue(u.username)}" aria-hidden="true">${esc(initials(u.name))}</span>`}
        <dl class="kv small"><dt>Utilizador</dt><dd class="mono">${esc(u.username)}</dd><dt>Perfil</dt><dd>${esc(u.role_name)}</dd>
        ${u.created_at ? `<dt>Criado em</dt><dd>${esc(fmtDate(u.created_at))}</dd>` : ''}${u.last_login ? `<dt>Última entrada</dt><dd>${esc(fmtDate(u.last_login))}</dd>` : ''}</dl></div>
      <div class="form" id="acc-name"><label class="wide">Nome que aparece no programa e nos registos<input name="name" value="${esc(u.name)}" maxlength="80" autocomplete="name" required></label></div>
      <h3 style="margin:14px 0 4px">Mudar a palavra-passe</h3>
      <p class="muted small" style="margin:0 0 6px">Deixe em branco para manter a atual.</p>
      <div class="form" id="acc-pw"><label class="wide">Palavra-passe atual<input type="password" name="current" autocomplete="current-password"></label>
        <label>Nova palavra-passe<input type="password" name="password" autocomplete="new-password" placeholder="pelo menos 8 caracteres"></label>
        <label>Repetir<input type="password" name="password2" autocomplete="new-password"></label></div>
      <p class="muted small">${a.role === 'admin' ? 'O perfil e os acessos mudam-se em "Utilizadores e acessos".' : 'O perfil e os acessos são definidos pelo contabilista (administrador).'}</p>`,
    actions: [{ label: 'Cancelar' }, { label: 'Guardar', primary: true, onClick: async (el) => {
      const n = formData(el.querySelector('#acc-name'));
      const p = formData(el.querySelector('#acc-pw'));
      if (p.password || p.current) {
        if (p.password !== p.password2) throw Object.assign(new Error('As duas palavras-passe novas não são iguais.'), { user: true });
        await api.post('auth.password', { current: p.current, password: p.password });
      }
      if (n.name.trim() !== u.name) await api.post('auth.profile', { name: n.name });
      toast(p.password ? 'Conta atualizada e palavra-passe alterada.' : 'Conta atualizada.', 'good');
      await hooks.refresh();
    } }],
  });
}

/** Utilizadores e acessos (o mesmo cartão da página Empresa e cópias), num diálogo que abre em qualquer ecrã. */
async function accessDialog(hooks, openLog = false) {
  const { accessCard } = await import('./views/users.js');
  const m = modal({ title: 'Utilizadores e acessos', wide: true, body: '<div class="access-box"><div class="loading">A carregar…</div></div>', actions: [{ label: 'Fechar' }] });
  const box = (m?.el || document.querySelector('#modal-root .modal-back:last-child'))?.querySelector('.access-box');
  if (!box) return;
  const draw = async () => {
    try {
      await accessCard(box, async () => { await hooks.refresh(); draw(); });
      box.querySelector('h2')?.remove(); // o título já está no diálogo
      if (openLog) { openLog = false; box.querySelector('#acc-log')?.click(); }
    } catch (e) { box.innerHTML = `<div class="alert bad">${esc(e.message)}</div>`; }
  };
  draw();
}
