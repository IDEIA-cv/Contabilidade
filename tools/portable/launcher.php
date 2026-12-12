<?php
declare(strict_types=1);

/**
 * Lançador da versão portátil: arranca o servidor embutido do PHP e abre o browser.
 * Chamado pelos ficheiros "Abrir IDEIA" (Windows .bat, Mac .command, Linux .sh); também funciona sozinho:
 *   php tools/portable/launcher.php [--no-browser] [--port=8765] [--app=<pasta app>]
 *
 * No Windows uma pasta não muda de nome enquanto um ficheiro dela está aberto, e o PHP mantém aberto o script que está
 * a correr. Por isso o "Abrir IDEIA.bat" corre uma cópia deste ficheiro em dados\.lancador.php com --app=<pasta app>:
 * assim a troca da pasta app/ numa atualização (ou ao voltar atrás) não fica bloqueada pelo próprio lançador.
 *
 * Estrutura do pacote portátil (copiar para qualquer pasta, sem instalar nada):
 *   IDEIA-Contabilidade/
 *     Abrir IDEIA ...      lançadores
 *     app/                 a aplicação (substituída nas atualizações)
 *     php/                 PHP portátil para cada sistema
 *     dados/               empresas (.ideia), cópias de segurança e utilizadores — nunca é substituída
 */

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

const IDEIA_FIRST_PORT = 8765;
const IDEIA_LAST_PORT = 8799;

$opts = getopt('', ['no-browser', 'port:', 'data:', 'app:']);
$app = isset($opts['app']) ? (realpath(rtrim((string) $opts['app'], '\\/')) ?: rtrim((string) $opts['app'], '\\/')) : dirname(__DIR__, 2);
$browser = !isset($opts['no-browser']);

// Pasta de dados: ao lado de app/ quando é o pacote portátil; senão a definida em config.php.
$data = $opts['data'] ?? (getenv('IDEIA_DATA_DIR') ?: null);
if ($data === null && basename($app) === 'app') {
    $data = dirname($app) . DIRECTORY_SEPARATOR . 'dados';
}
if ($data !== null) {
    if (!is_dir($data) && !@mkdir($data, 0777, true)) {
        fail("Não foi possível criar a pasta de dados: {$data}\nCopie a pasta do programa para um sítio onde possa escrever (por exemplo Documentos).");
    }
    $data = realpath($data) ?: $data;
    // o sistema pode proibir escrever aqui (macOS: Transferências/Documentos/Secretária protegidos; pasta só de leitura)
    $probe = $data . DIRECTORY_SEPARATOR . '.teste-escrita';
    if (@file_put_contents($probe, 'ok') === false) {
        $hint = PHP_OS_FAMILY === 'Darwin'
            ? "\nNo Mac: mova a pasta do programa para a sua pasta pessoal (a que tem o seu nome) e, no Terminal, corra\n"
              . "  xattr -dr com.apple.quarantine <pasta do programa>\n"
              . "ou dê acesso ao Terminal em Definições do Sistema → Privacidade e Segurança → Ficheiros e pastas."
            : "\nCopie a pasta do programa para um sítio onde possa escrever (por exemplo Documentos).";
        fail("O sistema não deixa o programa escrever na pasta de dados: {$data}{$hint}");
    }
    @unlink($probe);
    putenv('IDEIA_DATA_DIR=' . $data);
}

$missing = array_values(array_filter(['pdo_sqlite', 'mbstring', 'zip', 'xmlwriter', 'dom', 'simplexml', 'zlib'], static fn($e) => !extension_loaded($e)));
if ($missing) {
    fail('O PHP desta pasta não tem as extensões necessárias: ' . implode(', ', $missing) . '.');
}

$stateFile = ($data ?? sys_get_temp_dir()) . DIRECTORY_SEPARATOR . '.servidor.json';
// a aplicação sabe que corre pelo lançador (atualizações: a troca da pasta app/ é feita aqui, com o servidor parado)
putenv('IDEIA_LAUNCHER=1');

// Já está aberto? Então só abre o browser.
$state = is_file($stateFile) ? json_decode((string) file_get_contents($stateFile), true) : null;
if (is_array($state) && isset($state['port']) && isOurs((int) $state['port'], $data)) {
    $url = 'http://127.0.0.1:' . (int) $state['port'] . '/';
    say("O IDEIA Contabilidade já está aberto em {$url}");
    if ($browser) {
        openBrowser($url);
    }
    exit(0);
}

