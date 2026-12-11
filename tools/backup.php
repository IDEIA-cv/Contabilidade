<?php
declare(strict_types=1);

// só pela linha de comandos (cron): num servidor web este ficheiro não pode ser chamado pelo browser
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Cópia de segurança de todas as empresas, para o cron do servidor (ou o Agendador de Tarefas no Windows).
 *
 *   php tools/backup.php --dados=/home/conta/ideia-dados --destino=/home/conta/copias-ideia [--manter=30] [--cifrar] [--externa]
 *
 *   --dados      pasta das empresas (por omissão IDEIA_DATA_DIR ou a do config.php). No cron as variáveis SetEnv do
 *                .htaccess não existem: indique a pasta aqui ou com IDEIA_DATA_DIR=... antes do comando.
 *   --destino    onde guardar as cópias (por omissão <dados>/backups). Cada empresa tem as suas cópias com data e hora.
 *   --manter     quantas cópias guardar por empresa (por omissão 30); as mais antigas são apagadas.
 *   --cifrar     cifra as cópias (AES-256) com a palavra-passe em IDEIA_BACKUP_PASSWORD (nunca na linha de comandos,
 *                que fica visível na lista de processos). Para abrir: "Abrir cópia (.ideia)" com a mesma palavra-passe.
 *   --externa    o destino é copiado para fora do servidor (disco remoto, rclone, sincronização): o aviso
 *                "sem cópia fora do servidor" do diagnóstico deixa de aparecer.
 *
 * Termina com código 0 se todas as empresas foram copiadas, 1 se alguma falhou (o cron envia o erro por email).
 */

require __DIR__ . '/../src/bootstrap.php';

use Ideia\Companies;
use Ideia\Config;
use Ideia\System;

$opt = getopt('', ['dados:', 'destino:', 'manter:', 'cifrar', 'externa', 'ajuda']);
if (isset($opt['ajuda'])) {
    echo "Uso: php tools/backup.php --dados=PASTA --destino=PASTA [--manter=30] [--cifrar] [--externa]\n";
    exit(0);
}
if (!empty($opt['dados'])) {
    $d = rtrim((string) $opt['dados'], '/\\');
    Config::override(['data_dir' => $d, 'backup_dir' => $d . '/backups']);
}
$data = Companies::dataDir();
// como root, o SQLite criaria ficheiros auxiliares (-wal, -shm) que o servidor web depois não consegue escrever
if (function_exists('posix_geteuid') && posix_geteuid() === 0 && is_dir($data) && fileowner($data) !== 0) {
    $owner = function_exists('posix_getpwuid') ? (posix_getpwuid((int) fileowner($data))['name'] ?? 'dono da pasta') : 'dono da pasta';
    fwrite(STDERR, "Não corra como root: use o utilizador do servidor web, ex.: sudo -u {$owner} php tools/backup.php ...\n");
    exit(1);
}
$dest = rtrim((string) ($opt['destino'] ?? Config::get('backup_dir', $data . '/backups')), '/\\');
$keep = max(1, (int) ($opt['manter'] ?? 30));
$password = isset($opt['cifrar']) ? (string) getenv('IDEIA_BACKUP_PASSWORD') : '';
if (isset($opt['cifrar']) && $password === '') {
    fwrite(STDERR, "Para --cifrar defina a palavra-passe em IDEIA_BACKUP_PASSWORD.\n");
    exit(1);
}
if (!is_dir($dest) && !@mkdir($dest, 0700, true) && !is_dir($dest)) {
    fwrite(STDERR, "Não foi possível criar a pasta de destino: {$dest}\n");
    exit(1);
}

$failed = 0;
$companies = Companies::list();
foreach ($companies as $c) {
    $id = $c['id'];
    try {
        if (!empty($c['error'])) {
            throw new RuntimeException($c['error']);
        }
        if ($password !== '') {
            [$content, $name] = Companies::encryptedBackup($id, $password);
            $file = $dest . '/' . $name;
            if (file_put_contents($file, $content, LOCK_EX) === false) {
                throw new RuntimeException("não foi possível escrever {$file}");
            }
        } else {
            $file = Companies::backup($id, $dest);
        }
        @chmod($file, 0600);
        // retenção: só as cópias desta empresa feitas por este script ou à mão (as automáticas _auto têm a sua própria regra)
        $mine = array_values(array_filter(glob($dest . '/' . $id . '_*.ideia') ?: [], static fn($f) => !str_contains(basename($f), '_auto')
            && preg_match('/^' . preg_quote($id, '/') . '_\d{8}_\d{6}/', basename($f))));
        sort($mine);
        foreach (array_slice($mine, 0, max(0, count($mine) - $keep)) as $old) {
            @unlink($old);
        }
        echo date('Y-m-d H:i:s') . "  ok    {$id} -> " . basename($file) . "\n";
    } catch (Throwable $e) {
        $failed++;
        fwrite(STDERR, date('Y-m-d H:i:s') . "  ERRO  {$id}: {$e->getMessage()}\n");
    }
}
if (!$companies) {
    echo "Sem empresas em {$data}.\n";
}
if (!$failed && isset($opt['externa']) && $companies) {
    System::markExternalBackup('cron');
}
exit($failed ? 1 : 0);
