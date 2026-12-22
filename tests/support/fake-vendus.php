<?php
// API do Vendus de teste (tests/e2e/vendus.mjs), com dados inventados: php -S 127.0.0.1:8798 tests/support/fake-vendus.php
// Recusa tudo o que não seja GET e, uma vez, responde com o limite de pedidos (429).
header('Content-Type: application/json');
$send = static function (int $code, mixed $body): bool {
    http_response_code($code);
    echo json_encode($body);
    return true;
};
if ($_SERVER['REQUEST_METHOD'] !== 'GET') {
    file_put_contents(sys_get_temp_dir() . '/ideia-fake-vendus-escrita', $_SERVER['REQUEST_METHOD'] . ' ' . $_SERVER['REQUEST_URI']);
    return $send(405, []);
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer chaveinventada123') {
    return $send(401, ['errors' => [['message' => 'Unauthorized']]]);
}
$y = date('Y');
$client = ['id' => 50, 'name' => 'Hotel Exemplo', 'fiscal_id' => '123456789', 'country' => 'CV'];
$docs = [];
$doc = static function (int $id, string $type, string $date, float $net, array $more = []) use (&$docs, $client): void {
    $f = static fn(float $v) => number_format($v, 2, '.', '');
    $docs[$id] = $more + ['id' => $id, 'type' => $type, 'number' => "$type 01P/$id", 'date' => $date, 'local_time' => "$date 10:00:00", 'amount_gross' => $f($net * 1.15), 'amount_net' => $f($net),
        'status' => ['id' => 'N'], 'client' => $client, 'taxes' => [['rate' => 15, 'base' => $f($net), 'amount' => $f($net * 0.15), 'total' => $f($net * 1.15)]],
        'items' => [['id' => 900, 'qty' => 1, 'type_id' => 'S', 'title' => 'Alojamento web', 'reference' => 'SRV', 'amounts' => [['net_unit' => $f($net), 'net_total' => $f($net)]], 'tax' => ['id' => 'NOR', 'rate' => 15]]]];
};
for ($i = 1; $i <= 12; $i++) {
    $doc($i, 'FT', "$y-01-" . str_pad((string) $i, 2, '0', STR_PAD_LEFT), 1000 * $i, ['debt' => ['unpaid' => $i === 1 ? '0' : (string) (1150 * $i)]]);
}
$doc(13, 'RG', "$y-01-20", 0, ['amount_gross' => '1150.00', 'items' => [], 'related_docs' => [['number' => 'FT 01P/1', 'amount' => '1150.00']], 'payments' => [['id' => 7, 'amount' => '1150.00']]]);
$doc(14, 'FT', "$y-01-21", 1000, ['amount_gross' => '7000.00', 'debt' => ['unpaid' => '7000']]); // não bate com as linhas

$path = trim(substr((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH), strlen('/ws/v1.1/')), '/');
if (preg_match('#^documents/(\d+)$#', $path, $m)) {
    $flag = sys_get_temp_dir() . '/ideia-fake-vendus-429';
    if ($m[1] === '6' && !is_file($flag)) {
        touch($flag);
        header('Rate-Limit-Reset: 1');
        return $send(429, []);
    }
    return isset($docs[(int) $m[1]]) ? $send(200, $docs[(int) $m[1]]) : $send(404, []);
}
$rows = match ($path) {
    'account' => ['company' => 'Empresa Inventada Lda', 'fiscal_id' => '200000001'],
    'taxes' => [['id' => 'NOR', 'rate' => 15]],
    'documents/paymentmethods' => [['id' => 7, 'title' => 'Dinheiro', 'type' => 'NU']],
    'clients' => [$client],
    'products' => [['id' => 900, 'reference' => 'SRV', 'title' => 'Alojamento web', 'type_id' => 'S', 'tax_id' => 'NOR', 'price_without_tax' => '1000.00', 'status' => 'on']],
    'documents' => array_values(array_map(static fn($d) => ['total_unpaid' => $d['debt']['unpaid'] ?? null, 'status' => 'N'] + $d,
        array_filter($docs, static fn($d) => $d['date'] >= $_GET['since'] && $d['date'] <= $_GET['until'] && (!isset($_GET['type']) || $d['type'] === $_GET['type'])))),
    default => null,
};
return $rows ? $send(200, $rows) : $send(404, []);
