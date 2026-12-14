<?php
declare(strict_types=1);

/**
 * Prepara uma cópia de uma empresa para o teste de injeção de código: acrescenta HTML a todos os textos que o utilizador
 * escreve e que não entram na cadeia de integridade (empresa, terceiros, artigos, contas, trabalhadores, imobilizado,
 * avenças, sócios). Depois: XSS=1 node tests/quality/crawl.mjs falha se algum ecrã criar elementos a partir desses textos.
 *   php tests/quality/xss-prepare.php <empresa.ideia> <cópia.ideia>
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
[$from, $to] = [$argv[1] ?? '', $argv[2] ?? ''];
if (!is_file($from) || $to === '') {
    fwrite(STDERR, "Uso: php tests/quality/xss-prepare.php <empresa.ideia> <cópia.ideia>\n");
    exit(2);
}
copy($from, $to);
$p = new PDO('sqlite:' . $to, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
const X = '"\'><img src=x data-xss=1><svg data-xss=1></svg>';
$n = 0;
foreach ($p->query("SELECT key FROM meta WHERE key LIKE 'company_%' AND key NOT IN ('company_nif', 'company_logo', 'company_legal_form', 'company_capital_cents')") as $r) {
    $n += $p->exec("UPDATE meta SET value = COALESCE(value, '') || " . $p->quote(X) . " WHERE key = " . $p->quote($r['key']));
}
$cols = [
    'third_parties' => ['name', 'address', 'city'], 'items' => ['name'], 'item_families' => ['name'], 'accounts' => ['name'],
    'employees' => ['name', 'job_title'], 'fixed_assets' => ['description'], 'sales_recurring' => ['name'], 'partners' => ['name'],
    'journals' => ['name'], 'vat_codes' => ['description'],
];
foreach ($cols as $t => $cs) {
    $have = array_column($p->query("PRAGMA table_info('$t')")->fetchAll(PDO::FETCH_ASSOC), 'name');
    foreach ($cs as $c) {
        if (in_array($c, $have, true)) {
            $n += $p->exec("UPDATE {$t} SET {$c} = COALESCE({$c}, '') || " . $p->quote(X));
        }
    }
}
echo "{$n} textos com HTML em {$to}\n";
