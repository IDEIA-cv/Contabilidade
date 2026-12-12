<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Gestão dos ficheiros das empresas na pasta de dados. Cada empresa = um ficheiro <id>.ideia.
 */
final class Companies
{
    public static function dataDir(): string
    {
        $dir = (string) Config::get('data_dir', IDEIA_ROOT . '/data');
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new UserError("Não foi possível criar a pasta de dados: {$dir}");
        }
        return $dir;
    }

    public static function validId(string $id): bool
    {
        return (bool) preg_match('/^[a-z0-9][a-z0-9_-]{0,63}$/', $id);
    }

    public static function path(string $id): string
    {
        if (!self::validId($id)) {
            throw new UserError('Identificador de empresa inválido.');
        }
        return self::dataDir() . '/' . $id . '.ideia';
    }

    public static function open(string $id): Db
    {
        return new Db(self::path($id));
    }

    public static function list(): array
    {
        $out = [];
        foreach (glob(self::dataDir() . '/*.ideia') ?: [] as $file) {
            $id = basename($file, '.ideia');
            if (!self::validId($id)) {
                continue;
            }
            try {
                $db = new Db($file);
                $out[] = [
                    'id' => $id,
                    'name' => $db->meta('company_name') ?? $id,
                    'nif' => $db->meta('company_nif'),
                    'years' => array_map('intval', array_column($db->all('SELECT year FROM fiscal_years ORDER BY year'), 'year')),
                    'size' => filesize($file),
                    'modified' => date('Y-m-d H:i', (int) filemtime($file)),
                ];
            } catch (\Throwable $e) {
                BugCatcher::notify($e);
                $out[] = ['id' => $id, 'name' => $id, 'error' => 'Ficheiro ilegível: ' . $e->getMessage()];
            }
        }
        usort($out, static fn($a, $b) => strcmp($a['name'], $b['name']));
        return $out;
    }

    public static function slug(string $name): string
    {
        $s = strtolower(trim($name));
        $s = strtr($s, ['á'=>'a','à'=>'a','â'=>'a','ã'=>'a','é'=>'e','ê'=>'e','í'=>'i','ó'=>'o','ô'=>'o','õ'=>'o','ú'=>'u','ç'=>'c']);
        $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
        $s = trim($s, '-');
        return substr($s !== '' ? $s : 'empresa', 0, 40);
    }

    /**
     * Cria um ficheiro de empresa com plano de contas, diários, códigos de IVA e o primeiro exercício.
     */
    public static function create(array $data): array
    {
        $name = trim((string) ($data['name'] ?? ''));
        if ($name === '') {
            throw new UserError('Indique o nome da empresa.');
        }
        $nif = preg_replace('/\D/', '', (string) ($data['nif'] ?? '')) ?? '';
        if ($nif !== '' && strlen($nif) !== 9) {
            throw new UserError('O NIF deve ter 9 dígitos.');
        }
        $year = (int) ($data['year'] ?? date('Y'));
        if ($year < 1990 || $year > 2100) {
            throw new UserError('Exercício inválido.');
        }
        $base = self::slug($name);
        $id = $base;
        $n = 2;
        while (is_file(self::path($id))) {
            $id = $base . '-' . $n++;
        }
        $db = new Db(self::path($id), true);
        $db->transaction(static function () use ($db, $name, $nif, $year, $data) {
            $db->setMeta('company_name', $name);
            $db->setMeta('company_nif', $nif);
            $db->setMeta('company_address', (string) ($data['address'] ?? ''));
            $db->setMeta('company_city', (string) ($data['city'] ?? ''));
            $db->setMeta('currency', 'CVE');
            $db->setMeta('created_at', date('c'));
            Ledger::seedChart($db, require IDEIA_ROOT . '/database/sncrf.php');
            Ledger::seedDefaults($db);
            Regime::initial($db, (string) ($data['regime'] ?? Regime::ORGANIZADA), isset($data['rempe_category']) ? (string) $data['rempe_category'] : null);
            Ledger::createFiscalYear($db, $year);
            $db->audit('empresa.criada', ['name' => $name, 'year' => $year]);
        });
        return ['id' => $id, 'name' => $name];
    }

    /** Cópia consistente do ficheiro (VACUUM INTO). Devolve o caminho da cópia. */
    /** Número de cópias automáticas mantidas por empresa (as manuais nunca são apagadas). */
    public const AUTO_KEEP = 14;

    /**
     * Cópia automática: no máximo uma por dia, e só se houve alterações desde a última cópia.
     * Nunca faz falhar o pedido em curso; devolve o ficheiro criado ou null.
     */
    public static function autoBackup(string $id): ?string
    {
        if (!Config::get('auto_backup', true) || Updates::locked()) {
            return null; // durante uma atualização nada se escreve (as cópias dessa altura são as do atualizador)
        }
        try {
            $db = self::open($id);
            $last = $db->value("SELECT MAX(ts) FROM audit_log WHERE action = 'copia.seguranca'");
            if ($last && strtotime((string) $last . ' UTC') > time() - 86400) {
                return null;
            }
            $changed = $db->value("SELECT MAX(ts) FROM audit_log WHERE action <> 'copia.seguranca'");
            if ($last && (!$changed || $changed <= $last)) {
                return null;
            }
            $file = self::backup($id, null, true);
            $dir = dirname($file);
            $autos = glob($dir . '/' . $id . '_*_auto.ideia') ?: [];
            rsort($autos);
            foreach (array_slice($autos, self::AUTO_KEEP) as $old) {
                @unlink($old);
            }
            ExternalBackup::copyFile($file, $id); // segundo destino (pen, disco externo, pasta da nuvem), se configurado
            return $file;
        } catch (\Throwable $e) {
            error_log('[IDEIA] cópia automática falhou: ' . $e->getMessage());
            BugCatcher::notify($e);
            if (isset($db)) {
                Notifications::companyAlert($db, 'copia.falhou', 'A cópia automática de hoje falhou', $e instanceof UserError ? $e->getMessage() : 'Veja o diagnóstico da instalação.',
                    'empresa', 'urgente', 'evento:copia-falhou:' . date('Y-m-d'));
            }
            return null;
        }
    }

    public static function backup(string $id, ?string $targetDir = null, bool $auto = false): string
    {
        $db = self::open($id);
        $dir = $targetDir ?? (string) Config::get('backup_dir', self::dataDir() . '/backups');
        if (!is_dir($dir) && !mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new UserError("Não foi possível criar a pasta de cópias: {$dir}");
        }
        $base = $dir . '/' . $id . '_' . date('Ymd_His');
        $target = $base . ($auto ? '_auto' : '') . '.ideia';
        for ($n = 2; is_file($target); $n++) {
            $target = $base . '-' . $n . ($auto ? '_auto' : '') . '.ideia'; // duas cópias no mesmo segundo
        }
        self::snapshot($db, $target);
        $db->audit('copia.seguranca', ['file' => basename($target), 'automatica' => $auto]);
        return $target;
    }

    /** Cópia consistente (VACUUM INTO) verificada com integrity_check. */
    public static function snapshot(Db $db, string $target): void
    {
        Db::vacuumInto($db->pdo, $target);
    }

    /**
     * Cópia encriptada para descarregar (AES-256-GCM com a palavra-passe indicada).
     * A cópia em claro é temporária e apagada logo a seguir; nada fica na pasta de cópias.
     * Devolve [conteúdo encriptado, nome do ficheiro].
     */
    public static function encryptedBackup(string $id, string $password): array
    {
        Crypto::checkPassword($password);
        $db = self::open($id);
        $tmp = tempnam(sys_get_temp_dir(), 'ideia');
        @unlink($tmp); // VACUUM INTO exige que o destino não exista
        try {
            self::snapshot($db, $tmp);
            $content = Crypto::encrypt((string) file_get_contents($tmp), $password);
        } finally {
            @unlink($tmp);
        }
        $db->audit('copia.encriptada', ['bytes' => strlen($content)]);
        return [$content, $id . '_' . date('Ymd_His') . '_encriptada.ideia'];
    }

    /** Restaura (importa) um ficheiro .ideia enviado. Nunca substitui uma empresa existente. */
    public static function restore(string $tmpFile, string $originalName, string $password = ''): array
    {
        $fh = fopen($tmpFile, 'rb');
        $header = $fh ? fread($fh, 16) : '';
        if ($fh) {
            fclose($fh);
        }
        if (Crypto::isEncrypted((string) $header)) {
            if ($password === '') {
                throw new UserError('Esta cópia está encriptada. Indique a palavra-passe da cópia.');
            }
            $plainFile = tempnam(sys_get_temp_dir(), 'ideia');
            try {
                file_put_contents($plainFile, Crypto::decrypt((string) file_get_contents($tmpFile), $password));
                return self::restore($plainFile, $originalName);
            } finally {
                @unlink($plainFile);
            }
        }
        if ($header !== "SQLite format 3\0") {
            throw new UserError('O ficheiro não é um ficheiro de empresa válido (.ideia).');
        }
        $damaged = 'O ficheiro está danificado e não pode ser aberto (por exemplo, a cópia ficou incompleta). Use outra cópia de segurança.';
        try {
            $probe = new Db($tmpFile);
            if ($probe->meta('app') !== 'IDEIA Contabilidade') {
                throw new UserError('O ficheiro não foi criado pelo IDEIA Contabilidade.');
            }
            if ($probe->value('PRAGMA integrity_check') !== 'ok') {
                throw new UserError($damaged);
            }
            $name = (string) ($probe->meta('company_name') ?? pathinfo($originalName, PATHINFO_FILENAME));
            $nif = (string) $probe->meta('company_nif');
            unset($probe);
        } catch (\PDOException $e) {
            // ex.: "database disk image is malformed" quando o ficheiro foi cortado a meio
            throw new UserError($damaged);
        }
        // já existe uma empresa com o mesmo nome e NIF: a cópia fica com um nome distinto para não se trabalhar na errada
        $same = array_filter(self::list(), static fn($c) => ($c['name'] ?? '') === $name && (string) ($c['nif'] ?? '') === $nif);
        $base = self::slug($name);
        $id = $base;
        $n = 2;
        while (is_file(self::path($id))) {
            $id = $base . '-' . $n++;
        }
        if (!copy($tmpFile, self::path($id))) {
            throw new UserError('Não foi possível gravar o ficheiro na pasta de dados.');
        }
        $db = self::open($id);
        if ($same) {
            $name .= ' (cópia de ' . date('d/m/Y H:i') . ')';
            $db->setMeta('company_name', $name);
        }
        // a cadeia de integridade é sempre recalculada (não se confia na verificação guardada no próprio ficheiro)
        $db->setMeta('chain_check', '');
        $db->setMeta('integrity_check', '');
        $check = Integrity::check($db); // v0.24: com falhas a cópia fica bloqueada até ao relato técnico (DL 79/2020, art. 9.º)
        $db->audit('empresa.restaurada', ['from' => $originalName, 'cadeia_ok' => $check['ok']]);
        return ['id' => $id, 'name' => $name, 'chain_ok' => (bool) $check['ok'], 'locked' => !$check['ok'], 'renamed' => (bool) $same];
    }
}
