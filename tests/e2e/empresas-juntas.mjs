// Duas empresas de regimes diferentes na mesma instalação, a trabalhar AO MESMO TEMPO: A no REMPE e B em contabilidade
// organizada. Ao contrário de cenarios-dois-regimes.mjs (que abre cada ecrã com a página recarregada), aqui a troca de
// empresa é feita como o utilizador a faz: no seletor do topo, sem recarregar. Assim apanham-se dados de uma empresa que
// ficam guardados no browser e aparecem na outra (contas, códigos de IVA, seleções, menus, regime). Também cobre dois
// separadores abertos ao mesmo tempo, um em cada empresa, a pesquisa global, o SAF-T, o TEU e o IVA de cada uma.
// Plano: docs/29-empresas-juntas.md (cenários C-01 a C-16). Os mesmos cenários estão no código em tests/unit/EmpresasJuntasTest.php.
// Uso: BASE=http://127.0.0.1:8765 node tests/e2e/empresas-juntas.mjs   (cria as duas empresas se ainda não existirem)
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
const { chromium } = createRequire(import.meta.url)('playwright');

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const OUT = process.env.OUT || new URL('./output/juntas/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1360, height: 900 } });
const page = await ctx.newPage();
const errors = [];
const results = [];
let current = '';
const watch = (p, tag = '') => {
  p.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('status of 400') && !(current === 'C-16' && m.text().includes('status of 403'))) errors.push(`[${current}${tag}] [console] ${m.text()}`); });
  p.on('pageerror', (e) => errors.push(`[${current}${tag}] [pageerror] ${e.message}`));
  p.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[${current}${tag}] [http ${r.status()}] ${r.url()}`); });
};
watch(page);
const fail = (m) => { results.push(['FALHA', current, m]); console.log(`FALHA [${current}]`, m); };
const ok = (m) => { results.push(['ok', current, m]); console.log(`ok   [${current}]`, m); };
const expect = (cond, m, extra = '') => (cond ? ok(m) : fail(m + (extra ? ` (${extra})` : '')));
const shot = (name, p = page) => p.screenshot({ path: `${OUT}${name}.png`, fullPage: false });
const apiOn = (p, action, params = {}, body = null) => p.evaluate(async ([a, q0, b]) => {
  const q = new URLSearchParams({ action: a, ...q0 });
  const r = await fetch(`api.php?${q}`, b ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify(b) } : {});
  const ct = r.headers.get('Content-Type') || '';
  return ct.includes('json') ? r.json() : { ok: r.ok, text: await r.text() };
}, [action, params, body]);
const api = (...a) => apiOn(page, ...a);
const must = async (p, what) => { const r = await p; if (r.ok === false) fail(`${what}: ${r.error}`); return r.data; };

/** Navegação dentro da aplicação (sem recarregar a página), como um clique numa ligação. */
async function nav(hash, waitFor = '.content h1', p = page) {
  await p.evaluate((h) => { location.hash = '#/' + h; }, hash);
  await p.waitForFunction((h) => location.hash === '#/' + h, hash);
  await p.waitForSelector(waitFor, { timeout: 15000 });
  await p.waitForLoadState('networkidle');
  await p.waitForTimeout(150);
}
/** Troca de empresa no seletor do topo (sem recarregar). */
async function switchTo(id, p = page) {
  await p.selectOption('#company-select', id);
  await p.waitForFunction((c) => location.hash.startsWith(`#/c/${c}/`), id);
  await p.waitForSelector('.content h1', { timeout: 15000 });
  await p.waitForLoadState('networkidle');
  await p.waitForTimeout(150);
}
const navText = (p = page) => p.locator('#nav').innerText();
const optionValues = (sel, p = page) => p.$$eval(`${sel} option`, (os) => os.map((o) => o.value).filter(Boolean));