// atualização pendente ("Atualizar quando fechar a app") ou interrompida: aplica-a antes de arrancar o servidor
if ($data !== null && ($msg = applyPendingUpdate($app, $data)) !== null) {
    say('  ' . $msg);
}

$port = isset($opts['port']) ? (int) $opts['port'] : freePort();
if (!$port) {
    fail('Não há nenhuma porta livre entre ' . IDEIA_FIRST_PORT . ' e ' . IDEIA_LAST_PORT . '. Feche outros programas e tente de novo.');
}
$url = "http://127.0.0.1:{$port}/";

$cmd = [PHP_BINARY];
if (php_ini_loaded_file()) {
    $cmd[] = '-c';
    $cmd[] = realpath(php_ini_loaded_file()) ?: php_ini_loaded_file();
}
if (PHP_OS_FAMILY === 'Windows' && ini_get('extension_dir')) {
    $cmd[] = '-d';
    $cmd[] = 'extension_dir=' . ini_get('extension_dir');
}
foreach (['-d', 'display_errors=0', '-d', 'log_errors=1', '-d', 'memory_limit=512M', '-d', 'upload_max_filesize=64M', '-d', 'post_max_size=80M',
          '-S', "127.0.0.1:{$port}", '-t', $app, $app . DIRECTORY_SEPARATOR . 'tools' . DIRECTORY_SEPARATOR . 'portable' . DIRECTORY_SEPARATOR . 'router.php'] as $a) {
    $cmd[] = $a;
}
$env = getenv();
$env['IDEIA_LAUNCHER'] = '1';
if (PHP_OS_FAMILY !== 'Windows') {
    $env['PHP_CLI_SERVER_WORKERS'] = '4'; // vários pedidos em paralelo (não suportado no Windows)
}

$log = ($data ?? sys_get_temp_dir()) . DIRECTORY_SEPARATOR . 'servidor.log';
$proc = startServer($cmd, $env, $app, $log, $port, $data);
if ($proc === null) {
    fail("O servidor não arrancou. Veja o registo em {$log}");
}
@file_put_contents($stateFile, json_encode(['port' => $port, 'pid' => proc_get_status($proc)['pid'], 'started' => date('c')]));

say('');
say('  IDEIA Contabilidade está aberto em ' . $url);
if ($data !== null) {
    say('  Dados: ' . $data);
}
say('');
say('  Mantenha esta janela aberta enquanto usa o programa.');
say('  Para sair, feche esta janela (ou carregue em Ctrl+C).');
say('');
if ($browser) {
    openBrowser($url);
}

// Enquanto o servidor corre: a aplicação pode pedir um reinício (atualizar agora / voltar à versão anterior) criando
// <dados>/atualizacao/reiniciar. O lançador para o servidor, troca a pasta app/ e volta a arrancá-lo na mesma porta.
$restartFlag = $data !== null ? $data . DIRECTORY_SEPARATOR . 'atualizacao' . DIRECTORY_SEPARATOR . 'reiniciar' : null;
while (true) {
    $st = proc_get_status($proc);
    if (!$st['running']) {
        $code = $st['exitcode'];
        break;
    }
    if ($restartFlag !== null && is_file($restartFlag)) {
        @unlink($restartFlag);
        usleep(500000); // deixa o pedido que criou o sinal acabar de responder ao browser
        say('  A atualizar: a parar o programa por um momento…');
        stopServer($proc, $port);
        if (($msg = applyPendingUpdate($app, $data)) !== null) {
            say('  ' . $msg);
        }
        $proc = startServer($cmd, $env, $app, $log, $port, $data);
        if ($proc === null) {
            @unlink($stateFile);
            fail("O servidor não voltou a arrancar depois da atualização. Feche esta janela e abra de novo \"Abrir IDEIA\". Registo: {$log}");
        }
        @file_put_contents($stateFile, json_encode(['port' => $port, 'pid' => proc_get_status($proc)['pid'], 'started' => date('c')]));
        say('  Pronto: IDEIA Contabilidade aberto de novo em ' . $url);
        continue;
    }
    usleep(500000);
}
proc_close($proc);
@unlink($stateFile);
exit((int) $code);

// ---------------------------------------------------------------------------------------------

