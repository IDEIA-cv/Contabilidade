// Percurso de qualidade por todos os ecrãs (revisão de qualidade): em cada ecrã, nos temas claro e escuro, auditoria axe
// (WCAG 2.1 A/AA e boas práticas), erros na consola, respostas 5xx da API e deslocamento horizontal a 390 px.
// Os ecrãs vêm do menu (NAV em assets/js/main.js) e das fichas abertas a partir das listas (primeira ligação de cada tipo).
//   BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda AXE=/caminho/axe.min.js node tests/quality/crawl.mjs
import { createRequire } from 'node:module';
import { readFileSync, existsSync } from 'node:fs';
import { fileURLToPath } from 'node:url';
import { dirname, join } from 'node:path';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const AXE = process.env.AXE || (() => { try { return require.resolve('axe-core/axe.min.js'); } catch { return ''; } })();
if (!AXE || !existsSync(AXE)) { console.error('axe-core não encontrado (defina AXE=/caminho/axe.min.js)'); process.exit(2); }
const axeSrc = readFileSync(AXE, 'utf8');

const main = readFileSync(join(ROOT, 'assets/js/main.js'), 'utf8');
const nav = main.slice(main.indexOf('const NAV = ['), main.indexOf('];', main.indexOf('const NAV = [')));
const routes = new Set(['painel', ...[...nav.matchAll(/\['([^']+)', '[^']+'\]/g)].map((m) => m[1])]);
const globals = ['', 'notificacoes', 'atualizacoes'];
// formulários e ecrãs sem entrada no menu
const extra = ['arranque', 'arranque?passo=inicio', 'arranque?passo=fiscal', 'vendas/novo', 'compras/novo?type=FC', 'lancamento/novo', 'imobilizado/novo', 'calendario', 'calendario/feriados', 'avencas/novo'];
for (const e of extra) routes.add(e);

const browser = await chromium.launch();
const ctx = await browser.newContext({ bypassCSP: true, viewport: { width: 1360, height: 900 } });
const page = await ctx.newPage();
let errs = [];
page.on('console', (m) => { if (m.type() === 'error') errs.push(`[consola] ${m.text().slice(0, 200)}`); });
page.on('pageerror', (e) => errs.push(`[js] ${e.message.slice(0, 200)}`));
page.on('response', (r) => { if (r.status() >= 500) errs.push(`[http ${r.status()}] ${r.url().slice(0, 160)}`); });