// ------------------------------------------------------------------------------------------------ C-15/C-16 modo servidor
// SERVER_BASE: instalação em modo servidor (IDEIA_MODE=servidor). Se ainda não tiver acessos, cria o primeiro contabilista
// com SETUP_CODE; senão entra com ADMIN_USER/ADMIN_PW. Cria as duas empresas se faltarem (com SERVER_ONLY=1 corre só esta
// parte, como no CI, depois de server.mjs). Dois utilizadores ao mesmo tempo: o contabilista na empresa A e um
// colaborador sem acesso ao Pessoal na B.
async function serverScenarios() {
  const SB = process.env.SERVER_BASE;
  const adminUser = process.env.ADMIN_USER || 'chefe';
  const adminPw = process.env.ADMIN_PW || 'segredo-forte-1';
  current = 'C-15';
  const opts = { viewport: { width: 1360, height: 900 }, ignoreHTTPSErrors: true };
  const cx1 = await browser.newContext(opts);
  const cx2 = await browser.newContext(opts);
  const p1 = await cx1.newPage(); const p2 = await cx2.newPage();
  watch(p1, ' (contabilista)'); watch(p2, ' (colaborador)');
  await p1.goto(`${SB}/`); await p2.goto(`${SB}/`);
  const st = (await apiOn(p1, 'auth.status')).data;
  if (!st?.enabled) {
    await must(apiOn(p1, 'auth.setup', {}, { username: adminUser, name: 'Contabilista', password: adminPw, code: process.env.SETUP_CODE || '' }), 'primeiro contabilista');
  }
  await must(apiOn(p1, 'auth.login', {}, { username: adminUser, password: adminPw }), 'entrar como contabilista');
  const tm = (await apiOn(p1, 'terms.status')).data;
  if (tm && !tm.accepted) await apiOn(p1, 'terms.accept', {}, { version: tm.version, name: 'Teste', role: 'Contabilista' });
  let sl = (await apiOn(p1, 'companies.list')).data;
  const sfind = (re) => sl.find((x) => re.test(x.name));
  for (const [n, nif, reg] of [['Loja Morabeza', '512345670', 'rempe'], ['Atlântico Comércio', '523456781', 'contabilidade_organizada']]) {
    if (!sfind(new RegExp('^' + n))) {
      await must(apiOn(p1, 'companies.create', {}, { name: n, nif, year: 2026, regime: reg, rempe_category: reg === 'rempe' ? 'micro' : undefined }), `criar ${n} no servidor`);
      sl = (await apiOn(p1, 'companies.list')).data;
    }
  }
  const cA = sfind(/^Loja Morabeza/).id;
  const cB = sfind(/^Atlântico Comércio/).id;
  for (const c of [cA, cB]) {
    const pend = (await apiOn(p1, 'fiscal.rules', { c })).data?.pending || [];
    for (const r of pend) await apiOn(p1, 'fiscal.rule_decide', { c }, { id: r.id, accept: true });
    if (!(await apiOn(p1, 'thirdparties.list', { c })).data.some((x) => x.type !== 'fornecedor')) {
      await apiOn(p1, 'thirdparties.save', { c }, { name: 'Cliente Servidor', nif: '123456789', kind: 'C' });
    }
  }
  await apiOn(p1, 'auth.user_save', {}, { username: 'rita', name: 'Rita', role: 'colaborador', password: 'colab-12345', payroll: '0' });
  await must(apiOn(p2, 'auth.login', {}, { username: 'rita', password: 'colab-12345' }), 'entrar como colaborador');
  // depois de entrar, recarrega (a página aberta antes ainda mostrava o pedido de palavra-passe)
  await p1.goto(`${SB}/?r=1#/c/${cA}/painel`); await p1.waitForSelector('#company-select');
  await p2.goto(`${SB}/?r=1#/c/${cB}/painel`); await p2.waitForSelector('#company-select');
  await p1.waitForLoadState('networkidle'); await p2.waitForLoadState('networkidle');
  await p1.click('#nav [data-group="relatorios"][aria-expanded="false"]').catch(() => {});
  await p2.click('#nav [data-group="relatorios"][aria-expanded="false"]').catch(() => {});
  expect((await navText(p1)).includes('Apuramento do TEU'), 'contabilista em A: menu com o TEU');
  expect(!(await navText(p2)).includes('Apuramento do TEU'), 'colaborador em B ao mesmo tempo: menu sem o TEU');
  expect(!(await navText(p2)).includes('Pessoal'), 'colaborador sem acesso: sem o Pessoal');
  const n0 = { A: (await apiOn(p1, 'sales.list', { c: cA, year: 2026 })).data.total, B: (await apiOn(p1, 'sales.list', { c: cB, year: 2026 })).data.total };
  const pa = (await apiOn(p1, 'thirdparties.list', { c: cA })).data.find((x) => x.type !== 'fornecedor')?.id;
  const pb = (await apiOn(p2, 'thirdparties.list', { c: cB })).data.find((x) => x.type !== 'fornecedor')?.id;
  const ln = (vat) => [{ description: 'Teste servidor', qty: 1, price: 2000, vat_code: vat }];
  const [r1, r2] = await Promise.all([
    p1.evaluate(async (b) => (await import('./assets/js/api.js')).api.post('sales.save', b).then(() => true, (e) => e.message), { type: 'FT', date: '2026-12-02', third_party: pa, lines: ln('TEU') }),
    p2.evaluate(async (b) => (await import('./assets/js/api.js')).api.post('sales.save', b).then(() => true, (e) => e.message), { type: 'FT', date: '2026-12-02', third_party: pb, lines: ln('NOR') }),
  ]);
  expect(r1 === true && r2 === true, 'os dois gravam ao mesmo tempo, cada um na sua empresa', `${r1} / ${r2}`);
  const n1 = { A: (await apiOn(p1, 'sales.list', { c: cA, year: 2026 })).data.total, B: (await apiOn(p1, 'sales.list', { c: cB, year: 2026 })).data.total };
  expect(n1.A === n0.A + 1 && n1.B === n0.B + 1, 'um documento a mais em cada empresa', JSON.stringify({ n0, n1 }));
  // o colaborador troca para A: continua sem Pessoal e sem a seleção/contas de B
  current = 'C-16';
  await switchTo(cA, p2);
  await p2.click('#nav [data-group="relatorios"][aria-expanded="false"]').catch(() => {});
  expect((await navText(p2)).includes('Apuramento do TEU') && !(await navText(p2)).includes('Pessoal'), 'colaborador troca para A: vê o TEU, continua sem o Pessoal');
  const deny = await apiOn(p2, 'payroll.simulate', { c: cA, base: 50000 });
  expect(deny.ok === false, 'colaborador: Pessoal recusado também em A', deny.error);
  const wrongTeu = await apiOn(p1, 'teu.post', { c: cB }, { year: 2026, quarter: 1 });
  expect(wrongTeu.ok === false, 'lançar TEU na empresa B (fora do REMPE) é recusado', wrongTeu.error);
  await shot('C-16-colaborador-A', p2);
  await cx1.close(); await cx2.close();
}

