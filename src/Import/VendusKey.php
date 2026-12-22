<?php
declare(strict_types=1);

namespace Ideia\Import;

use Ideia\Companies;
use Ideia\Crypto;
use Ideia\Db;
use Ideia\Server;
use Ideia\UserError;

/**
 * Chave da API do Vendus guardada neste computador, só se o utilizador o pedir (v0.31).
 *
 * Fica na pasta de dados, em <dados>/chaves/, fora do ficheiro .ideia: não vai nas cópias da empresa, nas cópias automáticas
 * nem na cópia externa, que só levam ficheiros .ideia. Está encriptada (AES-256-GCM) com um segredo desta instalação, ligado
 * também à empresa, ao NIF e à posição do ficheiro no disco: quem copiar a pasta para outro sítio tem de voltar a colar a chave.
 * Não protege de quem usa este computador com a mesma conta. No modo servidor não está disponível.
 *
 * A chave nunca é devolvida ao browser: o ecrã só sabe se há uma guardada.
 */
final class VendusKey
{
    private static function dir(): string
    {
        return Companies::dataDir() . '/chaves';
    }

    private static function file(Db $db): string
    {
        return self::dir() . '/vendus-' . basename($db->path, '.ideia') . '.json';
    }

    public static function available(): bool
    {
        return !Server::isServer() && Crypto::available();
    }

    /** @return array{available: bool, saved: bool, saved_at: ?string} */
    public static function status(Db $db): array
    {
        $on = self::available() && self::read($db) !== null;
        $f = self::file($db);
        return ['available' => self::available(), 'saved' => $on, 'saved_at' => $on ? date('Y-m-d H:i:s', (int) filemtime($f)) : null];
    }

    /** A chave guardada, ou null se não houver ou já não se conseguir abrir (pasta copiada, NIF mudado, ficheiro alterado). */
    public static function read(Db $db): ?string
    {
        $f = self::file($db);
        if (!self::available() || !is_file($f)) {
            return null;
        }
        $d = json_decode((string) @file_get_contents($f), true);
        $raw = is_array($d) ? base64_decode((string) ($d['k'] ?? ''), true) : false;
        $secret = self::secret(false);
        if ($raw === false || strlen($raw) < 29 || $secret === null) {
            return null;
        }
        $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', $secret, OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16), self::owner($db));
        return $plain === false ? null : $plain;
    }

    public static function save(Db $db, #[\SensitiveParameter] string $key): void
    {
        if (!self::available()) {
            throw new UserError('Nesta instalação a chave do Vendus não pode ficar guardada. Cole-a sempre que importar.');
        }
        $key = trim($key);
        if (self::read($db) === $key) {
            return;
        }
        $iv = random_bytes(12);
        $tag = '';
        $cipher = openssl_encrypt($key, 'aes-256-gcm', (string) self::secret(true), OPENSSL_RAW_DATA, $iv, $tag, self::owner($db), 16);
        if ($cipher === false) {
            throw new UserError('Não foi possível encriptar a chave do Vendus.');
        }
        self::write(self::file($db), (string) json_encode(['k' => base64_encode($iv . $tag . $cipher)]));
        $db->audit('vendus.chave_guardada');
    }

    public static function forget(Db $db): void
    {
        $f = self::file($db);
        if (!is_file($f)) {
            return;
        }
        if (!@unlink($f)) {
            throw new UserError('Não foi possível apagar a chave guardada. Tente de novo.');
        }
        $db->audit('vendus.chave_apagada');
    }

    private static function owner(Db $db): string
    {
        return 'vendus|' . basename($db->path, '.ideia') . '|' . (string) $db->meta('company_nif');
    }

    /** Chave de cifra: segredo aleatório desta instalação, misturado com o número do ficheiro no disco (muda ao copiar). */
    private static function secret(bool $create): ?string
    {
        $f = self::dir() . '/segredo';
        if (!is_file($f)) {
            if (!$create) {
                return null;
            }
            self::write($f, bin2hex(random_bytes(32)));
        }
        clearstatcache(true, $f);
        $s = trim((string) @file_get_contents($f));
        return strlen($s) === 64 ? hash_pbkdf2('sha256', $s, 'ideia-vendus|' . (string) @fileinode($f), 100000, 32, true) : null;
    }

    private static function write(string $file, #[\SensitiveParameter] string $content): void
    {
        $dir = self::dir();
        if (!is_dir($dir)) {
            @mkdir($dir, 0700, true);
            @file_put_contents($dir . '/.htaccess', "Require all denied\nDeny from all\n");
        }
        $old = umask(0077);
        $ok = @file_put_contents($file, $content, LOCK_EX) !== false;
        umask($old);
        if (!$ok) {
            throw new UserError('Não foi possível guardar a chave: o programa não consegue escrever na pasta de dados.');
        }
        @chmod($file, 0600);
    }
}
