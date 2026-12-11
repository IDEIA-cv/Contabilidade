<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Configuração: config.sample.php (valores por omissão), config.php (o que muda nesta instalação) e, por cima, variáveis de ambiente IDEIA_* definidas pelo servidor
 * (SetEnv no .htaccess/VirtualHost, env[...] no PHP-FPM) ou pelo lançador portátil. O ambiente ganha ao ficheiro, para
 * que uma atualização da aplicação (que substitui a pasta) nunca mude onde estão os dados nem o modo.
 *
 *   IDEIA_DATA_DIR       pasta das empresas (no servidor: fora da pasta pública do site)
 *   IDEIA_BACKUP_DIR     pasta das cópias automáticas (por omissão <dados>/backups)
 *   IDEIA_MODE           local (omissão) | servidor
 *   IDEIA_ALLOW_REMOTE   1/0: aceitar pedidos de outros computadores (no modo servidor é sempre 1)
 *   IDEIA_TRUSTED_PROXY  IPs do proxy à frente do PHP (separados por vírgula), para confiar em X-Forwarded-For/Proto
 *   IDEIA_BUGCATCHER     1/0: envio de erros (no modo servidor vem desligado, salvo IDEIA_BUGCATCHER=1)
 *   IDEIA_SETUP_CODE     código para criar o primeiro contabilista no modo servidor
 */
final class Config
{
    private static ?array $values = null;

    public static function get(string $key, mixed $default = null): mixed
    {
        if (self::$values === null) {
            self::$values = self::load();
        }
        return self::$values[$key] ?? $default;
    }

    /** Valor de uma variável de ambiente do servidor ($_SERVER com SetEnv/FastCGI, ou getenv); null se não existir. */
    public static function env(string $name): ?string
    {
        foreach ([$_SERVER[$name] ?? null, $_SERVER['REDIRECT_' . $name] ?? null, getenv($name)] as $v) {
            if (is_string($v) && trim($v) !== '') {
                return trim($v);
            }
        }
        return null;
    }

    private static function flag(?string $v): ?bool
    {
        return $v === null ? null : in_array(strtolower($v), ['1', 'true', 'on', 'yes', 'sim'], true);
    }

    private static function load(): array
    {
        // config.sample.php dá os valores por omissão; config.php (não vem nos pacotes, por isso sobrevive às atualizações)
        // só precisa de ter o que muda, ex.: return ['mode' => 'servidor', 'data_dir' => '/home/conta/ideia-dados'];
        $v = require IDEIA_ROOT . '/config.sample.php';
        $v = is_array($v) ? $v : [];
        $own = [];
        if (is_file(IDEIA_ROOT . '/config.php')) {
            $own = require IDEIA_ROOT . '/config.php';
            $own = is_array($own) ? $own : [];
            $v = array_merge($v, $own);
        }
        $default = IDEIA_ROOT . '/data';
        $v['data_dir'] = rtrim((string) ($v['data_dir'] ?? $default), '/\\');
        // cópias noutra pasta só se config.php o disser (um config.php antigo copiado do exemplo traz <app>/data/backups)
        $explicitBackup = isset($own['backup_dir']) && rtrim((string) $own['backup_dir'], '/\\') !== $default . '/backups';

        $mode = strtolower((string) (self::env('IDEIA_MODE') ?? ($v['mode'] ?? 'local')));
        $v['mode'] = in_array($mode, ['servidor', 'server'], true) ? 'servidor' : 'local';

        $dir = self::env('IDEIA_DATA_DIR');
        if ($dir !== null) {
            // versão portátil (lançador) ou servidor: a pasta de dados fica fora da pasta da aplicação
            $v['data_dir'] = rtrim($dir, '/\\');
            $explicitBackup = false;
        } elseif ($v['mode'] === 'servidor' && $v['data_dir'] === $default) {
            // no servidor, uma pasta "ideia-dados" ao lado do site (fora da pasta pública) é usada sem mais configuração
            $side = dirname(IDEIA_ROOT) . '/ideia-dados';
            if (is_dir($side) && is_writable($side)) {
                $v['data_dir'] = $side;
                $explicitBackup = false;
            }
        }
        $backup = self::env('IDEIA_BACKUP_DIR');
        if ($backup !== null) {
            $v['backup_dir'] = rtrim($backup, '/\\');
        } elseif (!$explicitBackup) {
            $v['backup_dir'] = $v['data_dir'] . '/backups';
        }

        $remote = self::flag(self::env('IDEIA_ALLOW_REMOTE'));
        if ($remote !== null) {
            $v['allow_remote'] = $remote;
        }
        if ($v['mode'] === 'servidor') {
            $v['allow_remote'] = true;
        }
        $proxy = self::env('IDEIA_TRUSTED_PROXY');
        if ($proxy !== null) {
            $v['trusted_proxies'] = $proxy;
        }
        if (is_string($v['trusted_proxies'] ?? null)) {
            $v['trusted_proxies'] = array_values(array_filter(array_map('trim', explode(',', $v['trusted_proxies']))));
        }
        $bug = self::flag(self::env('IDEIA_BUGCATCHER'));
        if ($bug !== null) {
            $v['bugcatcher_enabled'] = $bug;
        } elseif ($v['mode'] === 'servidor' && !array_key_exists('bugcatcher_enabled', $own)) {
            // no servidor os erros (que podem levar nomes de clientes) só saem com autorização explícita
            $v['bugcatcher_enabled'] = false;
        }
        $code = self::env('IDEIA_SETUP_CODE');
        if ($code !== null) {
            $v['setup_code'] = $code;
        }
        return $v;
    }

    /** Usado pelos testes para apontar para pastas temporárias. */
    public static function override(array $values): void
    {
        self::get('data_dir');
        self::$values = array_merge(self::$values ?? [], $values);
    }

    /** Só para testes: volta a ler o ficheiro e o ambiente. */
    public static function reset(): void
    {
        self::$values = null;
    }
}
