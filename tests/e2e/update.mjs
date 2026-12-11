// Teste de ponta a ponta das atualizações dentro da aplicação (v0.13), no pacote portátil real (lançador + php -S):
//  1. monta uma instalação "antiga" (versão atual) e uma versão "nova" (mesmo código, versão +1), assinada com uma chave de teste;
//  2. no browser: o sino mostra a versão nova, a vista Atualizações instala-a, o ecrã de espera aparece e a página recarrega na versão nova;
//  3. confirma que os dados das empresas ficaram iguais, que há uma cópia verificada antes de atualizar e que a pasta antiga foi guardada;
//  4. com o bloqueio de atualização ativo, as escritas são recusadas (503) e o browser mostra o ecrã de espera;
//  5. volta à versão anterior a partir da vista e confirma a versão e os dados.
// Uso: node tests/e2e/update.mjs   (PHP=php, PORT=8790; precisa do Playwright e do PHP com pdo_sqlite, zip e openssl)
// PHP_ARGS: argumentos extra para cada chamada ao PHP, separados por "|" (ex. no Windows: -c|php.ini|-d|extension_dir=C:\php\ext)
import { createRequire } from 'node:module';
import { spawn, execFileSync } from 'node:child_process';
import { mkdtempSync, mkdirSync, cpSync, copyFileSync, readFileSync, writeFileSync, existsSync, readdirSync, rmSync } from 'node:fs';
import { createHash } from 'node:crypto';
import { tmpdir } from 'node:os';
import { join, dirname, basename } from 'node:path';
import { fileURLToPath } from 'node:url';

const { chromium } = createRequire(import.meta.url)('playwright');
const ROOT = join(dirname(fileURLToPath(import.meta.url)), '..', '..');
const PHP = process.env.PHP || 'php';
const PHP_ARGS = (process.env.PHP_ARGS || '').split('|').filter(Boolean);
const PORT = Number(process.env.PORT || 8790);
const FILES_PORT = PORT + 1;
const OUT = join(ROOT, 'tests', 'e2e', 'output');
mkdirSync(OUT, { recursive: true });

const errors = [];
const check = (cond, msg) => { if (!cond) errors.push(`[falhou] ${msg}`); else console.log('ok', msg); };
const php = (args, env = {}) => execFileSync(PHP, [...PHP_ARGS, ...args], { env: { ...process.env, ...env }, encoding: 'utf8' });
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
/** Espera que o programa responda numa versão (o servidor reinicia a meio: os pedidos falham durante uns segundos). */
async function waitVersion(base, v, ms = 90000) {
  for (const end = Date.now() + ms; Date.now() < end; await sleep(1000)) {
    try { const j = await (await fetch(`${base}/api.php?action=ping`)).json(); if (j.data?.version === v) return true; } catch { /* a reiniciar */ }
  }
  throw new Error(`O programa não respondeu na versão ${v} a tempo.`);
}

// ---------------------------------------------------------------- preparação
const WORK = mkdtempSync(join(tmpdir(), 'ideia-atualizacao-'));
const PKG = join(WORK, 'IDEIA-Contabilidade');
const APP = join(PKG, 'app');
const DATA = join(PKG, 'dados');
const NEW = join(WORK, 'novo', 'app');
const SRV = join(WORK, 'servidor-de-ficheiros');
mkdirSync(SRV, { recursive: true });
const SKIP = new Set(['.git', 'node_modules', 'data', 'dist', 'output', '.github']);
const copyApp = (to) => cpSync(ROOT, to, { recursive: true, filter: (src) => !SKIP.has(basename(src)) || src === ROOT });
copyApp(APP);
copyApp(NEW);

