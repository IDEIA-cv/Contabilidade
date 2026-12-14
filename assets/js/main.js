// Arranque da interface: rotas (hash), barra lateral, seletor de empresa e de exercício.
import { renderUserMenu } from './usermenu.js';
import { api } from './api.js';
import { esc, toast } from './util.js';
import * as home from './views/home.js';
import * as dashboard from './views/dashboard.js';
import * as entries from './views/entries.js';
import * as accounts from './views/accounts.js';
import * as parties from './views/parties.js';
import * as reports from './views/reports.js';
import * as vat from './views/vat.js';
import * as stats from './views/stats.js';
import * as imports from './views/imports.js';
import * as settings from './views/settings.js';
import * as bank from './views/bank.js';
import * as sales from './views/sales.js';
import * as purchases from './views/purchases.js';
import * as efatura from './views/efatura.js';
import * as imobilizado from './views/assets.js';
import * as payroll from './views/payroll.js';
import * as recurring from './views/recurring.js';
import * as activity from './views/activity.js';
import * as notificacoes from './views/notifications.js';
import * as atualizacoes from './views/updates.js';
import * as calendario from './views/calendar.js';
import * as teu from './views/teu.js';
import * as socios from './views/socios.js';
import * as contas from './views/contas.js';
import * as fechoMes from './views/month-close.js';
import * as arranque from './views/onboarding.js';
import * as ajuda from './views/help.js';
import { attachHelp, helpKey, hasHelp, helpHref, searchHelp } from './help.js';
import { initNotifications, hideBell, refreshBell, ensureTerms } from './notifications.js';
import { initSearch, renderSearchButton } from './search.js';

export const state = { company: null, info: null, year: null, companies: [] };

