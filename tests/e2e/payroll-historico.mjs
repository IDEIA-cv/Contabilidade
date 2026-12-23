// Teste no browser dos recibos de meses já lançados (v0.37): pré-visualização, erro por linha, importação, mês e mapa anual.
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/payroll-historico.mjs
// Precisa da empresa de demonstração sem processamento em abril de 2025. Apaga o histórico no fim.
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');
import { mkdirSync } from 'node:fs';

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const c = `c/${process.env.COMPANY || 'empresa-demonstracao-lda'}`;
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
const errors = [];
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });
const check = (cond, msg) => { if (!cond) errors.push(`[falhou] ${msg}`); else console.log('ok', msg); };
const text = async (sel) => (await page.locator(sel).first().innerText()).replace(/\s+/g, ' ').trim();
const goto = async (hash, sel) => { await page.goto(`${BASE}/?r=${Date.now()}#/${hash}`); await page.waitForSelector(sel); await page.waitForLoadState('networkidle'); };
const csv = (net) => ({ name: 'recibos.csv', mimeType: 'text/csv', buffer: Buffer.from(`Mês;Nome;Vencimento base;INPS trabalhador;IRPS;Líquido;INPS entidade\n2025-04;Histórico E2E;50000;4250;2000;${net};8000\n`) });

await goto(`${c}/pessoal`, '#new-emp');
if (await page.$('.modal')) { // numa empresa sem taxas, o assistente abre sozinho
  await page.locator('.modal button', { hasText: 'Fazer mais tarde' }).first().click();
  await page.waitForSelector('.modal', { state: 'detached' });
}
await page.click('#new-emp');
await page.fill('.modal [name=name]', 'Histórico E2E');
await page.fill('.modal [name=base]', '50000');
await page.click('.modal footer button.primary');
await page.waitForSelector('.modal', { state: 'detached' });

await goto(`${c}/pessoal/importar`, '#history');
await page.setInputFiles('#hist-file', csv(40000));
await page.click('#hist-preview');
await page.waitForSelector('#hist-out .alert.warn');
check((await text('#hist-out .alert.warn')).includes('líquido não bate'), 'erro na linha');
check(await page.isDisabled('#hist-commit'), 'com erros não importa');
await page.setInputFiles('#hist-file', csv(43750));
await page.click('#hist-preview');
await page.waitForSelector('#hist-commit:not([disabled])');
check((await text('#hist-months tbody')).includes('2025-04'), 'mês na pré-visualização');
await page.screenshot({ path: `${OUT}historico-01-previsualizar.png`, fullPage: true });
await page.click('#hist-commit');
await page.waitForSelector('.toast.good');
await page.waitForSelector('#new-emp');
await page.waitForLoadState('networkidle');
const run = page.locator('tr', { hasText: 'Histórico' }).locator('a[href*="processamento"]').first();
await run.click();
await page.waitForSelector('#historic');
check((await text('#historic')).includes('não mudam as contas'), 'nota do mês importado');
check(!(await page.$('#unpost')) && !(await page.$('#pay')) && !(await page.$('#other-costs')), 'sem pagar, anular nem aviso de duplicado');
await page.screenshot({ path: `${OUT}historico-02-mes.png`, fullPage: true });
const url = page.url();
await goto(`${c}/pessoal/mapa-anual`, '#annual');
check((await text('#annual')).includes('Histórico E2E'), 'entra no mapa anual');
await page.screenshot({ path: `${OUT}historico-03-mapa.png`, fullPage: true });
await page.goto(url);
await page.waitForSelector('#historic');
await page.click('#del');
await page.click('.modal footer button.danger, .modal footer button.primary');
await page.waitForSelector('#new-emp');
check(!(await page.$('tr:has-text("Histórico") a[href*="processamento"]')), 'histórico apagado');

await browser.close();
if (errors.length) { console.error('\nERROS:\n' + errors.join('\n')); process.exit(1); }
