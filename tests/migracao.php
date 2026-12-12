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
use Ideia\FiscalParams;
use Ideia\Ledger;
use Ideia\Sales;

$dir = rtrim((string) ($argv[1] ?? ''), '/\\');
$label = (string) ($argv[2] ?? basename($dir));
if ($dir === '' || !is_dir($dir)) {
    fwrite(STDERR, "Uso: php tests/migracao.php <pasta de dados> [rótulo]\n");
    exit(2);
}
Config::override(['data_dir' => $dir, 'backup_dir' => $dir . '/backups']);

/** Forma do esquema: tabela.coluna (tipo, NOT NULL), índices e gatilhos. */
function schemaShape(Db $db): array
{
    $out = [];
    foreach ($db->all("SELECT type, name, tbl_name FROM sqlite_master WHERE name NOT LIKE 'sqlite_%'") as $o) {
        if ($o['type'] === 'table') {
            $out["tabela {$o['name']}"] = 1;
            foreach ($db->all("PRAGMA table_info(\"{$o['name']}\")") as $c) {
                $out["coluna {$o['name']}.{$c['name']}"] = 1;
            }
        } elseif ($o['type'] === 'index') {
            $out["índice {$o['name']}"] = 1;
        } elseif ($o['type'] === 'trigger') {
            $out["proteção {$o['name']}"] = 1;
        }
    }
    return $out;
}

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
    // tipos de abono: a aplicação acrescenta os tipos novos de cada versão (ex.: v18 isenção de horário, nocturno, turno)
    $itemCodes = in_array('payroll_items', array_keys($before), true) ? $raw->query('SELECT code FROM payroll_items')->fetchAll(PDO::FETCH_COLUMN) : [];
    // plano de contas: a v19 acrescenta as subcontas de sócios (Partners::ACCOUNTS) e nada mais
    $accCodes = $raw->query('SELECT code FROM accounts')->fetchAll(PDO::FETCH_COLUMN);
    // parâmetros fiscais antes da v17 (meta fp_*): têm de dar o mesmo valor depois, no passado e hoje
    $fp = [];
    foreach ($raw->query("SELECT key, value FROM meta WHERE key LIKE 'fp_%' AND value <> ''")->fetchAll(PDO::FETCH_KEY_PAIR) as $k => $v) {
        $fp[substr($k, 3)] = $v;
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
            if ($t === 'payroll_items') {
                $codes = array_column($db->all('SELECT code FROM payroll_items'), 'code');
                $added = array_diff($codes, $itemCodes);
                $seeded = array_column(\Ideia\Payroll::DEFAULT_ITEMS, 0);
                if (array_diff($itemCodes, $codes) || array_diff($added, $seeded)) {
                    $problems[] = "tabela $t: tipos de abono perdidos ou inesperados (" . implode(', ', array_merge(array_diff($itemCodes, $codes), array_diff($added, $seeded))) . ')';
                }
                continue;
            }
            if ($t === 'accounts') {
                $codes = array_column($db->all('SELECT code FROM accounts'), 'code');
                $added = array_diff($codes, $accCodes);
                if (array_diff($accCodes, $codes) || array_diff($added, array_map('strval', array_keys(\Ideia\Partners::ACCOUNTS)))) {
                    $problems[] = "tabela $t: contas perdidas ou inesperadas (" . implode(', ', array_merge(array_diff($accCodes, $codes), array_diff($added, array_map('strval', array_keys(\Ideia\Partners::ACCOUNTS))))) . ')';
                }
                continue;
            }
            if ($now !== $n) {
                $problems[] = "tabela $t: $n linhas antes, $now depois";
            }
        }
        foreach ($fp as $k => $v) {
            if ($from >= 17 || !isset(FiscalParams::DEFS[$k])) {
                continue;
            }
            $want = FiscalParams::DEFS[$k][1] === 'table' ? json_decode($v, true) : (in_array(FiscalParams::DEFS[$k][1], ['rate', 'money'], true) ? (int) $v : $v);
            foreach (['2000-01-01', date('Y-m-d')] as $day) {
                if (FiscalParams::get($db, $k, $day) != $want) {
                    $problems[] = "parâmetro fiscal $k mudou na migração ($day)";
                }
            }
        }
        // esquema igual ao de um ficheiro novo: as mesmas tabelas, colunas, índices e proteções (nada esquecido na migração)
        $fresh = new Db(sys_get_temp_dir() . '/ideia-esquema-' . getmypid() . '.ideia', true);
        foreach (array_diff_assoc(schemaShape($fresh), schemaShape($db)) as $k => $_) {
            $problems[] = "esquema: falta {$k} (existe num ficheiro novo)";
        }
        foreach (array_diff_assoc(schemaShape($db), schemaShape($fresh)) as $k => $_) {
            if (!str_starts_with($k, 'índice ') && !str_starts_with($k, 'coluna ')) { // índices e colunas antigas a mais não fazem mal
                $problems[] = "esquema: {$k} não existe num ficheiro novo";
            }
        }
        @unlink($fresh->path);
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
