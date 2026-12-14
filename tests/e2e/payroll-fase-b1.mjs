// Teste no browser do Pessoal, fase B1 (v0.20): passos "Horário e acréscimos" e "Feriados" do assistente, ecrã de feriados
// (novo, retirar com histórico), registo de faltas e horas extra pelo ecrã, processamento com as faltas pelo valor-hora,
// horas extra num feriado a 100%, baixa com complemento, recibo com o detalhe e falta registada depois de lançar.
// Valores à mão (base 88 000, 44 h, segunda a sexta): valor-hora 461,54; 2 dias de falta 8 123,10; 3 h num feriado 2 769,24;
// baixa de 5 dias com atestado: 3 pagos pela empresa, 2 descontam (8 123,10), complemento 7 432,64 − 2 000 = 5 432,64.
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/payroll-fase-b1.mjs
// Precisa do exercício 2025 aberto, sem processamento em dezembro de 2025, e das taxas do Pessoal (corra depois de payroll-fase-a).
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
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, bypassCSP: true });
const page = await context.newPage();
const errors = [];
page.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('status of 400')) errors.push(`[console] ${m.text()} @ ${page.url()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });

const c = `c/${COMPANY}`;
let step = 0;
const shot = async (name) => page.screenshot({ path: `${OUT}pessoal-b1-${String(++step).padStart(2, '0')}-${name}.png`, fullPage: true });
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

// 1. Assistente: passo 4 (horário e acréscimos, valores publicados) e passo 5 (feriados sugeridos)
await goto(`${c}/pessoal`, '#setup');
await api('fiscal.save', { work_week_hours: '', overtime_bp: '', overtime_rest_bp: '', night_bp: '' }, true);
await page.click('#setup');
await page.waitForSelector('.modal [data-wz-next]');
for (let i = 0; i < 3; i++) await page.click('.modal [data-wz-next]');
check(await page.isVisible('.modal [data-wz="3"]'), 'passo 4: horário e acréscimos');
await page.click('.modal [data-wz="3"] [data-wz-fill]');
check(await page.inputValue('.modal [name=work_week_hours]') === '44', '44 h por semana (art. 149.º)');
check(await page.inputValue('.modal [name=overtime_bp]') === '35', 'horas extra 35% (art. 207.º)');
check(await page.inputValue('.modal [name=overtime_rest_bp]') === '100', 'descanso e feriado 100% (art. 208.º)');
check(await page.inputValue('.modal [name=night_bp]') === '25', 'nocturno 25%');
await shot('assistente-horario');
await page.click('.modal [data-wz-next]');
check(await page.isVisible('.modal #wz-hol'), 'passo 5: feriados');
await shot('assistente-feriados');
await axe('Assistente (feriados)');
await page.click('.modal [data-wz-next]');
check((await text('#wz-summary')).includes('35%'), 'resumo com os acréscimos');
await page.click('.modal [data-wz-next]');
await page.waitForSelector('.modal', { state: 'detached' });
await page.waitForLoadState('networkidle');
const fp = (await api('fiscal.params')).data;
check(fp.overtime_bp.value === 3500 && fp.overtime_rest_bp.value === 10000 && fp.night_bp.value === 2500 && fp.work_week_hours.value === 44, 'acréscimos gravados pelo assistente');

// 2. Feriados de 2025: preencher, acrescentar um municipal, retirar com motivo (fica no histórico)
await api('calendar.holidays_fill', { year: 2025 }, true);
await goto(`${c}/calendario`, '.content h1');
await page.click('a[href*="calendario/feriados"]');
await page.waitForSelector('#hol');
await page.selectOption('#year', '2025');
await page.waitForFunction(() => document.querySelector('.card:not(.help-panel) h2')?.textContent.includes('2025'));
await page.waitForLoadState('networkidle');
check((await text('#hol')).includes('25/12/2025') && (await text('#hol')).includes('Dia de Natal'), 'Natal de 2025 na lista');
check((await text('#hol')).includes('18/04/2025'), 'Sexta-feira Santa de 2025 (Páscoa a 20/04)');
await page.click('#new-h');
await page.fill('.modal [name=date]', '2025-12-09');
await page.fill('.modal [name=name]', 'Feriado municipal de teste');
await page.selectOption('.modal [name=scope]', 'municipal');
await modalOk();
await page.waitForFunction(() => document.querySelector('#hol')?.innerText.includes('Feriado municipal de teste'));
check(true, 'feriado municipal acrescentado');
await shot('feriados');
await axe('Feriados');
await narrow('Feriados');
const row = page.locator('#hol tr', { hasText: 'Feriado municipal de teste' });
await row.locator('[data-rm]').click();
await page.fill('.modal [name=reason]', 'Só para o teste');
await page.click('.modal footer button.danger');
await page.waitForSelector('.modal', { state: 'detached' });
await page.waitForFunction(() => !document.querySelector('#hol')?.innerText.includes('Feriado municipal de teste'));
check((await page.content()).includes('Só para o teste'), 'retirado: fica no histórico com o motivo');

// 3. Trabalhadora e registos pelo ecrã "Faltas e horas extra"
const emp = await api('payroll.employee_save', { name: 'Dora Fase B1', nif: '523456789', inps_number: '9201', role: 'Contabilista', base: '88 000', start_date: '2025-01-01' }, true);
check(emp.ok !== false && emp.data?.id, 'trabalhadora criada');
const empId = String(emp.data.id);
await goto(`${c}/pessoal`, '#new-run');
await page.click('a[href*="pessoal/faltas"]');
await page.waitForSelector('#abs');
await page.click('#new-abs');
await page.selectOption('.modal [name=employee_id]', empId);
await page.selectOption('.modal [name=kind]', 'injustificada');
check((await text('.modal [data-help]')).includes('art. 190.º'), 'ajuda do tipo com o artigo');
await page.fill('.modal [name=date_from]', '2025-12-02');
await page.fill('.modal [name=date_to]', '2025-12-03');
await shot('falta');
await axe('Registar ausência');
await modalOk();
check((await text('#abs')).includes('Falta injustificada') && (await text('#abs')).includes('2 d'), 'falta de 2 dias na lista');
await page.click('#new-abs');
await page.selectOption('.modal [name=employee_id]', empId);
await page.selectOption('.modal [name=kind]', 'doenca');
check(await page.isVisible('.modal [name=certificate]') && await page.isVisible('.modal [name=inps_subsidy]'), 'baixa: atestado e subsídio do INPS');
await page.fill('.modal [name=date_from]', '2025-12-15');
await page.fill('.modal [name=date_to]', '2025-12-19');
await page.check('.modal [name=certificate]');
await page.fill('.modal [name=inps_subsidy]', '2 000');
await modalOk();
await page.click('#new-ot');
await page.selectOption('.modal [name=employee_id]', empId);
await page.fill('.modal [name=date]', '2025-12-25');
await page.fill('.modal [name=hours]', '3:00');
await modalOk();
check((await text('#ot')).includes('Feriado') && (await text('#ot')).includes('3h00'), 'horas extra no Natal: tipo de dia feriado');
await shot('faltas-horas');
await axe('Faltas e horas extra');
await narrow('Faltas e horas extra');

// 4. Processamento de dezembro: faltas pelo valor-hora, horas extra a 100%, complemento de baixa
const run = await api('payroll.create', { year: 2025, month: 12 }, true);
check(run.ok !== false && run.data?.id, 'processamento de dezembro criado');
const runId = run.data.id;
const line = run.data.lines.find((l) => l.name === 'Dora Fase B1');
check(Number(line.hourly_cents) === 46154, 'valor-hora 461,54 (art. 210.º)');
check(Number(line.absence_cents) === 1624620, 'faltas: 2 injustificadas + 2 dias de baixa = 16 246,20');
const items = Object.fromEntries(line.items.filter((i) => i.source).map((i) => [i.source, Number(i.amount_cents)]));
check(items.horas_extra === 276924, '3 h no feriado a 100% = 2 769,24');
check(items.complemento === 543264, 'complemento de baixa = 5 432,64');
await goto(`${c}/pessoal/processamento/${runId}`, '#tbl');
const dora = page.locator('#tbl tr', { hasText: 'Dora Fase B1' });
check((await dora.innerText()).includes('faltas registadas'), 'linha mostra as faltas registadas');
check((await dora.innerText()).includes('3h00 extra'), 'linha mostra as horas extra');
await dora.locator('[data-items]').click();
await page.waitForSelector('.modal');
check((await text('.modal')).includes('Trabalho em feriado') && (await text('.modal')).includes('100%'), 'abonos calculados dos registos, só de leitura');
await page.click('.modal [data-close]');
await shot('processamento');
await axe('Processamento com faltas');
const slip = await context.newPage();
await slip.goto(`${BASE}/api.php?action=payroll.payslip&c=${COMPANY}&line=${line.id}`);
const slipText = await slip.innerText('body');
check(slipText.includes('Faltas: falta injustificada') && slipText.includes('Valor-hora: 461,54'), 'recibo com cada falta e o valor-hora');
check(slipText.includes('3h00 × 461,54 + 100%'), 'recibo com as horas, o valor-hora e o acréscimo');
await slip.close();

// 5. Lançado: uma falta registada depois não muda o processamento e fica em aberto (acerto no mês seguinte)
const posted = await api('payroll.post', { id: runId }, true);
check(posted.data?.status === 'lancado', 'processamento lançado');
check(posted.data?.inps_due_date === '2026-01-15', 'prazo do INPS guardado no lançamento');
const late = await api('payroll.absence_save', { employee_id: empId, kind: 'injustificada', date_from: '2025-12-10' }, true);
check(late.ok !== false && Object.keys(late.data?.runs || {}).length === 0, 'falta tardia: nenhum processamento lançado alterado');
const after = (await api('payroll.get', { id: runId })).data.lines.find((l) => l.name === 'Dora Fase B1');
check(Number(after.absence_cents) === 1624620, 'o lançado não muda');
await goto(`${c}/pessoal/faltas`, '#abs');
check((await page.locator('#abs tr', { hasText: '10/12/2025' }).innerText()).includes('Em aberto'), 'a falta tardia fica em aberto (entra no mês seguinte)');
check((await page.locator('#abs tr', { hasText: '02/12/2025' }).innerText()).includes('Lançado 12/2025'), 'as do mês ficam ligadas ao lançado');

// limpeza: anular e apagar o processamento, apagar os registos e desativar a trabalhadora (os testes seguintes não os esperam)
await api('payroll.unpost', { id: runId }, true);
await api('payroll.delete', { id: runId }, true);
const att = (await api('payroll.attendance', { year: 2025, employee_id: empId })).data;
for (const a of att.absences) await api('payroll.absence_delete', { id: a.id }, true);
for (const o of att.overtime) await api('payroll.overtime_delete', { id: o.id }, true);
await api('payroll.employee_save', { id: empId, name: 'Dora Fase B1', nif: '523456789', inps_number: '9201', role: 'Contabilista', base: '88 000', start_date: '2025-01-01', active: false }, true);

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
console.log('Teste do Pessoal (fase B1) sem erros.');
