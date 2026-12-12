// v0.24.0: DL 79/2020 (regime jurídico da fatura eletrónica), de ponta a ponta no browser, com um Middleware de teste
// (tests/support/fake-middleware.php, arrancado aqui). Empresa nova com a e-Fatura ativa:
//  - configuração: envio ao emitir ligado; dados a comunicar à DNRE e confirmação (art. 13.º)
//  - emitir uma fatura no ecrã: vai logo à e-Fatura e fica autorizada; XML enviado e assinado guardados e servidos (art. 7.º e 10.º)
//  - nota de crédito com IVA: aguarda a manifestação do cliente, aviso no apuramento do IVA, registo da aceitação (art. 8.º)
//  - documentos recebidos: XML original guardado e descarregado tal como veio (art. 10.º e 11.º)
//  - dados alterados fora do programa: empresa bloqueada (só leitura), relatório técnico, desbloqueio com o relato (art. 9.º)
//  - documentação técnica da versão (art. 9.º, n.os 3 e 5)
// Uso: BASE=http://127.0.0.1:8765 node tests/e2e/fatura-eletronica.mjs
// PHP_AS: como correr o PHP que altera o ficheiro da empresa (ex.: "sudo -u www-data php" quando a app corre no Apache).
import { createRequire } from 'node:module';
import { mkdirSync, readFileSync } from 'node:fs';
import { spawn, execFileSync } from 'node:child_process';
const { chromium } = createRequire(import.meta.url)('playwright');

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const OUT = process.env.OUT || new URL('./output/fatura-eletronica/', import.meta.url).pathname;
const MW_PORT = process.env.MW_PORT || '8799';
mkdirSync(OUT, { recursive: true });
const root = new URL('../../', import.meta.url).pathname;
const mw = spawn('php', ['-S', `127.0.0.1:${MW_PORT}`, `${root}tests/support/fake-middleware.php`], { stdio: 'ignore' });
await new Promise((r) => setTimeout(r, 600));

