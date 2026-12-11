<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Termos de utilização (resources/termos/termos.md): aceites uma vez por instalação, por um administrador, e de novo
 * quando a versão muda. A aceitação fica em <dados>/termos.json (quem, quando, que versão).
 */
final class Terms
{
    /** Aumentar quando o texto mudar: o programa volta a pedir a aceitação. */
    public const VERSION = 1;

    private static function file(): string
    {
        return Companies::dataDir() . '/termos.json';
    }

    private static function read(): array
    {
        $f = self::file();
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        return is_array($d) ? $d : [];
    }

    public static function text(): string
    {
        return (string) file_get_contents(IDEIA_ROOT . '/resources/termos/termos.md');
    }

    public static function accepted(): bool
    {
        return (int) (self::read()['version'] ?? 0) >= self::VERSION;
    }

    public static function status(): array
    {
        $d = self::read();
        return [
            'version' => self::VERSION,
            'accepted' => self::accepted(),
            'accepted_by' => $d['by'] ?? null,
            'accepted_at' => $d['at'] ?? null,
            'can_accept' => Auth::role() === 'admin',
            'text' => self::text(),
        ];
    }

    public static function accept(int $version): array
    {
        if ($version !== self::VERSION) {
            throw new UserError('Os termos mudaram entretanto. Recarregue a página e leia a versão atual.');
        }
        if (Auth::role() !== 'admin') {
            throw new UserError('Os termos têm de ser aceites pelo administrador (contabilista).', 403);
        }
        $d = self::read();
        $history = is_array($d['history'] ?? null) ? $d['history'] : [];
        $entry = ['version' => self::VERSION, 'by' => Auth::author() ?? 'este computador', 'at' => date('Y-m-d H:i:s'), 'app' => IDEIA_VERSION];
        $history[] = $entry;
        $data = $entry + ['history' => array_slice($history, -20)];
        if (@file_put_contents(self::file(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
            throw new UserError('Não foi possível gravar a aceitação dos termos na pasta de dados.');
        }
        Auth::log('termos.aceites', ['versao' => self::VERSION]);
        return self::status();
    }
}
