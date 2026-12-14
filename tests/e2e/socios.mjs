// v0.19: Código das Sociedades Comerciais (fase 2), de ponta a ponta no browser.
// Sócios (registo e avisos), capital pela contabilidade, aplicação do resultado de 2024 (fechado na demonstração, 2025
// aberto) com reserva legal e dividendos por sócio, dividendos no Calendário, movimentos com sócios, marca de parte
// relacionada na ficha do terceiro, ecrã a 390 px.
// Corre depois de sociedades.mjs (a empresa já é uma Lda com capital de 1.000.000).
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/socios.mjs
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

// 0. A empresa é uma Lda (sociedades.mjs); as regras do CSC confirmadas pelo contabilista
await go(`${c}/painel`);
const info = (await api('company.info', { c: COMPANY })).data;
if (info.legal?.legal_form !== 'lda') await api('company.update', { c: COMPANY }, { name: 'Empresa Demonstração, Lda', nif: info.nif, legal_form: 'lda', capital: '1 000 000' });
const pend = ((await api('fiscal.rules', { c: COMPANY })).data.pending || []).filter((r) => r.pack === 'cv-sociedades-2019');
for (const r of pend) await api('fiscal.rule_decide', { c: COMPANY }, { id: r.id, accept: true });
ok(`${pend.length} regras do CSC confirmadas`);

// 1. Menu e registo de sócios
await go(`${c}/socios`, '#new-partner');
if (!(await page.locator('nav a[href$="/socios"]').count())) fail('falta "Sócios, capital e lucros" no menu'); else ok('entrada no menu');
for (const [name, nif, nominal] of [['Ana Lopes', '111222333', '600 000'], ['Bruno Silva', '444555666', '400 000']]) {
  await page.click('#new-partner');
  await page.fill('.modal [name=name]', name);
  await page.fill('.modal [name=nif]', nif);
  await page.fill('.modal [name=nominal]', nominal);
  await page.fill('.modal [name=since]', '2020-01-15');
  await page.click('.modal button.primary');
  await page.waitForSelector('.modal', { state: 'detached' });
  await page.waitForLoadState('networkidle');
}
await page.waitForSelector('.card table >> text=Bruno Silva');
const table = await page.innerText('.card table');
if (!table.includes('Ana Lopes') || !table.includes('60%') || !table.includes('40%')) fail(`tabela de sócios: ${table}`); else ok('sócios com as percentagens');
const partnersCard = page.locator('.card').filter({ has: page.locator('#new-partner') });
if (await partnersCard.locator('.alert.warn').count()) fail(`avisos inesperados: ${await partnersCard.locator('.alert.warn').first().innerText()}`); else ok('sem avisos (soma = capital social)');
// quota abaixo do mínimo legal: aviso
await page.click('#new-partner');
await page.fill('.modal [name=name]', 'Carla Teste');
await page.fill('.modal [name=nominal]', '50');
await page.click('.modal button.primary');
await page.waitForSelector('.modal', { state: 'detached' });
await page.waitForSelector('.alert.warn:has-text("inferior ao mínimo")', { timeout: 10000 }).catch(() => {});
const warns = await page.locator('.alert.warn').allInnerTexts();
if (!warns.some((w) => w.includes('inferior ao mínimo'))) fail(`sem aviso da quota mínima: ${warns.join(' | ')}`); else ok('aviso da quota mínima (art. 185.º)');
const carla = (await api('partners.list', { c: COMPANY })).data.partners.find((p) => p.name === 'Carla Teste');
await api('partners.delete', { c: COMPANY }, { id: carla.id });

