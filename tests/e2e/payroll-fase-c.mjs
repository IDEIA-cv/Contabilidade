// Teste no browser do Pessoal, fase C (v0.23): mapa anual (conferência com a contabilidade, Excel com uma folha por
// trabalhador, declaração de rendimentos) e fecho do mês (itens automáticos, marcação à mão com nota, itens da empresa).
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/payroll-fase-c.mjs
// Precisa do exercício 2025 aberto e sem processamentos de janeiro a março de 2025 (corra depois de payroll-fase-b2).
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
const shot = async (name) => page.screenshot({ path: `${OUT}pessoal-c-${String(++step).padStart(2, '0')}-${name}.png`, fullPage: true });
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

// 0. Exercício 2025, trabalhador e processamentos de janeiro a março lançados
await goto(`${c}/pessoal`, '.content h1');
await page.evaluate((co) => localStorage.setItem('ideia.year.' + co, '2025'), COMPANY);
const emp = await api('payroll.employee_save', { name: 'Fábio Fase C', nif: '527456789', inps_number: '9203', role: 'Técnico', base: '60 000', start_date: '2025-01-01', email: 'fabio@exemplo.cv' }, true);
check(emp.ok !== false && emp.data?.id, 'trabalhador criado');
const empId = emp.data.id;
const runs = [];
for (const month of [1, 2, 3]) {
  const r = await api('payroll.create', { year: 2025, month }, true);
  check(r.data?.id, `processamento de ${month}/2025 criado`);
  runs.push(r.data.id);
  const p = await api('payroll.post', { id: r.data.id }, true);
  check(p.data?.status === 'lancado', `processamento de ${month}/2025 lançado`);
}

// 1. Mapa anual a partir do Pessoal
await goto(`${c}/pessoal`, '#new-run');
// menu de contexto no topo: as entradas do Pessoal, com o ecrã aberto realçado (também nos ecrãs dentro do Pessoal)
for (const [path, wait, label] of [['pessoal', '#new-run', 'Trabalhadores e salários'], ['pessoal/faltas', '.content h1', 'Faltas e horas extra'], ['pessoal/ferias', '.content h1', 'Férias e 13.º mês'], ['pessoal/simulador', '.content h1', 'Simulador de custo'], ['pessoal/importar', '.content h1', 'Importar trabalhadores'], [`pessoal/processamento/${runs[0]}`, '#tbl', 'Trabalhadores e salários']]) {
  await goto(`${c}/${path}`, wait);
  const ctx = page.locator('#ctx-nav');
  const ok = await ctx.isVisible() && (await ctx.locator('a').count()) === 6 && (await ctx.locator('a.active').innerText()).trim() === label;
  check(ok, `menu de contexto do Pessoal em ${path.replace(/\/\d+$/, '/…')} com "${label}" realçado`);
}
await goto(`${c}/pessoal`, '#new-run');
await page.click('#ctx-nav a[href*="pessoal/mapa-anual"]');
await page.waitForSelector('#annual');
await page.waitForLoadState('networkidle');
const row = (await page.locator('#annual tr', { hasText: 'Fábio Fase C' }).innerText()).replace(/\s+/g, ' ');
check(row.includes('527456789') && row.includes('180 000,00'), `Fábio: 3 meses de 60 000 = 180 000,00 ilíquido (${row})`);
check((await page.locator('#check .badge.good').count()) === 3, 'INPS, IRPS e líquido batem com os lançamentos do Pessoal');
check((await page.locator('#check .badge.warn').count()) === 3, 'salários lançados à mão na demonstração aparecem à parte');
await shot('mapa-anual');
await axe('Mapa anual');
await narrow('Mapa anual');
const [dl] = await Promise.all([page.waitForEvent('download'), page.click('#xlsx')]);
check(dl.suggestedFilename() === 'mapa_anual_pessoal_2025.xlsx', 'Excel do mapa anual descarregado');
const path = await dl.path();
const { execFileSync } = await import('node:child_process');
const listing = execFileSync('unzip', ['-l', path]).toString();
const sheets = (listing.match(/xl\/worksheets\/sheet\d+\.xml/g) || []).length;
const people = (await api('payroll.annual', { year: 2025 })).data.employees.length;
check(sheets === people + 2, `Excel com resumo, por mês e uma folha por trabalhador (${sheets} folhas, ${people} trabalhadores)`);
const decl = await context.newPage();
await decl.goto(`${BASE}/api.php?action=payroll.declaration&c=${COMPANY}&employee_id=${empId}&year=2025`);
const declText = await decl.innerText('body');
check(declText.includes('Declaração de rendimentos e retenções · 2025') && declText.includes('Fábio Fase C') && declText.includes('Março'), 'declaração de rendimentos do trabalhador');
await decl.close();
await page.locator('#annual tr', { hasText: 'Fábio Fase C' }).locator('[data-email]').click();
await page.waitForSelector('.modal');
check((await page.inputValue('.modal [name=to]')) === 'fabio@exemplo.cv', 'enviar a declaração: email da ficha');
await page.click('.modal [data-close]');

// 2. Fecho do mês (Dados e configuração → Fecho do mês), fevereiro de 2025
await goto(`${c}/fecho-mes`, '#months');
await page.click('#months [data-m="2"]');
await page.waitForFunction(() => document.querySelector('.content .card-head h2')?.textContent.includes('Fevereiro'));
await page.waitForLoadState('networkidle');
const item = async (key) => (await page.locator(`#close-items tr[data-item="${key}"]`).innerText()).replace(/\s+/g, ' ');
check((await item('salarios')).includes('Por fazer') && (await item('salarios')).includes('Salários por pagar'), 'salários de fevereiro lançados mas por pagar');
check((await item('inps_irps')).includes('01/2025'), 'INPS e IRPS de janeiro por entregar');
await page.locator('#close-items tr[data-item="efatura"] [data-mark]').click();
await page.fill('.modal [name=note]', 'Importadas no e-Fatura');
await modalOk();
await page.waitForFunction(() => document.querySelector('#close-items tr[data-item="efatura"]')?.innerText.includes('à mão'));
check((await item('efatura')).includes('Importadas no e-Fatura'), 'marcado à mão com a nota');
await page.click('#custom');
await page.fill('.modal [name=items]', 'Enviar documentos ao contabilista');
await modalOk();
await page.waitForFunction(() => document.querySelector('#close-items')?.innerText.includes('Enviar documentos ao contabilista'));
check(true, 'item da empresa acrescentado');
await shot('fecho-mes');
await axe('Fecho do mês');
await narrow('Fecho do mês');

// limpeza: desmarcar, retirar os itens da empresa, anular e apagar os processamentos, desativar o trabalhador
await api('month.close_mark', { year: 2025, month: 2, item: 'efatura', done: 0 }, true);
await api('month.close_items', { items: [] }, true);
for (const id of runs.reverse()) {
  await api('payroll.unpost', { id }, true);
  await api('payroll.delete', { id }, true);
}
await api('payroll.employee_save', { id: empId, name: 'Fábio Fase C', nif: '527456789', inps_number: '9203', role: 'Técnico', base: '60 000', start_date: '2025-01-01', active: false }, true);

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
console.log('Teste do Pessoal (fase C) sem erros.');