async function finish() {
  current = 'fim';
  await browser.close();
  const nFail = results.filter((r) => r[0] === 'FALHA').length;
  console.log(`\n${results.length - nFail} verificações certas, ${nFail} falhas, ${errors.length} erros no browser.`);
  if (errors.length) console.log(errors.join('\n'));
  if (nFail || errors.length) process.exit(1);
  console.log('Empresas juntas no browser: tudo certo.');
  process.exit(0);
}

// ------------------------------------------------------------------------------------------------ preparação
if (process.env.SERVER_ONLY) { await serverScenarios(); await finish(); }

current = 'P';
await page.goto(`${BASE}/`);
const terms = (await api('terms.status')).data;
if (terms && !terms.accepted) await api('terms.accept', {}, { version: terms.version, name: 'Teste', role: 'Contabilista' });
let list = (await api('companies.list')).data;
const find = (re) => list.find((c) => re.test(c.name));
async function ensure(name, nif, regime, category) {
  if (find(new RegExp('^' + name))) return;
  await must(api('companies.create', {}, { name, nif, year: 2026, regime, rempe_category: category }), `criar ${name}`);
  list = (await api('companies.list')).data;
}
await ensure('Loja Morabeza', '512345670', 'rempe', 'micro');
await ensure('Atlântico Comércio', '523456781', 'contabilidade_organizada');
const cA = find(/^Loja Morabeza/).id;
const cB = find(/^Atlântico Comércio/).id;
for (const c of [cA, cB]) {
  const pend = (await api('fiscal.rules', { c })).data?.pending || [];
  for (const r of pend) await api('fiscal.rule_decide', { c }, { id: r.id, accept: true });
}
const infoA = (await api('company.info', { c: cA })).data;
const infoB = (await api('company.info', { c: cB })).data;
expect(infoA.regime === 'rempe' && infoB.regime === 'contabilidade_organizada', 'A no REMPE e B em contabilidade organizada', `${infoA.regime} / ${infoB.regime}`);

