// Teste no browser da fase 0 do Código Laboral (v0.14.1): acesso ao Pessoal por utilizador (arts. 45.º e 47.º),
// prazo dos salários no cartão de pagamentos (art. 200.º) e categoria profissional na ficha (art. 213.º).
// Uso: BASE=http://127.0.0.1:8765 COMPANY=empresa-demonstracao-lda node tests/e2e/payroll-access.mjs
// Precisa de uma instalação SEM utilizadores (liga os acessos no início e desliga-os no fim) e, para o cartão de pagamentos,
// de um processamento lançado (por exemplo, depois de tests/e2e/payroll.mjs).
import { createRequire } from 'node:module';
const { chromium } = createRequire(import.meta.url)('playwright');
import { mkdirSync } from 'node:fs';

const BASE = process.env.BASE || 'http://127.0.0.1:8765';
const COMPANY = process.env.COMPANY || 'empresa-demonstracao-lda';
const OUT = new URL('./output/', import.meta.url).pathname;
mkdirSync(OUT, { recursive: true });

const browser = await chromium.launch();
const page = await browser.newPage({ viewport: { width: 1440, height: 900 } });
const errors = [];
page.on('console', (m) => { if (m.type() === 'error' && !m.text().includes('403')) errors.push(`[console] ${m.text()} @ ${page.url()}`); });
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500) errors.push(`[http ${r.status()}] ${r.url()}`); });

const c = `c/${COMPANY}`;
const check = (cond, msg) => { if (!cond) errors.push(`[falhou] ${msg}`); else console.log('ok', msg); };
const shot = (name) => page.screenshot({ path: `${OUT}pessoal-acesso-${name}.png`, fullPage: true });
const post = (action, body) => page.evaluate(async ([a, b]) => {
  const r = await fetch(`api.php?action=${a}`, { method: 'POST', headers: { 'X-Requested-With': 'IDEIA', 'Content-Type': 'application/x-www-form-urlencoded' }, body: new URLSearchParams(b) });
  return { status: r.status, ...(await r.json()) };
}, [action, body]);
const get = (action, params = {}) => page.evaluate(async ([a, p, co]) => {
  const r = await fetch(`api.php?action=${a}&c=${co}&${new URLSearchParams(p)}`);
  return { status: r.status, ...(await r.json()) };
}, [action, params, COMPANY]);
const open = async (hash, waitFor) => {
  await page.goto(`${BASE}/?r=${Date.now()}#/${hash}`);
  await page.waitForSelector(waitFor, { timeout: 10000 });
  await page.waitForLoadState('networkidle');
};

// 1. Sem utilizadores: o Pessoal está acessível e o cartão de pagamentos tem os salários
await open(`${c}/pessoal`, '#obligations');
const card = (await page.locator('#obligations').innerText()).replace(/\s+/g, ' ');
check(card.includes('Pagamentos: salários, INPS e IRPS'), 'cartão de pagamentos com salários, INPS e IRPS');
check(card.includes('último dia útil do mês'), 'nota do prazo dos salários (art. 200.º)');
const ob = await get('payroll.obligations', { year: 2025 });
if (ob.data?.length) check(ob.data.some((o) => o.kind === 'salarios'), 'obrigação dos salários na API');
await page.click('#new-emp');
check(await page.isVisible('.modal label:has-text("Categoria profissional") [name=role]'), 'ficha com "Categoria profissional"');
await page.click('.modal footer button:not(.primary)');
await shot('pagamentos');

// 2. Ligar os acessos: administrador + colaborador sem acesso ao Pessoal
check((await post('auth.setup', { username: 'chefe', name: 'Chefe', password: 'segredo-forte' })).ok, 'acessos ligados');
check((await post('auth.user_save', { username: 'rui', name: 'Rui', role: 'colaborador', password: 'colab-1234', payroll: '0' })).ok, 'colaborador criado sem acesso ao Pessoal');
await open(`${c}/empresa`, '#users');
check((await page.locator('#users').innerText()).includes('Pessoal'), 'coluna Pessoal na lista de utilizadores');
await page.click('#users [data-edit="rui"]');
const pay = page.locator('.modal [name=payroll]');
check(!(await pay.isChecked()) && !(await pay.isDisabled()), 'caixa "Acesso ao Pessoal" desmarcada para o colaborador');
await page.selectOption('.modal [name=role]', 'admin');
check(await pay.isChecked() && await pay.isDisabled(), 'administrador: acesso sempre ligado');
await page.selectOption('.modal [name=role]', 'colaborador');
await shot('utilizador');
await page.click('.modal footer button:not(.primary)');

// 3. O colaborador sem acesso: menu sem Pessoal, ecrã com explicação, API recusada
await post('auth.logout', {});
check((await post('auth.login', { username: 'rui', password: 'colab-1234' })).ok, 'entrou como colaborador');
await open(`${c}/painel`, '#nav');
check(!(await page.locator('#nav').innerText()).includes('Pessoal'), 'menu sem Pessoal');
await open(`${c}/pessoal`, '.content h1');
check((await page.locator('.content').innerText()).includes('Não tem acesso ao Pessoal'), 'ecrã do Pessoal explica a falta de acesso');
const denied = await get('payroll.employees');
check(denied.status === 403 && String(denied.error).includes('Não tem acesso ao Pessoal'), 'API do Pessoal recusada (403)');
await shot('sem-acesso');

// 4. O administrador dá o acesso; o colaborador passa a ver o Pessoal
await post('auth.logout', {});
await post('auth.login', { username: 'chefe', password: 'segredo-forte' });
check((await post('auth.user_save', { username: 'rui', existing: '1', name: 'Rui', role: 'colaborador', payroll: '1' })).ok, 'acesso dado ao colaborador');
await post('auth.logout', {});
await post('auth.login', { username: 'rui', password: 'colab-1234' });
await open(`${c}/pessoal`, '#obligations');
check((await page.locator('#nav').innerText()).includes('Pessoal'), 'menu com Pessoal depois da permissão');

// 5. Desligar os acessos (deixa a instalação como estava)
await post('auth.logout', {});
await post('auth.login', { username: 'chefe', password: 'segredo-forte' });
check((await post('auth.disable', { password: 'segredo-forte' })).ok, 'acessos desligados');

await browser.close();
if (errors.length) {
  console.error('\nFalhas:\n' + errors.join('\n'));
  process.exit(1);
}
console.log('\nTeste do acesso ao Pessoal sem erros.');
