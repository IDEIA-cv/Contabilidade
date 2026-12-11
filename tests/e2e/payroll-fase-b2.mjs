// Teste no browser do Pessoal, fase B2 (v0.22): ecrã Férias e 13.º mês (saldo, marcar férias, acerto, mapa, Excel),
// troca de uma falta por férias no ecrã das faltas (art. 191.º), 13.º mês e férias da saída propostos no processamento
// (arts. 206.º e 62.º) e importação de trabalhadores e saldos de um CSV.
// Valores à mão (base 88 000, segunda a sexta, sem feriados nas datas usadas): direito 22; saldo inicial 3; férias de
// 7 a 11/07/2025 (5 dias); falta de 2 dias trocada → saldo no fim do ano 3 + 22 − 5 − 2 = 18. Outra falta injustificada de
// 2 dias conta 4 para o 13.º mês → 75% de 88 000 = 66 000,00; a trocada por férias não conta.
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/payroll-fase-b2.mjs
// Precisa do exercício 2025 aberto, sem processamento em dezembro de 2025 (corra depois de payroll-fase-b1, que o apaga).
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
const shot = async (name) => page.screenshot({ path: `${OUT}pessoal-b2-${String(++step).padStart(2, '0')}-${name}.png`, fullPage: true });
const check = (cond, msg) => { if (!cond) errors.push(`[falhou] ${msg}`); else console.log('ok', msg); };
const text = async (sel) => (await page.locator(sel).first().innerText()).replace(/\s+/g, ' ').trim();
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
const modalOk = async () => { await page.click('.modal footer button.primary'); await page.waitForSelector('.modal', { state: 'detached' }); await page.waitForLoadState('networkidle'); };
const narrow = async (label) => {
  await page.setViewportSize({ width: 390, height: 844 });
  await page.waitForTimeout(150);
  const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
  check(over <= 1, `${label}: sem transbordar a 390 px (${over} px)`);
  await page.setViewportSize({ width: 1440, height: 900 });
};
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
const balanceRow = () => page.locator('#balance tr', { hasText: 'Eva Fase B2' });
const cells = async () => (await balanceRow().locator('td').allInnerTexts()).map((t) => t.replace(/\s+/g, ' ').trim());

// 0. Exercício 2025 e trabalhadora de teste
await goto(`${c}/pessoal`, '.content h1');
await page.evaluate((co) => localStorage.setItem('ideia.year.' + co, '2025'), COMPANY);
const emp = await api('payroll.employee_save', { name: 'Eva Fase B2', nif: '524456789', inps_number: '9202', role: 'Técnica', base: '88 000', start_date: '2020-01-06' }, true);
check(emp.ok !== false && emp.data?.id, 'trabalhadora criada');
const empId = String(emp.data.id);

// 1. Ecrã Férias e 13.º mês a partir do Pessoal
await goto(`${c}/pessoal`, '#new-run');
await page.click('a[href*="pessoal/ferias"]');
await page.waitForSelector('#balance');
await page.waitForLoadState('networkidle');
check((await text('.content')).includes('Saldo de férias de 2025'), 'ecrã do ano 2025');
check((await cells())[1] === '22', 'direito de 22 dias (art. 52.º)');
check((await text('.content')).includes('22 dias úteis por ano'), 'parâmetros visíveis');

// 2. Marcar férias pelo ecrã
await page.click('#mark');
await page.selectOption('.modal [name=employee_id]', empId);
await page.fill('.modal [name=date_from]', '2025-07-07');
await page.fill('.modal [name=date_to]', '2025-07-11');
await page.fill('.modal [name=notes]', 'Verão');
await modalOk();
await page.waitForSelector('#leave-map tr:has-text("Eva Fase B2")');
const mapRow = await page.locator('#leave-map tr', { hasText: 'Eva Fase B2' }).innerText();
check(mapRow.includes('07/07/2025') && mapRow.includes('11/07/2025') && mapRow.includes('5') && mapRow.includes('Verão'), 'mapa de férias com o período e os 5 dias');

// 3. Acerto: saldo inicial de 3 dias
await page.click('#adjust');
await page.selectOption('.modal [name=employee_id]', empId);
await page.selectOption('.modal [name=kind]', 'inicial');
await page.fill('.modal [name=days]', '3');
await modalOk();
await page.waitForSelector('#adjustments tr:has-text("Eva Fase B2")');
check((await cells()).at(-1) === '20', 'saldo no fim do ano 3 + 22 − 5 = 20');
await shot('ferias');
await axe('Férias e 13.º mês');
await narrow('Férias e 13.º mês');

// 4. Excel do saldo
const [dl] = await Promise.all([page.waitForEvent('download'), page.click('#xlsx-bal')]);
check(dl.suggestedFilename() === 'saldo_ferias_2025.xlsx', 'Excel do saldo descarregado');

// 5. Troca de uma falta por férias no ecrã das faltas (art. 191.º)
await api('payroll.absence_save', { employee_id: empId, kind: 'injustificada', date_from: '2025-11-03', date_to: '2025-11-04' }, true);
await api('payroll.absence_save', { employee_id: empId, kind: 'injustificada', date_from: '2025-11-10', date_to: '2025-11-11' }, true);
await goto(`${c}/pessoal/faltas`, '#abs');
const absRow = page.locator('#abs tr', { hasText: '03/11/2025' });
check((await absRow.innerText()).includes('Desconta'), 'antes da troca: desconta');
await absRow.locator('[data-swap]').click();
await modalOk();
await page.waitForFunction(() => [...document.querySelectorAll('#abs tr')].some((tr) => tr.innerText.includes('03/11/2025') && tr.innerText.includes('Trocada por férias')));
check(true, 'falta marcada como trocada por férias');
await shot('falta-trocada');
await goto(`${c}/pessoal/ferias`, '#balance');
const after = await cells();
check(after[7] === '2' && after.at(-1) === '18', `trocados 2 e saldo 18 (${after.join(' | ')})`);

