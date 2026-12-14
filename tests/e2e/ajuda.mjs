// v0.28: área de Ajuda de ponta a ponta no browser (empresa de demonstração). Entrada no menu (com e sem empresa) e no
// menu do avatar, índice por área, pesquisa sem acentos, tema com "Ir para o ecrã", "Ver toda a ajuda" no painel "?",
// F1 no tema do ecrã aberto, Ctrl+K com o grupo "Ajuda", glossário, imprimir tudo, guia em PDF, versão, comunicar um
// problema (com o envio de erros ligado: IDEIA_BUGCATCHER=1), axe e telemóvel.
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/ajuda.mjs
import { createRequire } from 'node:module';
import { mkdirSync, readFileSync } from 'node:fs';
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');
const AXE = process.env.AXE || (() => { try { return require.resolve('axe-core/axe.min.js'); } catch { return ''; } })();

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const ctx = await browser.newContext({ bypassCSP: true, viewport: { width: 1360, height: 900 } }); // bypassCSP: só para injetar o axe
const page = await ctx.newPage();
const errors = [];
page.on('console', (m) => { if (m.type() === 'error') errors.push(`[console] ${m.text()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });
const fail = (m) => { errors.push(m); console.log('FALHA', m); };
const ok = (m) => console.log('ok', m);
const expect = (cond, m) => (cond ? ok(m) : fail(m));
const c = `c/${COMPANY}`;
const axe = async (sel, what) => {
  if (!AXE) return;
  if (!(await page.evaluate(() => !!window.axe))) await page.addScriptTag({ content: readFileSync(AXE, 'utf8') });
  const v = await page.evaluate(async (s) => (await window.axe.run(s, { runOnly: { type: 'tag', values: ['wcag2a', 'wcag2aa', 'wcag21a', 'wcag21aa'] } })).violations.map((x) => `${x.id}: ${x.nodes.length}`), sel);
  expect(!v.length, `${what} sem erros de acessibilidade (axe)${v.length ? ': ' + v.join(', ') : ''}`);
};

// 1. sem empresa: "Ajuda" no menu abre o índice
await page.goto(`${BASE}/?r=${Date.now()}#/`);
await page.waitForSelector('.content h1');
expect(await page.isVisible('#nav a[href="#/ajuda"]'), 'sem empresa: "Ajuda" no menu');
await page.click('#nav a[href="#/ajuda"]');
await page.waitForSelector('#help-index');
expect((await page.$$('.help-group')).length >= 10, `índice com as áreas do programa (${(await page.$$('.help-group')).length})`);
expect(await page.evaluate(() => document.activeElement?.id === 'help-q'), 'o campo de pesquisa fica com o foco');
await page.click('.help-group a >> text=Balanço');
await page.waitForSelector('.help-topic');
expect((await page.innerText('.help-topic')).includes('ativo'), 'tema "Balanço" com o texto da ajuda');
expect((await page.innerText('.view-box')).includes('Abra uma empresa para ir para este ecrã'), 'sem empresa: aviso em vez de "Ir para o ecrã"');

// 2. com empresa: menu, índice, pesquisa sem acentos e tema
await page.goto(`${BASE}/?r=${Date.now()}#/${c}/painel`);
await page.waitForSelector('.kpi');
expect(await page.isVisible(`#nav a[href="#/${c}/ajuda"]`), 'com empresa: "Ajuda" no menu lateral');
await page.click(`#nav a[href="#/${c}/ajuda"]`);
await page.waitForSelector('#help-index');
expect(await page.isVisible(`#nav a.active[href="#/${c}/ajuda"]`), 'a entrada "Ajuda" fica realçada');
await page.screenshot({ path: `${OUT}ajuda-01-indice.png` });
await axe('.view-box', 'índice da Ajuda');
await page.fill('#help-q', 'lancamento estorno');
await page.waitForFunction(() => /encontrado/.test(document.querySelector('#help-q-status')?.textContent || ''));
let hits = await page.$$eval('.help-hits li b', (bs) => bs.map((b) => b.textContent));
expect(hits[0] === 'Lançamentos', `"lancamento estorno" (sem acentos) encontra "Lançamentos" primeiro: ${hits.join(', ')}`);
expect((await page.$$('.help-hits mark')).length > 0, 'palavras realçadas nos resultados');
expect(await page.isHidden('#help-index'), 'o índice esconde-se enquanto há resultados');
expect(page.url().includes('?q=lancamento'), 'a pesquisa fica no endereço');
await page.screenshot({ path: `${OUT}ajuda-02-pesquisa.png` });
await page.fill('#help-q', 'xyzzy');
await page.waitForFunction(() => /Nada encontrado/.test(document.querySelector('#help-q-status')?.textContent || ''));
expect(await page.isVisible('#help-index'), 'sem resultados: o índice volta a aparecer');
await page.fill('#help-q', 'dpr');
await page.waitForSelector('.help-hits a');
await page.keyboard.press('Enter');
await page.waitForURL(/\/ajuda\/pessoal\/dpr$/);
await page.waitForSelector('.help-topic');
expect((await page.innerText('h1')).includes('DPR'), 'Enter abre o primeiro resultado (DPR)');
expect((await page.innerText('.help-related')).includes('Férias e 13.º mês'), 'outros temas da mesma área');
await page.screenshot({ path: `${OUT}ajuda-03-tema.png` });
await page.click('.page-head a.btn >> text=Ir para o ecrã');
await page.waitForURL(new RegExp(`/${c}/pessoal/dpr$`));
await page.waitForSelector('.help-btn');
ok('"Ir para o ecrã" abre a DPR');

// 3. ecrã do Pessoal com ajuda própria e "Ver toda a ajuda" no painel "?"
await page.click('.help-btn');
await page.waitForSelector('.help-panel:not([hidden])');
expect((await page.innerText('.help-panel')).includes('Retenção autónoma'), 'a DPR tem ajuda própria (já não a geral do Pessoal)');
await page.click('.help-panel .help-more a');
await page.waitForURL(/\/ajuda\/pessoal\/dpr$/);
ok('"Ver toda a ajuda" abre o tema na área de Ajuda');

// 4. F1 abre o tema do ecrã aberto
await page.goto(`${BASE}/?r=${Date.now()}#/${c}/relatorios/balanco`);
await page.waitForSelector('.help-btn');
await page.keyboard.press('F1');
await page.waitForURL(/\/ajuda\/relatorios\/balanco$/);
await page.waitForSelector('.help-topic');
ok('F1 no Balanço abre o tema "Balanço"');
await page.keyboard.press('F1');
await page.waitForTimeout(300);
expect(page.url().endsWith('/ajuda/relatorios/balanco'), 'F1 dentro da Ajuda não muda de página');

// 5. Ctrl+K: grupo "Ajuda" no fim, Enter abre o tema
await page.goto(`${BASE}/?r=${Date.now()}#/${c}/painel`);
await page.waitForSelector('.kpi');
await page.keyboard.press('Control+K');
await page.waitForSelector('#gs-input');
await page.fill('#gs-input', 'estorno');
await page.waitForFunction(() => /resultado|Nada encontrado/.test(document.querySelector('#gs-status')?.textContent || ''), null, { timeout: 15000 });
const heads = await page.$$eval('#gs-list .gs-head', (hs) => hs.map((h) => h.textContent));
expect(heads[heads.length - 1] === 'Ajuda', `Ctrl+K: grupo "Ajuda" no fim (${heads.join(', ')})`);
const opts = await page.$$eval('#gs-list [role=option]', (os) => os.map((o) => o.dataset.href));
const i = opts.findIndex((h) => h === 'ajuda/lancamentos');
expect(i >= 0, 'Ctrl+K "estorno" encontra o tema Lançamentos');
for (let k = 0; k < i; k++) await page.keyboard.press('ArrowDown');
await page.keyboard.press('Enter');
await page.waitForURL(new RegExp(`/${c}/ajuda/lancamentos$`));
ok('Enter no resultado da ajuda abre o tema');

// 6. menu do avatar
await page.click('#avatar-btn');
await page.click('#user-pop [data-act="help"]');
await page.waitForURL(new RegExp(`/${c}/ajuda$`));
ok('"Ajuda" no menu do avatar');

// 7. glossário com letras e filtro
await page.click('.help-tile >> text=Glossário');
await page.waitForSelector('.help-glossary');
const total = (await page.$$('.gl-item')).length;
expect(total > 60, `glossário com ${total} termos`);
await page.fill('#gl-q', 'retencao');
await page.waitForFunction(() => /termo/.test(document.querySelector('#gl-status')?.textContent || ''));
const shown = await page.$$eval('.gl-item:not([hidden]) dt', (d) => d.map((x) => x.textContent));
expect(shown.length >= 1 && shown.length < total && shown.some((t) => /Retenção/.test(t)), `filtro "retencao": ${shown.join(', ')}`);
await page.fill('#gl-q', '');
await page.waitForFunction(() => !document.querySelector('.gl-item[hidden]'));
await page.screenshot({ path: `${OUT}ajuda-04-glossario.png` });
await axe('.view-box', 'glossário');

// 8. contacto: guia em PDF, versão e comunicar um problema
await page.goto(`${BASE}/?r=${Date.now()}#/${c}/ajuda/contacto`);
await page.waitForSelector('#guide-box a.btn, #guide-box p');
const pdf = await page.getAttribute('#guide-box a.btn.primary', 'href').catch(() => null);
expect(!!pdf, 'guia do utilizador em PDF disponível');
if (pdf) {
  const r = await page.request.get(`${BASE}/${pdf}`);
  expect(r.status() === 200 && (r.headers()['content-type'] || '').includes('pdf'), `o PDF abre (${r.status()} ${r.headers()['content-type']})`);
}
await page.waitForSelector('.help-facts');
expect(/\d+\.\d+\.\d+/.test(await page.innerText('.help-facts')), 'versão instalada');
const form = await page.$('#report-form');
if (form) {
  await page.click('#report-form button');
  expect(await page.evaluate(() => !document.querySelector('#report-text').checkValidity()), 'descrição vazia não segue');
  await page.fill('#report-text', 'A página de Balanço fica em branco depois de imprimir.');
  await page.click('#report-form button');
  await page.waitForFunction(() => /Obrigado|desligado|frase/.test(document.querySelector('#report-result')?.textContent || ''), null, { timeout: 20000 });
  expect((await page.innerText('#report-result')).includes('Obrigado'), `mensagem registada: ${await page.innerText('#report-result')}`);
} else {
  ok('envio de erros desligado: formulário substituído por aviso');
}
await page.screenshot({ path: `${OUT}ajuda-05-contacto.png`, fullPage: true });
await axe('.view-box', 'contacto');

// 9. imprimir tudo: todos os temas do índice
await page.goto(`${BASE}/?r=${Date.now()}#/${c}/ajuda/imprimir`);
await page.waitForSelector('.help-print-group');
const topics = (await page.$$('.help-print-group .help-topic')).length;
expect(topics >= 45, `imprimir: ${topics} temas`);

// 10. tema que não existe e telemóvel
await page.goto(`${BASE}/?r=${Date.now()}#/${c}/ajuda/nao-existe`);
await page.waitForSelector('#help-index');
expect((await page.innerText('.view-box')).includes('Não há nenhum tema'), 'tema desconhecido: aviso e índice');
await page.setViewportSize({ width: 390, height: 844 });
for (const p of ['ajuda', 'ajuda/lancamentos', 'ajuda/glossario', 'ajuda/contacto']) {
  await page.goto(`${BASE}/?r=${Date.now()}#/${c}/${p}`);
  await page.waitForSelector('.view-box h1');
  await page.waitForTimeout(300);
  const over = await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
  expect(over <= 1, `telemóvel ${p}: sem transbordar (${over}px)`);
}
await page.goto(`${BASE}/?r=${Date.now()}#/${c}/ajuda/relatorios/balanco`);
await page.waitForSelector('.help-topic');
await page.screenshot({ path: `${OUT}ajuda-06-telemovel.png` });

await browser.close();
if (errors.length) { console.error('\n' + errors.join('\n')); process.exit(1); }
console.log('\nÁrea de Ajuda: tudo certo.');