// Contas que só existem numa das empresas: a conta de banco 1219 só em B, a conta de gasto 6229 só em A.
// Se o browser guardar as contas de uma empresa e as mostrar na outra, o formulário oferece uma conta que não existe.
await api('accounts.save', { c: cB }, { code: '1219', name: 'Banco só da Atlântico', parent: '121', new: 1 });
await api('accounts.save', { c: cA }, { code: '6229', name: 'Gasto só da Morabeza', parent: '622', new: 1 });
const accB = (await api('accounts.list', { c: cB })).data.map((a) => a.code);
const accA = (await api('accounts.list', { c: cA })).data.map((a) => a.code);
expect(accB.includes('1219') && !accA.includes('1219'), 'conta 1219 só em B');
expect(accA.includes('6229') && !accB.includes('6229'), 'conta 6229 só em A');

// ------------------------------------------------------------------------------------------------ C-01 menus
current = 'C-01';
await page.goto(`${BASE}/#/c/${cA}/painel`);
await page.waitForSelector('.content h1');
await page.click('#nav [data-group="relatorios"][aria-expanded="false"]').catch(() => {});
expect((await navText()).includes('Apuramento do TEU'), 'A (REMPE): menu mostra o TEU');
await switchTo(cB);
await page.click('#nav [data-group="relatorios"][aria-expanded="false"]').catch(() => {});
expect(!(await navText()).includes('Apuramento do TEU'), 'troca para B no seletor: o TEU sai do menu');
await shot('C-01-menu-B');
await switchTo(cA);
await page.click('#nav [data-group="relatorios"][aria-expanded="false"]').catch(() => {});
expect((await navText()).includes('Apuramento do TEU'), 'volta a A: o TEU volta ao menu');

// ------------------------------------------------------------------------------------------------ C-02 IVA por omissão na venda
current = 'C-02';
await nav(`c/${cA}/vendas/novo?type=FT`, '.content h1');
const vatA = await page.$eval('select[name=vat_code]', (s) => s.value).catch(() => '');
expect(vatA === 'TEU', 'A: fatura nova com o código TEU por omissão', vatA);
await switchTo(cB);
await nav(`c/${cB}/vendas/novo?type=FT`, '.content h1');
const vatB = await page.$eval('select[name=vat_code]', (s) => s.value).catch(() => '');
expect(vatB !== 'TEU' && vatB !== '', 'troca para B: fatura nova com IVA (não TEU)', vatB);
await shot('C-02-fatura-B');

// ------------------------------------------------------------------------------------------------ C-03 contas de caixa/banco na venda
current = 'C-03';
await switchTo(cA);
await nav(`c/${cA}/vendas/novo?type=FR`, '.content h1');
const cashA = await optionValues('[name=cash_account]');
await switchTo(cB);
await nav(`c/${cB}/vendas/novo?type=FR`, '.content h1');
const cashB = await optionValues('[name=cash_account]');
expect(cashB.includes('1219'), 'B: a fatura-recibo oferece a conta de banco 1219 de B', cashB.join(','));
expect(!cashA.includes('1219'), 'A: a fatura-recibo não oferece a conta 1219 (é de B)', cashA.join(','));
await shot('C-03-caixa-B');

// ------------------------------------------------------------------------------------------------ C-04 contas e IVA na compra
current = 'C-04';
await switchTo(cA);
await nav(`c/${cA}/compras/novo?type=FC`, '.content h1');
const accsA = await page.$$eval('#dl-accs option', (os) => os.map((o) => o.value));
await switchTo(cB);
await nav(`c/${cB}/compras/novo?type=FC`, '.content h1');
const accsBp = await page.$$eval('#dl-accs option', (os) => os.map((o) => o.value));
expect(accsA.some((v) => v.startsWith('6229')), 'A: compra oferece a conta 6229 de A');
expect(!accsBp.some((v) => v.startsWith('6229')), 'troca para B: a compra já não oferece a conta 6229 (é de A)');
await shot('C-04-compra-B');

