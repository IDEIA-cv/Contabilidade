<?php
declare(strict_types=1);

/**
 * Fuzz da API (revisão de qualidade): cada ação de src/Api.php recebe pedidos com dados vazios, inexistentes, com tipos
 * errados, listas no lugar de valores, textos enormes e caracteres de controlo. Falha se alguma resposta for 5xx, não
 * for JSON (ou um download), ou se o PHP escrever avisos no registo de erros.
 *
 *   php tests/quality/api-fuzz.php http://127.0.0.1:8765 <empresa> <registo-de-erros-do-php>
 *
 * O servidor deve correr com uma pasta de dados descartável (as ações de escrita são chamadas a sério).
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
[$base, $company, $log] = [$argv[1] ?? 'http://127.0.0.1:8765', $argv[2] ?? 'empresa-demonstracao-lda', $argv[3] ?? ''];
$src = (string) file_get_contents(__DIR__ . '/../../src/Api.php');
preg_match_all("/case '([a-z_]+(?:\.[a-z_]+)?)'/", $src, $m);
$actions = array_values(array_unique($m[1]));
// ações que mudam o estado global e deixariam o resto do fuzz sem sentido
$skip = ['auth.setup', 'auth.logout', 'auth.disable', 'updates.start', 'updates.rollback', 'updates.resume', 'companies.restore', 'system.reset'];
$payloads = [
    'vazio' => [],
    'inexistente' => ['id' => 999999, 'year' => 1999, 'code' => 'XX', 'date' => '2025-02-31', 'account' => '999999'],
    'tipos' => ['id' => 'abc', 'year' => 'x', 'from' => 'y', 'to' => -5, 'date' => 12, 'lines' => 'texto', 'amount' => true],
    'listas' => ['id' => [1], 'year' => [2025], 'date' => ['a'], 'name' => ['x'], 'lines' => [[1, 2]], 'description' => ['y']],
    'grande' => ['id' => PHP_INT_MAX, 'year' => 99999999, 'amount' => '9' . str_repeat('9', 40), 'name' => str_repeat('A', 70000), 'qty' => 1e308],
    'controlo' => ['name' => "a\0b\x1b<script>", 'description' => "\u{202E}x", 'nif' => "1\n2", 'date' => '0000-00-00', 'email' => '"@'],
];
$cookie = tempnam(sys_get_temp_dir(), 'fz');
$req = function (string $action, array $body, string $method) use ($base, $company, $cookie): array {
    $ch = curl_init();
    $q = ['action' => $action, 'c' => $company];
    if ($method === 'GET') {
        $q += array_map(fn($v) => is_array($v) ? json_encode($v) : (string) (is_bool($v) ? (int) $v : $v), $body);
    }
    curl_setopt_array($ch, [
        CURLOPT_URL => $base . '/api.php?' . http_build_query($q),
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 60, CURLOPT_COOKIEJAR => $cookie, CURLOPT_COOKIEFILE => $cookie,
        CURLOPT_HTTPHEADER => ['X-Requested-With: IDEIA', 'Content-Type: application/json'],
    ]);
    if ($method === 'POST') {
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, json_encode($body, JSON_INVALID_UTF8_SUBSTITUTE));
    }
    $out = (string) curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);
    return [$code, $type, $out];
};
$logSize = fn() => $log !== '' && is_file($log) ? filesize($log) : 0;
$fails = [];
$n = 0;
$typed = 0;
foreach ($actions as $a) {
    if (in_array($a, $skip, true)) {
        continue;
    }
    foreach ($payloads as $pn => $body) {
        foreach (['GET', 'POST'] as $method) {
            clearstatcache();
            $before = $logSize();
            [$code, $type, $out] = $req($a, $body, $method);
            $n++;
            clearstatcache();
            $added = $logSize() > $before ? (string) file_get_contents($log, false, null, $before) : '';
            // dados de tipo errado recusados com 400 ficam registados (\TypeError) para não esconder um erro do programa:
            // contam à parte; um aviso do PHP (Warning, Notice, Deprecated) é sempre falha
            if (str_contains($added, 'TypeError') && !preg_match('/PHP (Warning|Notice|Deprecated|Fatal)/', $added) && $code === 400) {
                $typed++;
                $added = '';
            }
            $grew = $added !== '';
            $json = str_contains($type, 'json') ? json_decode($out, true) : null;
            $download = $code === 200 && !str_contains($type, 'json');
            if ($code >= 500 || $code === 0 || (!$download && !is_array($json)) || $grew) {
                $extra = $grew ? ' | ' . trim(substr($added, 0, 400)) : '';
                $fails[] = sprintf('%s %s [%s] HTTP %d %s%s', $method, $a, $pn, $code, substr(is_array($json) ? (string) ($json['error'] ?? '') : $out, 0, 160), $extra);
            }
        }
    }
}
@unlink($cookie);
printf("%d ações, %d pedidos, %d falhas (%d pedidos com dados de tipo errado recusados com 400)\n", count($actions) - count(array_intersect($actions, $skip)), $n, count($fails), $typed);
foreach ($fails as $f) {
    echo '  ', $f, "\n";
}
exit($fails ? 1 : 0);
