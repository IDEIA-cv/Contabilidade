<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Cópias encriptadas do ficheiro da empresa (.ideia).
 *
 * Formato (versão 1): "IDEIAENC" + versão (1 byte) + iterações PBKDF2 (4 bytes, big-endian)
 * + sal (16) + IV (12) + etiqueta GCM (16) + dados cifrados.
 * Chave: PBKDF2-HMAC-SHA256 da palavra-passe; cifra: AES-256-GCM (autenticada, por isso uma
 * palavra-passe errada ou um ficheiro alterado são recusados, nunca dão dados errados).
 * O cabeçalho entra como dados autenticados (AAD).
 */
final class Crypto
{
    public const MAGIC = 'IDEIAENC';
    private const VERSION = 1;
    private const ITERATIONS = 200000;
    private const HEADER = 8 + 1 + 4 + 16 + 12 + 16;

    public static function available(): bool
    {
        return function_exists('openssl_encrypt') && in_array('aes-256-gcm', openssl_get_cipher_methods(), true);
    }

    public static function isEncrypted(string $head): bool
    {
        return str_starts_with($head, self::MAGIC);
    }

    public static function checkPassword(string $password): void
    {
        if (mb_strlen($password) < 8) {
            throw new UserError('A palavra-passe da cópia encriptada deve ter pelo menos 8 caracteres.');
        }
    }

    public static function encrypt(string $plain, string $password, int $iterations = self::ITERATIONS): string
    {
        self::requireOpenssl();
        self::checkPassword($password);
        $salt = random_bytes(16);
        $iv = random_bytes(12);
        $aad = self::MAGIC . chr(self::VERSION) . pack('N', $iterations) . $salt . $iv;
        $key = hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
        $tag = '';
        $cipher = openssl_encrypt($plain, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad, 16);
        if ($cipher === false) {
            throw new UserError('Não foi possível encriptar a cópia.');
        }
        return $aad . $tag . $cipher;
    }

    public static function decrypt(string $data, string $password): string
    {
        self::requireOpenssl();
        if (!self::isEncrypted($data) || strlen($data) < self::HEADER) {
            throw new UserError('O ficheiro não é uma cópia encriptada do IDEIA.');
        }
        $version = ord($data[8]);
        if ($version !== self::VERSION) {
            throw new UserError('Esta cópia encriptada foi criada por uma versão mais recente do IDEIA. Atualize a aplicação.');
        }
        $iterations = unpack('N', substr($data, 9, 4))[1];
        if ($iterations < 10000 || $iterations > 5000000) {
            throw new UserError('Cópia encriptada danificada (cabeçalho inválido).');
        }
        $salt = substr($data, 13, 16);
        $iv = substr($data, 29, 12);
        $tag = substr($data, 41, 16);
        $aad = substr($data, 0, 41);
        $key = hash_pbkdf2('sha256', $password, $salt, $iterations, 32, true);
        $plain = openssl_decrypt(substr($data, self::HEADER), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, $aad);
        if ($plain === false) {
            throw new UserError('Palavra-passe errada, ou o ficheiro foi alterado ou está danificado.');
        }
        return $plain;
    }

    private static function requireOpenssl(): void
    {
        if (!self::available()) {
            throw new UserError('O PHP deste computador não tem a extensão openssl, necessária para as cópias encriptadas.');
        }
    }
}
