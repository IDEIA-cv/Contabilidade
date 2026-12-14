// v0.27.1: fatura eletrónica (DL 79/2020) com uma empresa no REMPE e outra em contabilidade organizada na mesma
// instalação, as duas ligadas ao mesmo Middleware de teste (tests/support/fake-middleware.php, arrancado aqui):
//  - FT no ecrã da empresa REMPE: vai logo à e-Fatura, fica autorizada; XML com TEU (motivo 20, TaxTypeCode NA) válido no XSD
//  - logo a seguir, FT com IVA na empresa em contabilidade organizada (troca no seletor): autorizada, XML com 15% e o NIF dela
//  - nota de crédito e nota de débito da FT REMPE: motivo 20, sem IVA, sem esperar a manifestação do cliente, válidas no XSD
//  - contingência: Middleware desligado → FT REMPE fica pendente (sem ligação); Middleware de volta → enviar → autorizada
// Uso: BASE=http://127.0.0.1:8765 node tests/e2e/fatura-eletronica-rempe.mjs   (docs/29-empresas-juntas.md, C-18 a C-21)
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
import { spawn } from 'node:child_process';
const { chromium } = createRequire(import.meta.url)('playwright');

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const OUT = process.env.OUT || new URL('./output/fatura-eletronica-rempe/', import.meta.url).pathname;
const MW_PORT = process.env.MW_PORT || '8798';
mkdirSync(OUT, { recursive: true });
const root = new URL('../../', import.meta.url).pathname;
let mw = null;
const startMw = async () => { mw = spawn('php', ['-S', `127.0.0.1:${MW_PORT}`, `${root}tests/support/fake-middleware.php`], { stdio: 'ignore' }); await new Promise((r) => setTimeout(r, 600)); };
const stopMw = async () => { if (mw) { mw.kill(); await new Promise((r) => mw.once('exit', r)); mw = null; } };
await startMw();

const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1360, height: 900 } });
const page = await ctx.newPage();
const errors = [];
let current = '';
page.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('status of 400')) errors.push(`[${current}] [console] ${m.text()}`); });
page.on('pageerror', (e) => errors.push(`[${current}] [pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[${current}] [http ${r.status()}] ${r.url()}`); });
let nOk = 0;
const fail = (m) => { errors.push(`[${current}] ${m}`); console.log(`FALHA [${current}]`, m); };
const ok = (m) => { nOk++; console.log(`ok   [${current}]`, m); };
const expect = (cond, m, extra = '') => (cond ? ok(m) : fail(m + (extra ? ` (${extra})` : '')));
const shot = (n) => page.screenshot({ path: `${OUT}${n}.png`, fullPage: false });
const api = (action, params = {}, body = null) => page.evaluate(async ([a, p, b]) => {
  const q = new URLSearchParams({ action: a, ...p });
  const r = await fetch(`api.php?${q}`, b ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify(b) } : {});
  const t = await r.text();
  try { return JSON.parse(t); } catch { return { raw: t, status: r.status }; }
}, [action, params, body]);
const xmlOf = (c, id) => page.evaluate(async ([cc, i]) => (await fetch(`api.php?action=efatura.xml&c=${cc}&id=${i}`)).text(), [c, id]);
const toastText = async () => (await page.waitForSelector('.toast', { timeout: 15000 })).innerText();
async function nav(hash, waitFor = '.content h1') {
  await page.evaluate((h) => { location.hash = '#/' + h; }, hash);
  await page.waitForSelector(waitFor, { timeout: 15000 });
  await page.waitForLoadState('networkidle');
}
async function switchTo(id) {
  await page.selectOption('#company-select', id);
  await page.waitForFunction((c) => location.hash.startsWith(`#/c/${c}/`), id);
  await page.waitForSelector('.content h1', { timeout: 15000 });
  await page.waitForLoadState('networkidle');
}
/** Fatura no ecrã: cliente, artigo, emitir. Devolve o id do documento e o texto do aviso. */
async function invoiceOnScreen(c, customer, item) {
  await nav(`c/${c}/vendas/novo?type=FT`, '#lines tr');
  await page.fill('#head [name=customer]', customer);
  await page.dispatchEvent('#head [name=customer]', 'change');
  await page.fill('#lines tr [name=item]', item);
  await page.dispatchEvent('#lines tr [name=item]', 'change');
  await page.waitForTimeout(200);
  await page.click('#issue');
  await page.click('.modal button.primary');
  await page.waitForSelector('.page-head h1 >> text=FT ');
  const t = await toastText();
  return [page.url().match(/vendas\/(\d+)/)[1], t.trim()];
}