/** Arranca o servidor embutido e espera que responda (devolve null se não arrancou). */
/** @return resource|null processo do servidor embutido, ou null se não arrancou */
function startServer(array $cmd, array $env, string $app, string $log, int $port, ?string $data)
{
    for ($attempt = 0; $attempt < 3; $attempt++) {
        $proc = proc_open($cmd, [0 => ['pipe', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']], $pipes, $app, $env);
        if (!is_resource($proc)) {
            return null;
        }
        for ($i = 0; $i < 100; $i++) {
            usleep(100000);
            $st = proc_get_status($proc);
            if (!$st['running']) {
                break;
            }
            if (isOurs($port, $data)) {
                return $proc;
            }
        }
        proc_terminate($proc);
        proc_close($proc);
        sleep(1); // a porta pode ainda estar presa pelo servidor anterior (reinício)
    }
    return null;
}

/** Para o servidor e espera que a porta fique livre. */
/** @param resource $proc */
function stopServer($proc, int $port): void
{
    proc_terminate($proc);
    for ($i = 0; $i < 50 && proc_get_status($proc)['running']; $i++) {
        usleep(100000);
    }
    if (proc_get_status($proc)['running']) {
        proc_terminate($proc, 9);
    }
    proc_close($proc);
    for ($i = 0; $i < 50; $i++) {
        $s = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
        if ($s) {
            fclose($s);
            return;
        }
        usleep(100000);
    }
}

/**
 * Atualização pendente (ou voltar atrás): carrega a aplicação atual e deixa-a trocar a pasta app/ (src/Updates.php).
 * Só se houver alguma coisa a fazer; devolve a mensagem para esta janela.
 */
function applyPendingUpdate(string $app, string $data): ?string
{
    $dir = $data . DIRECTORY_SEPARATOR . 'atualizacao';
    if (!is_file($dir . DIRECTORY_SEPARATOR . 'pendente.json') && !is_file($dir . DIRECTORY_SEPARATOR . 'reverter')) {
        return null;
    }
    $lock = $data . DIRECTORY_SEPARATOR . '.atualizacao.lock';
    $pending = json_decode((string) @file_get_contents($dir . DIRECTORY_SEPARATOR . 'pendente.json'), true);
    // "agora" já preparado pela aplicação (bloqueio "a-reiniciar"), "ao fechar" ou voltar atrás
    $now = is_array($pending) && ($pending['quando'] ?? '') === 'agora';
    if ($now && !is_file($lock) && !is_file($dir . DIRECTORY_SEPARATOR . 'reverter')) {
        return null; // bloqueio já libertado (atualização terminada ou cancelada): nada a trocar
    }
    try {
        require_once $app . '/src/bootstrap.php';
        return \Ideia\Updates::launcherApply();
    } catch (\Throwable $e) {
        return 'A atualização não foi aplicada: ' . $e->getMessage();
    }
}

function say(string $s): void
{
    fwrite(STDOUT, $s . PHP_EOL);
}

/** @return never */
function fail(string $s)
{
    fwrite(STDERR, PHP_EOL . '  ERRO: ' . $s . PHP_EOL . PHP_EOL);
    exit(1);
}

function freePort(): int
{
    for ($p = IDEIA_FIRST_PORT; $p <= IDEIA_LAST_PORT; $p++) {
        $s = @stream_socket_server("tcp://127.0.0.1:{$p}", $errno, $errstr);
        if ($s) {
            fclose($s);
            return $p;
        }
    }
    return 0;
}

/** O servidor nesta porta é o IDEIA, a usar a mesma pasta de dados? */
function isOurs(int $port, ?string $data): bool
{
    $ctx = stream_context_create(['http' => ['timeout' => 1, 'ignore_errors' => true]]);
    $r = @file_get_contents("http://127.0.0.1:{$port}/api.php?action=ping", false, $ctx);
    $j = is_string($r) ? json_decode($r, true) : null;
    $info = $j['data'] ?? $j;
    if (!is_array($info) || ($info['app'] ?? '') !== 'IDEIA Contabilidade') {
        return false;
    }
    return $data === null || !isset($info['data_dir']) || (realpath((string) $info['data_dir']) ?: $info['data_dir']) === $data;
}

function openBrowser(string $url): void
{
    $u = escapeshellarg($url);
    if (PHP_OS_FAMILY === 'Windows') {
        pclose(popen('start "" "' . $url . '"', 'r'));
    } elseif (PHP_OS_FAMILY === 'Darwin') {
        exec("open {$u} >/dev/null 2>&1 &");
    } else {
        exec("(xdg-open {$u} || sensible-browser {$u}) >/dev/null 2>&1 &");
    }
}
