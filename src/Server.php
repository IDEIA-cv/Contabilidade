<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Modo de funcionamento e origem do pedido.
 *
 *  - local     (omissão) programa no próprio computador: abre sem palavra-passe enquanto não houver utilizadores.
 *              Com allow_remote (rede local), quem chega de outro computador tem sempre de entrar com utilizador.
 *  - servidor  instalação num servidor (Apache/cPanel, nuvem): utilizador e palavra-passe obrigatórios, HTTPS obrigatório,
 *              mensagens de erro sem pormenores internos, o primeiro contabilista é criado com um código de instalação.
 */
final class Server
{
    private const LOOPBACK = ['127.0.0.1', '::1'];

    public static function mode(): string
    {
        return Config::get('mode', 'local') === 'servidor' ? 'servidor' : 'local';
    }

    public static function isServer(): bool
    {
        return self::mode() === 'servidor';
    }

    /** O pedido chegou de um proxy configurado (o único caso em que X-Forwarded-* é de confiança). */
    private static function fromTrustedProxy(): bool
    {
        $proxies = (array) Config::get('trusted_proxies', []);
        return $proxies && in_array($_SERVER['REMOTE_ADDR'] ?? '', $proxies, true);
    }

    /** IP do cliente: o do pedido, ou (atrás de um proxy de confiança) o último endereço de X-Forwarded-For que não é do proxy. */
    public static function clientIp(): string
    {
        $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if (self::fromTrustedProxy() && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $proxies = (array) Config::get('trusted_proxies', []);
            $chain = array_reverse(array_map('trim', explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR'])));
            foreach ($chain as $hop) {
                if (filter_var($hop, FILTER_VALIDATE_IP) && !in_array($hop, $proxies, true)) {
                    return $hop;
                }
            }
        }
        return $ip;
    }

    /**
     * Pedido feito no próprio computador onde corre o PHP. Um pedido que chega pelo endereço local mas traz X-Forwarded-For
     * veio de fora através de um proxy (ex.: nginx à frente do Apache) e não conta como local.
     */
    public static function isLocalRequest(): bool
    {
        if (PHP_SAPI === 'cli' && !isset($_SERVER['REMOTE_ADDR'])) {
            return true; // scripts e testes
        }
        if (!self::fromTrustedProxy() && !empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            return false;
        }
        return in_array(self::clientIp(), self::LOOPBACK, true);
    }

    public static function isHttps(): bool
    {
        $https = strtolower((string) ($_SERVER['HTTPS'] ?? ''));
        if ($https !== '' && $https !== 'off') {
            return true;
        }
        if (($_SERVER['REQUEST_SCHEME'] ?? '') === 'https') {
            return true;
        }
        return self::fromTrustedProxy() && strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    }

    /** É preciso utilizador e palavra-passe: sempre no servidor; na rede local, para quem não está no próprio computador. */
    public static function requiresLogin(): bool
    {
        return self::isServer() || !self::isLocalRequest();
    }

    /** No servidor só se aceita HTTPS (exceto pedidos do próprio servidor, ex.: testes ou um proxy local). */
    public static function requiresHttps(): bool
    {
        return self::isServer() && !self::isLocalRequest() && !self::isHttps();
    }

    /** Pormenores internos (versões, caminhos de pastas) só para o próprio computador no modo local. */
    public static function exposeDetails(): bool
    {
        return !self::isServer() && self::isLocalRequest();
    }

    /** Cabeçalhos de segurança comuns a todas as respostas (página, API e ficheiros). */
    public static function headers(): void
    {
        if (headers_sent()) {
            return;
        }
        header_remove('X-Powered-By');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: no-referrer');
        header('X-Frame-Options: DENY');
        if (self::isHttps() && self::isServer()) {
            header('Strict-Transport-Security: max-age=31536000');
        }
    }

    // ------------------------------------------------------------------ código de instalação (primeiro contabilista)

    private static function setupCodeFile(): string
    {
        return Companies::dataDir() . '/codigo-instalacao.txt';
    }

    /** Código exigido para criar o primeiro utilizador no modo servidor: IDEIA_SETUP_CODE ou um gerado na pasta de dados. */
    public static function setupCode(): string
    {
        $code = (string) Config::get('setup_code', '');
        if ($code !== '') {
            return $code;
        }
        $f = self::setupCodeFile();
        if (is_file($f)) {
            $code = trim((string) file_get_contents($f));
            if ($code !== '') {
                return $code;
            }
        }
        $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        $code = '';
        for ($i = 0; $i < 12; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)] . ($i % 4 === 3 && $i < 11 ? '-' : '');
        }
        if (@file_put_contents($f, $code . "\n", LOCK_EX) === false) {
            throw new UserError('Não foi possível criar o código de instalação: a pasta de dados não tem permissão de escrita.');
        }
        @chmod($f, 0600);
        return $code;
    }

    public static function checkSetupCode(string $given): void
    {
        $norm = static fn(string $c) => strtoupper(preg_replace('/[\s-]+/', '', $c));
        $expected = $norm(self::setupCode()); // cria o ficheiro com o código, se ainda não existir
        if ($given === '' || !hash_equals($expected, $norm($given))) {
            Auth::log('instalacao.codigo_errado', [], null);
            usleep(700000);
            throw new UserError('Código de instalação errado. Veja o ficheiro codigo-instalacao.txt na pasta de dados do servidor (ou a variável IDEIA_SETUP_CODE).');
        }
    }

    /** Depois de criado o primeiro contabilista o código gerado deixa de servir. */
    public static function clearSetupCode(): void
    {
        $f = self::setupCodeFile();
        if (is_file($f)) {
            @unlink($f);
        }
    }

    /** Referência curta para um erro interno (mostrada ao utilizador e escrita no registo do servidor). */
    public static function errorRef(): string
    {
        return strtoupper(bin2hex(random_bytes(4)));
    }
}
