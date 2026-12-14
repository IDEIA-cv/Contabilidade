// Capturas de ecrã para o guia do utilizador (uma por ecrã), a partir de uma empresa de demonstração.
//   php tools/seed-demo.php /tmp/guia --aceitar-termos --pessoal
//   IDEIA_DATA_DIR=/tmp/guia php -S 127.0.0.1:8766 &
//   BASE=http://127.0.0.1:8766 OUT=/tmp/guia-capturas node tools/guias/capturas.mjs
// Precisa do Playwright (só para gerar os guias; o programa não depende dele).
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');

const BASE = process.env.BASE || 'http://127.0.0.1:8766';
const CO = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = process.env.OUT || '/tmp/guia-capturas';
const YEAR = process.env.YEAR || '2025';
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1360, height: 860 }, deviceScaleFactor: 1.5 });
const errors = [];
page.on('pageerror', (e) => errors.push(String(e)));
const api = (action, params = {}) => page.evaluate(async ([a, p, co]) => (await (await fetch(`api.php?action=${a}&c=${co}&${new URLSearchParams(p)}`)).json()).data, [action, params, CO]);

await page.goto(BASE + '/');
await page.evaluate(([co, y]) => { localStorage.setItem('ideia.year.' + co, y); localStorage.setItem('ideia.theme', 'light'); }, [CO, YEAR]);
const sale = (await api('sales.list', { year: YEAR })).rows?.find((r) => r.type === 'FT' && r.status === 'emitido');
const purchase = (await api('purchases.list', { year: YEAR })).rows?.find((r) => r.type === 'FC') || null;
const run = (await api('payroll.runs', { year: YEAR }))?.[0];
const parties = await api('thirdparties.list');
const party = (Array.isArray(parties) ? parties : parties?.rows || []).find((p) => p.kind === 'C') || null;
const post = (action, body, co = CO) => page.evaluate(async ([a, b, c]) => (await (await fetch(`api.php?action=${a}&c=${c}`, { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify(b) })).json()), [action, body, co]);
// segunda empresa, no REMPE (v0.27.1: empresas de regimes diferentes na mesma instalação): assistente de arranque e TEU
const RYEAR = new Date().getFullYear();
let rempe = (await page.evaluate(async () => (await (await fetch('api.php?action=companies.list')).json()).data)).find((x) => /^Quiosque Morabeza/.test(x.name));
if (!rempe) {
  rempe = (await post('companies.create', { name: 'Quiosque Morabeza, Unipessoal Lda', nif: '255555556', year: RYEAR, regime: 'rempe', rempe_category: 'pequena' }, '')).data;
  const R = rempe.id;
  await post('company.update', { name: rempe.name, nif: '255555556', address: 'Mercado do Plateau', city: 'Praia' }, R);
  const pend = (await page.evaluate(async (c) => (await (await fetch(`api.php?action=fiscal.rules&c=${c}`)).json()).data, R))?.pending || [];
  for (const x of pend) await post('fiscal.rule_decide', { id: x.id, accept: true }, R);
  const cli = (await post('thirdparties.save', { name: 'Hotel Praia Mar', nif: '123456789', kind: 'C' }, R)).data;
  for (const [m, v] of [['01-20', '420 000'], ['02-18', '380 000'], ['03-25', '510 000'], ['04-15', '460 000']]) {
    await post('sales.save', { type: 'FT', date: `${RYEAR}-${m}`, third_party: cli.id, issue: true, lines: [{ description: 'Fornecimento de refeições', qty: 1, price: v }] }, R);
  }
}
const RC = rempe.id;
// DPR: a empresa de demonstração precisa da repartição de finanças (Praia) para o ecrã mostrar a declaração pronta
const demo = await page.evaluate(async (c) => (await (await fetch(`api.php?action=company.info&c=${c}`)).json()).data, CO);
if (!demo.legal?.tax_office && !demo.tax_office) await post('company.update', { name: demo.name, nif: demo.nif, address: demo.address, city: demo.city, tax_office: '223' });

