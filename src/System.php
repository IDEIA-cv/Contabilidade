<?php
declare(strict_types=1);

namespace Ideia;

/** Diagnóstico da instalação, mostrado na página inicial quando algo impede a aplicação de funcionar bem. */
final class System
{
    /** Devolve [{id, ok, label, fix}] — fix é a instrução para o utilizador quando ok = false. */
    public static function check(): array
    {
        $dir = Companies::dataDir();
        $backup = (string) Config::get('backup_dir', $dir . '/backups');
        $mac = PHP_OS_FAMILY === 'Darwin';
        $owner = $mac ? 'daemon' : 'o utilizador do Apache';
        $writable = static fn(string $d) => is_dir($d) ? is_writable($d) : is_writable(dirname($d));
        $files = glob($dir . '/*.ideia') ?: [];
        $readonlyFiles = array_values(array_filter($files, static fn($f) => !is_writable($f)));
        $checks = [
            ['id' => 'php', 'ok' => PHP_VERSION_ID >= 80000, 'label' => 'PHP ' . PHP_VERSION, 'fix' => 'É necessário PHP 8.0 ou mais recente. Atualize o XAMPP.'],
            ['id' => 'sqlite', 'ok' => extension_loaded('pdo_sqlite'), 'label' => 'Extensão PDO SQLite', 'fix' => 'Ative a extensão pdo_sqlite no php.ini (linha extension=pdo_sqlite) e reinicie o Apache.'],
            ['id' => 'data', 'ok' => $writable($dir) && !$readonlyFiles, 'label' => 'Pasta de dados com permissão de escrita',
                'fix' => $mac
                    ? "Abra o Terminal e corra: sudo chown -R {$owner} \"{$dir}\" && sudo chmod -R u+rwX \"{$dir}\""
                    : "Nas propriedades da pasta {$dir}, dê permissão de escrita a {$owner}."],
            ['id' => 'backup', 'ok' => $writable($backup), 'label' => 'Pasta de cópias de segurança com permissão de escrita',
                'fix' => $mac ? "sudo chown -R {$owner} \"{$backup}\"" : "Dê permissão de escrita à pasta {$backup}."],
            ['id' => 'fileinfo', 'ok' => extension_loaded('fileinfo'), 'label' => 'Extensão fileinfo (anexos)', 'fix' => 'Ative a extensão fileinfo no php.ini e reinicie o Apache.'],
            ['id' => 'upload', 'ok' => self::bytes((string) ini_get('upload_max_filesize')) >= 8 * 1024 * 1024, 'label' => 'Tamanho máximo de envio: ' . ini_get('upload_max_filesize'),
                'fix' => 'Aumente upload_max_filesize e post_max_size para 16M no php.ini, para poder importar SAF-T e anexos grandes.', 'warn' => true],
        ];
        $missing = array_values(array_filter(['mbstring', 'zip', 'xmlwriter', 'dom', 'simplexml', 'zlib', 'openssl'], static fn($e) => !extension_loaded($e)));
        $checks[] = ['id' => 'extensions', 'ok' => !$missing, 'label' => 'Extensões PHP (zip, dom, xmlwriter, simplexml, zlib, openssl)',
            'fix' => 'Ative no PHP (php.ini ou "Selecionar versão do PHP" no painel do alojamento): ' . implode(', ', $missing) . '.'];
        if (Server::isServer()) {
            $checks = array_merge($checks, self::serverChecks($dir));
        }
        return ['ok' => !array_filter($checks, static fn($c) => !$c['ok'] && empty($c['warn'])), 'checks' => $checks, 'data_dir' => $dir, 'mode' => Server::mode()];
    }

    /** Verificações próprias de uma instalação num servidor (internet). */
    private static function serverChecks(string $dir): array
    {
        // caminhos comparáveis também no Windows (barras invertidas, letras da unidade sem distinção de maiúsculas)
        $norm = static function (string $p): string {
            $p = rtrim(str_replace('\\', '/', realpath($p) ?: $p), '/') . '/';
            return PHP_OS_FAMILY === 'Windows' ? strtolower($p) : $p;
        };
        $insideSite = str_starts_with($norm($dir), $norm(IDEIA_ROOT));
        $last = self::lastExternalBackup();
        $days = $last ? (int) floor((time() - strtotime($last['ts'])) / 86400) : null;
        $display = filter_var(ini_get('display_errors'), FILTER_VALIDATE_BOOLEAN) || in_array(strtolower((string) ini_get('display_errors')), ['stdout', 'stderr'], true);
        return [
            ['id' => 'https', 'ok' => Server::isHttps() || Server::isLocalRequest(), 'label' => 'Ligação cifrada (HTTPS)',
                'fix' => 'Ative um certificado (ex.: Let\'s Encrypt / AutoSSL no cPanel). Se o HTTPS termina num proxy, indique-o em IDEIA_TRUSTED_PROXY.'],
            ['id' => 'display_errors', 'ok' => !$display, 'label' => 'Erros do PHP escondidos dos visitantes',
                'fix' => 'Desligue display_errors no PHP do alojamento (os erros continuam no registo do servidor).'],
            ['id' => 'data_outside', 'ok' => !$insideSite, 'label' => 'Pasta de dados fora da pasta pública do site', 'warn' => true,
                'fix' => 'Os dados estão dentro da pasta do site (protegidos só pelo .htaccess). Mova-os para fora (ex.: uma pasta ideia-dados ao lado de public_html) e indique-a em IDEIA_DATA_DIR.'],
            ['id' => 'external_backup', 'ok' => $days !== null && $days <= 7, 'warn' => true,
                'label' => $days === null ? 'Ainda não foi descarregada nenhuma cópia para fora do servidor' : "Última cópia descarregada há {$days} dia(s)",
                'fix' => 'Descarregue regularmente uma cópia de cada empresa ("Empresa e cópias" → Descarregar cópia) ou configure tools/backup.php no cron com envio para outro local.'],
        ];
    }

    private static function markerFile(): string
    {
        return Companies::dataDir() . '/ultima-copia-externa.json';
    }

    /** Regista que foi feita uma cópia que saiu do servidor (descarga ou cópia por cron para outro local). */
    public static function markExternalBackup(string $how): void
    {
        @file_put_contents(self::markerFile(), json_encode(['ts' => date('c'), 'how' => $how, 'user' => Auth::author()], JSON_UNESCAPED_UNICODE), LOCK_EX);
    }

    public static function lastExternalBackup(): ?array
    {
        $f = self::markerFile();
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        return is_array($d) && !empty($d['ts']) && strtotime($d['ts']) ? $d : null;
    }

    private static function bytes(string $v): int
    {
        $n = (int) $v;
        return match (strtolower(substr(trim($v), -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }
}
