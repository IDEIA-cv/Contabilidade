// Teste da revisão de qualidade v0.11.2: diálogo acessível pelo teclado, mensagem sem ligação ao servidor e ajuda nos ecrãs de faturação.
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/quality.mjs
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const c = `c/${COMPANY}`;
const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1360, height: 900 } });
const errors = [];
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));

// 1. diálogo: o Tab não sai do diálogo, Escape fecha e o foco volta ao botão que o abriu
await page.goto(`${BASE}/#/${c}/artigos`);
await page.waitForSelector('#new');
await page.focus('#new');
await page.keyboard.press('Enter');
await page.waitForSelector('.modal');
for (let i = 0; i < 40; i++) {
  await page.keyboard.press(i % 3 ? 'Tab' : 'Shift+Tab');
  if (!(await page.evaluate(() => !!document.activeElement.closest('.modal')))) { errors.push(`[diálogo] o foco saiu do diálogo ao fim de ${i + 1} Tab`); break; }
}
await page.keyboard.press('Escape');
if (await page.$('.modal')) errors.push('[diálogo] Escape não fechou');
if (await page.evaluate(() => document.activeElement.id) !== 'new') errors.push('[diálogo] o foco não voltou ao botão "Novo artigo"');
console.log('ok diálogo: Tab preso, Escape fecha, foco devolvido');

// 2. sem ligação ao servidor: mensagem em português em vez de "Failed to fetch"
await page.route('**/api.php**', (r) => r.abort('connectionrefused'));
await page.goto(`${BASE}/?r=${Date.now()}#/${c}/vendas`);
await page.waitForSelector('.alert.bad, .toast', { timeout: 10000 });
const msg = await page.innerText('body');
if (!msg.includes('Sem ligação ao programa')) errors.push('[sem ligação] mensagem esperada não apareceu: ' + msg.slice(0, 200));
if (/Failed to fetch/i.test(msg)) errors.push('[sem ligação] continua a aparecer "Failed to fetch"');
await page.unroute('**/api.php**');
console.log('ok mensagem sem ligação');

// 3. ajuda nos ecrãs de faturação, com o texto certo
for (const [p, word] of [['vendas', 'Nota de crédito'], ['compras', 'IVA dedutível'], ['efatura', 'Middleware'], ['painel', 'Volume de negócios'], ['artigos', 'isenção']]) {
  await page.goto(`${BASE}/?r=${Date.now()}#/${c}/${p}`);
  await page.waitForSelector('.help-btn');
  await page.click('.help-btn');
  await page.waitForSelector('.help-panel:not([hidden])');
  if (!(await page.innerText('.help-panel')).includes(word)) errors.push(`[ajuda] ${p} sem "${word}"`);
}
console.log('ok ajuda nos ecrãs de faturação');

await browser.close();
if (errors.length) { console.error('\n' + errors.join('\n')); process.exit(1); }
console.log('\nRevisão de qualidade sem erros.');
