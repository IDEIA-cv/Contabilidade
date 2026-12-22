// v0.26: assistente de arranque de ponta a ponta no browser. Empresa nova pelo diálogo "Nova empresa" → abre o
// assistente; dados da empresa (Lda com capital), trabalhadores, parâmetros com os valores publicados, saldos de
// abertura (diferença, depois equilibrados → rascunho no diário ABE), primeiro artigo, concluir → Painel sem o botão.
// Também: "Fazer mais tarde" leva ao Painel com o botão para voltar; ecrã a 390 px sem transbordar.
// Uso: BASE=http://127.0.0.1:8765 node tests/e2e/arranque.mjs
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
const { chromium } = createRequire(import.meta.url)('playwright');

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1360, height: 900 } });
const page = await ctx.newPage();
const errors = [];
// as recusas esperadas (saldos desequilibrados) chegam como HTTP 400, que o browser também escreve na consola
page.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('status of 400')) errors.push(`[console] ${m.text()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });
const fail = (m) => { errors.push(m); console.log('FALHA', m); };
const ok = (m) => console.log('ok', m);
const expect = (cond, m) => (cond ? ok(m) : fail(m));
const api = (action, params = {}, body = null) => page.evaluate(async ([a, p, b]) => {
  const q = new URLSearchParams({ action: a, ...p });
  const r = await fetch(`api.php?${q}`, b ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify(b) } : {});
  return r.json();
}, [action, params, body]);
const step = () => page.getAttribute('#wz-step', 'data-step');
const next = async (to) => {
  await page.click('#wz-next');
  await page.waitForSelector(`#wz-step[data-step="${to}"]`, { timeout: 15000 });
};