// ------------------------------------------------------------------------------------------------ C-05 imobilizado
current = 'C-05';
await switchTo(cA);
await nav(`c/${cA}/imobilizado`, '.content h1');
await switchTo(cB);
await nav(`c/${cB}/imobilizado`, '.content h1');
ok('imobilizado abre nas duas empresas seguidas');

// ------------------------------------------------------------------------------------------------ C-06 seleção de documentos
current = 'C-06';
await switchTo(cA);
await nav(`c/${cA}/vendas`, '.content h1');
const boxes = page.locator('[data-sel]');
if (await boxes.count() >= 2) {
  await boxes.nth(0).check(); await boxes.nth(1).check();
  const selA = await page.locator('#sel-box').innerText();
  expect(/2\s*selecionado/.test(selA), 'A: dois documentos selecionados', selA);
  await switchTo(cB);
  await nav(`c/${cB}/vendas`, '.content h1');
  const selB = await page.locator('#sel-box').innerText();
  expect(!/selecionado/.test(selB), 'troca para B: a seleção de A não passa para B', selB);
  await shot('C-06-selecao-B');
} else fail('A sem documentos de venda para selecionar');

// ------------------------------------------------------------------------------------------------ C-07 painel e TEU/IVA de cada empresa
current = 'C-07';
await switchTo(cA);
await nav(`c/${cA}/teu`, '.content h1');
expect(/TEU/i.test(await page.locator('.content h1').innerText()), 'A: ecrã do TEU abre');
await switchTo(cB);
await nav(`c/${cB}/teu`, '.content h1');
const teuB = await page.locator('.content').innerText();
expect(/não está no REMPE|não se aplica|contabilidade organizada|nunca esteve/i.test(teuB), 'B: o TEU explica que a empresa não está no REMPE', teuB.slice(0, 160).replace(/\s+/g, ' '));
await shot('C-07-teu-B');
await nav(`c/${cB}/iva`, '.content h1');
ok('B: apuramento do IVA abre');
await switchTo(cA);
await nav(`c/${cA}/iva`, '.content h1');
const ivaA = await page.locator('.content').innerText();
expect(/REMPE|TEU/i.test(ivaA), 'A: o IVA avisa que a empresa está no REMPE', ivaA.slice(0, 160).replace(/\s+/g, ' '));
await shot('C-07-iva-A');

// ------------------------------------------------------------------------------------------------ C-08 pesquisa global
current = 'C-08';
const qA = (await api('search.global', { c: cA, q: 'Atlântico' })).data;
const qB = (await api('search.global', { c: cB, q: 'Morabeza' })).data;
const hits = (r) => (r?.groups || r?.results || []).flatMap((g) => g.items || [g]).length;
expect(hits(qB) === 0, 'pesquisa em B não devolve dados de A', JSON.stringify(qB).slice(0, 120));
ok(`pesquisa em A por "Atlântico": ${hits(qA)} resultado(s) (só dados de A)`);

// ------------------------------------------------------------------------------------------------ C-09 dois separadores ao mesmo tempo
current = 'C-09';
const tab2 = await ctx.newPage();
watch(tab2, ' (separador 2)');
await page.goto(`${BASE}/#/c/${cA}/vendas`); await page.waitForSelector('.content h1');
await tab2.goto(`${BASE}/#/c/${cB}/vendas`); await tab2.waitForSelector('.content h1');
const before = { A: (await api('sales.list', { c: cA, year: 2026 })).data.total, B: (await api('sales.list', { c: cB, year: 2026 })).data.total };
// cada separador grava pelo seu próprio cliente da API (api.company de cada página)
const saveFrom = (p, body) => p.evaluate(async (b) => (await import('./assets/js/api.js')).api.post('sales.save', b), body);
const line = (vat) => ({ description: 'Teste separadores', qty: 1, price: 1000, vat_code: vat });
const firstClient = async (c) => (await api('thirdparties.list', { c })).data.find((x) => x.type !== 'fornecedor')?.id;
const [pA, pB] = [await firstClient(cA), await firstClient(cB)];
await Promise.all([
  saveFrom(page, { type: 'FT', date: '2026-12-01', third_party: pA, notes: 'separador A', lines: [line('TEU')] }),
  saveFrom(tab2, { type: 'FT', date: '2026-12-01', third_party: pB, notes: 'separador B', lines: [line('NOR')] }),
]);
const after = { A: (await api('sales.list', { c: cA, year: 2026 })).data.total, B: (await api('sales.list', { c: cB, year: 2026 })).data.total };
expect(after.A === before.A + 1 && after.B === before.B + 1, 'um rascunho em cada empresa, cada um na sua', JSON.stringify({ before, after }));
const tpA = (await api('thirdparties.list', { c: cA })).data.map((x) => x.id);
expect(tpA.includes(pA), 'o rascunho de A ficou com o cliente de A');
await tab2.close();