// Menu lateral: cada secção é um item que abre e fecha os seus submenus.
const ICONS = {
  painel: '<path d="M3 13h8V3H3zM13 21h8V11h-8zM3 21h8v-6H3zM13 3v6h8V3z"/>',
  vendas: '<path d="M6 2h9l5 5v15H6z"/><path d="M14 2v6h6M9 13h8M9 17h6"/>',
  compras: '<path d="M3 3h2l2.4 12.2a2 2 0 0 0 2 1.8h8.2a2 2 0 0 0 2-1.6L21 8H6"/><circle cx="10" cy="21" r="1"/><circle cx="18" cy="21" r="1"/>',
  efatura: '<path d="M4 4h16v16H4z"/><path d="M4 9h16M9 14l2 2 4-4"/>',
  contabilidade: '<path d="M4 19.5V5a2 2 0 0 1 2-2h14v16H6.5a2.5 2.5 0 0 0 0 5H20"/>',
  relatorios: '<path d="M14 2H6v20h12V6z"/><path d="M14 2v4h4M9 18v-4M12 18v-7M15 18v-2"/>',
  estatisticas: '<path d="M3 3v18h18"/><path d="M7 15l4-4 3 3 5-6"/>',
  pessoal: '<circle cx="9" cy="8" r="3.5"/><path d="M2.5 20c.6-3.6 3.3-5.5 6.5-5.5s5.9 1.9 6.5 5.5"/><path d="M16 4.6a3.5 3.5 0 0 1 0 6.8M18.5 14.8c1.7.8 2.8 2.6 3 5.2"/>',
  ajuda: '<circle cx="12" cy="12" r="9.5"/><path d="M9.3 9.2a2.8 2.8 0 0 1 5.4 1c0 1.9-2.7 2.4-2.7 4.1"/><path d="M12 17.6v.1"/>',
  dados: '<ellipse cx="12" cy="5" rx="8" ry="3"/><path d="M4 5v14c0 1.7 3.6 3 8 3s8-1.3 8-3V5M4 12c0 1.7 3.6 3 8 3s8-1.3 8-3"/>',
};
const NAV = [
  { key: 'painel', label: 'Painel', href: 'painel' },
  { key: 'vendas', label: 'Vendas', items: [['vendas', 'Documentos de venda'], ['dividas', 'Dívidas de clientes'], ['avencas', 'Avenças'], ['artigos', 'Artigos'], ['artigos?tipos=1', 'Tipos de artigo']] },
  { key: 'compras', label: 'Compras', items: [['compras', 'Faturas de fornecedores'], ['dividas-fornecedores', 'Dívidas a fornecedores'], ['pagamentos', 'Mapa de pagamentos']] },
  { key: 'efatura', label: 'Fatura eletrónica', items: [['efatura', 'Estado e envio'], ['efatura/recebidos', 'Documentos recebidos'], ['efatura/conferencia', 'Conferência do IVA'], ['efatura/configurar', 'Configuração'], ['efatura/documentacao', 'Documentação oficial']] },
  { key: 'contabilidade', label: 'Contabilidade', items: [['lancamentos', 'Lançamentos'], ['contas', 'Plano de contas'], ['terceiros', 'Clientes e fornecedores'], ['reconciliacao', 'Reconciliação bancária'], ['imobilizado', 'Imobilizado'], ['socios', 'Sócios, capital e lucros']] },
  { key: 'pessoal', label: 'Pessoal', items: [['pessoal', 'Trabalhadores e salários'], ['pessoal/faltas', 'Faltas e horas extra'], ['pessoal/ferias', 'Férias e 13.º mês'], ['pessoal/mapa-anual', 'Mapa anual'], ['pessoal/dpr', 'DPR (XML)'], ['pessoal/simulador', 'Simulador de custo'], ['pessoal/importar', 'Importar trabalhadores']] },
  { key: 'relatorios', label: 'Relatórios', items: [['relatorios/balancete', 'Balancete'], ['relatorios/razao', 'Extrato de conta'], ['relatorios/diario', 'Diário'], ['relatorios/balanco', 'Balanço'], ['relatorios/dr', 'Demonstração dos resultados'], ['iva', 'Apuramento do IVA'], ['teu', 'Apuramento do TEU']] },
  { key: 'estatisticas', label: 'Estatísticas', items: [['estatisticas/racios', 'Rácios financeiros'], ['estatisticas/vendas', 'Vendas e artigos'], ['estatisticas/compras', 'Compras'], ['estatisticas/prazos', 'Prazos de pagamento'], ['estatisticas/gastos', 'Estrutura de gastos'], ['estatisticas/terceiros', 'Clientes e fornecedores'], ['estatisticas/orcamento', 'Orçamento'], ['estatisticas/previsao', 'Previsão'], ['estatisticas/indicadores', 'Indicadores próprios'], ['estatisticas/pessoal', 'Pessoal'], ['estatisticas/relatorio', 'Relatório de atividade']] },
  { key: 'dados', label: 'Dados e configuração', items: [['importar', 'Importar e exportar'], ['exercicios', 'Exercícios e fecho'], ['fecho-mes', 'Fecho do mês'], ['prestacao-contas', 'Prestação de contas'], ['iva/codigos', 'Códigos de IVA'], ['empresa', 'Empresa e cópias'], ['atividade', 'Histórico de atividade']] },
  { key: 'ajuda', label: 'Ajuda', href: 'ajuda' },
];
/** Entradas de menu visíveis: o TEU só aparece a empresas que estão ou estiveram no REMPE. */
const everRempe = () => (state.info?.regime_info?.history || []).some((h) => h.regime === 'rempe');
/** Sócios, capital e lucros: só para sociedades comerciais (ou enquanto a forma jurídica não estiver indicada). */
const society = () => { const f = state.info?.legal?.legal_form || ''; return f === '' || ['lda', 'unipessoal', 'sa'].includes(f); };
/** Importar trabalhadores: só administradores (o servidor também recusa aos outros). */
const admin = () => !state.auth?.role || state.auth.role === 'admin';
const visible = (items) => items.filter(([p]) => (p !== 'teu' || everRempe()) && (p !== 'socios' || society()) && (p !== 'pessoal/importar' || admin()));
/** Ecrãs do Pessoal com entrada própria no menu; os restantes (processamento, trabalhador...) pertencem a "Trabalhadores e salários". */
const PAYROLL_SUBS = ['faltas', 'ferias', 'mapa-anual', 'dpr', 'simulador', 'importar'];
const icon = (k) => `<svg class="nav-ico" viewBox="0 0 24 24" aria-hidden="true">${ICONS[k] || ''}</svg>`;
const openGroups = () => { try { return JSON.parse(localStorage.getItem('ideia.nav') || '[]'); } catch { return []; } };
const chevAll = (d) => `<svg viewBox="0 0 24 24" aria-hidden="true"><path d="${d}"/></svg>`;
const saveGroups = (g) => { try { localStorage.setItem('ideia.nav', JSON.stringify(g)); } catch { /* sem armazenamento */ } };
/** A ligação corresponde ao ecrã atual? (com ?query: tem de coincidir exatamente) */
function navActive(p, cur, full) {
  if (p.includes('?')) return full === p;
  if (p === 'artigos' && full.startsWith('artigos?tipos=')) return false;
  if (p === 'iva' && cur.startsWith('iva/codigos')) return false;
  if (p === 'pessoal') return cur === 'pessoal' || (cur.startsWith('pessoal/') && !PAYROLL_SUBS.includes(cur.split('/')[1]));
  return cur === p || (cur.startsWith(p + '/') && p !== 'painel' && p !== 'efatura') || (p === 'lancamentos' && cur.startsWith('lancamento'));
}