// 1. empresa nova → assistente
await page.goto(`${BASE}/?r=${Date.now()}#/`);
await page.waitForSelector('#create');
const name = `Arranque E2E ${Date.now() % 100000}`;
await page.click('#create');
await page.fill('.modal [name=name]', name);
await page.click('.modal button.primary');
await page.waitForURL(/#\/c\/[^/]+\/arranque/, { timeout: 15000 });
await page.waitForSelector('#wz-step');
const c = page.url().match(/#\/c\/([^/]+)\//)[1];
expect(await step() === 'empresa', 'abre no passo "Dados da empresa"');
expect((await page.locator('.onboarding-steps li').count()) === 6, 'seis passos');
await page.screenshot({ path: `${OUT}arranque-01-empresa.png` });

// 2. dados da empresa (Lda mostra capital e conservatória)
expect(!(await page.isVisible('[name=capital]')), 'capital escondido sem forma jurídica');
await page.selectOption('[name=legal_form]', 'lda');
expect(await page.isVisible('[name=capital]'), 'capital visível numa Lda');
await page.fill('[name=nif]', '255555555');
await page.fill('[name=address]', 'Rua da Praia, 10');
await page.fill('[name=city]', 'Praia');
await page.fill('[name=registry_no]', '12345');
await page.fill('[name=registry_office]', 'Conservatória da Praia');
await page.fill('[name=capital]', '200 000');
await next('regime');
const info = (await api('company.info', { c })).data;
expect(info.nif === '255555555' && info.legal.capital === 20000000, 'dados gravados (NIF e capital)');
expect(info.legal.registry_office === 'Conservatória da Praia', 'conservatória gravada');

// 3. regime e trabalhadores
expect((await page.innerText('#wz-step')).includes('Contabilidade organizada'), 'mostra o regime');
await page.click('#wz-next');
await page.waitForSelector('.toast.bad');
expect((await page.innerText('.toast.bad')).includes('Escolha'), 'pede uma escolha');
await page.check('[name=employees][value=sim]');
await next('fiscal');

// 4. parâmetros fiscais: preencher com os publicados
for (const k of ['irpc_rate_bp', 'inps_employee_bp', 'inps_employer_bp', 'min_wage_cents']) {
  if (!(await page.isVisible(`[name=${k}]`))) fail(`campo ${k} em falta`);
}
await page.click('#wz-fill');
expect((await page.inputValue('[name=inps_employee_bp]')) !== '', 'INPS preenchido com o valor publicado');
expect(await page.isVisible('#wz-src'), 'mostra a fonte');
await page.screenshot({ path: `${OUT}arranque-02-parametros.png` });
await next('inicio');
let st = (await api('onboarding.status', { c })).data;
expect(st.done.fiscal, 'parâmetros obrigatórios gravados');

// 5. ponto de partida: saldos de abertura
await page.check('[name=start][value=saldos]');
expect(await page.isVisible('#wz-lines'), 'tabela de saldos');
const row = (acc) => page.locator('#wz-lines tbody tr', { has: page.locator(`input[name=account][value="${acc}"]`) });
await row('121').locator('[name=debit]').fill('300 000');
await row('51').locator('[name=credit]').fill('200 000');
expect((await page.innerText('#wz-diff')).includes('100 000,00'), 'mostra a diferença');
await page.click('#wz-next');
expect(await page.waitForSelector('.toast.bad >> text=não batem certo', { timeout: 10000 }).then(() => true, () => false), 'recusa saldos desequilibrados');
await row('56').locator('[name=credit]').fill('100 000');
expect((await page.innerText('#wz-diff')).includes('iguais'), 'débitos e créditos iguais');
await page.screenshot({ path: `${OUT}arranque-03-saldos.png` });
await next('faturacao');
st = (await api('onboarding.status', { c })).data;
expect(st.opening?.status === 'rascunho' && st.opening.lines.length === 3, 'lançamento de abertura em rascunho com 3 linhas');

// 6. faturação: primeiro artigo
await page.click('#wz-next');
await page.waitForSelector('.toast.bad >> text=descrição do produto');
await page.fill('#wz-form [name=name]', 'Consultoria (hora)');
await page.fill('#wz-form [name=price]', '5 000');
await next('fim');
const items = (await api('items.list', { c })).data;
expect(items.length === 1 && items[0].name === 'Consultoria (hora)', 'artigo registado');
expect((await page.innerText('#wz-step')).includes('Está tudo pronto'), 'tudo feito');
await page.screenshot({ path: `${OUT}arranque-04-concluir.png` });

// 7. navegação pelos passos e telemóvel
await page.click('[data-goto="1"]');
expect(await step() === 'regime', 'volta a um passo pela lista');
expect(await page.isChecked('[name=employees][value=sim]'), 'a escolha ficou gravada');
await page.setViewportSize({ width: 390, height: 844 });
const overflow = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
expect(!overflow, 'sem transbordar a 390 px');
await page.setViewportSize({ width: 1360, height: 900 });
await page.click('[data-goto="5"]');

// 8. concluir → painel sem o botão do assistente
await page.click('#wz-finish-panel');
await page.waitForURL(/\/painel/, { timeout: 15000 });
await page.waitForSelector('.kpi');
expect(!(await page.locator('#pp-notificacoes a[href$="/arranque"]').count()), 'Painel sem o botão do assistente depois de concluído');
st = (await api('onboarding.status', { c })).data;
expect(st.finished, 'assistente concluído');

// 9. outra empresa: "Fazer mais tarde" → Painel com o botão para voltar
const other = (await api('companies.create', {}, { name: `Mais tarde ${Date.now() % 100000}`, year: 2026 })).data.id;
await page.goto(`${BASE}/?r=${Date.now()}#/c/${other}/arranque`);
await page.waitForSelector('#wz-step');
await page.click('#wz-later');
await page.waitForURL(/\/painel/, { timeout: 15000 });
await page.waitForSelector('.kpi');
await page.click('#pt-notificacoes');
expect(await page.isVisible('a[href$="/arranque"]'), 'Painel com "Abrir o assistente de arranque"');
await page.click('a[href$="/arranque"]');
await page.waitForSelector('#wz-step[data-step="empresa"]');
ok('volta ao assistente a partir do Painel');

await browser.close();
if (errors.length) {
  console.log(`\n${errors.length} problema(s):\n` + errors.join('\n'));
  process.exit(1);
}
console.log('\nassistente de arranque: tudo certo');
