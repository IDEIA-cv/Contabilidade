// Teste no browser do módulo Pessoal (v0.10): parâmetros com os valores publicados, abonos com incidência e retenção autónoma,
// IRPS pela tabela, avisos, lançamento, pagamento dos salários e das obrigações do dia 15, recibo e FOS.
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/payroll.mjs
// Precisa de uma empresa com o exercício 2025 aberto e sem processamentos em março de 2025 (ex.: tools/seed-demo.php).
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');
import { mkdirSync, readFileSync } from 'node:fs';

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
const errors = [];
page.on('console', (m) => { if (m.type() === 'error') errors.push(`[console] ${m.text()} @ ${page.url()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });

const c = `c/${COMPANY}`;
let step = 0;
const shot = async (name) => page.screenshot({ path: `${OUT}pessoal-${String(++step).padStart(2, '0')}-${name}.png`, fullPage: true });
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
const modalOk = async () => { await page.click('.modal footer button.primary'); await page.waitForSelector('.modal', { state: 'detached' }); await page.waitForLoadState('networkidle'); };
const lineRow = (name) => page.locator('tr[data-line]', { hasText: name });

// 1. Parâmetros fiscais: preencher com os valores publicados e guardar
await goto(`${c}/empresa`, '#fp-fill');
await page.click('#fp-fill');
await page.waitForSelector('#fp-source:not([hidden])');
check(await page.inputValue('#fp [name=inps_employee_bp]') === '8,5', 'INPS do trabalhador preenchido (8,5)');
check(await page.inputValue('#fp [name=min_wage_cents]') === '17 000,00', 'salário mínimo preenchido (17 000)');
check(await page.inputValue('#fp [data-irps-row]:nth-child(2) [data-f=deduct]') === '10 725,00', 'tabela de IRPS preenchida');
check(await page.isVisible('#fp-source'), 'fonte dos valores visível');
let fp = await api('fiscal.params');
check(fp.data?.irps_table?.value === null, 'preencher não grava sozinho');
await shot('parametros-preenchidos');
await page.click('#fp-save');
await page.waitForSelector('.toast.good');
await page.waitForLoadState('networkidle');
fp = await api('fiscal.params');
check(fp.data?.irps_table?.value?.brackets?.length === 3 && fp.data.min_wage_cents.value === 1700000 && fp.data.inps_employee_bp.value === 850, 'parâmetros gravados');

// 2. Trabalhadores: um com abono fixo, outro abaixo do salário mínimo e sem NIF
await goto(`${c}/pessoal`, '#new-emp');
check(!(await page.$('.content .alert.bad')), 'sem alertas de erro no Pessoal');
await page.click('#new-emp');
await page.fill('.modal [name=name]', 'Ana E2E');
await page.fill('.modal [name=nif]', '123456789');
await page.fill('.modal [name=inps_number]', '9001');
await page.fill('.modal [name=base]', '100 000');
await page.fill('.modal [name=email]', 'ana@exemplo.cv');
await page.fill('.modal [name=iban]', 'CV64 0003 0000 4547 0691 1017 6');
await page.click('.modal [data-add]');
await page.selectOption('.modal #ei tbody tr:last-child select', { label: 'Subsídio de transporte' });
await page.fill('.modal #ei tbody tr:last-child input', '3 000');
check((await text('.modal #ei [data-flags]')).includes('INPS Sim'), 'incidência do abono visível no editor');
await shot('ficha-com-abono');
await modalOk();
await page.click('#new-emp');
await page.fill('.modal [name=name]', 'Beto E2E');
await page.fill('.modal [name=base]', '15 000');
await modalOk();
const beto = page.locator('#emps tr', { hasText: 'Beto E2E' });
check((await beto.innerText()).includes('salário mínimo') && (await beto.innerText()).includes('Falta o NIF'), 'avisos na lista de trabalhadores');
check((await page.locator('#emps tr', { hasText: 'Ana E2E' }).innerText()).includes('3 000,00'), 'abono fixo na lista');
await shot('trabalhadores-avisos');

// 3. Processamento de março de 2025
await page.click('#new-run');
await page.selectOption('.modal [name=month]', '3');
await page.fill('.modal [name=year]', '2025');
await page.click('.modal footer button.primary');
await page.waitForSelector('#tbl');
await page.waitForLoadState('networkidle');
check((await lineRow('Ana E2E').locator('input[name=irps]').getAttribute('placeholder')) === 'calculado', 'IRPS calculado (sem valor manual)');
const runId = Number(page.url().split('/').pop());
let run = (await api('payroll.get', { id: runId })).data;
const ana = () => run.lines.find((l) => l.name === 'Ana E2E');
check(ana().irps_cents === 1090500, `IRPS pela tabela: 21% × 103 000 − 10 725 = 10 905 (obtido ${ana().irps_cents / 100})`);
check(ana().inps_employee_cents === 875500, 'INPS 8,5% de 103 000');
check((await text('#other-costs')).includes('já tem salários na contabilidade'), 'aviso: março já tem salários lançados à mão');
check(await page.isVisible('#warnings') && (await text('#warnings')).includes('Beto E2E'), 'avisos no topo do processamento');
await shot('processamento-criado');

// 4. Subsídio de férias no mês (retenção autónoma)
await lineRow('Ana E2E').locator('[data-items]').click();
await page.click('.modal [data-add]');
await page.selectOption('.modal #li tbody tr:last-child select', { label: 'Subsídio de férias' });
await page.fill('.modal #li tbody tr:last-child input', '100 000');
check((await text('.modal #li tbody tr:last-child [data-flags]')).includes('retenção autónoma'), 'subsídio de férias marcado com retenção autónoma');
await shot('abonos-do-mes');
await modalOk();
await page.waitForSelector('#tbl');
run = (await api('payroll.get', { id: runId })).data;
check(ana().irps_cents === 1090500 + 1027500, `IRPS do mês + autónomo = 21 180 (obtido ${ana().irps_cents / 100})`);
check(ana().irps_separate_base_cents === 10000000, 'base autónoma de 100 000');
check((await lineRow('Ana E2E').innerText()).includes('203 000,00'), 'ilíquido com o subsídio no ecrã');

// 5. IRPS indicado à mão e volta ao cálculo
const betoIrps = lineRow('Beto E2E').locator('input[name=irps]');
await betoIrps.fill('500');
await betoIrps.press('Tab');
await page.waitForLoadState('networkidle');
await page.waitForFunction(() => [...document.querySelectorAll('tr[data-line]')].some((tr) => tr.innerText.includes('Beto E2E') && tr.innerText.includes('manual')));
check(true, 'IRPS manual assinalado');
await lineRow('Beto E2E').locator('input[name=irps]').fill('');
await lineRow('Beto E2E').locator('input[name=irps]').press('Tab');
await page.waitForLoadState('networkidle');
await page.waitForFunction(() => [...document.querySelectorAll('tr[data-line]')].some((tr) => tr.innerText.includes('Beto E2E') && !tr.innerText.includes('manual')));
run = (await api('payroll.get', { id: runId })).data;
check(run.lines.find((l) => l.name === 'Beto E2E').irps_cents === 0, 'IRPS de volta ao cálculo (15 000 abaixo do limiar = 0)');

// 6. Mapas em Excel (FOS e INPS/IRPS) com os valores dos campos editáveis
for (const [btn, name] of [['#fos', 'fos'], ['#xlsx', 'salarios']]) {
  const [dl] = await Promise.all([page.waitForEvent('download'), page.click(btn)]);
  const path = `${OUT}${name}.xlsx`;
  await dl.saveAs(path);
  check(readFileSync(path).subarray(0, 2).toString() === 'PK' && dl.suggestedFilename().startsWith(name), `${name}.xlsx descarregado`);
}

// 7. Lançar (o diálogo menciona os avisos), pagar salários, INPS e IRPS
await page.click('#post');
check((await text('.modal')).includes('contar a dobrar'), 'a confirmação de lançar repete o aviso');
check((await text('.modal .body')).includes('aviso'), 'diálogo de lançamento menciona os avisos');
await modalOk();
await page.waitForSelector('#pay');
await shot('lancado');
await page.click('#pay');
await page.waitForSelector('.modal [name=date]');
await modalOk();
await page.waitForSelector('#run-obligations [data-obk="inps"]');
await page.click('#run-obligations [data-obk="inps"]');
await page.waitForSelector('.modal [name=date]');
check(await page.inputValue('.modal [name=date]') === '2025-04-15', 'data proposta = data-limite (15/04/2025)');
await modalOk();
await page.waitForSelector('#run-obligations [data-obk="irps"]');
await page.click('#run-obligations [data-obk="irps"]');
await page.waitForSelector('.modal [name=date]');
await modalOk();
await page.waitForFunction(() => !document.querySelector('#run-obligations [data-obk]'));
check((await text('#run-obligations')).match(/Pago/g)?.length === 2, 'INPS e IRPS pagos no processamento');
run = (await api('payroll.get', { id: runId })).data;
check(run.inps_payment_entry_id && run.irps_payment_entry_id && run.payment_entry_id, 'lançamentos de pagamento ligados');
check(!(await page.$('#unpost')), 'sem "Anular lançamento" depois dos pagamentos');
await shot('obrigacoes-pagas');

// 7b. Recibos e entrega: email do recibo, todos os recibos, transferências
await page.click('[data-email]');
await page.waitForSelector('.modal [name=to]');
check(await page.inputValue('.modal [name=to]') === 'ana@exemplo.cv', 'email do recibo com o endereço da ficha');
check((await page.inputValue('.modal [name=body]')).includes('Bom dia Ana') && (await page.inputValue('.modal [name=subject]')).includes('Recibo de vencimento de Março 2025'), 'mensagem do recibo preenchida');
const [slipPdf] = await Promise.all([page.waitForEvent('popup'), page.click('.modal #em-pdf')]);
await slipPdf.waitForLoadState();
check(slipPdf.url().includes('autoprint=1') && (await slipPdf.innerText('body')).includes('Ana E2E'), 'recibo aberto para guardar em PDF');
await slipPdf.close();
await shot('email-recibo');
await page.click('.modal footer button');
const betoEmail = page.locator('tr[data-line]', { hasText: 'Beto E2E' }).locator('[data-email]');
await betoEmail.click();
check((await text('.modal .body')).includes('não tem email na ficha'), 'aviso de trabalhador sem email');
await page.click('.modal footer button');
const [all] = await Promise.all([page.waitForEvent('popup'), page.click('#slips')]);
await all.waitForLoadState();
check(await all.locator('section.slip').count() === 2, 'todos os recibos numa página (2)');
await all.close();
await page.click('#transfers');
await page.waitForSelector('.modal #tr-tbl');
check((await text('.modal #tr-tbl')).includes('CV64 0003 0000 4547 0691 1017 6') && (await text('.modal #tr-missing')).includes('Beto E2E'), 'transferências: Ana com IBAN, Beto sem IBAN indicado');
await shot('transferencias');
const [csv] = await Promise.all([page.waitForEvent('download'), page.click('.modal #tr-csv')]);
const csvPath = `${OUT}transferencias.csv`;
await csv.saveAs(csvPath);
const csvText = readFileSync(csvPath, 'utf8');
check(csvText.includes('"Ana E2E";"123456789";"CV64000300004547069110176";164565,00;"Salario 03/2025"') && !csvText.includes('Beto'), 'CSV das transferências');
const [trx] = await Promise.all([page.waitForEvent('download'), page.click('.modal #tr-xlsx')]);
check(trx.suggestedFilename() === 'transferencias_2025_03.xlsx', 'Excel das transferências');
await page.click('.modal footer button');

// 8. Cartão das obrigações no Pessoal e recibo
await goto(`${c}/pessoal`, '#obligations');
const ob = await text('#obligations');
check(ob.includes('Março 2025'), 'obrigações de março no cartão');
check((await page.locator('#obligations tr', { hasText: 'Março 2025' }).allInnerTexts()).every((t) => t.includes('Pago')), 'obrigações de março pagas no cartão');
await shot('pessoal-obrigacoes');
const line = run.lines.find((l) => l.name === 'Ana E2E');
await page.goto(`${BASE}/api.php?action=payroll.payslip&c=${COMPANY}&line=${line.id}`);
const slip = await page.innerText('body');
check(slip.includes('Subsídio de férias') && slip.includes('Subsídio de transporte') && slip.includes('tabela de retenção') && slip.includes('Base de incidência do INPS'), 'recibo com abonos, modo de IRPS e bases');
await shot('recibo');

// 9. Ajuda contextual do Pessoal
await goto(`${c}/pessoal`, '.help-btn');
await page.click('.help-btn');
check((await page.innerText('.content')).includes('Retenção autónoma'), 'ajuda do Pessoal');

await browser.close();
if (errors.length) {
  console.log('\nERROS:\n' + errors.join('\n'));
  process.exit(1);
}
console.log('\nTeste do Pessoal sem erros.');