const results = [];
async function settle() {
  await page.waitForLoadState('networkidle').catch(() => {});
  await page.waitForTimeout(250);
}
async function audit(hash, label) {
  errs = [];
  const issues = [];
  for (const theme of ['light', 'dark']) {
    await page.setViewportSize({ width: 1360, height: 900 });
    await page.evaluate((t) => { localStorage.setItem('ideia.theme', t); document.documentElement.dataset.theme = t; }, theme);
    await page.goto(`${BASE}/?t=${Date.now()}#/${hash}`);
    await settle();
    if (!(await page.evaluate(() => !!window.axe))) await page.addScriptTag({ content: axeSrc });
    const r = await page.evaluate(async () => {
      const res = await window.axe.run(document, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa', 'best-practice'] } });
      window.__axePasses = res.passes.length;
      return res.violations.map((v) => `${v.id} (${v.nodes.length}): ${v.nodes[0]?.target?.join(' ')}`);
    });
    for (const v of r) issues.push(`[axe ${theme}] ${v}`);
    if (!(await page.evaluate(() => window.__axePasses > 0))) issues.push('[axe] não correu');
  }
  // ecrãs que abrem um diálogo de propósito (ex.: assistente do Pessoal): a auditoria acima já o incluiu; fecha-o
  if (await page.$('.modal')) { await page.keyboard.press('Escape'); await settle(); }
  await page.setViewportSize({ width: 390, height: 844 });
  await settle();
  const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  if (over > 1) issues.push(`[390px] desloca ${over}px na horizontal`);
  // teste de injeção (XSS=1, empresa preparada com tests/quality/xss-prepare.php): nenhum texto pode virar HTML
  if (process.env.XSS) {
    const inj = await page.$$eval('[data-xss]', (els) => els.map((e) => e.outerHTML.slice(0, 80))).catch(() => []);
    if (inj.length) issues.push(`[injeção] ${inj.length} elemento(s) criados a partir de texto: ${inj[0]}`);
  }
  const alerts = await page.$$eval('.alert.bad', (els) => els.map((e) => e.textContent.trim().slice(0, 120))).catch(() => []);
  for (const a of alerts) issues.push(`[alerta] ${a}`);
  issues.push(...errs);
  // ajuda (?): ecrãs com título e sem botão de ajuda ficam numa lista à parte (não é falha)
  const noHelp = await page.evaluate(() => !!document.querySelector('#view .page-head h1') && !document.querySelector('#view .help-btn')).catch(() => false);
  results.push({ hash, label, issues, noHelp });
  console.log(`${issues.length ? 'FALHA' : 'ok   '} ${label || hash}${issues.length ? '\n    ' + issues.join('\n    ') : ''}`);
}

await page.goto(`${BASE}/`);
// termos de utilização aceites antes do percurso (senão o diálogo tapa todos os ecrãs)
await page.evaluate(async () => {
  const t = await (await fetch('api.php?action=terms.status')).json();
  if (t.ok && !t.data.accepted) await fetch(`api.php?action=terms.accept&version=${t.data.version}`, { method: 'POST', headers: { 'X-Requested-With': 'IDEIA', 'Content-Type': 'application/json' }, body: '{}' });
});
await settle();
const c = `c/${COMPANY}`;
const details = new Set();
for (const g of globals) await audit(g, `/${g}`);
for (const r of routes) {
  await audit(`${c}/${r}`, r);
  // fichas a partir da lista: primeira ligação de cada forma (ex.: vendas/123, terceiros/5)
  await page.setViewportSize({ width: 1360, height: 900 });
  const links = await page.$$eval('#view a[href^="#/c/"]', (as) => as.map((a) => a.getAttribute('href'))).catch(() => []);
  // listas com linhas clicáveis (tr[data-id]): abre a primeira e guarda o endereço da ficha
  const row = await page.$('#view tbody tr[data-id]');
  if (row) {
    const before = await page.evaluate(() => location.hash);
    await row.click().catch(() => {});
    await settle();
    const after = await page.evaluate(() => location.hash);
    if (after !== before) links.push(after);
  }
  for (const h of links) {
    const path = h.replace(/^#\//, '');
    if (!/\/\d+(\/|$|\?)/.test(path)) continue;
    const shape = path.replace(/\d+/g, 'N');
    if ([...details].some((d) => d.replace(/\d+/g, 'N') === shape)) continue;
    details.add(path);
  }
}
// fichas sem lista clicável no ecrã inicial: primeiro registo pela API
for (const [action, prefix] of [['payroll.runs', 'pessoal/processamento/'], ['assets.list', 'imobilizado/'], ['recurring.list', 'avencas/']]) {
  const id = await page.evaluate(async ([a, co]) => {
    const r = await (await fetch(`api.php?action=${a}&c=${co}`)).json();
    const rows = Array.isArray(r.data) ? r.data : (r.data?.rows || r.data?.items || []);
    return rows[0]?.id ?? null;
  }, [action, COMPANY]);
  if (id) details.add(`${c}/${prefix}${id}`);
}
for (const d of details) await audit(d, d.replace(`${c}/`, ''));
await browser.close();
const bad = results.filter((r) => r.issues.length);
const noHelp = results.filter((r) => r.noHelp).map((r) => r.label || r.hash);
console.log(`\nEcrãs sem ajuda (?): ${noHelp.length}${noHelp.length ? ' — ' + noHelp.join(', ') : ''}`);
console.log(`\n${results.length} ecrãs, ${bad.length} com falhas, ${bad.reduce((n, r) => n + r.issues.length, 0)} problemas`);
process.exit(bad.length ? 1 : 0);