// ------------------------------------------------------------------------------------------------ C-10 SAF-T de cada empresa
current = 'C-10';
const saftA = await api('saft.export', { c: cA, year: 2026 });
const saftB = await api('saft.export', { c: cB, year: 2026 });
const nif = (x) => (x.text || '').match(/<TaxRegistrationNumber>(\d+)</)?.[1];
expect(nif(saftA) === infoA.nif && nif(saftB) === infoB.nif, 'SAF-T: cada ficheiro com o NIF da sua empresa', `${nif(saftA)} / ${nif(saftB)}`);
expect((saftA.text || '').includes('<TaxCode>TEU</TaxCode>') && !(saftB.text || '').includes('<TaxCode>TEU</TaxCode>'), 'SAF-T: código TEU só na tabela de impostos de A');

// ------------------------------------------------------------------------------------------------ C-11 parâmetros fiscais
current = 'C-11';
const rulesA = (await api('fiscal.rules', { c: cA })).data;
const rulesB = (await api('fiscal.rules', { c: cB })).data;
const keys = (r) => JSON.stringify(r).match(/teu_[a-z_]+/g) || [];
expect(keys(rulesA).length > 0, 'A: parâmetros do TEU visíveis');
expect(keys(rulesB).length === 0, 'B: parâmetros do TEU escondidos', keys(rulesB).slice(0, 3).join(','));

// ------------------------------------------------------------------------------------------------ C-12 avenças e recorrentes
current = 'C-12';
await switchTo(cA);
await nav(`c/${cA}/avencas`, '.content h1');
await switchTo(cB);
await nav(`c/${cB}/avencas`, '.content h1');
ok('avenças abrem nas duas empresas seguidas');

// ------------------------------------------------------------------------------------------------ C-14 INPS da entidade e DPR
current = 'C-14';
const simA = (await api('payroll.simulate', { c: cA, base: 50000, date: '2026-06-30' })).data;
const simB = (await api('payroll.simulate', { c: cB, base: 50000, date: '2026-06-30' })).data;
expect(simA.inps_employer_bp === 0 && simB.inps_employer_bp === 1600, 'INPS da entidade: 0% em A (REMPE), 16% em B', `${simA.inps_employer_bp} / ${simB.inps_employer_bp}`);
expect(simA.inps_employee_bp === simB.inps_employee_bp && simA.irps_cents === simB.irps_cents, 'parte do trabalhador e IRPS iguais nas duas');
await switchTo(cA);
await nav(`c/${cA}/pessoal/simulador`, '.content h1');
await switchTo(cB);
await nav(`c/${cB}/pessoal/simulador`, '.content h1');
ok('simulador abre nas duas empresas seguidas');
const dprA = (await api('payroll.dpr', { c: cA, year: 2026, month: 1 })).data;
const dprB = (await api('payroll.dpr', { c: cB, year: 2026, month: 1 })).data;
expect(dprA.company.nif === infoA.nif && dprB.company.nif === infoB.nif, 'DPR: cada declaração com o NIF da sua empresa');
expect(dprB.lines.every((l) => !dprA.lines.some((x) => x.nif === l.nif && x.designacao === l.designacao)) || !dprA.lines.length, 'DPR: trabalhadores de B não aparecem em A');

