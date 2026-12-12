// v0.16: Código Comercial e Código das Sociedades Comerciais (fase 1), de ponta a ponta no browser.
// Dados legais na ficha da empresa (aviso da firma e pré-visualização), menções na fatura impressa, aviso no sino,
// contas anuais em Exercícios e fecho, limites do CSC nos Parâmetros fiscais, ecrã a 390 px.
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/sociedades.mjs
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
const { chromium } = createRequire(import.meta.url)('playwright');

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });
const c = `c/${COMPANY}`;

const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1360, height: 900 } });
const page = await ctx.newPage();
const errors = [];
page.on('console', (m) => { if (m.type() === 'error') errors.push(`[console] ${m.text()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });
const fail = (m) => { errors.push(m); console.log('FALHA', m); };
const ok = (m) => console.log('ok', m);
const api = (action, params = {}, body = null) => page.evaluate(async ([a, p, b]) => {
  const q = new URLSearchParams({ action: a, ...p });
  const r = await fetch(`api.php?${q}`, b ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify(b) } : {});
  return r.json();
}, [action, params, body]);

async function go(hash, waitFor = '.content h1') {
  await page.goto(`${BASE}/?r=${Date.now()}#/${hash}`);
  await page.waitForSelector(waitFor, { timeout: 15000 });
  await page.waitForLoadState('networkidle');
}

// 1. Dados legais na ficha da empresa
await go(`${c}/empresa`, '#f [name=legal_form]');
await page.fill('#f [name=name]', 'Empresa Demonstração');
await page.selectOption('#f [name=legal_form]', 'lda');
await page.fill('#f [name=registry_no]', '4321/2020');
await page.fill('#f [name=registry_office]', 'Praia');
await page.fill('#f [name=capital]', '1 000 000');
await page.fill('#f [name=capital_paid]', '');
let oldForm = await page.$('#f');
await page.click('#save');
await page.waitForSelector('.toast');
await oldForm.waitForElementState('hidden'); // o formulário é redesenhado depois de guardar
const toast = await page.innerText('.toast');
if (!toast.includes('Limitada')) fail(`aviso da firma sem "Lda" em falta: ${toast}`); else ok('aviso da firma sem "Lda"');
await page.waitForSelector('#f [name=legal_form]');
await page.fill('#f [name=name]', 'Empresa Demonstração, Lda');
oldForm = await page.$('#f');
await page.click('#save');
await oldForm.waitForElementState('hidden');
await go(`${c}/empresa`, '#identity-preview');
const preview = await page.innerText('#identity-preview');
if (!preview.includes('Capital social 1 000 000 ECV') || !preview.includes('Matrícula n.º 4321/2020 na Conservatória do Registo Comercial de Praia')) fail(`pré-visualização: ${preview}`);
else ok('pré-visualização do bloco de identificação');
if (await page.isVisible('#f .alert.warn')) fail('ainda há avisos com os dados completos');
await page.locator('#f').screenshot({ path: `${OUT}sociedades-01-dados-legais.png` });

// 2. Fatura impressa com as menções
const info = (await api('company.info', { c: COMPANY })).data;
const sales = (await api('sales.list', { c: COMPANY, type: 'FT', year: 2025 })).data;
const ft = (sales.rows || sales).find((d) => d.status === 'emitido') || (sales.rows || sales)[0];
if (!ft) fail('sem fatura na demonstração');
else {
  const p2 = await ctx.newPage();
  await p2.goto(`${BASE}/api.php?action=sales.print&c=${COMPANY}&id=${ft.id}`);
  const legal = await p2.innerText('.legal-id');
  if (legal !== info.identity) fail(`fatura: "${legal}" ≠ "${info.identity}"`); else ok('fatura com as menções do art. 169.º');
  await p2.screenshot({ path: `${OUT}sociedades-02-fatura.png`, fullPage: true });
  await p2.close();
}

// 3. Contas anuais: registar aprovação em Exercícios e fecho
await go(`${c}/exercicios`, '[data-accounts]');
await page.click('[data-accounts="2025"]');
await page.fill('.modal [name=approved]', '2026-03-28');
await page.fill('.modal [name=minutes]', 'Ata n.º 3');
await page.click('.modal button.primary');
await page.waitForTimeout(800);
const cell = await page.locator('tr', { has: page.locator('[data-accounts="2025"]') }).innerText();
if (!cell.includes('Aprovadas 28/03/2026')) fail(`estado das contas: ${cell}`); else ok('aprovação das contas registada');
await page.screenshot({ path: `${OUT}sociedades-03-exercicios.png`, fullPage: true });
const cal = (await api('calendar.upcoming', { c: COMPANY, days: 45 })).data;
if (!cal.items.some((o) => o.kind === 'contas_deposito')) fail('falta o depósito no calendário'); else ok('depósito na conservatória no calendário');

// 4. Limites do CSC por confirmar nos Parâmetros fiscais
await go(`${c}/empresa`, '#fiscal-rules h2');
const rules = await page.innerText('#fiscal-rules');
if (!rules.includes('Revisão legal de contas')) fail('regras do CSC por confirmar não aparecem'); else ok('limites do CSC por confirmar');
if (!(await page.isVisible('#fp [name=audit_employees]'))) fail('campo "trabalhadores acima de" em falta'); else ok('parâmetro em número inteiro');
await page.locator('#fiscal-rules').screenshot({ path: `${OUT}sociedades-04-regras.png` });

// 5. Ecrã da empresa em telemóvel
await page.setViewportSize({ width: 390, height: 844 });
await go(`${c}/empresa`, '#f [name=legal_form]');
const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
if (over > 2) fail(`Empresa a 390 px transborda ${over}px`); else ok(`Empresa a 390 px sem transbordar (${over}px)`);

await browser.close();
if (errors.length) {
  console.log('\n' + errors.join('\n'));
  process.exit(1);
}
console.log('\nCódigo Comercial e das Sociedades (fase 1) sem erros.');
