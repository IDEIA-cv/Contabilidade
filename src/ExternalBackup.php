<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Cópias fora deste computador: um segundo destino escolhido pelo cliente (pen, disco externo, pasta do OneDrive,
 * Google Drive ou Dropbox) que recebe também a cópia automática diária, e o lembrete "Última cópia fora deste
 * computador" (verde até 7 dias, amarelo até 30, vermelho depois ou nunca).
 *
 * As cópias automáticas normais ficam no mesmo disco e não protegem contra avaria, roubo ou vírus.
 */
final class ExternalBackup
{
    public const KEEP = 14;
    public const OK_DAYS = 7;
    public const WARN_DAYS = 30;

    private static function file(): string
    {
        return Companies::dataDir() . '/copia-externa.json';
    }

    public static function dir(): ?string
    {
        $f = self::file();
        $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
        $dir = is_array($d) ? trim((string) ($d['dir'] ?? '')) : '';
        return $dir !== '' ? $dir : null;
    }

    public static function status(): array
    {
        $dir = self::dir();
        $last = System::lastExternalBackup();
        $days = $last ? (int) floor((time() - strtotime((string) $last['ts'])) / 86400) : null;
        return [
            'dir' => $dir,
            'configured' => $dir !== null,
            'reachable' => $dir !== null && is_dir($dir) && is_writable($dir),
            'last' => $last,
            'days' => $days,
            'level' => $days === null ? 'nunca' : ($days <= self::OK_DAYS ? 'ok' : ($days <= self::WARN_DAYS ? 'aviso' : 'alerta')),
            'server' => Server::isServer(),
        ];
    }

    /** Define (ou retira, com '') o segundo destino. Tem de existir, aceitar escrita e ficar fora da pasta de dados. */
    public static function save(string $dir): array
    {
        $dir = rtrim(trim($dir), '/\\');
        if ($dir === '') {
            @unlink(self::file());
            return self::status();
        }
        $isAbs = str_starts_with($dir, '/') || preg_match('#^[a-z]:[\\\\/]#i', $dir) || str_starts_with($dir, '\\\\');
        if (!$isAbs) {
            throw new UserError('Indique o caminho completo da pasta (ex.: D:\Cópias IDEIA, /Volumes/PEN/IDEIA ou a pasta do OneDrive).');
        }
        if (!is_dir($dir)) {
            throw new UserError('A pasta não existe ou não está ligada a este computador (a pen ou o disco estão ligados?).');
        }
        $norm = static fn(string $p) => rtrim(str_replace('\\', '/', (string) (realpath($p) ?: $p)), '/') . '/';
        if (str_starts_with($norm($dir), $norm(Companies::dataDir())) || str_starts_with($norm(Companies::dataDir()), $norm($dir))) {
            throw new UserError('Escolha uma pasta fora da pasta de dados do programa (de preferência noutro disco).');
        }
        $probe = $dir . '/.ideia-teste-' . bin2hex(random_bytes(4));
        if (@file_put_contents($probe, 'ok') === false) {
            throw new UserError('O programa não consegue escrever nessa pasta.');
        }
        @unlink($probe);
        if (@file_put_contents(self::file(), json_encode(['dir' => $dir, 'by' => Auth::author(), 'at' => date('Y-m-d H:i:s')], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false) {
            throw new UserError('Não foi possível gravar a definição na pasta de dados.');
        }
        return self::status();
    }

    /** Copia um ficheiro de cópia para o segundo destino (silencioso se não estiver configurado ou ligado). */
    public static function copyFile(string $file, string $id): bool
    {
        $dir = self::dir();
        if ($dir === null || !is_dir($dir) || !is_writable($dir)) {
            return false;
        }
        $target = $dir . '/' . basename($file);
        $tmp = $target . '.parcial';
        if (!@copy($file, $tmp) || hash_file('sha256', $tmp) !== hash_file('sha256', $file) || !@rename($tmp, $target)) {
            @unlink($tmp);
            return false;
        }
        $autos = glob($dir . '/' . $id . '_*_auto.ideia') ?: [];
        rsort($autos);
        foreach (array_slice($autos, self::KEEP) as $old) {
            @unlink($old);
        }
        System::markExternalBackup('pasta externa');
        return true;
    }

    /** "Guardar agora": cópia verificada de cada empresa para o segundo destino. */
    public static function copyAll(): array
    {
        $dir = self::dir();
        if ($dir === null) {
            throw new UserError('Escolha primeiro a pasta fora deste computador (pen, disco externo ou pasta da nuvem).');
        }
        if (!is_dir($dir) || !is_writable($dir)) {
            throw new UserError("A pasta {$dir} não está disponível. Ligue a pen ou o disco e tente de novo.");
        }
        $done = [];
        foreach (Companies::list() as $c) {
            if (!empty($c['error'])) {
                continue;
            }
            $file = Companies::backup($c['id']);
            if (!self::copyFile($file, $c['id'])) {
                throw new UserError("Não foi possível copiar {$c['name']} para {$dir}.");
            }
            $done[] = $c['name'];
        }
        return ['copied' => $done] + self::status();
    }

    /** Notificação de sistema quando nunca houve cópia fora do computador ou a última tem mais de 30 dias. */
    public static function syncNotification(): void
    {
        try {
            $pdo = Notifications::systemPdo();
            $s = self::status();
            $where = $s['server'] ? 'fora do servidor' : 'fora deste computador';
            if (!glob(Companies::dataDir() . '/*.ideia') || in_array($s['level'], ['ok', 'aviso'], true)) {
                Notifications::resolve($pdo, 'sistema:copia-externa');
                return;
            }
            $title = $s['days'] === null ? "Ainda não guardou nenhuma cópia {$where}" : "A última cópia {$where} tem {$s['days']} dias";
            Notifications::state($pdo, 'sistema:copia-externa', 'copia.externa', $title,
                'Se o computador avariar ou for roubado, só uma cópia guardada noutro sítio permite recuperar os dados. Escolha uma pen, um disco externo ou uma pasta da nuvem em Empresa e cópias.',
                'empresa', 'atencao', ['admin']);
        } catch (\Throwable $e) {
            BugCatcher::notify($e, 'warning', false);
        }
    }
}