const browser = await chromium.launch();
const ctx = await browser.newContext({ viewport: { width: 1360, height: 900 }, acceptDownloads: true });
const page = await ctx.newPage();
const errors = [];
page.on('console', (m) => { if (m.type() === 'error' && !/status of 423/.test(m.text())) errors.push(`[console] ${m.text()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });
const fail = (m) => { errors.push(m); console.log('FALHA', m); };
const ok = (m) => console.log('ok', m);
const shot = (n) => page.screenshot({ path: `${OUT}${n}.png`, fullPage: true });
const api = (action, params = {}, body = null) => page.evaluate(async ([a, p, b]) => {
  const q = new URLSearchParams({ action: a, ...p });
  const r = await fetch(`api.php?${q}`, b ? { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify(b) } : {});
  const t = await r.text();
  try { return JSON.parse(t); } catch { return { raw: t, status: r.status }; }
}, [action, params, body]);
async function go(hash, waitFor = '.content h1') {
  await page.goto(`${BASE}/?r=${Date.now()}#/${hash}`);
  await page.waitForSelector(waitFor, { timeout: 15000 });
  await page.waitForLoadState('networkidle');
}
const toastText = async () => (await page.waitForSelector('.toast', { timeout: 15000 })).innerText();

try {
  // 0. Empresa nova (NIF do adquirente dos documentos recebidos de exemplo), com a e-Fatura ativa e o Middleware de teste
  await go('', '.content h1');
  const year = new Date().getFullYear();
  const created = await api('companies.create', {}, { name: `Fatura Eletrónica ${Date.now() % 100000}`, nif: '250000001', year: 2025 });
  const id = created.data.id;
  const c = `c/${id}`;
  if (year > 2025) await api('years.create', { c: id }, { year });
  await api('company.update', { c: id }, { name: created.data.name, nif: '250000001', address: 'Avenida Cidade de Lisboa', city: 'Praia', email: 'geral@teste.cv', phone: '2600000' });
  const cfg = await api('efatura.save', { c: id }, { enabled: true, since: '2025-01-01', repo: '3', led: '7', software_code: 'IDEIA01', mw_url: `http://127.0.0.1:${MW_PORT}`, mw_key: 'k'.repeat(64), contingency_reason: '4' });
  if (!cfg.ok) fail('configuração: ' + cfg.error);
  await api('thirdparties.save', { c: id }, { name: 'Cliente Achada', nif: '123456789', kind: 'C', address: 'Achada Santo António', city: 'Praia', email: 'compras@cliente.cv' });
  await api('items.save', { c: id }, { name: 'Cimento 50 kg', kind: 'P', price: '1 000,00', vat_code: 'NOR' });

  // 1. Configuração: envio ao emitir ligado; comunicação à DNRE (art. 13.º)
  await go(`${c}/efatura/configurar`, '#comm');
  if (!(await page.isChecked('[name=auto_send]'))) fail('envio ao emitir desligado por omissão'); else ok('envio ao emitir ligado por omissão');
  const comm = await page.innerText('#comm');
  if (!comm.includes('IDEIA Contabilidade') || !comm.includes('Avenida Cidade de Lisboa, Praia') || !comm.includes('Ainda não confirmou')) fail('dados a comunicar: ' + comm);
  await shot('01-comunicacao-dnre');
  await page.click('#comm-ok');
  await page.waitForSelector('#comm >> text=Última comunicação confirmada');
  ok('comunicação à DNRE confirmada');

  // 2. Fatura emitida no ecrã: vai logo à e-Fatura (art. 7.º, n.º 1) e o XML fica guardado (art. 10.º)
  await go(`${c}/vendas/novo?type=FT`, '#lines tr');
  await page.fill('#head [name=customer]', 'Cliente Achada — 123456789');
  await page.dispatchEvent('#head [name=customer]', 'change');
  await page.fill('#lines tr [name=item]', 'P0001 — Cimento 50 kg');
  await page.dispatchEvent('#lines tr [name=item]', 'change');
  await page.fill('#lines tr [name=qty]', '2');
  await page.dispatchEvent('#lines tr [name=qty]', 'input');
  await page.click('#issue');
  await page.click('.modal button.primary');
  await page.waitForSelector('.page-head h1 >> text=FT ');
  const t1 = await toastText();
  if (!t1.includes('Autorizado pela e-Fatura')) fail('emitir sem envio automático: ' + t1); else ok('emitida e autorizada logo: ' + t1.trim());
  await page.waitForSelector('#ef-files li');
  const files = await page.innerText('#ef-files');
  if (!files.includes('XML enviado') || !files.includes('XML assinado e autorizado')) fail('XML guardados: ' + files); else ok('XML enviado e assinado guardados');
  await shot('02-fatura-autorizada-xml-guardados');
  const ftId = page.url().match(/vendas\/(\d+)/)[1];
  const xml = await page.evaluate(async ([cc, i]) => (await fetch(`api.php?action=efatura.xml&c=${cc}&id=${i}`)).text(), [id, ftId]);
  if (!xml.includes('<SignatureValue>') || !xml.includes('<Dfe')) fail('Descarregar XML não serve o assinado'); else ok('"Descarregar XML guardado" serve o XML assinado');

  // 3. Nota de crédito com IVA: aguarda a manifestação do cliente; aviso no apuramento; aceitação (art. 8.º, n.º 2)
  await page.click('#credit');
  await page.waitForSelector('#lines tr');
  await page.selectOption('#head [name=issue_reason]', '2');
  await page.click('#issue');
  await page.click('.modal button.primary');
  await page.waitForSelector('.page-head h1 >> text=NC ');
  await page.waitForSelector('#manifest-card');
  if (!(await page.innerText('.page-head')).includes('Aguarda a manifestação do cliente')) fail('NC sem o estado da manifestação'); else ok('nota de crédito aguarda a manifestação do cliente');
  const ncUrl = page.url();
  const month = new Date().getMonth() + 1;
  await go(`${c}/iva?from=${month}&to=${month}`, '.kpis');
  if (!(await page.isVisible('#manifests'))) fail('apuramento sem aviso da manifestação'); else ok('apuramento do IVA avisa a NC por manifestar');
  await shot('03-iva-aviso-manifestacao');
  await page.goto(ncUrl);
  await page.waitForSelector('#mf-ok');
  await shot('04-nc-aguarda-manifestacao');
  await page.click('#mf-ok');
  await page.waitForSelector('.page-head >> text=Aceite pelo cliente');
  ok('manifestação do cliente registada');

  // 4. Documentos recebidos: o XML original fica guardado e descarrega-se igual (art. 10.º e 11.º)
  await go(`${c}/efatura/recebidos`, '#rec-file');
  await page.setInputFiles('#rec-file', new URL('./fixtures/efatura-recebidos.zip', import.meta.url).pathname);
  await page.click('#rec-preview');
  await page.waitForSelector('#rec-import');
  await page.click('#rec-import');
  await page.waitForSelector('#rec-out .alert.good');
  await shot('05-recebidos-importados');
  const plist = (await api('purchases.list', { c: id })).data;
  const prow = (plist.rows || plist).map((r) => ({ id: r.id, iud: (String(r.notes || '').match(/IUD (CV\d{43})/) || [])[1] })).find((r) => r.iud);
  const got = await page.evaluate(async ([cc, i]) => (await fetch(`api.php?action=efatura.received_xml&c=${cc}&id=${i}`)).text(), [id, prow.id]);
  const unzipped = execFileSync('unzip', ['-p', new URL('./fixtures/efatura-recebidos.zip', import.meta.url).pathname, `${prow.iud}.xml`]).toString();
  if (got !== unzipped) fail('XML recebido guardado diferente do original'); else ok('XML recebido guardado tal como veio');

  // 5. Documentação técnica da versão (art. 9.º, n.os 3 e 5)
  await go(`${c}/efatura/documentacao`, '#techdoc');
  const [doc] = await Promise.all([page.waitForEvent('popup'), page.click('#techdoc')]);
  await doc.waitForLoadState();
  const docText = await doc.innerText('body');
  if (!docText.includes('7. Dicionário de dados') || !docText.includes('efatura_files')) fail('documentação técnica incompleta'); else ok('documentação técnica abre com o dicionário de dados');
  await doc.screenshot({ path: `${OUT}06-documentacao-tecnica.png` });
  await doc.close();

  // 6. Dados alterados fora do programa: a escrita seguinte bloqueia a empresa (art. 9.º, n.º 2, c))
  const info = (await api('company.info', { c: id })).data;
  const php = (process.env.PHP_AS || 'php').split(' ');
  execFileSync(php[0], [...php.slice(1), '-r', `$p = new PDO('sqlite:' . $argv[1]); $p->exec('DROP TRIGGER IF EXISTS entry_lines_validated_no_update'); $p->exec("UPDATE entry_lines SET description = 'alterado fora do programa' WHERE entry_id = (SELECT MIN(id) FROM entries WHERE status = 'validado')"); $p->exec("UPDATE meta SET value = '' WHERE key = 'integrity_check'");`, info.path]);
  await go(`${c}/vendas/novo?type=FT`, '#lines tr');
  await page.fill('#head [name=customer]', 'Cliente Achada — 123456789');
  await page.dispatchEvent('#head [name=customer]', 'change');
  await page.fill('#lines tr [name=item]', 'P0001 — Cimento 50 kg');
  await page.dispatchEvent('#lines tr [name=item]', 'change');
  await page.click('#save');
  const t2 = await toastText();
  if (!t2.includes('Empresa bloqueada')) fail('gravar com dados alterados não bloqueou: ' + t2); else ok('escrita recusada: empresa bloqueada');
  await page.waitForSelector('.lock-banner');
  await shot('07-empresa-bloqueada');
  if (await page.isVisible('#issue')) fail('botão Emitir visível com a empresa bloqueada'); else ok('botões de escrita escondidos');
  await go(`${c}/vendas/${ftId}`, '.page-head h1');
  if (!(await page.isVisible('.lock-banner'))) fail('faixa de bloqueio em falta noutros ecrãs');
  const r = await api('efatura.send', { c: id }, { ids: [Number(ftId)] });
  if (!r.locked) fail('envio à e-Fatura não foi recusado'); else ok('envio à e-Fatura recusado');

  // 7. Relatório técnico e desbloqueio com o relato do produtor
  await go(`${c}/empresa?integridade=1`, '#integrity');
  const integ = await page.innerText('#integrity');
  if (!integ.includes('Empresa bloqueada') || !integ.includes('não confere com a cadeia de integridade')) fail('cartão da integridade: ' + integ);
  if (!(await page.isDisabled('#integ-resolve'))) fail('desbloquear sem relatório');
  await shot('08-integridade-falhas');
  const [dl] = await Promise.all([page.waitForEvent('download'), page.click('#integ-report')]);
  const rep = JSON.parse(readFileSync(await dl.path(), 'utf8'));
  if (rep.programa?.versao !== info.version && !rep.programa?.versao) fail('relatório sem versão');
  if (!rep.falhas?.length || !rep.empresa?.sha256) fail('relatório técnico incompleto'); else ok(`relatório técnico descarregado (${rep.falhas.length} falha(s), versão ${rep.programa.versao})`);
  await page.waitForSelector('#integ-resolve:not([disabled])');
  await page.fill('#integ-form [name=producer_ref]', 'RT-2026-001');
  await page.fill('#integ-form [name=producer_text]', 'Linha alterada por um editor de SQLite; valores confirmados pelo contabilista.');
  await shot('09-relato-tecnico');
  await page.click('#integ-resolve');
  await page.click('.modal button.primary');
  try { await page.waitForSelector('.toast >> text=Empresa desbloqueada', { timeout: 15000 }); ok('empresa desbloqueada com o relato técnico'); } catch { fail('desbloqueio: ' + await page.innerText('.toast').catch(() => '')); }
  await page.waitForSelector('#integrity >> text=Os dados conferem');
  await page.waitForSelector('#integrity >> text=RT-2026-001');
  await shot('10-integridade-historico');
  if (await page.isVisible('.lock-banner')) fail('faixa de bloqueio ficou depois do desbloqueio');
  const again = await api('items.save', { c: id }, { name: 'Areia', kind: 'P', price: '500' });
  if (!again.ok) fail('depois do relato não grava: ' + again.error); else ok('depois do relato volta a gravar');

  // 8. Ecrãs novos a 390 px sem transbordar
  await page.setViewportSize({ width: 390, height: 844 });
  for (const [hash, sel] of [[`${c}/efatura/configurar`, '#comm'], [`${c}/vendas/${ftId}`, '#ef-files'], [`${c}/empresa?integridade=1`, '#integrity']]) {
    await go(hash, sel);
    const over = await page.evaluate(() => document.documentElement.scrollWidth > window.innerWidth + 1);
    if (over) fail(`${hash} transborda a 390 px`);
  }
  ok('ecrãs a 390 px sem transbordar');
} catch (e) {
  fail('exceção: ' + (e.stack || e.message));
  await shot('erro').catch(() => {});
} finally {
  await browser.close();
  mw.kill();
}
if (errors.length) { console.log(errors.join('\n')); process.exit(1); }
console.log('Fatura eletrónica (DL 79/2020) no browser: tudo certo.');
