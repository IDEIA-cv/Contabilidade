// v0.26: pesquisa global de ponta a ponta no browser (empresa de demonstração). Botão e Ctrl+K, resultados por grupo
// (ecrãs, clientes, documentos, contas…), sem acentos, setas + Enter abrem o resultado, valor procura totais, Esc fecha
// e devolve o foco, telemóvel (botão só com o ícone) e sem empresa aberta não há pesquisa.
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/pesquisa.mjs
import { createRequire } from 'node:module';
import { mkdirSync, readFileSync } from 'node:fs';
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
// acessibilidade do diálogo com axe-core, quando instalado (como em tests/quality/crawl.mjs)
const AXE = process.env.AXE || (() => { try { return require.resolve('axe-core/axe.min.js'); } catch { return ''; } })();

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const ctx = await browser.newContext({ bypassCSP: true, viewport: { width: 1360, height: 900 } }); // bypassCSP: só para injetar o axe
const page = await ctx.newPage();
const errors = [];
page.on('console', (m) => { if (m.type() === 'error') errors.push(`[console] ${m.text()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });
const fail = (m) => { errors.push(m); console.log('FALHA', m); };
const ok = (m) => console.log('ok', m);
const expect = (cond, m) => (cond ? ok(m) : fail(m));
const results = async () => page.$$eval('#gs-list [role=option]', (os) => os.map((o) => ({ label: o.querySelector('.gs-label').textContent, href: o.dataset.href, sel: o.getAttribute('aria-selected') })));
const heads = async () => page.$$eval('#gs-list .gs-head', (hs) => hs.map((h) => h.textContent));
const typeAndWait = async (q) => {
  await page.evaluate(() => { document.querySelector('#gs-status').textContent = ''; });
  await page.fill('#gs-input', q);
  await page.waitForFunction(() => /resultado|Nada encontrado/.test(document.querySelector('#gs-status')?.textContent || ''), null, { timeout: 15000 });
};

// sem empresa: sem botão e o atalho não faz nada
await page.goto(`${BASE}/?r=${Date.now()}#/`);
await page.waitForSelector('.content h1');
expect(!(await page.isVisible('#search-open')), 'sem empresa aberta não há botão de pesquisa');
await page.keyboard.press('Control+K');
expect(!(await page.isVisible('#gs-input')), 'Ctrl+K sem empresa não abre');

// com empresa: botão e Ctrl+K
await page.goto(`${BASE}/?r=${Date.now()}#/c/${COMPANY}/painel`);
await page.waitForSelector('.kpi');
expect(await page.isVisible('#search-open'), 'botão "Pesquisar" na barra do topo');
await page.keyboard.press('Control+K');
await page.waitForSelector('#gs-input');
expect(await page.evaluate(() => document.activeElement?.id === 'gs-input'), 'o campo fica com o foco');
await typeAndWait('atlantico');
let h = await heads();
expect(h.includes('Clientes e fornecedores') && h.includes('Documentos de venda'), `grupos: ${h.join(', ')}`);
let r = await results();
expect(r.some((x) => x.label.includes('Atlântico')), 'sem acentos encontra "Atlântico"');
expect(r[0].sel === 'true', 'o primeiro resultado fica escolhido');
expect((await page.$$('#gs-list mark')).length > 0, 'parte encontrada realçada');
await page.screenshot({ path: `${OUT}pesquisa-01-resultados.png` });
if (AXE) {
  await page.addScriptTag({ content: readFileSync(AXE, 'utf8') });
  const v = await page.evaluate(async () => (await window.axe.run('.gs-modal', { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] } })).violations.map((x) => `${x.id}: ${x.nodes.length}`));
  expect(!v.length, `diálogo sem erros de acessibilidade (axe)${v.length ? ': ' + v.join(', ') : ''}`);
}

// setas e Enter: abre o primeiro documento de venda
const firstSale = r.findIndex((x) => x.href.startsWith('vendas/'));
for (let i = 0; i < firstSale; i++) await page.keyboard.press('ArrowDown');
r = await results();
expect(r[firstSale].sel === 'true', 'seta para baixo muda a escolha');
await page.keyboard.press('Enter');
await page.waitForURL(new RegExp(`/${r[firstSale].href.replace('/', '\\/')}$`), { timeout: 15000 });
expect(!(await page.isVisible('#gs-input')), 'Enter abre e fecha a pesquisa');

// ecrãs do menu e contas
await page.click('#search-open');
await typeAndWait('balancete');
r = await results();
expect(r.some((x) => x.href === 'relatorios/balancete'), 'encontra o ecrã "Balancete"');
await typeAndWait('211');
r = await results();
expect(r.some((x) => x.href === 'relatorios/razao?account=211'), 'encontra a conta 211 pelo código');

// valor: documentos com esse total
await typeAndWait('190 037,50');
r = await results();
expect(r.some((x) => x.href.startsWith('vendas/')), 'valor encontra documentos com esse total');

// nada encontrado e Esc
await typeAndWait('zzzzqqq');
expect((await page.innerText('#gs-status')).includes('Nada encontrado'), 'mensagem quando não há resultados');
await page.keyboard.press('Escape');
expect(!(await page.isVisible('#gs-input')), 'Esc fecha');
expect(await page.evaluate(() => document.activeElement?.id === 'search-open'), 'o foco volta ao botão');

// telemóvel: só o ícone, sem transbordar
await page.setViewportSize({ width: 390, height: 844 });
await page.waitForTimeout(300);
expect(!(await page.isVisible('.search-label')), 'no telemóvel o botão mostra só o ícone');
const wide = await page.evaluate(() => [...document.querySelectorAll('.topbar *')].filter((e) => !e.closest('.crumbs') && e.getBoundingClientRect().right > window.innerWidth + 1).map((e) => e.id || e.className || e.tagName));
expect(!wide.length, `barra do topo sem transbordar a 390 px ${wide.join(' ')}`);
await page.click('#search-open');
await typeAndWait('sodade');
await page.screenshot({ path: `${OUT}pesquisa-02-telemovel.png` });

await browser.close();
if (errors.length) {
  console.log(`\n${errors.length} problema(s):\n` + errors.join('\n'));
  process.exit(1);
}
console.log('\npesquisa global: tudo certo');