// 2. Capital pela contabilidade
await go(`${c}/socios`, '#capital .big');
const cap = (await api('partners.list', { c: COMPANY, year: 2025 })).data.capital;
const capText = await page.innerText('#capital');
if (cap.subscribed <= 0 || !capText.includes('Capital subscrito')) fail(`capital: ${JSON.stringify(cap)}`); else ok(`capital subscrito na contabilidade ${cap.subscribed / 100}`);
await page.locator('#capital').screenshot({ path: `${OUT}socios-01-capital.png` });
// a demonstração tem 3.000.000 na conta 51 e os dados legais dizem 1.000.000: usar os valores da contabilidade
if (cap.subscribed !== cap.legal_capital) {
  await page.click('#sync');
  await page.waitForSelector('#capital .big');
  await page.waitForLoadState('networkidle');
  const identity = (await api('company.info', { c: COMPANY })).data.identity;
  if (!identity.includes(`Capital social ${(cap.subscribed / 100).toLocaleString('pt-PT').replace(/\s|\u202f|\u00a0/g, ' ')}`) && !identity.includes('Capital social 3 000 000 ECV')) fail(`identidade depois de sincronizar: ${identity}`);
  else ok('dados legais com o capital da contabilidade');
  // o ecrã volta a desenhar-se depois de sincronizar: esperar pelo aviso antes de o ler (senão a leitura pode apanhar o cartão a meio)
  await partnersCard.locator('.alert.warn', { hasText: 'diferente do capital social' }).first().waitFor({ timeout: 10000 }).catch(() => {});
  const w = await partnersCard.locator('.alert.warn').allInnerTexts();
  if (!w.some((x) => x.includes('diferente do capital social'))) fail(`sem aviso soma das quotas ≠ capital: ${w.join(' | ')}`); else ok('aviso: soma das quotas diferente do capital social');
}

// 3. Aplicação do resultado de 2024
await page.selectOption('#ryear', '2024');
await page.waitForSelector('#rbody table.kv');
await page.waitForLoadState('networkidle');
const p = (await api('profits.preview', { c: COMPANY, year: 2024 })).data;
if (p.nothing) {
  fail(`2024 sem lucro a aplicar na demonstração: ${p.message}`);
} else {
  await page.fill('#rf [name=date]', '2025-03-25');
  await page.fill('#rf [name=minutes]', 'Ata n.º 2');
  await page.screenshot({ path: `${OUT}socios-02-resultados.png`, fullPage: true });
  await page.click('#post');
  await page.waitForSelector('#rbody .alert.good', { timeout: 10000 });
  const done = await page.innerText('#rbody .alert.good');
  if (!done.includes('Ata n.º 2') && !done.includes('ata Ata n.º 2')) fail(`aplicação: ${done}`); else ok(`aplicação registada (reserva legal ${p.proposal.legal_reserve / 100}, dividendos ${p.proposal.dividends / 100})`);
  const a = (await api('profits.preview', { c: COMPANY, year: 2024 })).data.posted;
  if (!a || a.legal_reserve_cents < p.reserve_min) fail('reserva legal abaixo do mínimo'); else ok('reserva legal ≥ 1/20 do lucro');
  if (p.proposal.dividends > 0) {
    const e = (await api('entries.get', { c: COMPANY, id: a.entry_id })).data;
    const div = e.lines.filter((l) => l.account === '264');
    if (div.length !== 2) fail(`dividendos não divididos pelos 2 sócios: ${div.length}`); else ok('dividendos por sócio (264)');
    const cal = (await api('calendar.upcoming', { c: COMPANY, days: 400 })).data;
    if (!cal.items.some((o) => o.kind === 'dividendos')) fail('dividendos por pagar não aparecem no calendário'); else ok('dividendos no calendário');
  } else {
    ok('sem dividendos (reserva legal por preencher, art. 254.º, n.º 3)');
  }
}

// 4. Marca de parte relacionada na ficha do terceiro
await go(`${c}/terceiros`, '#new');
await page.click('#new');
if (!(await page.isVisible('.modal [name=related]'))) fail('ficha do terceiro sem "Sócio ou parte relacionada"'); else ok('marca de parte relacionada na ficha');
await page.keyboard.press('Escape');

// 5. Telemóvel
await page.setViewportSize({ width: 390, height: 844 });
await go(`${c}/socios`, '#capital .big');
const over = await page.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
if (over > 2) fail(`Sócios a 390 px transborda ${over}px`); else ok(`Sócios a 390 px sem transbordar (${over}px)`);
await page.screenshot({ path: `${OUT}socios-03-telemovel.png`, fullPage: true });

await browser.close();
if (errors.length) {
  console.log('\n' + errors.join('\n'));
  process.exit(1);
}
console.log('\nSócios, capital e lucros sem erros.');
