// Teste no browser da DPR em XML (v0.27): repartição de finanças nos dados da empresa, tipologia na ficha, linha da DPR
// dos tipos de abono, pré-visualização com erros e avisos, exportação (zip com dpr_mod.xml e dpr_sal.xml), substituição
// sugerida, 390 px e axe (claro e escuro).
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/dpr.mjs
// Precisa do exercício 2025 aberto e sem processamento de setembro de 2025.
import { createRequire } from 'node:module';
import { mkdirSync, readFileSync } from 'node:fs';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
let axeSource = null;
try { axeSource = readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8'); } catch { /* sem axe-core */ }

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, bypassCSP: true, acceptDownloads: true });
const page = await context.newPage();
const errors = [];
page.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('status of 400')) errors.push(`[console] ${m.text()} @ ${page.url()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });

const c = `c/${COMPANY}`;
let step = 0;
const shot = async (name) => page.screenshot({ path: `${OUT}dpr-${String(++step).padStart(2, '0')}-${name}.png`, fullPage: true });
const check = (cond, msg) => { if (!cond) errors.push(`[falhou] ${msg}`); else console.log('ok', msg); };
const goto = async (hash, waitFor = '.content h1') => {
  await page.goto(`${BASE}/?r=${Date.now()}#/${hash}`);
  await page.waitForSelector(waitFor, { timeout: 10000 });
  await page.waitForLoadState('networkidle');
};
const api = (action, params = {}, post = false) => page.evaluate(async ([a, p, co, isPost]) => {
  const url = `api.php?action=${a}&c=${co}`;
  const r = isPost
    ? await fetch(url, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify(p) })
    : await fetch(`${url}&${new URLSearchParams(p)}`);
  return r.json();
}, [action, params, COMPANY, post]);
const axe = async (label) => {
  if (!axeSource) return;
  for (const theme of ['light', 'dark']) {
    await page.evaluate((t) => { document.documentElement.dataset.theme = t; }, theme);
    await page.addScriptTag({ content: axeSource });
    const res = await page.evaluate(async () => (await window.axe.run(document, { runOnly: ['wcag2a', 'wcag2aa', 'best-practice'] })).violations.map((v) => `${v.id}: ${v.nodes.length}`));
    check(!res.length, `${label} (${theme}): axe sem violações ${res.join(', ')}`);
  }
  await page.evaluate(() => { delete document.documentElement.dataset.theme; });
};

// 1. Repartição de finanças nos dados da empresa
await goto(`${c}/empresa`, '#f');
check(await page.isVisible('#f [name=tax_office]'), 'campo "Repartição de finanças" nos dados da empresa');
await page.selectOption('#f [name=tax_office]', '223');
await page.click('#save');
await page.waitForLoadState('networkidle');
const info = await api('company.info');
check(info.data?.tax_office === '223', 'repartição da Praia gravada (223)');

// 2. Trabalhadora com Natal no mês, processamento de setembro lançado
await goto(`${c}/pessoal`, '#emps');
await page.evaluate((co) => localStorage.setItem('ideia.year.' + co, '2025'), COMPANY);
// parâmetros do Pessoal (os publicados), se a empresa ainda não os tiver
const fp = (await api('fiscal.params')).data;
if (fp.inps_employee_bp.value === null || !fp.irps_table.value) {
  const pub = (await api('fiscal.published')).data;
  await api('fiscal.save', { inps_employee_bp: '8,5', inps_employer_bp: '16', irps_table: JSON.stringify(pub.irps_table), min_wage_cents: '17 000' }, true);
}
const emp = await api('payroll.employee_save', { name: 'Dora DPR', nif: '128456789', inps_number: '9301', role: 'Técnica', base: '90 000', start_date: '2025-01-01', dpr_type: 'A.1' }, true);
check(emp.data?.id, 'trabalhadora criada');
const items = (await api('payroll.items')).data;
const nat = items.find((i) => i.code === 'NAT');
check(nat?.dpr_period === '13', 'Subsídio de Natal com linha 13 da DPR');
const run = await api('payroll.create', { year: 2025, month: 9 }, true);
check(run.data?.id, 'processamento de setembro criado');
const line = run.data.lines.find((l) => l.employee_id === emp.data.id || l.name === 'Dora DPR');
await api('payroll.line_save', { id: line.id, items: JSON.stringify([{ item_id: nat.id, amount: '90 000' }]) }, true);
const posted = await api('payroll.post', { id: run.data.id }, true);
check(posted.data?.status === 'lancado', 'processamento lançado');

// 3. Tipos de abono: coluna "Linha DPR"; ficha com a tipologia
await goto(`${c}/pessoal`, '#emps');
check((await page.textContent('.content')).includes('Linha DPR'), 'coluna "Linha DPR" nos tipos de abono');
await page.click(`[data-edit="${emp.data.id}"]`);
await page.waitForSelector('.modal [name=dpr_type]');
check(await page.inputValue('.modal [name=dpr_type]') === 'A.1', 'tipologia A.1 na ficha');
await page.click('.modal [data-close]');

// 4. Ecrã da DPR
await goto(`${c}/pessoal/dpr?ano=2025&mes=9`, '#dpr-lines');
await shot('pre-visualizacao');
const rows = await page.$$eval('#dpr-lines tbody tr', (trs) => trs.map((t) => t.textContent));
check(rows.some((r) => r.includes('Dora DPR') && r.includes('2025-09')), 'linha do mês');
check(rows.some((r) => r.includes('Dora DPR') && r.includes('2025-13')), 'linha do Natal (2025-13)');
const prev = (await api('payroll.dpr', { year: 2025, month: 9 })).data;
check(prev.lines.length >= 2 && prev.g1 > 0, `G1 = ${prev.g1}`);
const dorasErrors = prev.errors.filter((e) => e.includes('Dora'));
check(!dorasErrors.length, 'sem erros da trabalhadora nova');
await axe('DPR');
await page.setViewportSize({ width: 390, height: 844 });
await page.waitForTimeout(150);
const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
check(over <= 1, `DPR: sem transbordar a 390 px (${over} px)`);
await page.setViewportSize({ width: 1440, height: 900 });

// 5. Exportação (só se a empresa de demonstração não tiver outros erros, ex.: trabalhadores sem NIF)
if (!prev.errors.length) {
  const [download] = await Promise.all([page.waitForEvent('download'), page.click('#export')]);
  check(/dpr_\d+_2025-09\.zip$/.test(download.suggestedFilename()), `zip descarregado: ${download.suggestedFilename()}`);
  await page.waitForSelector('#dpr-history tbody tr td a');
  await shot('exportada');
  const again = (await api('payroll.dpr', { year: 2025, month: 9 })).data;
  check(again.suggested_dec === 4 && again.history.length === 1, 'segunda exportação: substituição sugerida');
  const sal = await page.evaluate(async (co) => (await fetch(`api.php?action=payroll.dpr_file&c=${co}&id=${encodeURIComponent('' + 0)}`)).status, COMPANY);
  check(sal >= 400, 'exportação inexistente recusada');
} else {
  check(await page.isDisabled('#export'), `com erros o botão fica desativado (${prev.errors.join(' ')})`);
  await shot('com-erros');
}

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
console.log('DPR: tudo ok');
