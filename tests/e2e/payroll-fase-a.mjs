// Teste no browser do Pessoal, fase A (v0.15): assistente dos parâmetros (abre sozinho, valores publicados, "Fazer mais tarde"),
// admissão a meio do mês (proporcional), descontos por tipo com o aviso de 1/3, simulador nos dois sentidos, calendário no Painel
// (prazo ultrapassado que desaparece ao pagar) e ecrãs novos sem transbordar a 390 px. Se o axe-core estiver instalado, corre-o
// nos ecrãs novos (claro e escuro).
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/payroll-fase-a.mjs
// Precisa de uma empresa com o exercício 2025 aberto e sem processamento em novembro de 2025 (ex.: tools/seed-demo.php).
// Apaga as taxas do Pessoal no início (para o assistente abrir): corra-o depois dos outros testes do Pessoal.
import { createRequire } from 'node:module';
import { mkdirSync, readFileSync } from 'node:fs';

const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
let axeSource = null;
try { axeSource = readFileSync(require.resolve('axe-core/axe.min.js'), 'utf8'); } catch { /* sem axe-core: salta a verificação de acessibilidade */ }

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const context = await browser.newContext({ viewport: { width: 1440, height: 900 }, bypassCSP: true, acceptDownloads: true });
const page = await context.newPage();
const errors = [];
// os erros 400 são recusas esperadas (ex.: adiantamento sem referência), mostradas ao utilizador
page.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('status of 400')) errors.push(`[console] ${m.text()} @ ${page.url()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });

const c = `c/${COMPANY}`;
let step = 0;
const shot = async (name) => page.screenshot({ path: `${OUT}pessoal-a-${String(++step).padStart(2, '0')}-${name}.png`, fullPage: true });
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

// 0. Pessoal sem taxas (o assistente abre sozinho na primeira entrada)
await goto(`${c}/painel`);
const cleared = await api('fiscal.save', { inps_employee_bp: '', inps_employer_bp: '', irps_table: '', min_wage_cents: '' }, true);
check(cleared.ok !== false, 'taxas do Pessoal apagadas para o teste');
const setup = await api('payroll.setup');
check(setup.data?.needed === true, 'assistente necessário');

// 1. Painel: 4.º passo dos primeiros passos (não abre nenhuma janela)
await goto(`${c}/painel`);
check(!(await page.$('.modal')), 'o Painel não abre o assistente');

// 2. Pessoal: o assistente abre sozinho; valores publicados em cada passo; guardar no resumo
await goto(`${c}/pessoal`, '.modal [data-wz]');
check(await page.isVisible('.modal [data-wz="0"]'), 'assistente aberto no passo 1 (INPS)');
await page.click('.modal [data-wz="0"] [data-wz-fill]');
check(await page.inputValue('.modal [name=inps_employee_bp]') === '8,5', 'INPS do trabalhador com o valor publicado');
check(await page.isVisible('.modal [data-wz="0"] [data-wz-src]'), 'fonte visível');
await shot('assistente-inps');
await axe('Assistente');
await page.click('.modal [data-wz-next]');
await page.click('.modal [data-wz="1"] [data-wz-fill]');
check(await page.inputValue('.modal [data-irps-row]:nth-child(2) [data-f=deduct]') === '10 725,00', 'tabela de IRPS preenchida');
await page.click('.modal [data-wz-next]');
await page.click('.modal [data-wz="2"] [data-wz-fill]');
check(await page.inputValue('.modal [name=min_wage_cents]') === '17 000,00', 'salário mínimo preenchido');
await page.click('.modal [data-wz-next]');
// v0.20: horário e acréscimos (passo 4) e feriados (passo 5, sem gravar aqui: o teste da fase B1 trata deles)
await page.click('.modal [data-wz="3"] [data-wz-fill]');
await page.click('.modal [data-wz-next]');
if (await page.$('.modal #wz-hol-fill')) await page.uncheck('.modal #wz-hol-fill');
await page.click('.modal [data-wz-next]');
check((await text('#wz-summary')).includes('8,5%') && !(await text('#wz-summary')).includes('por definir'), 'resumo completo');
await shot('assistente-resumo');
check(await page.locator('.modal [data-wz-next]').innerText() === 'Guardar', 'último passo: Guardar');
await page.click('.modal [data-wz-next]');
await page.waitForSelector('.modal', { state: 'detached' });
await page.waitForLoadState('networkidle');
const fp = await api('fiscal.params');
check(fp.data?.irps_table?.value?.brackets?.length === 3 && fp.data.inps_employer_bp.value === 1600 && fp.data.min_wage_cents.value === 1700000, 'parâmetros gravados pelo assistente');
await goto(`${c}/pessoal`, '#new-emp');
check(!(await page.$('.modal')), 'configurado: o assistente não volta a abrir');
check(!(await page.$('.content .alert.warn', { hasText: 'taxas de INPS' })), 'sem alerta de taxas em falta');
// reabrir pelo botão "Configurar" e fechar com "Fazer mais tarde"
await page.click('#setup');
await page.waitForSelector('.modal [data-wz-later]');
check((await page.inputValue('.modal [name=inps_employee_bp]')) === '8,5', 'o assistente mostra os valores gravados');
await page.click('.modal [data-wz-later]');
await page.waitForSelector('.modal', { state: 'detached' });
check((await api('payroll.setup')).data?.later === true, '"Fazer mais tarde" fica registado');

// 3. Trabalhadora admitida a 16/11/2025 com contrato a termo; isenção de horário abaixo do mínimo
await page.click('#new-emp');
await page.fill('.modal [name=name]', 'Carla Fase A');
await page.fill('.modal [name=nif]', '423456789');
await page.fill('.modal [name=inps_number]', '9101');
await page.fill('.modal [name=role]', 'Técnica de contas');
await page.fill('.modal [name=base]', '90 000');
await page.fill('.modal [name=start_date]', '2025-11-16');
await page.selectOption('.modal [name=contract_type]', 'termo');
check(await page.isVisible('.modal [name=contract_end]'), 'fim do contrato visível no contrato a termo');
await page.fill('.modal [name=contract_end]', '2027-11-15');
await page.click('.modal [data-add]');
await page.selectOption('.modal #ei tbody tr:last-child select', { label: 'Isenção de horário' });
await page.fill('.modal #ei tbody tr:last-child input', '10 000');
await shot('ficha-contrato');
await modalOk();
const carla = page.locator('#emps tr', { hasText: 'Carla Fase A' });
check((await carla.innerText()).includes('A termo até 15/11/2027'), 'contrato na lista');
check((await carla.innerText()).includes('Isenção de horário abaixo do mínimo legal de 20%'), 'aviso da isenção de horário');

// 4. Processamento de novembro de 2025: metade da base (15 de 30 dias)
await page.click('#new-run');
await page.selectOption('.modal [name=month]', '11');
await page.fill('.modal [name=year]', '2025');
await page.click('.modal footer button.primary');
await page.waitForSelector('tr[data-line]');
await page.waitForLoadState('networkidle');
const row = page.locator('tr[data-line]', { hasText: 'Carla Fase A' });
check((await row.innerText()).includes('Admitido a 16/11 · 15 de 30 dias'), 'nota da admissão a meio do mês');
check(await row.locator('input[name=base]').inputValue() === '45 000,00', 'metade da base');

// 5. Descontos por tipo: penhora acima de 1/3 → aviso
await row.locator('[data-ded]').click();
await page.waitForSelector('.modal tbody tr');
await page.selectOption('.modal tbody tr:last-child [name=kind]', 'judicial');
await page.fill('.modal tbody tr:last-child [name=reference]', 'Ofício 123/2025');
await page.fill('.modal tbody tr:last-child [name=amount]', '16 000');
await page.click('.modal [data-add]');
await page.selectOption('.modal tbody tr:last-child [name=kind]', 'adiantamento');
await page.fill('.modal tbody tr:last-child [name=amount]', '2 000');
await page.click('.modal footer button.primary');
await page.waitForSelector('.toast.bad');
check((await text('.toast.bad')).includes('referência'), 'adiantamento sem referência recusado');
await page.fill('.modal tbody tr:last-child [name=reference]', 'Recibo assinado 5/11');
await shot('descontos');
await modalOk();
await page.waitForSelector('#warnings');
check((await text('#warnings')).includes('1/3 da retribuição base'), 'aviso de 1/3 (16 000 > 15 000)');
check((await row.innerText()).includes('2 descontos') && (await row.innerText()).includes('18 000,00'), 'descontos na linha');
await shot('processamento-novembro');
await axe('Processamento com descontos');
await narrow('Processamento');

// 6. Lançar: os salários de novembro de 2025 ficam em atraso (prazo 28/11/2025) e aparecem no Painel
await page.click('#post');
await page.click('.modal footer button.primary');
await page.waitForSelector('.badge.good');
await page.waitForLoadState('networkidle');
const runId = Number(page.url().split('/').pop());
await goto(`${c}/painel?tab=notificacoes`);
check(await page.isVisible('#cal-late'), 'alerta de prazos ultrapassados no Painel');
check((await text('#cal-late')).includes('Salários de 11/2025'), 'salários de novembro em atraso no Painel');
await shot('painel-prazos');
await page.click('#cal-late a[href$="calendario"]');
await page.waitForSelector('[data-cal="atraso"]');
check((await text('[data-cal="atraso"]')).includes('INPS de 11/2025'), 'calendário: INPS de novembro em atraso');
await shot('calendario');
await axe('Calendário');
await narrow('Calendário');
// pagar os salários: sai da lista
await api('payroll.pay', { id: runId, date: '2025-11-28' }, true);
await goto(`${c}/calendario`);
check(!(await page.locator('.content', { hasText: 'Salários de 11/2025: pagar' }).count()), 'salários pagos saem do calendário');

// 7. Simulador: a partir do ilíquido e do líquido pretendido
await goto(`${c}/pessoal/simulador`, '#sim');
await page.fill('#sf [name=base]', '100 000');
await page.check('#sf [name=christmas]');
await page.click('#sim');
await page.waitForSelector('#sim-tbl');
const sim1 = await text('#sim-tbl');
check(sim1.includes('Líquido do trabalhador 81 225,00'), `líquido de 100 000 = 81 225 (${sim1})`);
check(sim1.includes('Custo anual para a empresa'), 'custo anual');
await page.selectOption('#sf [name=mode]', 'net');
await page.fill('#sf [name=net]', '81 225');
await page.click('#sim');
await page.waitForFunction(() => document.querySelector('#sr')?.innerText.includes('líquido pretendido'));
check((await text('#sim-tbl')).includes('Vencimento base 100 000,00'), 'do líquido 81 225 volta ao vencimento base de 100 000');
const [xlsx] = await Promise.all([page.waitForEvent('download'), page.click('#sim-xlsx')]);
check(xlsx.suggestedFilename().startsWith('simulacao-custo-'), 'simulação em Excel');
await shot('simulador');
await axe('Simulador');
await narrow('Simulador');

await browser.close();
if (errors.length) {
  console.error(errors.join('\n'));
  process.exit(1);
}
console.log('Teste do Pessoal (fase A) sem erros.');