const bootstrap = readFileSync(join(APP, 'src', 'bootstrap.php'), 'utf8');
const OLD_VERSION = bootstrap.match(/IDEIA_VERSION', '([^']+)'/)[1];
const [a, b, c] = OLD_VERSION.split('.').map(Number);
const NEW_VERSION = `${a}.${b}.${c + 1}`;
writeFileSync(join(NEW, 'src', 'bootstrap.php'), bootstrap.replace(`'IDEIA_VERSION', '${OLD_VERSION}'`, `'IDEIA_VERSION', '${NEW_VERSION}'`));
const meta = JSON.parse(readFileSync(join(NEW, 'atualizacoes', 'versao.json'), 'utf8'));
Object.assign(meta, { versao: NEW_VERSION, nivel: 'normal', resumo: 'Versão de teste (e2e).', novidades: ['Novidade de teste'] });
writeFileSync(join(NEW, 'atualizacoes', 'versao.json'), JSON.stringify(meta, null, 2));

// chave de teste (a aplicação aceita-a só com IDEIA_TEST_UPDATE_KEY) e zip só com app/, como o do CI
const PRIV = join(WORK, 'teste-privada.pem');
const PUB = join(WORK, 'teste-publica.pem');
php(['-r', `require $argv[3]; [$p, $pub] = testEcKeyPair(); file_put_contents($argv[1], $p); file_put_contents($argv[2], $pub);`,
  PRIV, PUB, join(ROOT, 'tests', 'helpers.php')]);
const ZIP = join(SRV, `IDEIA-Contabilidade-${NEW_VERSION}-atualizacao.zip`);
php(['-r', `$z = new ZipArchive(); $z->open($argv[1], ZipArchive::CREATE); $base = dirname($argv[2]);
  foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[2], FilesystemIterator::SKIP_DOTS)) as $f) {
    $z->addFile($f->getPathname(), str_replace('\\\\', '/', substr($f->getPathname(), strlen($base) + 1))); }
  $z->close();`, ZIP, NEW]);
const env = { IDEIA_TEST_UPDATE_KEY: PUB, IDEIA_UPDATE_URL: `http://127.0.0.1:${FILES_PORT}/manifesto.json`, IDEIA_UPDATE_CHANNEL: 'develop' };
console.log(php([join(NEW, 'tools', 'atualizacoes', 'manifesto.php'), `--zip=${ZIP}`, `--url=http://127.0.0.1:${FILES_PORT}/${basename(ZIP)}`,
  '--canal=develop', `--out=${join(SRV, 'manifesto.json')}`, `--chave=${PRIV}`], env).trim());

// dados de demonstração na pasta dados/ do pacote (termos aceites, como num cliente que já usa o programa)
php([join(APP, 'tools', 'seed-demo.php'), DATA, '--aceitar-termos']);

/** Impressão digital dos dados de negócio de cada empresa (sem auditoria, notificações e metadados). */
function fingerprint() {
  const out = {};
  for (const f of readdirSync(DATA).filter((n) => n.endsWith('.ideia'))) {
    out[f] = php(['-r', `$p = new PDO('sqlite:' . $argv[1]); $h = hash_init('sha256');
      foreach ($p->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' AND name NOT IN ('meta','audit_log','notifications','notification_states') ORDER BY name")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        hash_update($h, $t); foreach ($p->query("SELECT * FROM \\"$t\\" ORDER BY rowid") as $r) hash_update($h, json_encode($r)); }
      echo hash_final($h);`, join(DATA, f)]);
  }
  return out;
}

// ---------------------------------------------------------------- servidores
const procs = [];
const files = spawn(PHP, [...PHP_ARGS, '-S', `127.0.0.1:${FILES_PORT}`, '-t', SRV], { stdio: 'ignore' });
procs.push(files);
// grupo de processos próprio (fora do Windows): no fim termina o lançador e o php -S que ele arrancou
// no Windows, como o "Abrir IDEIA.bat": o lançador corre de uma cópia em dados\ (a pasta app\ tem de poder mudar de nome)
let LAUNCHER = join(APP, 'tools', 'portable', 'launcher.php');
if (process.platform === 'win32') {
  mkdirSync(DATA, { recursive: true });
  copyFileSync(LAUNCHER, join(DATA, '.lancador.php'));
  LAUNCHER = join(DATA, '.lancador.php');
}
const launcher = spawn(PHP, [...PHP_ARGS, LAUNCHER, '--no-browser', `--port=${PORT}`, `--app=${APP}`], { env: { ...process.env, ...env }, stdio: ['ignore', 'pipe', 'pipe'], detached: process.platform !== 'win32' });
procs.push(launcher);
let launcherLog = '';
launcher.stdout.on('data', (d) => { launcherLog += d; });
launcher.stderr.on('data', (d) => { launcherLog += d; });
const BASE = `http://127.0.0.1:${PORT}`;
for (let i = 0; i < 50 && !launcherLog.includes('aberto em'); i++) await sleep(200);

const browser = await chromium.launch();
const page = await (await browser.newContext({ viewport: { width: 1440, height: 900 } })).newPage();
page.on('pageerror', (e) => errors.push(`[pageerror] ${e.message}`));
page.on('response', (r) => { if (r.url().includes('api.php') && r.status() >= 500 && r.status() !== 503) errors.push(`[http ${r.status()}] ${r.url()}`); });
let step = 0;
const shot = (name) => page.screenshot({ path: join(OUT, `atualizacao-${String(++step).padStart(2, '0')}-${name}.png`), fullPage: true });
const api = (action, params = {}, method = 'GET', body = null) => page.evaluate(async ([a, p, m, bd]) => {
  const r = await fetch(`api.php?action=${a}&${new URLSearchParams(p)}`, m === 'GET' ? {} : { method: m, headers: { 'Content-Type': 'application/json', 'X-Requested-With': 'IDEIA' }, body: JSON.stringify(bd || {}) });
  return { status: r.status, ...(await r.json()) };
}, [action, params, method, body]);

try {
  // ---------------------------------------------------------------- 1. a versão nova aparece no sino
  await page.goto(`${BASE}/#/`);
  await page.waitForSelector('#bell-btn');
  const ping = await api('ping');
  check(ping.data.version === OLD_VERSION, `instalação antiga na versão ${OLD_VERSION}`);
  // o ecrã Atualizações está no menu do avatar (também sem utilizadores)
  await page.click('#avatar-btn');
  await page.click('#user-pop [data-act=updates]');
  await page.waitForFunction(() => location.hash === '#/atualizacoes');
  check(await page.waitForSelector('h1:has-text("Atualizações")', { timeout: 10000 }).then(() => true, () => false), 'Atualizações no menu do avatar');
  const chk = await api('updates.check', { force: 1 });
  check(chk.ok && chk.data.available, `manifesto assinado aceite: versão ${NEW_VERSION} disponível`);
  const before = fingerprint();
  await page.reload();
  await page.waitForSelector('#bell-count:not([hidden])', { timeout: 10000 });
  await page.click('#bell-btn');
  await page.waitForSelector('#notif-panel .notif');
  check((await page.locator('#notif-panel').innerText()).includes(NEW_VERSION), 'o painel de notificações (Sistema) mostra a versão nova');
  await shot('painel');
  await page.locator('#notif-panel a.notif-title', { hasText: NEW_VERSION }).first().click();
  await page.waitForSelector('#up-now');
  check((await page.locator('.content').innerText()).includes('Novidade de teste'), 'a vista Atualizações mostra as novidades');
  // salvaguarda: com documentos por comunicar à e-Fatura não se atualiza (a demonstração tem faturas pendentes)
  check(await page.locator('#up-problems').count() === 1 && await page.locator('#up-now').isDisabled(), 'com e-Fatura por enviar, a atualização fica bloqueada e o motivo aparece');
  await shot('vista-efatura-pendente');
  php(['-r', `$p = new PDO('sqlite:' . $argv[1]); $p->exec("UPDATE meta SET value = '0' WHERE key = 'efatura_enabled'");`, join(DATA, 'empresa-demonstracao-lda.ideia')]);
  await page.click('#up-check');
  await page.waitForSelector('#up-now:not([disabled])', { timeout: 10000 });
  check(await page.locator('#up-problems').count() === 0, 'resolvido o impedimento, o botão Atualizar fica ativo');
  await shot('vista');

  // ---------------------------------------------------------------- 2. atualizar agora
  await page.click('#up-now');
  await page.click('.modal footer button.primary');
  await page.waitForSelector('.update-wait', { timeout: 5000 }).then(() => check(true, 'ecrã de espera durante a atualização')).catch(() => check(false, 'ecrã de espera durante a atualização'));
  await shot('espera');
  // a página recarrega sozinha quando o programa volta na versão nova
  await waitVersion(BASE, NEW_VERSION);
  await page.waitForSelector('.update-wait', { state: 'detached', timeout: 30000 });
  await page.waitForSelector('#bell-btn');
  const st = (await api('updates.status')).data;
  check(st.current === NEW_VERSION, `atualizado para ${NEW_VERSION}`);
  check(!st.locked, 'bloqueio retirado no fim');
  check(st.history[0]?.resultado === 'ok', 'histórico: atualização concluída (autoteste passou)');
  await shot('atualizado');

  // ---------------------------------------------------------------- 3. dados intactos e cópias
  const after = fingerprint();
  check(JSON.stringify(after) === JSON.stringify(before), 'os dados das empresas ficaram iguais depois de atualizar');
  const bdir = readdirSync(join(DATA, 'backups')).find((n) => n.startsWith(`antes-de-${NEW_VERSION}_`));
  check(!!bdir, `cópia antes de atualizar em dados/backups/${bdir}`);
  if (bdir) {
    const sums = readFileSync(join(DATA, 'backups', bdir, 'lista.sha256'), 'utf8').trim().split('\n').map((l) => l.split(/\s+\*?/));
    check(sums.length > 0 && sums.every(([h, f]) => createHash('sha256').update(readFileSync(join(DATA, 'backups', bdir, f))).digest('hex') === h), 'a cópia confere com a lista SHA-256');
    check(sums.some(([, f]) => f.endsWith('.ideia')), 'a cópia inclui as empresas');
  }
  check(existsSync(join(PKG, `app.anterior-${OLD_VERSION}`)), 'pasta da versão anterior guardada ao lado de app/');
  check(!existsSync(join(APP, 'data')) && readdirSync(DATA).some((n) => n.endsWith('.ideia')), 'a pasta dados/ não foi tocada pelo pacote novo');

  // ---------------------------------------------------------------- 4. bloqueio: escritas recusadas, ecrã de espera
  writeFileSync(join(DATA, '.atualizacao.lock'), JSON.stringify({ etapa: 'copias', de: NEW_VERSION, para: '9.9.9', at: new Date().toISOString().slice(0, 19).replace('T', ' '), updated_at: new Date().toISOString().slice(0, 19).replace('T', ' '), pid: 0 }));
  const w = await api('company.update', { c: 'empresa-demonstracao-lda' }, 'POST', { name: 'Não pode gravar' });
  check(w.status === 503 && w.updating === true, 'com a atualização em curso, uma escrita é recusada (503)');
  await page.goto(`${BASE}/?r=1#/`);
  await page.waitForSelector('.update-wait', { timeout: 15000 }).then(() => check(true, 'o browser mostra o ecrã de espera aos outros utilizadores')).catch(() => check(false, 'ecrã de espera com bloqueio'));
  await shot('bloqueio');
  rmSync(join(DATA, '.atualizacao.lock'));
  await page.waitForSelector('.update-wait', { state: 'detached', timeout: 15000 });

  // ---------------------------------------------------------------- 5. voltar à versão anterior
  await page.goto(`${BASE}/?r=2#/atualizacoes`);
  await page.waitForSelector('#up-rollback');
  await page.click('#up-rollback');
  await page.click('.modal footer button.primary');
  await waitVersion(BASE, OLD_VERSION);
  await page.waitForSelector('.update-wait', { state: 'detached', timeout: 30000 });
  const st2 = (await api('updates.status')).data;
  check(st2.current === OLD_VERSION && !st2.locked, `voltou à versão ${OLD_VERSION}`);
  check(JSON.stringify(fingerprint()) === JSON.stringify(before), 'os dados continuam iguais depois de voltar atrás');
  check(readdirSync(join(DATA, 'backups')).some((n) => n.startsWith(`depois-de-${NEW_VERSION}_`)), 'o estado de antes de voltar atrás ficou guardado (depois-de-…)');
  await shot('revertido');
} catch (err) {
  errors.push(`[exceção] ${err.stack || err}`);
  await shot('erro').catch(() => {});
} finally {
  await browser.close();
  // termina o lançador e o php -S que ele arrancou (no Windows, a árvore de processos com taskkill /T)
  for (const p of procs) {
    try {
      if (process.platform === 'win32') execFileSync('taskkill', ['/pid', String(p.pid), '/T', '/F'], { stdio: 'ignore' });
      else if (p.spawnargs.some((x) => /launcher\.php$|lancador\.php$/.test(x))) process.kill(-p.pid);
      else p.kill();
    } catch { try { p.kill(); } catch { /* já terminou */ } }
  }
  await sleep(1000);
}

if (errors.length) {
  console.error('\nERROS:\n' + errors.join('\n') + '\n\nLançador:\n' + launcherLog + `\nPasta de teste: ${WORK}`);
  process.exit(1);
}
// a pasta de teste é temporária: se o Windows ainda a segurar, fica para o sistema limpar
try { rmSync(WORK, { recursive: true, force: true, maxRetries: 10, retryDelay: 500 }); } catch (e) { console.log(`(pasta de teste não apagada: ${e.code})`); }
console.log('\nAtualização no browser sem erros.');