const ROUTES = {
  painel: dashboard, lancamentos: entries, lancamento: entries, contas: accounts, terceiros: parties,
  relatorios: reports, iva: vat, estatisticas: stats, importar: imports, exercicios: settings, empresa: settings, reconciliacao: bank, vendas: sales, artigos: sales, dividas: sales, cliente: sales, terceiro: sales, compras: purchases, 'dividas-fornecedores': purchases, pagamentos: purchases, efatura, imobilizado, pessoal: payroll, avencas: recurring, atividade: activity, calendario, teu, socios, 'prestacao-contas': contas, 'fecho-mes': fechoMes, arranque,
  notificacoes, atualizacoes, ajuda,
};
/** Ecrãs que também abrem sem empresa (a partir do sino, da faixa de atualização ou da Ajuda). */
const GLOBAL_ROUTES = { notificacoes, atualizacoes, ajuda };

export function go(path) {
  const hash = '#/' + path.replace(/^#?\/?/, '');
  // o mesmo endereço não dispara hashchange (ex.: emitir um rascunho já aberto): volta a desenhar o ecrã
  if (location.hash === hash) route_(); else location.hash = hash;
}
export function cpath(path) { return `c/${state.company}/${path}`; }

/** Faixa da empresa bloqueada (DL 79/2020, art. 9.º, n.º 2, c)): só leitura até ao relato técnico do produtor. */
function lockBanner() {
  return `<div class="alert bad lock-banner" role="alert"><b>Empresa bloqueada: só leitura.</b> A verificação de integridade encontrou dados alterados fora do programa.
    Pode consultar, imprimir e exportar; emitir, validar e enviar à e-Fatura ficam bloqueados até o administrador registar o relato técnico do produtor.
    <a href="#/${cpath('empresa?integridade=1')}">Ver a integridade</a></div>`;
}
// uma escrita recusada pelo bloqueio: atualiza o estado da empresa e mostra a faixa
window.addEventListener('ideia:locked', async () => {
  if (!state.company || state.info?.integrity_locked) return;
  try { await refreshInfo(); } catch { return; }
  const view = document.getElementById('view');
  if (state.info?.integrity_locked && !view.querySelector('.lock-banner, #integrity')) view.insertAdjacentHTML('afterbegin', lockBanner());
});

export async function refreshInfo() {
  state.info = await api.get('company.info');
  document.body.dataset.locked = state.info.integrity_locked ? '1' : '';
  const years = state.info.years.map((y) => Number(y.year));
  const saved = Number(localStorage.getItem('ideia.year.' + state.company));
  if (!state.year || !years.includes(state.year)) state.year = years.includes(saved) ? saved : Math.max(...years);
  renderChrome();
  return state.info;
}

function parseHash() {
  const raw = location.hash.replace(/^#\/?/, '');
  const [path, qs] = raw.split('?');
  const parts = path.split('/').filter(Boolean);
  return { parts, query: Object.fromEntries(new URLSearchParams(qs || '')) };
}

function renderChrome(route = '') {
  const nav = document.getElementById('nav');
  const sw = document.getElementById('company-switch');
  const right = document.getElementById('topbar-right');
  if (!state.company) {
    renderCtxNav(null);
    const help = parseHash().parts[0] === 'ajuda';
    nav.innerHTML = `<a href="#/" class="${help ? '' : 'active'}">Empresas</a>
      <a href="#/ajuda" class="nav-top ${help ? 'active' : ''}" ${help ? 'aria-current="page"' : ''}>${icon('ajuda')}<span>Ajuda</span></a>`;
    sw.innerHTML = '';
    right.innerHTML = '';
    renderSearchButton();
    return;
  }
  renderSearchButton();
  let cur = route || parseHash().parts.slice(2).join('/');
  let full = location.hash.replace(/^#\/c\/[^/]+\//, '');
  // endereço só com a secção (ex.: "estatisticas"): o ecrã aberto é o primeiro submenu dessa secção
  const items = NAV.flatMap((g) => g.items || []);
  if (cur && !items.some(([p]) => navActive(p, cur, full))) {
    const first = items.find(([p]) => p.startsWith(cur + '/'));
    if (first) { cur = first[0]; full = first[0]; }
  }
  const opened = openGroups();
  // sem acesso ao Pessoal (permissão por utilizador) o menu não mostra a secção
  const noPayroll = state.auth?.user && !state.auth.user.payroll;
  nav.innerHTML = NAV.filter((g) => !(noPayroll && g.key === 'pessoal')).map((g) => {
    if (!g.items) return `<a href="#/${cpath(g.href)}" class="nav-top ${navActive(g.href, cur, full) ? 'active' : ''}">${icon(g.key)}<span>${g.label}</span></a>`;
    const here = g.items.some(([p]) => navActive(p, cur, full));
    const open = here || opened.includes(g.key);
    return `<div class="nav-group ${here ? 'here' : ''}">
      <button type="button" class="nav-top" data-group="${g.key}" aria-expanded="${open}" aria-controls="nav-${g.key}">${icon(g.key)}<span>${g.label}</span><svg class="nav-chev" viewBox="0 0 24 24" aria-hidden="true"><path d="M9 6l6 6-6 6"/></svg></button>
      <div class="nav-sub" id="nav-${g.key}" ${open ? '' : 'hidden'}>${visible(g.items).map(([p, label]) => `<a href="#/${cpath(p)}" class="${navActive(p, cur, full) ? 'active' : ''}" ${navActive(p, cur, full) ? 'aria-current="page"' : ''}>${label}</a>`).join('')}</div></div>`;
  }).join('');
  renderCtxNav(NAV.find((g) => g.items?.some(([p]) => navActive(p, cur, full))), cur, full);
  nav.querySelectorAll('[data-group]').forEach((b) => {
    b.onclick = () => {
      const open = b.getAttribute('aria-expanded') !== 'true';
      b.setAttribute('aria-expanded', String(open));
      b.nextElementSibling.hidden = !open;
      const g = openGroups().filter((k) => k !== b.dataset.group);
      saveGroups(open ? [...g, b.dataset.group] : g);
    };
  });
  const opts = state.companies.map((c) => `<option value="${esc(c.id)}" ${c.id === state.company ? 'selected' : ''}>${esc(c.name)}</option>`).join('');
  sw.innerHTML = `<select aria-label="Empresa" id="company-select">${opts}<option value="">— Todas as empresas —</option></select>
    <div class="nav-all" role="group" aria-label="Secções do menu">
      <button type="button" data-nav-all="1" aria-controls="nav" title="Abrir todas as secções do menu">${chevAll('M7 9l5 5 5-5')}Expandir tudo</button>
      <button type="button" data-nav-all="0" aria-controls="nav" title="Fechar todas as secções do menu">${chevAll('M7 15l5-5 5 5')}Recolher tudo</button>
    </div>`;
  sw.querySelector('select').onchange = (e) => { e.target.value ? go(`c/${e.target.value}/painel`) : go(''); };
  // abrir/fechar todas as secções de uma vez; o estado fica guardado como quando se abre uma a uma
  sw.querySelectorAll('[data-nav-all]').forEach((b) => {
    b.onclick = () => {
      const open = b.dataset.navAll === '1';
      const keys = [];
      nav.querySelectorAll('[data-group]').forEach((t) => {
        t.setAttribute('aria-expanded', String(open));
        t.nextElementSibling.hidden = !open;
        keys.push(t.dataset.group);
      });
      saveGroups(open ? keys : []);
    };
  });
  if (state.info) {
    right.innerHTML = `<label class="small muted" style="display:flex;align-items:center;gap:6px"><span class="year-label">Exercício</span>
        <select id="year-select">${state.info.years.map((y) => `<option ${Number(y.year) === state.year ? 'selected' : ''}>${y.year}</option>`).join('')}</select></label>
        ${state.auth?.role === 'leitura' ? '<span class="badge warn" title="Pode consultar, imprimir e exportar, mas não alterar">Só leitura</span>' : ''}
        ${state.info.drafts ? `<a class="badge warn" href="#/${cpath('lancamentos?status=rascunho')}">${state.info.drafts} rascunho(s)</a>` : ''}`;
    right.querySelector('#year-select').onchange = (e) => {
      state.year = Number(e.target.value);
      localStorage.setItem('ideia.year.' + state.company, state.year);
      route_();
    };
  }
}

/** Menu de contexto no topo do conteúdo: os submenus da secção atual, com o ecrã aberto realçado. */
function renderCtxNav(group, cur, full) {
  const el = document.getElementById('ctx-nav');
  if (!group) { el.hidden = true; el.innerHTML = ''; return; }
  el.setAttribute('aria-label', `Menu de ${group.label}`);
  el.innerHTML = `<div class="ctx-nav-in">${visible(group.items).map(([p, label]) => {
    const on = navActive(p, cur, full);
    return `<a href="#/${cpath(p)}" class="${on ? 'active' : ''}" ${on ? 'aria-current="page"' : ''}>${label}</a>`;
  }).join('')}</div>`;
  el.hidden = false;
  // no telemóvel o menu desliza na horizontal: mostra o separador atual
  const on = el.querySelector('a.active');
  if (on && el.scrollWidth > el.clientWidth) on.scrollIntoView({ block: 'nearest', inline: 'center' });
}

export function setCrumbs(...items) {
  document.getElementById('crumbs').innerHTML = [state.info ? `<b>${esc(state.info.name)}</b>` : '<b>IDEIA Contabilidade</b>', ...items.map(esc)].join(' · ');
  document.title = [items[items.length - 1], state.info?.name, 'IDEIA Contabilidade'].filter(Boolean).join(' · ');
}

let routing = 0;
async function route_() {
  const my = ++routing;
  const { parts, query } = parseHash();
  // cada encaminhamento desenha numa caixa própria dentro de #view: se o utilizador mudar de ecrã antes de este acabar de
  // carregar, a caixa antiga sai da página e o que ainda chegar para ela já não tapa o ecrã novo
  const root = document.getElementById('view');
  const view = document.createElement('div');
  view.className = 'view-box';
  root.replaceChildren(view);
  helpObserver.disconnect();
  helpObserver.observe(view, { childList: true });
  document.getElementById('sidebar').classList.remove('open');
  // ecrã de onde se foi para a Ajuda: segue com "Comunicar um problema" (sem o identificador da empresa)
  if (!/^(c\/[^/]+\/)?ajuda(\/|$)/.test(parts.join('/'))) { try { sessionStorage.setItem('ideia.help.from', location.hash); } catch { /* sem armazenamento */ } }
  try {
    if (parts[0] !== 'c' || !parts[1]) {
      state.company = null; state.info = null; api.company = null;
      state.companies = await api.get('companies.list');
      renderChrome();
      const global = GLOBAL_ROUTES[parts[0]];
      currentHelp = null;
      if (global) {
        await global.render({ view, section: parts[0], params: parts.slice(1), query, state });
      } else {
        setCrumbs('Empresas');
        await home.render({ view, query, state });
      }
      if (my === routing) { currentHelp = global ? parts[0] : 'empresas'; attachHelp(view, currentHelp); refreshBell(); }
      return;
    }
    const id = parts[1];
    if (state.company !== id) {
      state.company = id; api.company = id; state.year = null; state.info = null;
      // dois encaminhamentos seguidos (ex.: entrada + hashchange) esperam pelo mesmo carregamento da empresa
      companyLoad = (async () => { state.companies = await api.get('companies.list'); await refreshInfo(); })();
      companyLoad.catch(() => { state.company = null; });
    }
    await companyLoad;
    if (my !== routing) return;
    // um encaminhamento intermédio (ex.: ida rápida à lista de empresas) pode ter limpo a empresa: recarrega
    if (state.company !== id || !state.info) {
      state.company = id; api.company = id;
      await refreshInfo();
      if (my !== routing) return;
    }
    currentHelp = null;
    const section = parts[2] || 'painel';
    const mod = ROUTES[section];
    renderChrome(parts.slice(2).join('/'));
    view.innerHTML = '<div class="loading">A carregar…</div>';
    if (!mod) { view.innerHTML = '<div class="empty">Página não encontrada.</div>'; return; }
    await mod.render({ view, section, params: parts.slice(3), query, state });
    if (my === routing && state.info?.integrity_locked && !view.querySelector('#integrity')) view.insertAdjacentHTML('afterbegin', lockBanner());
    if (my === routing) { currentHelp = helpKey(section, parts.slice(3)); attachHelp(view, currentHelp); refreshBell(); }
    if (my === routing) root.focus({ preventScroll: true });
  } catch (err) {
    if (err.auth) { view.innerHTML = ''; return; }
    console.error(err);
    window.IdeiaBug?.notify(err);
    view.innerHTML = `<div class="alert bad">${esc(err.message)}</div><p><a href="#/">Voltar às empresas</a></p>`;
  }
}
let companyLoad = null;
// ajuda contextual: os ecrãs que se redesenham sozinhos (ex.: depois de guardar) voltam a receber o botão "?"
let currentHelp = null;
const helpObserver = new MutationObserver((records) => { if (currentHelp) attachHelp(records[0].target, currentHelp); });
export const rerender = route_;

// ---------------------------------------------------------------- palavra-passe de acesso (opcional)
let loginShown = false;
function showLogin() {
  if (loginShown) return;
  loginShown = true;
  document.body.classList.add('locked');
  const box = document.createElement('div');
  box.className = 'login-screen';
  box.innerHTML = `<form class="card login-card" aria-label="Entrar">
      <img src="assets/img/icon.svg" alt="" width="40" height="40">
      <h1>IDEIA Contabilidade</h1>
      <p class="muted">Entre com o seu utilizador e palavra-passe.</p>
      <label class="sr-only" for="login-user">Utilizador</label>
      <input id="login-user" autocomplete="username" placeholder="Utilizador" autocapitalize="none">
      <label class="sr-only" for="login-pw">Palavra-passe</label>
      <input type="password" id="login-pw" autocomplete="current-password" placeholder="Palavra-passe" required>
      <p class="neg small" id="login-err" role="alert"></p>
      <button class="primary" type="submit">Entrar</button>
      <p class="small muted">Esqueceu-se? Peça ao administrador para lhe definir uma nova. Se ninguém se lembrar, quem instalou a aplicação pode apagar o ficheiro <span class="mono">acesso.json</span> na pasta de dados.</p></form>`;
  document.body.appendChild(box);
  const pw = box.querySelector('#login-pw');
  const user = box.querySelector('#login-user');
  try { user.value = localStorage.getItem('ideia.user') || ''; } catch { /* sem armazenamento */ }
  (user.value ? pw : user).focus();
  box.querySelector('form').onsubmit = async (e) => {
    e.preventDefault();
    const btn = box.querySelector('button');
    btn.disabled = true;
    try {
      await api.post('auth.login', { username: user.value, password: pw.value });
      try { localStorage.setItem('ideia.user', user.value); } catch { /* sem armazenamento */ }
      box.remove();
      loginShown = false;
      document.body.classList.remove('locked');
      await applyAuth(false);
      route_();
    } catch (err) {
      box.querySelector('#login-err').textContent = err.message;
      pw.select();
    } finally { btn.disabled = false; }
  };
}
// modo servidor sem utilizadores: criar o primeiro contabilista com o código de instalação
function showSetup() {
  if (loginShown) return;
  loginShown = true;
  document.body.classList.add('locked');
  const box = document.createElement('div');
  box.className = 'login-screen';
  box.innerHTML = `<form class="card login-card" aria-labelledby="setup-title">
      <img src="assets/img/icon.svg" alt="" width="40" height="40">
      <h1 id="setup-title">Criar o primeiro contabilista</h1>
      <p class="muted small">Esta instalação está num servidor e ainda não tem utilizadores. Indique o código de instalação
        (ficheiro <span class="mono">codigo-instalacao.txt</span> na pasta de dados do servidor, ou o valor de <span class="mono">IDEIA_SETUP_CODE</span>)
        e crie o utilizador do contabilista (administrador). Depois, em "Utilizadores e acessos", crie os restantes.</p>
      <label for="setup-code">Código de instalação</label>
      <input id="setup-code" autocomplete="off" autocapitalize="characters" required>
      <label for="setup-user">Utilizador</label>
      <input id="setup-user" autocomplete="username" autocapitalize="none" required>
      <label for="setup-name">Nome</label>
      <input id="setup-name" autocomplete="name">
      <label for="setup-pw">Palavra-passe (mínimo 8 caracteres)</label>
      <input type="password" id="setup-pw" autocomplete="new-password" minlength="8" required>
      <p class="neg small" id="setup-err" role="alert"></p>
      <button class="primary" type="submit">Criar e entrar</button></form>`;
  document.body.appendChild(box);
  box.querySelector('#setup-code').focus();
  box.querySelector('form').onsubmit = async (e) => {
    e.preventDefault();
    const btn = box.querySelector('button');
    btn.disabled = true;
    const v = (id) => box.querySelector(id).value;
    try {
      await api.post('auth.setup', { code: v('#setup-code'), username: v('#setup-user'), name: v('#setup-name') || v('#setup-user'), password: v('#setup-pw') });
      try { localStorage.setItem('ideia.user', v('#setup-user')); } catch { /* sem armazenamento */ }
      box.remove();
      loginShown = false;
      document.body.classList.remove('locked');
      await applyAuth(false);
      route_();
    } catch (err) {
      box.querySelector('#setup-err').textContent = err.message;
    } finally { btn.disabled = false; }
  };
}
// rede local sem utilizadores: noutro computador não se entra (os acessos criam-se no computador da instalação)
function showBlocked() {
  if (loginShown) return;
  loginShown = true;
  document.body.classList.add('locked');
  const box = document.createElement('div');
  box.className = 'login-screen';
  box.innerHTML = `<div class="card login-card" role="alert">
      <img src="assets/img/icon.svg" alt="" width="40" height="40">
      <h1>Acesso pela rede ainda não configurado</h1>
      <p class="muted">Para usar o programa a partir de outro computador, crie primeiro os utilizadores no computador onde ele está instalado
        (Empresa e cópias → Utilizadores e acessos). Depois entre aqui com o seu utilizador.</p></div>`;
  document.body.appendChild(box);
}
// 401 da API: volta a ler o estado para mostrar o ecrã certo (entrar, criar o primeiro contabilista ou sem acesso)
window.addEventListener('ideia:auth', () => { applyAuth(true).catch(showLogin); });
export async function logout() { await api.post('auth.logout'); renderUserMenu(null); hideBell(); showLogin(); }

// impressão sem atributos onclick (a política de segurança de conteúdos bloqueia scripts em linha)
document.addEventListener('click', (e) => { if (e.target.closest('[data-print]')) window.print(); });

/**
 * Tabelas mais largas do que o ecrã (sobretudo no telemóvel) deslocam-se na horizontal: a zona tem de se alcançar pelo
 * teclado e ter nome para os leitores de ecrã (WCAG 2.1.1). Só as que de facto deslocam ganham tabindex.
 */
let scrollMarkPending = false;
function markScrollRegions() {
  if (scrollMarkPending) return;
  scrollMarkPending = true;
  requestAnimationFrame(() => {
    scrollMarkPending = false;
    for (const w of document.querySelectorAll('.table-wrap')) {
      if (w.scrollWidth > w.clientWidth + 1) {
        if (!w.hasAttribute('tabindex')) {
          w.tabIndex = 0;
          w.setAttribute('role', 'region');
          const caption = w.querySelector('caption')?.textContent || w.closest('.card, section')?.querySelector('h2, h3')?.textContent || 'Tabela';
          w.setAttribute('aria-label', `${caption.trim()} (deslize para ver mais colunas)`);
          w.dataset.scrollMarked = '1';
        }
      } else if (w.dataset.scrollMarked) {
        w.removeAttribute('tabindex'); w.removeAttribute('role'); w.removeAttribute('aria-label'); delete w.dataset.scrollMarked;
      }
    }
  });
}
new MutationObserver(markScrollRegions).observe(document.body, { childList: true, subtree: true });
window.addEventListener('resize', markScrollRegions);

window.addEventListener('hashchange', route_);
// F1 abre a Ajuda no tema do ecrã aberto (ou o índice); dentro da Ajuda não faz nada
document.addEventListener('keydown', (e) => {
  if (e.key !== 'F1' || e.ctrlKey || e.metaKey || e.altKey || document.body.classList.contains('locked')) return;
  e.preventDefault();
  if (/^#\/(c\/[^/]+\/)?ajuda(\/|$|\?)/.test(location.hash)) return;
  location.hash = helpHref(currentHelp && hasHelp(currentHelp) ? currentHelp : '');
});
document.getElementById('menu-btn').onclick = () => document.getElementById('sidebar').classList.toggle('open');
// (o registo para o IdeiaBugCatcher é feito por assets/js/bugcatcher.js)
window.addEventListener('unhandledrejection', (e) => { if (!e.reason?.auth) toast(e.reason?.message || String(e.reason), 'bad'); });
/** Mostra quem está ligado (avatar no canto superior direito) e o perfil (atributo data-role no <body>). Devolve o estado. */
export async function applyAuth(rerouteIfLocked = true) {
  const a = await api.get('auth.status');
  state.auth = a;
  renderUserMenu(a, { logout, refresh: () => applyAuth(false) });
  document.body.dataset.role = a.role || 'admin';
  document.body.dataset.mode = a.mode || 'local';
  if (rerouteIfLocked && !a.logged) {
    if (a.needs_setup) showSetup();
    else if (a.remote_blocked) showBlocked();
    else showLogin();
  }
  if (a.logged) {
    // termos de utilização aceites antes de trabalhar; depois o sino (notificações e aviso de atualização)
    await ensureTerms();
    initNotifications({ go, state });
  } else {
    hideBell();
  }
  return a;
}
// pesquisa global: os ecrãs do menu (com os que não têm entrada própria) procuram-se sem ir ao servidor
const EXTRA_SCREENS = [['calendario', 'Calendário fiscal', 'Painel'], ['notificacoes', 'Notificações', 'Sistema'], ['arranque', 'Assistente de arranque', 'Dados e configuração'],
  ['vendas/novo?type=FT', 'Nova fatura', 'Vendas'], ['lancamento/novo', 'Novo lançamento', 'Contabilidade'], ['calendario/feriados', 'Feriados e dias de trabalho', 'Calendário']];
initSearch({
  state, go, cpath,
  // textos da Ajuda: abrem o tema na área de Ajuda da empresa aberta
  help: (q) => searchHelp(q, 4).map((x) => ({ href: 'ajuda/' + x.key, label: x.title, sub: x.snippet })),
  screens: () => {
    const noPayroll = state.auth?.user && !state.auth.user.payroll;
    return [...NAV.filter((g) => !(noPayroll && g.key === 'pessoal')).flatMap((g) => (g.items ? visible(g.items).map(([p, l]) => [p, l, g.label]) : [[g.href, g.label, '']])),
      ...EXTRA_SCREENS];
  },
});
applyAuth().then((a) => { if (a.logged) route_(); }).catch(() => route_());