// [ficheiro, endereço (sem "c/<empresa>/" quando começa por "/"), altura máxima, ação antes da captura]
const SHOTS = [
  ['empresas', '/', 700],
  ['arranque', `/c/${RC}/arranque`, 900, async () => { await page.waitForSelector('#wz-step'); }],
  ['pesquisa', 'painel', 700, async () => { await page.keyboard.press('Control+k'); await page.waitForTimeout(300); await page.keyboard.type('cliente'); await page.waitForTimeout(1200); }],
  ['painel', 'painel', 1250],
  ['ajuda', 'lancamentos', 760, async () => { await page.click('.help-btn'); await page.waitForTimeout(300); }],
  ['vendas', 'vendas', 900],
  ['venda-nova', 'vendas/novo?type=FT', 900],
  ['venda-detalhe', sale ? `vendas/${sale.id}` : 'vendas', 1000],
  ['dividas', 'dividas', 900],
  ['avencas', 'avencas', 800],
  ['artigos', 'artigos', 850],
  ['cliente', party ? `cliente/${party.id}` : 'terceiros', 950],
  ['compras', 'compras', 900],
  ['compra-detalhe', purchase ? `compras/${purchase.id}` : 'compras', 950],
  ['compra-nova', 'compras/novo?type=FC', 900],
  ['dividas-fornecedores', 'dividas-fornecedores', 850],
  ['pagamentos', 'pagamentos', 850],
  ['efatura', 'efatura', 950],
  ['efatura-recebidos', 'efatura/recebidos', 800],
  ['efatura-configurar', 'efatura/configurar', 950],
  ['lancamentos', 'lancamentos', 900],
  ['lancamento-novo', 'lancamento/novo', 760],
  ['contas', 'contas', 900],
  ['terceiros', 'terceiros', 850],
  ['reconciliacao', 'reconciliacao', 950],
  ['imobilizado', 'imobilizado', 850],
  ['socios', 'socios', 1000],
  ['pessoal', 'pessoal', 950],
  ['processamento', run ? `pessoal/processamento/${run.id}` : 'pessoal', 1000],
  ['trabalhador', 'pessoal', 900, async () => { await page.locator('#emps [data-edit]').first().click(); await page.waitForSelector('.modal'); await page.waitForTimeout(400); }],
  ['faltas', 'pessoal/faltas', 900],
  ['ferias', 'pessoal/ferias', 900],
  ['mapa-anual', 'pessoal/mapa-anual', 950],
  ['simulador', 'pessoal/simulador', 900],
  ['dpr', `pessoal/dpr?ano=${YEAR}&mes=10`, 1000],
  ['balancete', 'relatorios/balancete', 950],
  ['razao', 'relatorios/razao?account=211', 900],
  ['balanco', 'relatorios/balanco', 1050],
  ['dr', 'relatorios/dr', 1000],
  ['iva', 'iva', 950],
  ['teu', `/c/${RC}/teu`, 950],
  ['menu-rempe', `/c/${RC}/painel`, 860, async () => { await page.click('#nav [data-group="relatorios"][aria-expanded="false"]').catch(() => {}); await page.waitForTimeout(300); }],
  ['racios', 'estatisticas/racios', 1000],
  ['estat-vendas', 'estatisticas/vendas', 1100],
  ['estat-pessoal', 'estatisticas/pessoal', 1250],
  ['orcamento', 'estatisticas/orcamento', 950],
  ['previsao', 'estatisticas/previsao', 900],
  ['importar', 'importar', 950],
  ['exercicios', 'exercicios', 950],
  ['fecho-mes', 'fecho-mes', 1000],
  ['prestacao-contas', 'prestacao-contas', 1000],
  ['codigos-iva', 'iva/codigos', 850],
  ['empresa', 'empresa', 1100],
  ['atividade', 'atividade', 800],
  ['calendario', 'calendario', 850],
  ['feriados', 'calendario/feriados', 950],
  ['notificacoes', '/notificacoes', 750],
  ['atualizacoes', '/atualizacoes', 750],
];

for (const [file, route, maxH, before] of SHOTS) {
  const hash = route.startsWith('/') ? route.slice(1) : `c/${CO}/${route}`;
  await page.evaluate(() => Object.keys(localStorage).filter((k) => k.startsWith('ideia.help.')).forEach((k) => localStorage.removeItem(k))).catch(() => {});
  await page.goto(`${BASE}/?g=${Date.now()}#/${hash}`);
  await page.waitForSelector('#view h1', { timeout: 20000 }).catch(() => {});
  await page.waitForTimeout(1800);
  // diálogos que abrem sozinhos (assistentes) ficam fora da captura
  for (let i = 0; i < 3 && await page.locator('.modal').count(); i++) { await page.keyboard.press('Escape'); await page.waitForTimeout(200); }
  if (before) await before();
  await page.evaluate(() => window.scrollTo(0, 0));
  const h = await page.evaluate(() => Math.max(document.documentElement.scrollHeight, document.body.scrollHeight));
  await page.screenshot({ path: `${OUT}/${file}.jpg`, type: 'jpeg', quality: 82, clip: { x: 0, y: 0, width: 1360, height: Math.min(h, maxH) }, fullPage: true });
  process.stdout.write(`${file} `);
}
console.log(`\n${SHOTS.length} capturas em ${OUT}${errors.length ? '\nErros: ' + errors.join(' | ') : ''}`);
await browser.close();
