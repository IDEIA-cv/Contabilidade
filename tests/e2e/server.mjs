// Modo servidor atrás de um Apache real (HTTPS): pastas internas fechadas, cabeçalhos, API fechada sem sessão,
// primeiro contabilista com o código de instalação, e aviso de conflito com o mesmo rascunho aberto em dois separadores.
// Uso: BASE=https://<ip>:8443 HTTP_BASE=http://<ip>:8081 CODE=XXXX-XXXX-XXXX node tests/e2e/server.mjs
//   (use o IP da máquina e não 127.0.0.1: os pedidos do próprio servidor não exigem HTTPS)
//   NODE_TLS_REJECT_UNAUTHORIZED=0 para um certificado de teste.
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');
import { mkdirSync } from 'node:fs';

const BASE = (process.env.BASE || '').replace(/\/$/, '');
const HTTP_BASE = (process.env.HTTP_BASE || '').replace(/\/$/, '');
const CODE = process.env.CODE || '';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });
if (!BASE || !CODE) { console.error('Defina BASE e CODE.'); process.exit(2); }

const errors = [];
const fail = (m) => { errors.push(m); console.log('FALHA', m); };
const ok = (m) => console.log('ok', m);

// ---------------------------------------------------------------- 1. HTTP: pastas internas, listagens e cabeçalhos
const internal = ['data/', 'data/index.html', 'data/acesso.json', 'data/codigo-instalacao.txt', 'src/Api.php', 'src/', 'database/schema.sql', 'tests/run.php',
  'tools/backup.php', 'tools/portable/launcher.php', 'docs/21-servidor.md', 'resources/', 'config.php', 'config.sample.php', 'README.md', 'CONTRIBUTING.md',
  '.git/HEAD', '.github/workflows/portatil.yml', '.htaccess', '.gitignore', 'assets/', 'assets/js/'];
for (const p of internal) {
  const r = await fetch(`${BASE}/${p}`, { redirect: 'manual' });
  if (r.status === 200) fail(`/${p} acessível (HTTP 200)`);
}
ok(`${internal.length} caminhos internos fechados`);
for (const p of ['', 'assets/js/main.js', 'assets/css/app.css', 'assets/img/icon.svg']) {
  const r = await fetch(`${BASE}/${p}`);
  if (r.status !== 200) fail(`/${p} devia abrir (HTTP ${r.status})`);
}
const home = await fetch(`${BASE}/`);
const h = Object.fromEntries(home.headers);
for (const k of ['content-security-policy', 'x-content-type-options', 'x-frame-options', 'referrer-policy', 'strict-transport-security']) if (!h[k]) fail(`cabeçalho ${k} em falta`);
if (h['x-powered-by']) fail('X-Powered-By revela o PHP');
const js = Object.fromEntries((await fetch(`${BASE}/assets/js/main.js`)).headers);
if (js['x-content-type-options'] !== 'nosniff') fail('ficheiros estáticos sem nosniff');
ok('cabeçalhos de segurança');
const ping = await (await fetch(`${BASE}/api.php?action=ping`)).json();
if (ping.data?.php || ping.data?.data_dir || ping.data?.sqlite) fail('ping revela versões ou pastas');
if (ping.data?.mode !== 'servidor') fail('modo servidor não ativo: ' + JSON.stringify(ping));
const closed = await fetch(`${BASE}/api.php?action=companies.list`);
if (closed.status !== 401) fail(`API sem sessão devia dar 401 (deu ${closed.status})`);
if (HTTP_BASE) {
  const r = await fetch(`${HTTP_BASE}/`, { redirect: 'manual' });
  const t = await r.text();
  if (r.status !== 403 || !t.includes('Ligação insegura')) fail(`HTTP devia ser recusado (HTTP ${r.status})`);
  const a = await fetch(`${HTTP_BASE}/api.php?action=auth.status`);
  if (a.status !== 403) fail(`API por HTTP devia dar 403 (deu ${a.status})`);
  ok('HTTP recusado');
}
ok('API fechada e ping reduzido');

// ---------------------------------------------------------------- 2. Browser: primeiro contabilista e conflito de edição
const browser = await chromium.launch();
const ctx = await browser.newContext({ ignoreHTTPSErrors: true, viewport: { width: 1360, height: 900 } });
const page = await ctx.newPage();
page.on('pageerror', (e) => fail(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) fail(`[http ${r.status()}] ${r.url()}`); });

await page.goto(`${BASE}/`);
await page.waitForSelector('#setup-code');
await page.screenshot({ path: `${OUT}servidor-primeiro-contabilista.png` });
await page.fill('#setup-code', 'ERRADO');
await page.fill('#setup-user', 'contabilista');
await page.fill('#setup-pw', 'segredo-forte-9');
await page.click('.login-card button[type=submit]');
await page.waitForFunction(() => document.querySelector('#setup-err')?.textContent.includes('Código'));
ok('código errado recusado');
await page.fill('#setup-code', CODE.toLowerCase());
await page.fill('#setup-name', 'Contabilista');
await page.click('.login-card button[type=submit]');
// termos de utilização (v0.13): o primeiro administrador aceita-os antes de trabalhar
await page.waitForSelector('.terms-card');
await page.check('#terms-ok');
await page.click('.terms-card button[type=submit]');
await page.waitForSelector('.content h1:has-text("Empresas")');
ok('termos de utilização aceites pelo primeiro contabilista');
const foot = await page.textContent('.sidebar-foot');
if (!foot.includes('no servidor')) fail('rodapé devia dizer "dados guardados no servidor"');
ok('primeiro contabilista criado');

