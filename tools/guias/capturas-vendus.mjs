// Capturas da importação do Vendus, com dados fictícios: arranca o programa e uma API do Vendus fingida, importa um ano e guarda
//   <OUT>/importar-vendus.jpg                  para o guia do utilizador (gerar.mjs)
//   assets/img/ajuda/importar-vendus.png       para a Ajuda do programa, o README e a documentação
// Uso: OUT=/tmp/guia-capturas node tools/guias/capturas-vendus.mjs   (precisa do Playwright)
import { createRequire } from 'node:module';
import { mkdirSync, mkdtempSync, rmSync } from 'node:fs';
import { execFileSync, spawn } from 'node:child_process';
import { tmpdir } from 'node:os';
import { fileURLToPath } from 'node:url';
const require = createRequire(import.meta.url);
const { chromium } = require('playwright');

const ROOT = fileURLToPath(new URL('../../', import.meta.url));
const OUT = process.env.OUT || '/tmp/guia-capturas';
const YEAR = Number(process.env.YEAR || '2025');
const BASE = 'http://127.0.0.1:8795';
mkdirSync(OUT, { recursive: true });
mkdirSync(`${ROOT}assets/img/ajuda`, { recursive: true });

const data = mkdtempSync(`${tmpdir()}/ideia-capturas-`);
const env = { ...process.env, IDEIA_DATA_DIR: data, IDEIA_VENDUS_URL: 'http://127.0.0.1:8796/ws/v1.1', VENDUS_DEMO: String(YEAR), NO_PROXY: '127.0.0.1', no_proxy: '127.0.0.1' };
execFileSync('php', [`${ROOT}tools/seed-demo.php`, data, '--aceitar-termos'], { env, stdio: 'ignore' });
const fake = spawn('php', ['-S', '127.0.0.1:8796', `${ROOT}tests/support/fake-vendus.php`], { env, stdio: 'ignore' });
const app = spawn('php', ['-S', '127.0.0.1:8795', `${ROOT}tools/portable/router.php`], { env, stdio: 'ignore' });
for (let i = 0; i < 50; i++) { try { await fetch(BASE); break; } catch { await new Promise((r) => { setTimeout(r, 100); }); } }
const browser = await chromium.launch();
try {
  const page = await browser.newPage({ locale: 'pt-PT', viewport: { width: 1360, height: 860 }, deviceScaleFactor: 1.5 });
  await page.goto(BASE);
  const id = await page.evaluate(async (year) => {
    localStorage.setItem('ideia.theme', 'light');
    const r = await fetch('api.php?action=companies.create', { method: 'POST', headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify({ name: 'Loja Exemplo, Lda', nif: '200000001', year }) });
    return (await r.json()).data.id;
  }, YEAR);
  await page.goto(`${BASE}/?g=1#/c/${id}/importar/vendus`);
  await page.waitForSelector('#vd-form');
  for (let i = 0; i < 3 && await page.locator('.modal').count(); i++) { await page.keyboard.press('Escape'); await page.waitForTimeout(200); }
  await page.fill('#vd-key', 'chaveinventada123');
  await page.click('#vd-connect');
  await page.click('#vd-run');
  await page.waitForSelector('#vd-out .alert.good', { timeout: 120000 });
  await page.waitForSelector('#vd-cmp .alert.good');
  if (await page.locator('#vd-cmp .alert:not(.good)').count()) throw new Error('A comparação de exemplo tem diferenças: ' + await page.innerText('#vd-cmp'));
  await page.waitForTimeout(4500); // deixa sair os avisos passageiros
  await page.evaluate(() => window.scrollTo(0, 0));
  const h = await page.evaluate(() => document.documentElement.scrollHeight);
  await page.screenshot({ path: `${OUT}/importar-vendus.jpg`, type: 'jpeg', quality: 82, clip: { x: 0, y: 0, width: 1360, height: Math.min(h, 1250) }, fullPage: true });
  await page.locator('.card', { has: page.locator('#vd-cmp') }).screenshot({ path: `${ROOT}assets/img/ajuda/importar-vendus.png` });
  console.log(`capturas: ${OUT}/importar-vendus.jpg e assets/img/ajuda/importar-vendus.png`);
} finally {
  await browser.close();
  fake.kill();
  app.kill();
  rmSync(data, { recursive: true, force: true });
}
