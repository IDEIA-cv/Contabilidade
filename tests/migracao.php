<?php
declare(strict_types=1);

/**
 * Migração a partir de versões antigas (salvaguarda das atualizações, docs/22): abre com a versão ATUAL as empresas
 * criadas por uma versão anterior e confirma que nada se perdeu.
 *
 *   php tests/migracao.php <pasta de dados criada pela versão antiga> [rótulo]
 *
 * Para cada .ideia: contagens de linhas por tabela antes e depois (iguais), esquema na versão atual, uma cópia
 * "antes-esquema" quando o esquema mudou, PRAGMA integrity_check, cadeias de integridade dos lançamentos e das vendas.
 * Usado por tests/migracao.sh (últimas 5 versões do develop) no CI.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('IDEIA_TESTS', true);
require __DIR__ . '/../src/bootstrap.php';

use Ideia\Companies;
use Ideia\Config;
use Ideia\Db;
use Ideia\Ledger;
use Ideia\Sales;

$dir = rtrim((string) ($argv[1] ?? ''), '/\\');
$label = (string) ($argv[2] ?? basename($dir));
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "Uso: php tests/migracao.php <pasta de dados> [rótulo]\n");
    exit(2);
}
Config::override(['data_dir' => $dir, 'backup_dir' => $dir . '/backups']);

$fail = 0;
$files = glob($dir . '/*.ideia') ?: [];
if (!$files) {
    fwrite(STDERR, "[$label] sem empresas em $dir\n");
    exit(1);
}
foreach ($files as $file) {
    $id = basename($file, '.ideia');
    $raw = new PDO('sqlite:' . $file);
    $raw->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $from = (int) $raw->query("SELECT value FROM meta WHERE key = 'schema_version'")->fetchColumn();
    $before = [];
    foreach ($raw->query("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) as $t) {
        // a auditoria e os metadados podem crescer ao abrir (migração registada): comparam-se os dados de negócio
        if (!in_array($t, ['audit_log', 'meta'], true)) {
            $before[$t] = (int) $raw->query("SELECT COUNT(*) FROM \"$t\"")->fetchColumn();
        }
    }
    $raw = null;

    $problems = [];
    try {
        $db = Companies::open($id);
        $to = (int) $db->meta('schema_version');
        if ($to !== Db::SCHEMA_VERSION) {
            $problems[] = "esquema ficou em v$to (esperado v" . Db::SCHEMA_VERSION . ')';
        }
        foreach ($before as $t => $n) {
            $now = (int) $db->value("SELECT COUNT(*) FROM \"$t\"");
            if ($now !== $n) {
                $problems[] = "tabela $t: $n linhas antes, $now depois";
            }
        }
        if (($ic = (string) $db->value('PRAGMA integrity_check')) !== 'ok') {
            $problems[] = "integrity_check: $ic";
        }
        $chain = Ledger::verifyChain($db);
        if (empty($chain['ok'])) {
            $problems[] = 'cadeia dos lançamentos quebrada';
        }
        $sales = Sales::verifyChain($db);
        if (empty($sales['ok'])) {
            $problems[] = 'cadeia das vendas: ' . implode('; ', array_slice((array) ($sales['errors'] ?? []), 0, 3));
        }
        if ($from < Db::SCHEMA_VERSION && !glob($dir . '/backups/' . $id . '_antes-esquema-v' . $from . '-v' . Db::SCHEMA_VERSION . '_*')) {
            $problems[] = 'sem cópia antes da migração do esquema';
        }
    } catch (Throwable $e) {
        $problems[] = get_class($e) . ': ' . $e->getMessage();
    }
    $rows = array_sum($before);
    if ($problems) {
        $fail++;
        echo "FALHOU [$label] $id (v$from → v" . Db::SCHEMA_VERSION . ", $rows linhas):\n  - " . implode("\n  - ", $problems) . "\n";
    } else {
        echo "ok [$label] $id: v$from → v" . Db::SCHEMA_VERSION . ", $rows linhas iguais, cadeias e integridade ok\n";
    }
}
exit($fail ? 1 : 0);
