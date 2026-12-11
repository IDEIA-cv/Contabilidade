// v0.21: prestação de contas (fase 3 do Código Comercial e das Sociedades), de ponta a ponta no browser.
// Balanço com o ano anterior, gerência, textos do relatório de gestão, pacote de contas com assinaturas, ata, ligação
// "Preparar" em Exercícios e fecho, ecrã a 390 px. Corre depois de socios.mjs (Lda com sócios e o resultado de 2024 aplicado).
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/prestacao-contas.mjs
import { createRequire } from 'node:module';
import { mkdirSync } from 'node:fs';
const { chromium } = createRequire(import.meta.url)('playwright');

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });
const c = `c/${COMPANY}`;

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


// 1. Balanço de 2025 com a coluna de 2024
await go(`${c}/relatorios/balanco`, '.content h1');
const bal = (await api('reports.balance', { c: COMPANY, year: 2025 })).data;
if (!bal.previous || bal.previous.year !== 2024) fail('API do Balanço sem o ano anterior'); else ok('Balanço com o ano anterior na API');
await page.waitForSelector('.content table thead th');
const ths = await page.locator('.content table thead').first().innerText();
if (!/2024/.test(ths)) fail(`Balanço sem a coluna 2024: ${ths}`); else ok('coluna 2024 no Balanço');

// 2. Prestação de contas de 2024: gerência e textos
await go(`${c}/prestacao-contas?ano=2024`, '#save-t');
const miss1 = await page.innerText('.card .alert');
if (!miss1.includes('gerentes ou administradores')) fail(`falta da gerência não assinalada: ${miss1}`); else ok('gerência em falta assinalada');
await page.fill('#mt tbody tr:first-child [name=name]', 'Ana Lopes');
await page.selectOption('#mt tbody tr:first-child [name=role]', 'gerente');
await page.click('#add-m');
await page.fill('#mt tbody tr:nth-child(2) [name=name]', 'Bruno Silva');
await page.click('#save-m');
await page.waitForSelector('.toast');
await page.waitForSelector('[data-absent="Bruno Silva"]');
await page.fill('#tf [name=rel_evolucao]', 'O volume de negócios cresceu com novos contratos de serviços.');
await page.fill('#tf [name=rel_riscos]', 'Dependência de poucos clientes grandes.');
await page.fill('#tf [name=rel_factos]', 'Não ocorreram factos relevantes após o termo do exercício.');
await page.fill('#tf [name=rel_previsao]', 'Prevê-se a manutenção da atividade.');
await page.fill('#tf [name=place]', 'Praia');
await page.fill('#tf [name=date]', '2025-03-15');
await page.fill('[data-absent="Bruno Silva"]', 'ausente no estrangeiro');
await page.fill('#tf [name=ata_numero]', '7');
await page.fill('#tf [name=ata_data]', '2025-03-25');
await page.fill('#tf [name=ata_hora]', '10h00');
await page.fill('#tf [name=ata_local]', 'sede social');
await page.fill('#tf [name=ata_presidente]', 'Ana Lopes');
await page.click('#save-t');
await page.waitForSelector('.toast');
await page.waitForLoadState('networkidle');
await page.waitForSelector('#pack');
const st = (await api('contas.get', { c: COMPANY, year: 2024 })).data.status;
if (st.missing.some((x) => x.includes('Escrever') || x.includes('gerentes'))) fail(`ainda falta: ${st.missing.join(' | ')}`); else ok('textos e gerência completos');
await page.screenshot({ path: `${OUT}contas-01-ecra.png`, fullPage: true });

// 3. Pacote de contas e ata
const href = await page.getAttribute('#pack', 'href');
const p2 = await ctx.newPage();
await p2.goto(`${BASE}/${href}`);
const pack = await p2.innerText('body');
for (const s of ['Prestação de contas do exercício de 2024', 'Balanço em 31 de dezembro de 2024', 'Anexo às demonstrações financeiras de 2024', 'Relatório de gestão do exercício de 2024',
  'O volume de negócios cresceu', 'Praia, 15 de março de 2025', 'Não assinado: ausente no estrangeiro', 'Gerente', 'Proposta de aplicação de resultados']) {
  if (!pack.includes(s)) fail(`pacote sem "${s}"`);
}
ok('pacote de contas com as partes e as assinaturas');
await p2.screenshot({ path: `${OUT}contas-02-pacote.png`, fullPage: true });
const mhref = await page.getAttribute('#minutes', 'href');
await p2.goto(`${BASE}/${mhref}`);
const ata = await p2.innerText('body');
for (const s of ['Ata n.º 7', '25 de março de 2025, pelas 10h00', 'sob a presidência de Ana Lopes', 'Ordem de trabalhos', 'Ana Lopes', 'quota no valor nominal']) {
  if (!ata.includes(s)) fail(`ata sem "${s}"`);
}
ok('ata com o conteúdo do art. 63.º');
await p2.screenshot({ path: `${OUT}contas-03-ata.png`, fullPage: true });
await p2.close();

// 4. Exercícios e fecho: ligação "Preparar"
await go(`${c}/exercicios`, '[data-accounts]');
if (!(await page.locator('a[href*="prestacao-contas?ano=2024"]').count())) fail('sem "Preparar" em Exercícios'); else ok('"Preparar" em Exercícios e fecho');

// 5. Telemóvel
await page.setViewportSize({ width: 390, height: 844 });
await go(`${c}/prestacao-contas?ano=2024`, '#save-t');
const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
if (over > 2) fail(`Prestação de contas a 390 px transborda ${over}px`); else ok(`Prestação de contas a 390 px sem transbordar (${over}px)`);

await browser.close();
if (errors.length) {
  console.log('\n' + errors.join('\n'));
  process.exit(1);
}
console.log('\nPrestação de contas sem erros.');
