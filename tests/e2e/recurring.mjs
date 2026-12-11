// Teste no browser das avenças (faturas recorrentes) e dos lembretes de cobrança (v0.11).
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/recurring.mjs
// Precisa de uma empresa com o exercício 2025 aberto, clientes e faturas vencidas (ex.: tools/seed-demo.php).
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');
import { mkdirSync } from 'node:fs';

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 900 } });
const page = await context.newPage();
const errors = [];
page.on('console', (m) => { if (m.type() === 'error') errors.push(`[console] ${m.text()} @ ${page.url()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });

const c = `c/${COMPANY}`;
let step = 0;
const shot = async (name, p = page) => p.screenshot({ path: `${OUT}avencas-${String(++step).padStart(2, '0')}-${name}.png`, fullPage: true });
const check = (cond, msg) => { if (!cond) errors.push(`[falhou] ${msg}`); else console.log('ok', msg); };
const text = async (sel) => (await page.locator(sel).first().innerText()).replace(/\s+/g, ' ').trim();
const goto = async (hash, waitFor = '.content h1') => {
  await page.goto(`${BASE}/?r=${Date.now()}#/${hash}`);
  await page.waitForSelector(waitFor, { timeout: 10000 });
  await page.waitForLoadState('networkidle');
};
const api = (action, params = {}) => page.evaluate(async ([a, p, co]) => {
  const r = await fetch(`api.php?action=${a}&c=${co}&${new URLSearchParams(p)}`);
  return r.json();
}, [action, params, COMPANY]);

// 1. Nova avença mensal com fim: dois períodos por faturar (novembro e dezembro de 2025)
await goto(`${c}/avencas`, '#new');
check((await page.locator('nav a[href$="/avencas"]').count()) > 0, 'Avenças no menu de Vendas');
await page.click('#new');
await page.fill('.modal [name=name]', 'Avença E2E informática');
await page.selectOption('.modal [name=third_party]', { index: 1 });
await page.fill('.modal [name=next_date]', '2025-11-01');
await page.fill('.modal [name=end_date]', '2025-12-31');
await page.fill('.modal [name=notes]', 'Serviços de {periodo}');
await page.fill('.modal #rec-lines [name=description]', 'Assistência informática {mes} de {ano}');
await page.fill('.modal #rec-lines [name=price]', '12 000,00');
await shot('nova-avenca');
await page.click('.modal footer button.primary');
await page.waitForSelector('.modal', { state: 'detached' });
await page.waitForLoadState('networkidle');
const row = page.locator('#t-rec tr', { hasText: 'Avença E2E informática' });
// a lista volta a carregar depois de fechar o diálogo: espera pela linha (a contagem sozinha não espera)
await row.first().waitFor({ timeout: 10000 }).catch(() => {});
check(await row.count() === 1, 'avença aparece na lista');
check((await row.innerText()).includes('13 800,00') || (await row.innerText()).includes('13.800,00'), 'valor com IVA 15% (13 800,00)');
check((await row.innerText()).includes('Por faturar (2)'), 'dois períodos por faturar');
check(await page.isVisible('#due-alert'), 'aviso de faturas por gerar');
await shot('lista');

// 2. Painel avisa
await goto(`${c}/painel`);
check((await page.locator('.alert', { hasText: 'avenças' }).count()) > 0, 'Painel avisa das avenças por gerar');

// 3. Gerar em rascunho com data de 15/12/2025
await goto(`${c}/avencas`, '#gen');
await page.click('#gen');
await page.waitForSelector('.modal [name=date]');
const boxes = page.locator('.modal [name=g]');
for (let i = 0; i < await boxes.count(); i++) {
  const label = await boxes.nth(i).getAttribute('aria-label');
  if (label !== 'Avença E2E informática') await boxes.nth(i).uncheck();
}
await page.fill('.modal [name=date]', '2025-12-15');
await page.check('.modal [name=mode][value=issue]');
check(await page.isVisible('#g-warn'), 'aviso de emissão definitiva ao escolher emitir já');
await page.check('.modal [name=mode][value=draft]');
check(!(await page.isVisible('#g-warn')), 'aviso some ao voltar a rascunho');
await shot('gerar');
await page.click('.modal footer button.primary');
await page.waitForSelector('.modal h2:has-text("documento(s) gerados em rascunho")');
check((await text('.modal .body')).includes('novembro de 2025') && (await text('.modal .body')).includes('dezembro de 2025'), 'dois rascunhos: novembro e dezembro');
await shot('gerados');
await page.click('.modal footer button.primary');
await page.waitForLoadState('networkidle');
const recId = (await api('recurring.list')).data.rows.find((r) => r.name === 'Avença E2E informática').id;
const hist = (await api('recurring.get', { id: recId })).data.history;
check(hist.length === 2 && hist.every((h) => h.status === 'rascunho') && hist.some((h) => h.notes === 'Serviços de novembro de 2025'), 'rascunhos criados com as observações do período');
await page.waitForSelector('#t-rec tr:has-text("Avença E2E informática"):has-text("Terminada")');
check(true, 'avença com fim em dezembro fica terminada');
check(await page.isVisible('#issue-drafts'), 'opção de emitir os rascunhos');

// 4. Emitir os rascunhos das avenças
await page.click('#issue-drafts');
await page.click('.modal footer button.primary'); // confirmar
await page.waitForSelector('.modal h2:has-text("emitidos")');
const issuedText = await text('.modal .body');
check(/FT 2025\/\d+/.test(issuedText), 'documentos emitidos e numerados: ' + issuedText.slice(0, 80));
await shot('emitidos');
await page.click('.modal footer button.primary');

// 5. Lembrete de cobrança a partir das dívidas de clientes
await goto(`${c}/dividas`, '#debtors');
check((await text('#debtors thead')).includes('Último lembrete'), 'coluna do último lembrete');
const remindBtn = page.locator('[data-remind]').first();
check(await remindBtn.count() === 1, 'botão Lembrete nos clientes com valores vencidos');
const party = await remindBtn.getAttribute('data-remind');
await remindBtn.click();
await page.waitForSelector('.modal #rm-level');
check((await page.inputValue('.modal [name=subject]')).startsWith('Lembrete de pagamento'), 'assunto do primeiro aviso');
check((await page.inputValue('.modal [name=body]')).includes('Total em atraso'), 'mensagem com as faturas e o total');
await shot('lembrete');
await page.selectOption('.modal #rm-level', '3');
await page.waitForSelector('.modal h2:has-text("último aviso")');
check((await page.inputValue('.modal [name=subject]')).startsWith('Último aviso'), 'mudar o tom para último aviso');
const [popup] = await Promise.all([context.waitForEvent('page'), page.click('.modal #rm-letter')]);
await popup.waitForLoadState();
const letter = await popup.locator('body').innerText();
check(letter.includes('Último aviso') && letter.includes('Total em atraso'), 'carta de cobrança com a tabela das faturas');
await shot('carta', popup);
await popup.close();
await page.click('.modal #rm-letter-sent');
await page.waitForSelector('.toast.good');
await page.waitForLoadState('networkidle');
await page.click('.modal [data-close]');
const prev = (await api('reminders.preview', { party })).data;
check(prev.history.length >= 1 && prev.history[0].channel === 'carta' && prev.history[0].level === 3, 'carta registada com o nível 3');
check((await page.locator(`[data-remind="${party}"]`).locator('xpath=ancestor::tr').innerText()).match(/\d{2}\/\d{2}\/\d{4}/), 'data do último lembrete na tabela');
await shot('dividas-com-lembrete');

// 6. Ficha do cliente também envia lembretes
await goto(`${c}/cliente/${party}`, '#remind');
await page.click('#remind');
await page.waitForSelector('.modal #rm-level');
check(await page.inputValue('.modal #rm-level') === '3', 'ficha do cliente abre o lembrete no nível seguinte (máximo 3)');
await page.click('.modal [data-close]');

// 7. Ecrã estreito (telemóvel): sem deslocamento horizontal da página
await page.setViewportSize({ width: 390, height: 844 });
await goto(`${c}/avencas`, '#new');
const overflow = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
check(overflow <= 1, `avenças sem deslocamento horizontal no telemóvel (${overflow}px)`);
await shot('telemovel');

await browser.close();
if (errors.length) { console.error('\nERROS:\n' + errors.join('\n')); process.exit(1); }
console.log('\nTudo certo.');