// empresa, cliente e um rascunho de fatura
const api = (action, body) => page.evaluate(async ([a, b]) => {
  const r = await fetch(`api.php?action=${a}${b?.c ? `&c=${b.c}` : ''}`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify(b) });
  return r.json();
}, [action, body]);
const comp = await api('companies.create', { name: 'Empresa Servidor', nif: '200000001', year: 2026 });
if (!comp.ok) fail('criar empresa: ' + comp.error);
const c = comp.data.id;
const cli = await api('thirdparties.save', { c, name: 'Cliente Servidor', nif: '123456789', kind: 'C' });
const doc = await api('sales.save', { c, type: 'FT', date: '2026-01-15', third_party: cli.data.id, lines: [{ description: 'Serviço', qty: '1', price: '1000' }] });
if (!doc.ok) fail('rascunho: ' + doc.error);

// diagnóstico: só avisos esperados (cópia externa ainda não feita; pasta de dados de teste)
await page.goto(`${BASE}/?r=${Date.now()}#/`);
await page.waitForSelector('.content h1:has-text("Empresas")');
await page.waitForTimeout(800);
const bad = await page.$$eval('.content .alert.bad', (els) => els.map((e) => e.innerText));
if (bad.length) fail('diagnóstico com problemas: ' + bad.join(' | '));
await page.screenshot({ path: `${OUT}servidor-empresas.png`, fullPage: true });

const url = `${BASE}/#/c/${c}/vendas/${doc.data.id}`;
const a = page;
const b = await ctx.newPage();
await a.goto(url); await a.waitForSelector('#save');
await b.goto(url); await b.waitForSelector('#save');
await a.fill('#notes', 'Gravado no separador A');
await a.click('#save');
await a.waitForSelector('.toast:has-text("Rascunho guardado")');
await a.click('#save'); // a mesma pessoa volta a gravar: a revisão foi atualizada, não há conflito
await a.waitForTimeout(600);
await b.fill('#notes', 'Gravado no separador B');
await b.click('#save');
await b.waitForSelector('.toast:has-text("foi alterado")');
await b.screenshot({ path: `${OUT}servidor-conflito.png` });
const toastsA = await a.$$eval('.toast', (els) => els.map((e) => e.innerText).join(' | '));
if (toastsA.includes('foi alterado')) fail('o separador A teve conflito consigo próprio');
const notes = await a.evaluate(async ([cc, id]) => (await (await fetch(`api.php?action=sales.get&c=${cc}&id=${id}`)).json()).data.notes, [c, doc.data.id]);
if (notes !== 'Gravado no separador A') fail(`ficou "${notes}" em vez do texto do separador A`);
ok('conflito de edição avisado e alteração do outro separador preservada');

// avatar (v0.12.1): iniciais, menu com teclado, a minha conta muda o nome
const initials = (await a.textContent('#avatar-btn .avatar') || '').trim();
if (!/^[A-ZÀ-Ý]{1,2}$/u.test(initials)) fail(`avatar sem iniciais ("${initials}")`);
await a.click('#avatar-btn');
await a.waitForSelector('#user-pop:not([hidden])');
if (!(await a.locator('#user-pop [data-act=access]').count())) fail('contabilista sem "Utilizadores e acessos" no menu do avatar');
await a.keyboard.press('Escape');
if (!(await a.isHidden('#user-pop')) || (await a.evaluate(() => document.activeElement?.id)) !== 'avatar-btn') fail('Escape não fecha o menu ou não devolve o foco ao avatar');
await a.click('#avatar-btn');
await a.click('#user-pop [data-act=account]');
await a.waitForSelector('#acc-name');
await a.fill('#acc-name [name=name]', 'Rita Contabilista');
await a.click('.modal footer button.primary');
await a.waitForFunction(() => document.querySelector('#avatar-btn .avatar')?.textContent.trim() === 'RC');
await a.screenshot({ path: `${OUT}servidor-avatar.png` });
ok('avatar com menu e mudança do próprio nome');

// histórico de atividade: a minha atividade (avatar) e filtro por utilizador no histórico da empresa
await a.click('#avatar-btn');
await a.click('#user-pop [data-act=activity]');
await a.waitForSelector('h1:has-text("A minha atividade")');
await a.waitForFunction(() => /registo/.test(document.querySelector('#act-count')?.textContent || '') && document.querySelector('table.activity tbody a'));
const users = new Set(await a.$$eval('table.activity tbody tr td:nth-child(2)', (tds) => tds.map((t) => t.innerText.trim())));
if ([...users].some((u) => u !== 'contabilista')) fail(`a minha atividade mostra outros utilizadores: ${[...users].join(', ')}`);
await a.goto(`${BASE}/#/c/${c}/atividade`);
await a.waitForSelector('#act-f [name=user]');
await a.selectOption('#act-f [name=user]', 'contabilista');
await a.check('#act-f [name=access]');
await a.waitForFunction(() => /Entradas e utilizadores/.test(document.querySelector('table.activity tbody')?.innerText || ''));
ok('histórico de atividade por utilizador (com entradas)');

// sair (menu do avatar) e voltar a entrar
await a.click('#avatar-btn');
await a.click('#logout');
await a.waitForSelector('#login-pw');
await a.fill('#login-user', 'contabilista');
await a.fill('#login-pw', 'segredo-forte-9');
await a.click('.login-card button[type=submit]');
await a.waitForSelector('.content h1');
ok('sair e entrar');

await browser.close();
if (errors.length) { console.log(`\n${errors.length} falha(s)`); process.exit(1); }
console.log('\nservidor: tudo ok');