try {
  current = 'P';
  await page.goto(`${BASE}/?r=${Date.now()}#/`);
  await page.waitForSelector('.content h1');
  const terms = (await api('terms.status')).data;
  if (terms && !terms.accepted) await api('terms.accept', {}, { version: terms.version, name: 'Teste', role: 'Contabilista' });
  const stamp = Date.now() % 100000;
  const mk = async (name, nif, regime) => {
    const r = await api('companies.create', {}, { name: `${name} ${stamp}`, nif, year: new Date().getFullYear(), regime, rempe_category: regime === 'rempe' ? 'micro' : undefined });
    if (!r.ok) throw new Error(r.error);
    const id = r.data.id;
    const pend = (await api('fiscal.rules', { c: id })).data?.pending || [];
    for (const x of pend) await api('fiscal.rule_decide', { c: id }, { id: x.id, accept: true });
    await api('company.update', { c: id }, { name: r.data.name, nif, address: 'Rua Serpa Pinto', city: 'Praia', email: 'geral@teste.cv', phone: '2600000' });
    const cfg = await api('efatura.save', { c: id }, { enabled: true, since: '2025-01-01', repo: '3', led: '7', software_code: 'IDEIA01', mw_url: `http://127.0.0.1:${MW_PORT}`, mw_key: 'k'.repeat(64), contingency_reason: '4' });
    if (!cfg.ok) fail(`configuração ${name}: ${cfg.error}`);
    await api('thirdparties.save', { c: id }, { name: 'Cliente Achada', nif: '123456789', kind: 'C', address: 'Achada Santo António', city: 'Praia' });
    await api('items.save', { c: id }, { name: 'Bolo de mel', kind: 'P', price: '1 000,00' }); // sem código: TEU no REMPE, NOR fora
    return id;
  };
  const cA = await mk('REMPE e-Fatura', '250000002', 'rempe');
  const cB = await mk('Organizada e-Fatura', '250000003', 'contabilidade_organizada');
  const itemA = (await api('items.list', { c: cA })).data[0];
  const itemB = (await api('items.list', { c: cB })).data[0];
  expect(itemA.vat_code === 'TEU' && itemB.vat_code === 'NOR', 'artigo sem código: TEU em A, NOR em B', `${itemA.vat_code}/${itemB.vat_code}`);

  // C-18 FT no REMPE pelo ecrã → autorizada; XML com o motivo 20
  current = 'C-18';
  await page.goto(`${BASE}/?r=${Date.now()}#/c/${cA}/painel`);
  await page.waitForSelector('.content h1');
  const [ftA, tA] = await invoiceOnScreen(cA, 'Cliente Achada — 123456789', `${itemA.code} — Bolo de mel`);
  expect(tA.includes('Autorizado pela e-Fatura'), 'FT REMPE autorizada logo ao emitir', tA);
  const xA = await xmlOf(cA, ftA);
  expect(xA.includes('<TaxExemptionReasonCode>20</TaxExemptionReasonCode>') && xA.includes('TaxTypeCode="NA"'), 'XML com TEU: motivo 20 e TaxTypeCode NA');
  expect(xA.includes('250000002') && !xA.includes('250000003'), 'XML com o NIF de A');
  const chkA = (await api('efatura.check', { c: cA, id: ftA })).data;
  expect(chkA.ok, 'XML da FT REMPE válido no XSD', (chkA.errors || []).join('; '));
  await shot('C-18-ft-rempe-autorizada');

  // C-19 logo a seguir, na B (troca no seletor): FT com IVA autorizada pelo mesmo Middleware
  current = 'C-19';
  await switchTo(cB);
  const [ftB, tB] = await invoiceOnScreen(cB, 'Cliente Achada — 123456789', `${itemB.code} — Bolo de mel`);
  expect(tB.includes('Autorizado pela e-Fatura'), 'FT de B autorizada', tB);
  const xB = await xmlOf(cB, ftB);
  expect(/<TaxPercentage>15(\.00)?<\/TaxPercentage>/.test(xB) || xB.includes('>15<') || xB.includes('>15.00<'), 'XML de B com IVA 15%');
  expect(xB.includes('250000003') && !xB.includes('250000002'), 'XML com o NIF de B');
  expect(!xB.includes('<TaxExemptionReasonCode>20<'), 'XML de B sem o motivo 20');
  const iudA = xA.match(/CV\d{43}/)?.[0]; const iudB = xB.match(/CV\d{43}/)?.[0];
  expect(iudA && iudB && iudA !== iudB, 'IUD diferentes nas duas empresas');

  // C-20 nota de crédito (ecrã) e nota de débito da FT REMPE
  current = 'C-20';
  await switchTo(cA);
  await nav(`c/${cA}/vendas/${ftA}`, '#credit');
  await page.click('#credit');
  await page.waitForSelector('#lines tr');
  await page.selectOption('#head [name=issue_reason]', '2');
  expect((await page.$eval('#lines tr select[name=vat_code]', (s) => s.value)) === 'TEU', 'NC herda o código TEU');
  await page.click('#issue');
  await page.click('.modal button.primary');
  await page.waitForSelector('.page-head h1 >> text=NC ');
  const tNc = await toastText();
  expect(tNc.includes('Autorizado pela e-Fatura'), 'NC REMPE autorizada', tNc);
  expect(!(await page.innerText('.page-head')).includes('Aguarda a manifestação'), 'NC sem IVA não espera a manifestação do cliente');
  const ncA = page.url().match(/vendas\/(\d+)/)[1];
  const xNc = await xmlOf(cA, ncA);
  expect(xNc.includes('<TaxExemptionReasonCode>20</TaxExemptionReasonCode>'), 'XML da NC com o motivo 20');
  expect((await api('efatura.check', { c: cA, id: ncA })).data.ok, 'XML da NC válido no XSD');
  await shot('C-20-nc-rempe');
  const nd = await api('sales.save', { c: cA }, { type: 'ND', date: (await api('sales.get', { c: cA, id: ftA })).data.date, origin_id: Number(ftA), issue_reason: 'DD', issue: true,
    lines: [{ description: 'Portes', qty: 1, price: 200 }] });
  expect(nd.ok && nd.data.lines[0].vat_code === 'TEU', 'ND no REMPE com TEU por omissão', nd.error || nd.data?.lines?.[0]?.vat_code);
  if (nd.ok) {
    const st = (await api('sales.get', { c: cA, id: nd.data.id })).data.efatura_status;
    expect(st === 'autorizado', 'ND enviada e autorizada', st);
    expect((await api('efatura.check', { c: cA, id: nd.data.id })).data.ok, 'XML da ND válido no XSD');
  }

  // C-21 contingência: sem Middleware a FT fica pendente; com ele de volta, enviar → autorizada
  current = 'C-21';
  await stopMw();
  const [ftC, tC] = await invoiceOnScreen(cA, 'Cliente Achada — 123456789', `${itemA.code} — Bolo de mel`);
  expect(!tC.includes('Autorizado'), 'sem ligação: não fica autorizada', tC);
  const stC = (await api('sales.get', { c: cA, id: ftC })).data;
  expect(stC.status === 'emitido' && (stC.efatura_status || 'pendente') === 'pendente', 'documento emitido e pendente na e-Fatura (contingência)', stC.efatura_status);
  await shot('C-21-contingencia');
  // a B continua a emitir (o problema de ligação de A não a bloqueia)
  const bOk = await api('sales.save', { c: cB }, { type: 'FT', date: stC.date, third_party: (await api('thirdparties.list', { c: cB })).data[0].id, issue: true, lines: [{ item_id: itemB.id, qty: 1 }] });
  expect(bOk.ok && bOk.data.status === 'emitido', 'B emite na mesma, também pendente', bOk.error);
  await startMw();
  const sent = await api('efatura.send', { c: cA }, { ids: [Number(ftC)] });
  const after = (await api('sales.get', { c: cA, id: ftC })).data.efatura_status;
  expect(sent.ok && after === 'autorizado', 'Middleware de volta: enviada e autorizada', sent.error || after);
} catch (e) {
  fail('exceção: ' + (e.stack || e.message));
  await shot('erro').catch(() => {});
} finally {
  await browser.close();
  await stopMw();
}
console.log(`\n${nOk} verificações certas, ${errors.length} problema(s).`);
if (errors.length) { console.log(errors.join('\n')); process.exit(1); }
console.log('Fatura eletrónica com REMPE e organizada: tudo certo.');