// ------------------------------------------------------------------------------------------------ C-13 ano do exercício por empresa
current = 'C-13';
await switchTo(cA);
const yA = await page.$eval('#year-select', (s) => s.value);
await switchTo(cB);
const yB = await page.$eval('#year-select', (s) => s.value);
expect(yA && yB, `exercício de cada empresa (${yA} / ${yB})`);

// ------------------------------------------------------------------------------------------------ C-17 assistente de arranque REMPE
// empresa REMPE nova pelo diálogo, com a empresa B aberta antes; a meio do assistente troca para B e volta
current = 'C-17';
await page.goto(`${BASE}/?r=${Date.now()}#/c/${cB}/painel`);
await page.waitForSelector('.content h1');
await page.selectOption('#company-select', ''); // "Todas as empresas"
await page.waitForSelector('#create');
await page.click('#create');
const nameR = `Quiosque REMPE ${Date.now() % 100000}`;
await page.fill('.modal [name=name]', nameR);
await page.fill('.modal [name=nif]', '255555556');
await page.selectOption('.modal [name=regime]', 'rempe');
if (await page.isVisible('.modal [name=rempe_category]')) await page.selectOption('.modal [name=rempe_category]', 'micro');
await page.click('.modal button.primary');
await page.waitForURL(/#\/c\/[^/]+\/arranque/, { timeout: 15000 });
await page.waitForSelector('#wz-step');
const cR = page.url().match(/#\/c\/([^/]+)\//)[1];
const wzNext = async (to) => { await page.click('#wz-next'); await page.waitForSelector(`#wz-step[data-step="${to}"]`, { timeout: 15000 }); };
await page.fill('[name=address]', 'Mercado do Plateau');
await page.fill('[name=city]', 'Praia');
await wzNext('regime');
const regTxt = await page.innerText('#wz-step');
expect(/REMPE/.test(regTxt) && /Tributo Especial Unificado/.test(regTxt), 'passo do regime: REMPE e TEU em vez do IVA');
await page.check('[name=employees][value=sim]');
await wzNext('fiscal');
const fields = await page.$$eval('#wz-step [name]', (els) => els.map((e) => e.name));
expect(fields.includes('teu_rate_bp') && !fields.includes('irpc_rate_bp'), 'parâmetros: taxa do TEU, sem IRPC', fields.join(','));
await page.click('#wz-fill');
await shot('C-17-arranque-parametros');
// troca para B a meio do assistente e volta: B continua com IRPC e sem o TEU
await switchTo(cB);
await page.click('#nav [data-group="relatorios"][aria-expanded="false"]').catch(() => {});
expect(!(await navText()).includes('Apuramento do TEU'), 'a meio do assistente, B continua sem o TEU');
await nav(`c/${cR}/arranque`, '#wz-step');
await page.click('[data-goto="2"]').catch(() => {});
await page.waitForSelector('#wz-step[data-step="fiscal"]');
await page.click('#wz-fill');
await wzNext('inicio');
const stR = (await api('onboarding.status', { c: cR })).data;
expect(stR.done.fiscal, 'parâmetros do REMPE gravados (sem exigir o INPS da entidade)');
await page.check('[name=start][value=novo]');
await wzNext('faturacao');
expect((await page.innerText('#wz-step')).includes('Preço sem imposto'), 'faturação: "preço sem imposto"');
await page.fill('#wz-form [name=name]', 'Sumo natural');
await page.fill('#wz-form [name=price]', '150');
await wzNext('fim');
const itR = (await api('items.list', { c: cR })).data;
expect(itR[0]?.vat_code === 'TEU', 'artigo criado com o código TEU', itR[0]?.vat_code);
await page.click('#wz-finish');
await page.waitForURL(/vendas\/novo/, { timeout: 15000 });
await page.waitForSelector('select[name=vat_code]');
expect((await page.$eval('select[name=vat_code]', (s) => s.value)) === 'TEU', 'primeira fatura com TEU');
const itB = (await api('items.list', { c: cB })).data;
expect(!itB.some((x) => x.name === 'Sumo natural'), 'o artigo novo não aparece em B');

if (process.env.SERVER_BASE) await serverScenarios();

// ------------------------------------------------------------------------------------------------ fim
await finish();
