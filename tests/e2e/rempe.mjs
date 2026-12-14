// v0.17/v0.18: REMPE (micro e pequenas empresas), fase 1 "faturar certo" e fase 2 "TEU", de ponta a ponta no browser.
// Empresa nova no REMPE: fatura proposta sem IVA (TEU, motivo 20) e impressa com "Tributo Especial Unificado";
// aviso nas compras e no Pessoal; sem estimativa de IRPC; mudança de regime nas Definições (com a lista das exclusões)
// e desfazer; ecrã do TEU (dados do REMPE, regras, micro isenta, lançar e pagar o trimestre); ecrãs a 390 px sem transbordar.
// Uso: BASE=http://127.0.0.1:8765 node tests/e2e/rempe.mjs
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

// 1. Criar a empresa no REMPE pelo diálogo "Nova empresa"
await go('', '.content h1');
const year = new Date().getFullYear();
const name = `Loja REMPE ${Date.now() % 100000}`;
await page.click('#create');
await page.fill('.modal [name=name]', name);
await page.fill('.modal [name=nif]', '299999998');
await page.selectOption('.modal [name=regime]', 'rempe');
if (!(await page.isVisible('.modal [name=rempe_category]'))) fail('categoria do REMPE não aparece');
await page.selectOption('.modal [name=rempe_category]', 'micro');
await page.screenshot({ path: `${OUT}rempe-01-nova-empresa.png` });
await page.click('.modal button.primary');
await page.waitForURL(/#\/c\/[^/]+\/arranque/, { timeout: 15000 }); // empresa nova: assistente de arranque
const id = page.url().match(/#\/c\/([^/]+)\//)[1];
const c = `c/${id}`;
const info = (await api('company.info', { c: id })).data;
if (info.regime !== 'rempe' || info.regime_info.category !== 'micro') fail(`regime da empresa nova: ${info.regime} ${info.regime_info?.category}`); else ok('empresa criada no REMPE (micro)');
if (!info.vat_codes.some((v) => v.code === 'TEU')) fail('sem código TEU');

// 2. Fatura: a linha propõe TEU e o motivo 20; total sem IVA; impressão com "Tributo Especial Unificado"
await api('items.save', { c: id }, { name: 'Arroz 5 kg', kind: 'P', price: '1 000,00' });
await go(`${c}/vendas/novo?type=FT`, '#lines tr');
await page.click('#new-cust');
await page.fill('.modal [name=name]', 'Cliente REMPE');
await page.fill('.modal [name=nif]', '299999997');
await page.click('.modal button.primary');
await page.waitForSelector('.toast.good >> text=Cliente guardado');
await page.fill('#lines tr [name=item]', 'P0001 — Arroz 5 kg');
await page.dispatchEvent('#lines tr [name=item]', 'change');
await page.fill('#lines tr [name=qty]', '2');
await page.dispatchEvent('#lines tr [name=qty]', 'input');
const vat = await page.inputValue('#lines tr [name=vat_code]');
const ex = await page.inputValue('#lines tr [name=exemption]');
if (vat !== 'TEU' || ex !== '20') fail(`linha proposta: IVA ${vat}, motivo ${ex}`); else ok('linha proposta com TEU e motivo 20');
const total = (await page.innerText('#totals .grand td.num')).trim();
if (total !== '2 000,00 ECV') fail(`total ${total}`); else ok('total sem IVA');
await page.screenshot({ path: `${OUT}rempe-02-fatura.png`, fullPage: true });
await page.click('#issue');
await page.click('.modal button.primary');
await page.waitForSelector('.page-head h1 >> text=FT ');
const [popup] = await Promise.all([page.waitForEvent('popup'), page.click('#print')]);
await popup.waitForLoadState();
const printed = await popup.innerText('body');
if (!printed.includes('Tributo Especial Unificado')) fail('impressão sem "Tributo Especial Unificado"'); else ok('impressão com "Tributo Especial Unificado"');
await popup.screenshot({ path: `${OUT}rempe-03-impressao.png`, fullPage: true });
await popup.close();

// 3. Compras e Pessoal: avisos do REMPE; Exercícios: sem estimativa de IRPC
await go(`${c}/compras/novo?type=FC`, '#lines tr');
if (!(await page.isVisible('.alert >> text=IVA das compras não é dedutível'))) fail('compras sem aviso do REMPE'); else ok('aviso nas compras');
await go(`${c}/pessoal`, '.content h1');
if (!(await page.isVisible('.alert >> text=incluído no Tributo Especial Unificado'))) fail('Pessoal sem aviso do REMPE'); else ok('aviso no Pessoal');
await page.keyboard.press('Escape');
await go(`${c}/exercicios`, '#irpc h2');
await page.waitForSelector('#irpc >> text=está no REMPE');
ok('sem estimativa de IRPC');

// 3b. TEU (v0.18): menu, regras publicadas, dados do REMPE, micro isenta, lançar e pagar um trimestre terminado
await go(`${c}/painel`, '.content h1');
if (!(await page.isVisible('#nav a >> text=Apuramento do TEU')) && !(await page.locator('#nav a[href$="/teu"]').count())) fail('menu sem o TEU'); else ok('menu com o TEU');
const pend = (await api('fiscal.rules', { c: id })).data.pending.filter((r) => r.pack === 'cv-rempe');
if (pend.length !== 6) fail(`regras do TEU por confirmar: ${pend.length}`);
for (const r of pend) await api('fiscal.rule_decide', { c: id }, { id: r.id, accept: true });
await go(`${c}/teu`, '#teu-t');
await page.fill('#ficha [name=certificate]', '123/ST/' + year);
await page.fill('#ficha [name=constitution]', `${year - 3}-01-10`);
await page.click('#ficha-save');
await page.waitForSelector('.toast >> text=Dados do REMPE guardados');
ok('dados do REMPE guardados');
const curQ = Math.floor(new Date().getMonth() / 3) + 1;
let t = (await api('teu.year', { c: id, year })).data;
if (!t.quarters.some((q) => q.status === 'isento')) fail('micro com 2.000$ não aparece isenta'); else ok('micro isenta (volume abaixo do limite)');
if (!t.declaration) fail('sem a declaração anual da micro isenta'); else ok('declaração anual da micro isenta');
await page.screenshot({ path: `${OUT}rempe-06-teu-isento.png`, fullPage: true });
if (curQ > 1) {
  // sem isenção (limite de 0,01 a partir de 1/1): fatura-recibo de 100.000$ num trimestre já terminado (série própria das FR)
  const q = curQ - 1;
  await api('fiscal.save', { c: id }, { teu_micro_exempt_cents: '0,01', valid_from: `${year}-01-01` });
  const cust = (await api('thirdparties.list', { c: id, q: 'Cliente REMPE' })).data[0];
  const arroz = (await api('items.list', { c: id })).data.find((x) => x.name === 'Arroz 5 kg');
  const sale = await api('sales.save', { c: id }, { type: 'FR', payment_method: 'TB', date: `${year}-${String(q * 3).padStart(2, '0')}-10`, third_party: cust.id, issue: true,
    lines: [{ item_id: arroz.id, qty: '1', price: '100 000,00', vat_code: 'TEU' }] });
  if (sale.ok === false) fail(`venda no trimestre ${q}: ${sale.error}`);
  await go(`${c}/teu?ano=${year}`, '#teu-t');
  await page.click(`[data-post="${q}"]`);
  await page.click('#modal-root > .modal-back:last-child button.primary');
  await page.waitForSelector('.toast.good >> text=TEU lançado');
  await page.waitForSelector(`[data-pay="${q}"]`);
  t = (await api('teu.year', { c: id, year })).data;
  const tq = t.quarters[q - 1];
  if (tq.amount !== 400000 || !tq.entry) fail(`TEU do trimestre ${q}: ${tq.amount} ${tq.status}`); else ok('TEU lançado (4% de 100.000$ = 4.000$)');
  await page.click(`[data-pay="${q}"]`);
  await page.waitForSelector('.modal [name=payment_method]');
  await page.click('.modal button.primary');
  await page.waitForSelector('.toast.good >> text=Pagamento registado');
  t = (await api('teu.year', { c: id, year })).data;
  if (t.quarters[q - 1].status !== 'pago') fail(`estado depois de pagar: ${t.quarters[q - 1].status}`); else ok('TEU pago');
  await page.screenshot({ path: `${OUT}rempe-07-teu-pago.png`, fullPage: true });
  const dash = (await api('stats.dashboard', { c: id, year })).data;
  if (!dash.kpis.some((k) => k.key === 'teu') || dash.kpis.some((k) => k.key === 'iva')) fail('Painel sem o TEU no lugar do IVA'); else ok('Painel: TEU do trimestre');
}

// 4. Definições: mudar de regime (com a lista das exclusões) e desfazer
await go(`${c}/empresa`, '#regime-btn');
const shown = await page.innerText('#f');
if (!shown.includes('REMPE')) fail('ficha sem o regime'); else ok('ficha mostra o regime');
await page.click('#regime-btn');
await page.waitForSelector('.modal [name=regime]');
await page.selectOption('.modal [name=regime]', 'contabilidade_organizada');
if (await page.isVisible('.modal [name=confirm]')) fail('exclusões visíveis ao sair do REMPE');
await page.fill('.modal [name=from]', `${year + 1}-01-01`);
await page.screenshot({ path: `${OUT}rempe-04-mudar-regime.png` });
await page.click('.modal button.primary');
await page.waitForSelector('.toast.good >> text=Regime alterado');
let ri = (await api('company.info', { c: id })).data.regime_info;
if (ri.history.length !== 2 || ri.history[1].regime !== 'contabilidade_organizada') fail(`histórico: ${JSON.stringify(ri.history)}`); else ok('mudança de regime registada');
await go(`${c}/empresa`, '#regime-btn');
await page.click('#regime-btn');
await page.waitForSelector('.modal button >> text=Desfazer a última mudança');
await page.click('.modal button >> text=Desfazer a última mudança');
await page.click('#modal-root > .modal-back:last-child button.primary');
await page.waitForSelector('.toast.good >> text=Mudança desfeita');
ri = (await api('company.info', { c: id })).data.regime_info;
if (ri.history.length !== 1) fail('desfazer não funcionou'); else ok('desfazer a mudança');
// entrar no REMPE exige confirmar as exclusões
await go(`${c}/empresa`, '#regime-btn');
await page.click('#regime-btn');
await page.selectOption('.modal [name=regime]', 'rempe');
await page.selectOption('.modal [name=category]', 'pequena');
await page.fill('.modal [name=from]', `${year + 1}-01-01`);
await page.click('.modal button.primary');
await page.waitForSelector('.toast >> text=Confirme que nenhuma');
ok('entrada no REMPE pede a confirmação das exclusões');
await page.keyboard.press('Escape');

// 5. Telemóvel: 390 px sem transbordar
await page.setViewportSize({ width: 390, height: 844 });
for (const [hash, sel] of [[`${c}/vendas/novo?type=FT`, '#lines tr'], [`${c}/teu`, '#teu-t'], [`${c}/empresa`, '#regime-btn']]) {
  await go(hash, sel);
  const over = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
  if (over) fail(`${hash} transborda a 390 px`);
}
await page.click('#regime-btn');
await page.waitForSelector('.modal [name=regime]');
await page.screenshot({ path: `${OUT}rempe-05-regime-390.png` });
ok('390 px');

await browser.close();
if (errors.length) {
  console.log('\nERROS:\n' + errors.join('\n'));
  process.exit(1);
}
console.log('\nREMPE: tudo certo.');
