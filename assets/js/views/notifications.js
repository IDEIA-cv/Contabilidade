// Notificações: todas as da empresa aberta e do sistema, com filtros, ações em bloco e histórico.
// O histórico do sistema mostra também as arquivadas e as resolvidas (ex.: versões instaladas, avisos que já passaram).
import { api } from '../api.js';
import { setCrumbs } from '../main.js';
import { esc, toast, confirmDialog } from '../util.js';
import { itemHtml, bindItems, refreshBell } from '../notifications.js';

const TYPES = [['', 'Todos os tipos'], ['vend', 'Vendas'], ['compra', 'Compras'], ['efatura', 'Fatura eletrónica'], ['pessoal', 'Pessoal'],
  ['contabilidade', 'Contabilidade'], ['copia', 'Cópias de segurança'], ['atualizacao', 'Atualizações'], ['empresa', 'Empresas']];
const PAGE = 50;

export async function render({ view, query, state }) {
  setCrumbs('Notificações');
  let scope = query.ambito === 'sistema' || !state.company ? 'sistema' : 'empresa';
  let offset = 0;
  const f = { unread: query.unread === '1', history: query.historico === '1', type: query.tipo || '', from: '', to: '' };

  view.innerHTML = `<div class="page-head"><h1>Notificações</h1>
      <p class="muted">Avisos e acontecimentos ${state.company ? 'desta empresa' : ''} e do programa (atualizações, cópias de segurança).
      As da empresa já lidas apagam-se sozinhas ao fim de 3 meses; as do sistema ficam no histórico.</p></div>
    <div class="tabs" role="tablist" aria-label="Âmbito">
      <button type="button" role="tab" data-scope="empresa" ${state.company ? '' : 'disabled title="Abra uma empresa para ver as notificações dela"'}>Empresa${state.info ? ` · ${esc(state.info.name)}` : ''}</button>
      <button type="button" role="tab" data-scope="sistema">Sistema</button></div>
    <div class="card">
      <div class="toolbar filters">
        <label>Tipo <select id="nf-type">${TYPES.map(([v, l]) => `<option value="${v}" ${f.type === v ? 'selected' : ''}>${l}</option>`).join('')}</select></label>
        <label>De <input type="date" id="nf-from"></label>
        <label>Até <input type="date" id="nf-to"></label>
        <label class="check"><input type="checkbox" id="nf-unread" ${f.unread ? 'checked' : ''}> Só por ler</label>
        <label class="check"><input type="checkbox" id="nf-history" ${f.history ? 'checked' : ''}> Incluir histórico (resolvidas e arquivadas)</label>
        <span class="spacer"></span>
        <button type="button" id="nf-read-all">Marcar todas como lidas</button>
        <button type="button" id="nf-del-read"></button>
      </div>
      <div id="nf-list" class="notif-list page" aria-live="polite"><div class="loading">A carregar…</div></div>
      <div class="toolbar" id="nf-pager"></div>
    </div>`;

  const list = view.querySelector('#nf-list');
  const pager = view.querySelector('#nf-pager');
  const delBtn = view.querySelector('#nf-del-read');

  async function load() {
    view.querySelectorAll('[data-scope]').forEach((b) => b.setAttribute('aria-selected', String(b.dataset.scope === scope)));
    delBtn.textContent = scope === 'sistema' ? 'Arquivar as lidas' : 'Apagar as lidas';
    list.innerHTML = '<div class="loading">A carregar…</div>';
    try {
      const r = await api.get('notifications.list', { scope, unread: f.unread ? 1 : 0, history: f.history ? 1 : 0, type: f.type, from: f.from, to: f.to, limit: PAGE, offset });
      list.innerHTML = r.rows.length ? r.rows.map(itemHtml).join('')
        : `<p class="empty">${f.unread ? 'Nenhuma notificação por ler.' : 'Sem notificações com estes filtros.'}</p>`;
      bindItems(list, r.rows, async () => { await refreshBell(); await load(); });
      const pages = Math.ceil(r.total / PAGE);
      const page = Math.floor(offset / PAGE) + 1;
      pager.innerHTML = r.total > PAGE ? `<span class="small muted">${r.total} notificações · página ${page} de ${pages}</span><span class="spacer"></span>
          <button type="button" data-p="-1" ${page <= 1 ? 'disabled' : ''}>Anterior</button><button type="button" data-p="1" ${page >= pages ? 'disabled' : ''}>Seguinte</button>`
        : `<span class="small muted">${r.total} notificação(ões)</span>`;
      pager.querySelectorAll('[data-p]').forEach((b) => { b.onclick = () => { offset = Math.max(0, offset + Number(b.dataset.p) * PAGE); load(); }; });
    } catch (err) {
      list.innerHTML = `<div class="alert bad">${esc(err.message)}</div>`;
    }
  }

  view.querySelectorAll('[data-scope]').forEach((b) => { b.onclick = () => { scope = b.dataset.scope; offset = 0; load(); }; });
  const bind = (id, key, prop = 'value') => { view.querySelector(id).onchange = (e) => { f[key] = e.target[prop]; offset = 0; load(); }; };
  bind('#nf-type', 'type');
  bind('#nf-from', 'from');
  bind('#nf-to', 'to');
  bind('#nf-unread', 'unread', 'checked');
  bind('#nf-history', 'history', 'checked');
  view.querySelector('#nf-read-all').onclick = async () => {
    try { await api.post('notifications.read', { all: 1, scope }); await refreshBell(); await load(); } catch (err) { toast(err, 'bad'); }
  };
  delBtn.onclick = async () => {
    // só as lidas: o que ainda não foi visto não desaparece por engano
    const r = await api.get('notifications.list', { scope, limit: 500 }).catch((err) => { toast(err, 'bad'); return null; });
    if (!r) return;
    const ids = r.rows.filter((n) => n.read && !n.pinned).map((n) => n.id);
    if (!ids.length) { toast('Não há notificações lidas para ' + (scope === 'sistema' ? 'arquivar.' : 'apagar.')); return; }
    const verb = scope === 'sistema' ? 'Arquivar' : 'Apagar';
    if (!await confirmDialog(`${verb} as lidas?`, `${ids.length} notificação(ões) já lida(s).${scope === 'sistema' ? ' Continuam no histórico.' : ''}`, verb, { danger: verb === 'Apagar' })) return;
    try { await api.post('notifications.delete', { ids: { [scope]: ids } }); await refreshBell(); await load(); } catch (err) { toast(err, 'bad'); }
  };
  await load();
}
