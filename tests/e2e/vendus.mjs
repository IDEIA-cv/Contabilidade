// Importação do Vendus de ponta a ponta no browser, com uma API fingida (tests/support/fake-vendus.php): cria uma empresa,
// recusa a chave errada, importa (com pausa pelo limite de pedidos e um documento que não bate), compara e mostra o documento.
// Arranca o seu próprio programa (pasta de dados temporária) com IDEIA_VENDUS_URL a apontar para a API fingida.
// Uso: node tests/e2e/vendus.mjs
import { createRequire } from 'node:module';
import { mkdirSync, mkdtempSync, readFileSync, rmSync, existsSync, readdirSync } from 'node:fs';
import { execFileSync, spawn } from 'node:child_process';
import { tmpdir } from 'node:os';
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const AXE = process.env.AXE || (() => { try { return require.resolve('axe-core/axe.min.js'); } catch { return ''; } })();
const BASE = 'http://127.0.0.1:8797';
const ROOT = new URL('../../', import.meta.url).pathname;
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });
const WROTE = `${tmpdir()}/ideia-fake-vendus-escrita`;
for (const f of [WROTE, `${tmpdir()}/ideia-fake-vendus-429`]) rmSync(f, { force: true });

const fake = spawn('php', ['-S', '127.0.0.1:8798', new URL('../support/fake-vendus.php', import.meta.url).pathname], { stdio: 'ignore' });
const data = mkdtempSync(`${tmpdir()}/ideia-vendus-`);
const env = { ...process.env, IDEIA_DATA_DIR: data, IDEIA_VENDUS_URL: 'http://127.0.0.1:8798/ws/v1.1', NO_PROXY: '127.0.0.1', no_proxy: '127.0.0.1' };
execFileSync('php', [`${ROOT}tools/seed-demo.php`, data, '--aceitar-termos'], { env, stdio: 'ignore' });
const app = spawn('php', ['-S', '127.0.0.1:8797', `${ROOT}tools/portable/router.php`], { env, stdio: 'ignore' });
for (let i = 0; i < 50; i++) { try { await fetch(BASE); break; } catch { await new Promise((r) => { setTimeout(r, 100); }); } }
const errors = [];
const expect = (cond, m) => { console.log(cond ? 'ok' : 'FALHA', m); if (!cond) errors.push(m); };
const browser = await chromium.launch();
try {
  const ctx = await browser.newContext({ bypassCSP: true, viewport: { width: 1360, height: 900 }, deviceScaleFactor: 2 });
  const page = await ctx.newPage();
  page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
  page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });
  const y = new Date().getFullYear();
  await page.goto(BASE);
  const id = await page.evaluate(async (year) => {
    const r = await fetch('api.php?action=companies.create', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify({ name: `Vendus ${Date.now()}`, nif: '200000001', year }) });
    return (await r.json()).data.id;
  }, y);
  await page.goto(`${BASE}/#/c/${id}/importar`);
  await page.click('text=Abrir importação do Vendus');
  await page.waitForSelector('#vd-form');
  await page.click('text=Ver o guia');
  await page.waitForSelector('.help-img img');
  await page.locator('.help-img').scrollIntoViewIfNeeded();
  await page.waitForFunction(() => document.querySelector('.help-img img').naturalWidth > 0);
  expect((await page.innerText('.help-topic')).includes('Ligar ao Vendus'), 'guia do Vendus dentro do programa, com imagem');
  await page.evaluate(() => window.scrollTo(0, 0));
  await page.screenshot({ path: `${OUT}vendus-00-guia.png`, fullPage: true });
  await page.click('text=Ir para o ecrã');
  await page.waitForSelector('#vd-form');
  await page.fill('#vd-key', 'chaveerrada999');
  await page.click('#vd-connect');
  await page.waitForSelector('#vd-out .alert.bad');
  expect((await page.innerText('#vd-out')).includes('não aceitou a chave'), 'chave errada: mensagem clara');
  await page.fill('#vd-key', 'chaveinventada123');
  await page.fill('#vd-to', `${y}-01-31`);
  await page.click('#vd-connect');
  await page.waitForSelector('#vd-run');
  expect((await page.innerText('#vd-out')).includes('Empresa Inventada Lda'), 'mostra a conta do Vendus');
  await page.click('#vd-run');
  await page.waitForSelector('#vd-out .alert.warn', { timeout: 60000 });
  const done = await page.innerText('#vd-out');
  expect(done.includes('14 documento(s) importado(s), 1 com erro'), `importa e conta o erro: ${done.split('\n')[0]}`);
  expect(done.includes('receberam a categoria do Vendus: 1'), 'a categoria do artigo vem do Vendus');
  await page.waitForSelector('#vd-table');
  const cmp = await page.innerText('#vd-cmp');
  expect(cmp.includes('1 orçamento(s)'), 'orçamento importado, sem contar nos valores');
  expect(cmp.includes('Há diferenças') && cmp.includes('FT 01P/14') && cmp.includes('não batem'), 'a comparação aponta o documento que falta e o motivo');
  await page.screenshot({ path: `${OUT}vendus-01-comparacao.png`, fullPage: true });
  if (AXE) {
    await page.addScriptTag({ content: readFileSync(AXE, 'utf8') });
    const v = await page.evaluate(async () => (await window.axe.run('.view-box', { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] } })).violations.map((x) => `${x.id}: ${x.nodes.length}`));
    expect(!v.length, `sem erros de acessibilidade ${v.join(', ')}`);
  }
  const stored = await page.evaluate(() => JSON.stringify({ ...localStorage, ...sessionStorage }));
  expect(!stored.includes('chaveinventada'), 'a chave não fica guardada no browser');
  // guardar a chave neste computador: usa-se sem a colar, não chega ao browser e apaga-se
  await page.check('#vd-remember');
  await page.click('#vd-connect');
  await page.waitForSelector('#vd-forget');
  expect(await page.inputValue('#vd-key') === '', 'chave guardada: o campo fica vazio');
  await page.goto(`${BASE}/#/c/${id}/importar`);
  const key = page.waitForResponse((r) => r.url().includes('vendus.key'));
  await page.click('text=Abrir importação do Vendus');
  expect(!(await (await key).text()).includes('chaveinventada'), 'o programa nunca devolve a chave guardada');
  await page.waitForSelector('#vd-forget');
  await page.screenshot({ path: `${OUT}vendus-03-chave.png` });
  await page.click('#vd-connect');
  await page.waitForSelector('#vd-run');
  expect((await page.innerText('#vd-out')).includes('Empresa Inventada Lda'), 'liga com a chave guardada, sem a colar');
  await page.click('#vd-forget');
  await page.waitForSelector('#vd-remember');
  expect(!readdirSync(`${data}/chaves`).some((f) => f.startsWith('vendus-')), '"Esquecer a chave" apaga-a do disco');
  await page.goto(`${BASE}/#/c/${id}/vendas`);
  await page.click('text=FT 01P/12');
  await page.waitForSelector('text=Importado do Vendus');
  expect(!(await page.$('#ef-card')), 'documento importado sem envio à e-Fatura');
  await page.screenshot({ path: `${OUT}vendus-02-documento.png`, fullPage: true });
  expect(!existsSync(WROTE), 'nenhum pedido de escrita ao Vendus');
} finally {
  await browser.close();
  fake.kill();
  app.kill();
  rmSync(data, { recursive: true, force: true });
}
if (errors.length) { console.error(errors.join('\n')); process.exit(1); }