// 6. 13.º mês proposto no processamento de dezembro (a trabalhadora sai a 15/12: férias da saída, art. 62.º)
await api('payroll.employee_save', { id: empId, name: 'Eva Fase B2', nif: '524456789', inps_number: '9202', role: 'Técnica', base: '88 000', start_date: '2020-01-06', end_date: '2025-12-15' }, true);
const run = await api('payroll.create', { year: 2025, month: 12 }, true);
check(run.data?.id, 'processamento de dezembro criado');
await goto(`${c}/pessoal/processamento/${run.data.id}`, '#christmas');
await page.click('#christmas');
await modalOk();
await page.waitForSelector('.modal');
const prop = await page.locator('.modal tr', { hasText: 'Eva Fase B2' }).innerText();
check(prop.includes('75%') && prop.includes('66 000,00'), `13.º mês: 2 faltas injustificadas contam 4 → 75% (${prop.replace(/\s+/g, ' ')})`);
await shot('13-mes');
await page.click('.modal footer button.primary');
await page.waitForSelector('.modal', { state: 'detached' });
const line = (await api('payroll.get', { id: run.data.id })).data.lines.find((l) => l.name === 'Eva Fase B2');
check(line.items.some((i) => i.code === 'NAT' && Number(i.amount_cents) === 6600000), 'abono Subsídio de Natal na linha');
// férias da saída: 3 + 22 − 5 gozados − 2 trocados = 18 vencidas por gozar + 22 proporcionais (12 meses) = 40 dias × 4 061,55
await page.click('#exit-leave');
await modalOk();
await page.waitForSelector('.modal');
const exitRow = (await page.locator('.modal tr', { hasText: 'Eva Fase B2' }).innerText()).replace(/\s+/g, ' ');
check(exitRow.includes('18') && exitRow.includes('22') && exitRow.includes('4 061,55') && exitRow.includes('162 462,00'), `férias da saída propostas (${exitRow})`);
await shot('ferias-saida');
await page.click('.modal footer button.primary');
await page.waitForSelector('.modal', { state: 'detached' });

// 7. Importar trabalhadores e saldos de um CSV (colunas de outro programa), com um erro primeiro
const csv = (nif) => Buffer.from(`Funcionário;Contribuinte;Salário;Data admissão;Saldo férias\nIvo Importado;525456789;45.000,00;01/03/2022;4\nJoana Importada;${nif};50 000;15/09/2024;\n`);
await goto(`${c}/pessoal`, '#new-run');
await page.click('a[href*="pessoal/importar"]');
await page.waitForSelector('#imp-file');
await page.setInputFiles('#imp-file', { name: 'pessoal.csv', mimeType: 'text/csv', buffer: csv('1234') });
await page.fill('#imp-year', '2025');
await page.click('#preview');
await page.waitForSelector('#imp-rows');
check((await text('#imp-rows')).includes('NIF') && (await page.isDisabled('#commit')), 'linha com NIF errado: não deixa importar');
check(await page.locator('#imp-map [data-field=base]').inputValue() === '2', 'coluna "Salário" reconhecida como vencimento base');
await shot('importar-erro');
await axe('Importar trabalhadores');
await narrow('Importar trabalhadores');
await page.setInputFiles('#imp-file', { name: 'pessoal.csv', mimeType: 'text/csv', buffer: csv('526456789') });
await page.click('#preview');
await page.waitForFunction(() => !document.querySelector('#commit')?.disabled);
check((await text('#imp-rows')).includes('por gozar 4'), 'saldo de férias na pré-visualização');
await page.click('#commit');
await page.waitForSelector('#new-run');
await page.waitForLoadState('networkidle');
check((await text('#emps')).includes('Ivo Importado') && (await text('#emps')).includes('Joana Importada'), 'trabalhadores importados na lista');
const leave = (await api('payroll.leave', { year: 2025 })).data;
check(leave.employees.find((e) => e.name === 'Ivo Importado')?.initial === 4, 'saldo inicial importado');

// limpeza: apagar o processamento, os registos e os acertos, e desativar a trabalhadora
await api('payroll.delete', { id: run.data.id }, true);
const att = (await api('payroll.attendance', { year: 2025, employee_id: empId })).data;
for (const a of att.absences) await api('payroll.absence_delete', { id: a.id }, true);
for (const a of (await api('payroll.leave', { year: 2025 })).data.adjustments.filter((x) => String(x.employee_id) === empId)) await api('payroll.leave_adjust_delete', { id: a.id }, true);
await api('payroll.employee_save', { id: empId, name: 'Eva Fase B2', nif: '524456789', inps_number: '9202', role: 'Técnica', base: '88 000', start_date: '2020-01-06', active: false }, true);
for (const e of leave.employees.filter((x) => x.name.endsWith('Importado') || x.name.endsWith('Importada'))) {
  for (const a of leave.adjustments.filter((x) => x.employee_id === e.employee_id)) await api('payroll.leave_adjust_delete', { id: a.id }, true);
  const f = (await api('payroll.employees')).data.find((x) => x.id === e.employee_id);
  await api('payroll.employee_save', { ...f, base: '50 000', active: false }, true);
}

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
console.log('Teste do Pessoal (fase B2) sem erros.');
