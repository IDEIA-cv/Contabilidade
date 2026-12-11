// Teste no browser das regras fiscais com data (v0.14): taxa nova a partir de uma data nos Parâmetros fiscais,
// histórico por data, e "Nova taxa a partir de…" nos códigos de IVA, com documentos de cada lado da data.
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/fiscal-rules.mjs
// Precisa de uma empresa com o exercício 2025 aberto e clientes (ex.: tools/seed-demo.php).
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');
import { mkdirSync } from 'node:fs';

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
const errors = [];
page.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('status of 400')) errors.push(`[console] ${m.text()} @ ${page.url()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });

const c = `c/${COMPANY}`;
let step = 0;
const shot = async (name) => page.screenshot({ path: `${OUT}regras-${String(++step).padStart(2, '0')}-${name}.png`, fullPage: true });
const check = (cond, msg) => { if (!cond) errors.push(`[falhou] ${msg}`); else console.log('ok', msg); };
const goto = async (hash, waitFor = '.content h1') => {
  await page.goto(`${BASE}/?r=${Date.now()}#/${hash}`);
  await page.waitForSelector(waitFor, { timeout: 10000 });
  await page.waitForLoadState('networkidle');
};
const api = (action, params = {}, body = null) => page.evaluate(async ([a, p, co, b]) => {
  const r = await fetch(`api.php?action=${a}&c=${co}&${new URLSearchParams(p)}`, b ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify(b) } : {});
  const j = await r.json();
  return j.ok ? j.data : { error: j.error };
}, [action, params, COMPANY, body]);

// 1. Parâmetros fiscais: INPS 8,5% sem data, depois 9% a partir de 01/01/2026
await goto(`${c}/empresa`, '#fiscal-rules h2');
// guardar recarrega o ecrã: espera pelo novo histórico antes de continuar
const save = async () => {
  await Promise.all([page.waitForResponse((r) => r.url().includes('action=fiscal.rules')), page.click('#fp-save')]);
  await page.waitForLoadState('networkidle');
};
await page.fill('#fp [name=inps_employee_bp]', '8,5');
await save();
await page.fill('#fp [name=inps_employee_bp]', '9');
await page.fill('#fp [name=valid_from]', '2026-01-01');
await save();
await page.waitForSelector('#fiscal-rules td:has-text("9%")');
const rows = await page.locator('#fiscal-rules tbody tr:has-text("INPS a cargo do trabalhador")').allInnerTexts();
check(rows.length === 2, 'duas regras de INPS no histórico');
check(rows.some((r) => r.includes('sempre') && r.includes('31/12/2025') && r.includes('8,5%')), 'a antiga acaba a 31/12/2025');
check(rows.some((r) => r.includes('01/01/2026') && r.includes('9%')), 'a nova começa a 01/01/2026');
const dec = await api('fiscal.params', { date: '2025-12-31' });
const jan = await api('fiscal.params', { date: '2026-01-01' });
check(dec.inps_employee_bp?.value === 850 && jan.inps_employee_bp?.value === 900, 'API: 31/12 → 8,5%, 01/01 → 9%');
await page.locator('#fiscal-rules').scrollIntoViewIfNeeded();
await shot('historico');
// apagar a regra nova devolve o período à antiga
await page.click('#fiscal-rules tbody tr:has-text("01/01/2026") [data-del]');
await page.click('.modal footer button.primary');
await page.waitForFunction(() => document.querySelectorAll('#fiscal-rules tbody tr').length && ![...document.querySelectorAll('#fiscal-rules tbody tr')].some((tr) => tr.innerText.includes('01/01/2026')));
check((await api('fiscal.params', { date: '2026-06-01' })).inps_employee_bp?.value === 850, 'apagar: a regra anterior volta a valer');

// 2. Códigos de IVA: código próprio do teste (os outros testes podem ter usado o NOR em qualquer data de 2025),
//    nova taxa a partir de 20/12/2025
const made = await api('vat.code_save', {}, { new: '1', code: 'E2E10', name: 'Teste E2E 10%', kind: 'liquidado', rate: '10', account: '2433' });
check(made.code === 'E2E10', 'código de teste criado');
await goto(`${c}/iva/codigos`, '[data-rate="E2E10"]');
await page.click('[data-rate="E2E10"]');
await page.fill('.modal [name=rate]', '12');
await page.fill('.modal [name=from]', '2025-12-20');
await page.fill('.modal [name=new_code]', 'E2E12');
await shot('nova-taxa');
await page.click('.modal footer button.primary');
await page.waitForSelector('tr:has-text("E2E12")');
const oldRow = await page.locator('tbody tr:has(td.mono:text-is("E2E10"))').innerText();
const newRow = await page.locator('tbody tr:has(td.mono:text-is("E2E12"))').innerText();
check(oldRow.includes('até 19/12/2025'), 'código antigo em vigor até 19/12/2025');
check(newRow.includes('desde 20/12/2025') && newRow.includes('12%'), 'código novo desde 20/12/2025');
await shot('codigos');
const cli = (await api('thirdparties.list')).find((t) => String(t.kind).includes('C'))?.id;
const line = (code) => [{ description: 'Serviço E2E', price: '100', vat_code: code }];
const bad = await api('sales.save', {}, { type: 'FT', date: '2025-12-21', third_party: cli, lines: line('E2E10') });
check(String(bad.error || '').includes('Use o código E2E12'), 'fatura depois da data com o código antigo recusada com o código a usar');
const early = await api('sales.save', {}, { type: 'FT', date: '2025-12-19', third_party: cli, lines: line('E2E12') });
check(String(early.error || '').includes('Use o código E2E10'), 'fatura antes da data com o código novo recusada');
const ok = await api('sales.save', {}, { type: 'FT', date: '2025-12-21', third_party: cli, lines: line('E2E12') });
check(ok.total_cents === 11200, 'fatura de 21/12 com 12%');

check(errors.length === 0, 'sem erros na consola');
await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
console.log('\nRegras fiscais por data sem erros.');
