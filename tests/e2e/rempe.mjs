// v0.17: REMPE (micro e pequenas empresas), fase 1 "faturar certo", de ponta a ponta no browser.
// Empresa nova no REMPE: fatura proposta sem IVA (TEU, motivo 20) e impressa com "Tributo Especial Unificado";
// aviso nas compras e no Pessoal; sem estimativa de IRPC; mudança de regime nas Definições (com a lista das exclusões)
// e desfazer; ecrãs a 390 px sem transbordar.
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
await page.waitForURL(/#\/c\/[^/]+\/painel/, { timeout: 15000 });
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
for (const [hash, sel] of [[`${c}/vendas/novo?type=FT`, '#lines tr'], [`${c}/empresa`, '#regime-btn']]) {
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
