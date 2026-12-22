<?php
use Ideia\Companies;
use Ideia\Config;
use Ideia\Efatura;
use Ideia\Import\Vendus;
use Ideia\Import\VendusClient;
use Ideia\Import\VendusKey;
use Ideia\Sales;

/** Vendus fingido, com o formato da documentação da API (dados inventados). Regista os endereços pedidos em $log. */
function fakeVendus(array $docs, array &$log, array $clients = [], array $products = [], array $categories = []): VendusClient
{
    $list = static fn(array $rows, array $h = []) => $rows ? [200, $h, json_encode($rows)] : [404, $h, '{"errors":[{"code":"A001","message":"No data"}]}'];
    return new VendusClient('chaveinventada123', static function (string $url) use ($docs, $clients, $products, $categories, &$log, $list): array {
        $log[] = $url;
        $path = trim(substr((string) parse_url($url, PHP_URL_PATH), strlen('/ws/v1.1/')), '/');
        parse_str((string) parse_url($url, PHP_URL_QUERY), $q);
        $page = static fn(array $rows) => $list(array_slice($rows, ((int) $q['page'] - 1) * (int) $q['per_page'], (int) $q['per_page']), ['x-paginator-pages' => (string) max(1, (int) ceil(count($rows) / (int) $q['per_page']))]);
        if (preg_match('#^documents/(\d+)$#', $path, $m)) {
            foreach ($docs as $d) {
                if ((string) $d['id'] === $m[1]) {
                    return [200, [], json_encode($d)];
                }
            }
            return [404, [], '{}'];
        }
        return match ($path) {
            'account' => [200, [], json_encode(['company' => 'Teste Lda', 'fiscal_id' => '200000001'])],
            'taxes' => $page([['id' => 'NOR', 'rate' => 15, 'country' => 'CV'], ['id' => 'ISE', 'rate' => 0, 'country' => 'CV'], ['id' => 'NOR', 'rate' => 23, 'country' => 'PT']]),
            'documents/paymentmethods' => $page([['id' => 7, 'title' => 'Dinheiro', 'type' => 'NU'], ['id' => 8, 'title' => 'Transferência', 'type' => 'TB']]),
            'clients' => $page($clients),
            'products' => $page($products),
            'products/categories' => $page($categories),
            'documents' => $page(array_values(array_map(static fn($d) => ['total_unpaid' => $d['debt']['unpaid'] ?? null, 'status' => $d['status']['id']] + $d,
                array_filter($docs, static fn($d) => $d['date'] >= $q['since'] && $d['date'] <= $q['until'] && (!isset($q['type']) || $d['type'] === $q['type']))))),
            default => [500, [], ''],
        };
    });
}

/** Documento do Vendus a partir de linhas [título, quantidade, base, taxa]. */
function vendusDoc(int $id, string $type, string $date, array $lines, array $more = []): array
{
    $taxes = [];
    $net = 0;
    foreach ($lines as [, , $base, $rate]) {
        $taxes[$rate] = ($taxes[$rate] ?? 0) + $base;
        $net += $base;
    }
    $gross = $net;
    foreach ($taxes as $rate => $base) {
        $gross += round($base * $rate / 100, 2);
    }
    $f = static fn($v) => number_format((float) $v, 2, '.', '');
    return $more + ['id' => $id, 'type' => $type, 'number' => "$type 01P2025/$id", 'date' => $date, 'local_time' => "$date 10:00:00", 'amount_gross' => $f($gross), 'amount_net' => $f($net),
        'status' => ['id' => 'N'], 'client' => ['id' => 50, 'name' => 'Hotel Exemplo', 'fiscal_id' => '123456789', 'country' => 'CV'],
        'taxes' => array_map(static fn($r, $b) => ['rate' => $r, 'base' => $f($b), 'amount' => $f(round($b * $r / 100, 2)), 'total' => $f($b * (1 + $r / 100))], array_keys($taxes), $taxes),
        'items' => array_map(static fn($l) => ['id' => 900, 'qty' => $l[1], 'type_id' => 'S', 'title' => $l[0], 'reference' => 'SRV', 'amounts' => [['net_unit' => $f($l[2] / $l[1]), 'net_total' => $f($l[2])]],
            'tax' => ['id' => 'NOR', 'rate' => $l[3]]] + ($l[4] ?? []), $lines)];
}

/** Lê a lista e importa tudo, como o ecrã. */
function vendusRun($db, VendusClient $api, string $from = '2025-04-01', string $to = '2025-06-30'): array
{
    $todo = Vendus::listing($db, $api, $from, $to)['todo'];
    $out = [];
    foreach (array_chunk($todo, Vendus::BATCH) as $ids) {
        $r = Vendus::import($db, $api, $ids);
        array_push($out, ...$r['done']);
    }
    return $out;
}

$iud = Efatura::makeIud('1', '2025-04-03', '200000001', '1', 1, 1, '1234567890');

return [
    'Vendus: importa clientes, artigos, faturas, nota de crédito e recibos, e a comparação bate certo' => function () use ($iud) {
        [$db, $cli] = salesSetup();
        $log = [];
        $docs = [
            vendusDoc(1, 'FT', '2025-04-03', [['Alojamento', 2, 10000, 15]], ['observations' => "Obrigado. IUD: {$iud}", 'debt' => ['unpaid' => '4025.00'], 'date_due' => '2025-05-03']),
            vendusDoc(2, 'FR', '2025-04-10', [['Suporte', 1, 5000, 15]], ['payments' => [['id' => 8, 'amount' => '5750.00']]]),
            vendusDoc(3, 'NC', '2025-05-02', [['Alojamento', 1, 1500, 15, ['reference_document' => 'FT 01P2025/1']]]),
            ['client' => ['id' => 50, 'name' => 'Hotel Exemplo', 'fiscal_id' => '123456789']] + vendusDoc(4, 'RG', '2025-05-20', [], ['amount_gross' => '5750.00', 'items' => [], 'payments' => [['id' => 7, 'amount' => '5750.00']],
                'related_docs' => [['id' => 1, 'type' => 'FT', 'number' => 'FT 01P2025/1', 'amount' => '11500.00']]]),
            vendusDoc(5, 'FS', '2025-06-01', [['Café', 3, 300, 15]], ['client' => ['name' => 'Consumidor Final', 'fiscal_id' => '999999990'], 'payments' => [['id' => 7, 'amount' => '345.00']]]),
            vendusDoc(6, 'GT', '2025-06-02', [['Guia', 1, 9000, 15]]),
            vendusDoc(7, 'FT', '2025-06-03', [['Engano', 1, 100, 15]], ['status' => ['id' => 'A']]),
        ];
        $api = fakeVendus($docs, $log, [['id' => 50, 'name' => 'Hotel Exemplo', 'fiscal_id' => '123456789', 'country' => 'CV'], ['id' => 51, 'name' => 'Sem Nif', 'fiscal_id' => '', 'email' => 'nao-e-email']],
            [['id' => 900, 'reference' => 'SRV', 'title' => 'Alojamento', 'type_id' => 'S', 'tax_id' => 'NOR', 'price_without_tax' => '5000.00', 'status' => 'on']]);
        check(Vendus::connect($db, $api)['same_nif'], 'chave da empresa certa');
        $m = Vendus::masters($db, $api);
        same([1, 1], [$m['clients']['new'], $m['clients']['matched']], 'o cliente com o mesmo NIF não se duplica');
        same(1, $m['items']['new']);
        $done = vendusRun($db, $api);
        same([], array_values(array_filter($done, fn($r) => !$r['ok'])), 'sem erros');
        same(6, count($done));

        $ft = $db->one("SELECT * FROM sales_docs WHERE doc_no = 'FT 01P2025/1'");
        same([$cli, 'emitido', '2025-04-03', '2025-05-03', 1150000, $iud, 'excluido', null, null], [(int) $ft['third_party'], $ft['status'], $ft['date'], $ft['due_date'], (int) $ft['total_cents'], $ft['iud'], $ft['efatura_status'], $ft['number'], $ft['hash']]);
        same(402500, Sales::openAmount($db, (int) $ft['id']), 'fatura menos nota de crédito menos recibo');
        same('TB', $db->value("SELECT payment_method FROM sales_docs WHERE doc_no = 'FR 01P2025/2'"));
        same('anulado', $db->value("SELECT status FROM sales_docs WHERE doc_no = 'FT 01P2025/7'"));
        same(null, $db->value("SELECT entry_id FROM sales_docs WHERE doc_no = 'FT 01P2025/7'"));
        check(Sales::verifyChain($db)['ok'] && \Ideia\Integrity::check($db)['ok'], 'integridade');

        $c = Vendus::compare($db, '2025-04-01', '2025-06-30');
        check($c['sales_ok'] && $c['debt_ok'], json_encode($c));
        same([4, 1380000, 1587000, 575000], [$c['totals']['n'], $c['totals']['net'], $c['totals']['total'], $c['totals']['rec']]);
        same([['type' => 'GT', 'n' => 1]], $c['ignored']);
        same([], $c['missing']);

        same([], \Ideia\Saft\Exporter::validate(\Ideia\Saft\Exporter::export($db, 2025, 'F')), 'SAF-T válido com documentos importados');

        // repetir não duplica; a numeração própria continua do princípio
        same([], Vendus::listing($db, $api, '2025-04-01', '2025-06-30')['todo']);
        $own = Sales::save($db, ['type' => 'FT', 'date' => '2025-07-01', 'third_party' => $cli, 'lines' => [['description' => 'Novo', 'qty' => '1', 'price' => '100', 'vat_code' => 'NOR']], 'issue' => true]);
        same('FT 2025/1', $own['doc_no']);
        foreach ($log as $u) {
            check(str_starts_with($u, VendusClient::BASE . '/') && !str_contains($u, 'chaveinventada') && !str_contains($u, 'action='), "só leitura e sem a chave no endereço: $u");
        }
    },

    'Vendus: as categorias passam a tipos de artigo, também nos artigos já importados, sem mudar o que foi escolhido à mão' => function () {
        [$db] = salesSetup();
        $log = [];
        $p = static fn(int $id, string $title, int $cat) => ['id' => $id, 'reference' => "V-$id", 'title' => $title, 'type_id' => 'S', 'tax_id' => 'NOR', 'price_without_tax' => '10.00', 'status' => 'on', 'category_id' => $cat];
        $products = [$p(1, 'Plano 40GB', 30), $p(2, 'Logótipo', 31), $p(3, 'Plano 100GB', 30), $p(4, 'Avulso', 0), $p(5, 'Categoria apagada', 99)];
        $family = static fn(string $code) => $db->value('SELECT f.name FROM items i LEFT JOIN item_families f ON f.id = i.family_id WHERE i.code = ?', [$code]);
        $before = Vendus::masters($db, fakeVendus([], $log, [], $products)); // como numa versão que não lia as categorias
        same([5, 0], [$before['items']['new'], $before['items']['categorised']]);
        $own = Sales::saveFamily($db, ['name' => 'Escolhido à mão']);
        $db->run("UPDATE items SET family_id = ? WHERE code = 'V-3'", [$own['id']]);
        Sales::saveFamily($db, ['name' => 'ALOJAMENTO']);
        $api = fakeVendus([], $log, [], $products, [['id' => 30, 'title' => 'Alojamento'], ['id' => 31, 'title' => 'Design | Web Design'], ['id' => 32, 'title' => 'Sem artigos']]);
        $r = Vendus::masters($db, $api);
        same([0, 5, 2], [$r['items']['new'], $r['items']['matched'], $r['items']['categorised']]);
        same(['ALOJAMENTO', 'Design | Web Design', 'Escolhido à mão', null, null], array_map($family, ['V-1', 'V-2', 'V-3', 'V-4', 'V-5']));
        same(3, (int) $db->value('SELECT COUNT(*) FROM item_families'), 'junta-se ao que já existe e não cria os que não têm artigos');
        same(0, Vendus::masters($db, $api)['items']['categorised'], 'repetir não muda nada');
    },

    'Vendus: documento importado nunca vai à e-Fatura nem se anula aqui; anulado lá, é estornado' => function () {
        [$db] = efaturaSetup();
        $log = [];
        Sales::takeIssued(); // os de outros testes
        $doc = vendusDoc(1, 'FT', '2025-04-03', [['Serviço', 1, 1000, 15]], ['debt' => ['unpaid' => '1150.00']]);
        vendusRun($db, fakeVendus([$doc], $log));
        same([], Sales::takeIssued(), 'não entra no envio automático');
        $id = (int) $db->value("SELECT id FROM sales_docs WHERE doc_no = 'FT 01P2025/1'");
        same(0, Efatura::exclude($db, [$id], false), 'não volta à fila');
        $called = false;
        Efatura::send($db, [$id], function () use (&$called) { $called = true; return [200, '{"succeeded":true}']; });
        check(!$called, 'não é enviado');
        throws(fn() => Efatura::buildXml($db, $id), 'outro programa');
        throws(fn() => Sales::cancel($db, $id, 'teste'), 'Vendus');
        $r = vendusRun($db, fakeVendus([['status' => ['id' => 'A']] + $doc], $log));
        same(true, $r[0]['ok']);
        same('anulado', $db->value('SELECT status FROM sales_docs WHERE id = ?', [$id]));
        $c = Vendus::compare($db, '2025-04-01', '2025-06-30');
        same([0, 0, 0], [$c['totals']['v_n'], $c['totals']['n'], $c['totals']['l_net']]);
        check($c['sales_ok'], 'os dois sem o documento');
    },

    'Vendus: orçamentos e pró-formas entram sem contas, ligados às faturas, e uma lista antiga que os saltou é retomada' => function () {
        [$db] = salesSetup();
        $log = [];
        $rel = fn(string ...$n) => ['related_docs' => array_map(fn($x) => ['number' => $x, 'amount' => '1.00'], $n)];
        $docs = [
            vendusDoc(1, 'OT', '2025-04-02', [['Proposta', 1, 1000, 15]], ['date_due' => '2025-05-02'] + $rel('FT 01P2025/3')),
            vendusDoc(2, 'PF', '2025-04-03', [['Pró-forma', 1, 2000, 15]], ['date_due' => '2025-05-03']),
            vendusDoc(3, 'FT', '2025-04-04', [['Proposta', 1, 1000, 15]], ['debt' => ['unpaid' => '1150.00']] + $rel('OT 01P2025/1')),
            vendusDoc(4, 'OT', '2025-04-05', [['Anulado', 1, 500, 15]], ['status' => ['id' => 'A']]),
        ];
        $api = fakeVendus($docs, $log);
        Vendus::listing($db, $api, '2025-04-01', '2025-06-30');
        // como ficou numa versão anterior: só a fatura entrou
        Vendus::import($db, $api, ['3']);
        $db->run("UPDATE ext_docs SET state = 'ignorado' WHERE type IN ('OT','PF')");
        $entries = (int) $db->value('SELECT COUNT(*) FROM entries');
        $done = vendusRun($db, $api);
        same([true, true, true], array_column($done, 'ok'), json_encode($done));
        same($entries, (int) $db->value('SELECT COUNT(*) FROM entries'), 'sem lançamentos');
        $or = Sales::get($db, (int) $db->value("SELECT id FROM sales_docs WHERE doc_no = 'OT 01P2025/1'"));
        same(['OR', 'emitido', '2025-05-02', 115000, null, null], [$or['type'], $or['status'], $or['due_date'], (int) $or['total_cents'], $or['efatura_status'], $or['number']]);
        same(['FT 01P2025/3'], array_column($or['links'], 'doc_no'), 'ligado à fatura que entrou antes');
        same('anulado', $db->value("SELECT status FROM sales_docs WHERE doc_no = 'OT 01P2025/4'"));
        $c = Vendus::compare($db, '2025-04-01', '2025-06-30');
        check($c['sales_ok'] && $c['debt_ok'] && !$c['diffs'], json_encode($c));
        same([1, 115000], [$c['totals']['n'], $c['totals']['total']], 'só a fatura conta');
        same([['type' => 'OT', 'n' => 2], ['type' => 'PF', 'n' => 1]], $c['quotes']);
        same([], Vendus::listing($db, $api, '2025-04-01', '2025-06-30')['todo'], 'repetir não duplica');
        $saft = \Ideia\Saft\Exporter::export($db, 2025, 'F');
        same([], \Ideia\Saft\Exporter::validate($saft));
        check(!str_contains($saft, '<WorkDocument>'), 'constam do SAF-T do programa que os emitiu');
        check(\Ideia\Integrity::check($db)['ok'], 'integridade');
        // converte-se como um daqui e a numeração própria começa do princípio
        $ft = Sales::derive($db, (int) $db->value("SELECT id FROM sales_docs WHERE doc_no = 'PF 01P2025/2'"), 'FT');
        same(230000, (int) $ft['total_cents']);
        // numa empresa nova, o orçamento entra antes da fatura e fica ligado na mesma; um que falhe não estraga a comparação das vendas
        [$db2] = salesSetup();
        $docs[1]['amount_gross'] = '9999.00';
        vendusRun($db2, fakeVendus($docs, $log));
        same(1, (int) $db2->value('SELECT COUNT(*) FROM sales_doc_links'));
        $c = Vendus::compare($db2, '2025-04-01', '2025-06-30');
        same([true, 1], [$c['sales_ok'], count($c['missing'])]);
    },

    'Vendus: arredondamentos e desconto global acertam aos totais do documento; valores que não batem são recusados' => function () {
        [$db] = salesSetup();
        $log = [];
        $a = vendusDoc(1, 'FT', '2025-04-03', [['A', 3, 333.33, 15], ['B', 1, 666.66, 15], ['C', 1, 50, 0]], ['debt' => ['unpaid' => '1200']]);
        $a['amount_gross'] = '1200.00'; // o Vendus arredonda a escudos
        $a['items'][2]['tax'] = ['id' => 'ISE', 'country' => 'CV', 'exemption' => '13']; // formato real: isento sem taxa
        $b = vendusDoc(2, 'FT', '2025-04-04', [['A', 1, 900, 15]], ['debt' => ['unpaid' => '1035']]);
        $b['items'][0]['amounts'][0]['net_total'] = '1000.00'; // 10% de desconto no fim do documento
        $bad = vendusDoc(3, 'FT', '2025-04-05', [['A', 1, 1000, 15]]);
        $bad['amount_gross'] = '5000.00';
        $bad8 = vendusDoc(4, 'FT', '2025-04-06', [['A', 1, 1000, 8]]);
        $done = vendusRun($db, fakeVendus([$a, $b, $bad, $bad8], $log));
        same([true, true, false, false], array_column($done, 'ok'), json_encode($done));
        check(str_contains($done[1]['message'], 'desconto global') && str_contains($done[2]['message'], 'não batem') && str_contains($done[3]['message'], '8%'), json_encode($done));
        foreach ([1 => 120000, 2 => 103500] as $n => $total) {
            $d = Sales::get($db, (int) $db->value('SELECT id FROM sales_docs WHERE doc_no = ?', ["FT 01P2025/$n"]));
            same($total, (int) $d['total_cents']);
            same($total, array_sum(array_column($d['lines'], 'net_cents')) + array_sum(array_column($d['lines'], 'vat_cents')), 'linhas somam o total');
        }
        same('13', $db->value("SELECT exemption FROM sales_doc_lines WHERE vat_code = 'ISE' AND description = 'C'"));
        $c = Vendus::compare($db, '2025-04-01', '2025-04-30');
        check(!$c['sales_ok'], 'há documentos por importar');
        same(2, count($c['missing']));
        same(null, $db->value("SELECT id FROM sales_docs WHERE doc_no = 'FT 01P2025/3'"), 'o recusado não deixa nada');
    },

    'Vendus: recibos de várias faturas, de faturas de outro ano e fatura por importar' => function () {
        [$db] = salesSetup();
        $log = [];
        $rg = fn(int $id, string $total, array $rel) => vendusDoc($id, 'RG', '2025-05-20', [], ['amount_gross' => $total, 'items' => [], 'related_docs' => $rel]);
        $docs = [
            vendusDoc(1, 'FT', '2025-04-03', [['A', 1, 1000, 15]], ['debt' => ['unpaid' => '0']]),
            vendusDoc(2, 'FT', '2025-04-04', [['B', 1, 2000, 15]], ['debt' => ['unpaid' => '1000']]),
            $rg(3, '2150.00', [['number' => 'FT 01P2025/2', 'amount' => '2300.00'], ['number' => 'FT 01P2025/1', 'amount' => '1150.00']]),
            // formato real: as linhas do recibo dizem a fatura e o valor pago
            ['items' => [['title' => 'FT 01P2025/2', 'reference_document' => 'FT 01P2025/2', 'amounts' => ['gross_total' => '300.00']]]] + $rg(5, '300.00', []),
            $rg(4, '700.00', [['number' => 'FT 01P2024/99', 'amount' => '700.00']]),
        ];
        $done = vendusRun($db, fakeVendus($docs, $log));
        same([true, true, true, true, true], array_column($done, 'ok'), json_encode($done));
        check(str_contains($done[2]['message'], 'estimado') && str_contains($done[3]['message'], '2024/99') && $done[4]['message'] === null, json_encode($done));
        $c = Vendus::compare($db, '2025-04-01', '2025-06-30');
        check($c['sales_ok'] && $c['debt_ok'], json_encode($c['debt']));
        same(2, count($c['warnings']));
        // a fatura falhou: o recibo espera por ela
        [$db2] = salesSetup();
        $docs[0]['amount_gross'] = '9999.00';
        $done = vendusRun($db2, fakeVendus([$docs[0], $rg(5, '1150.00', [['number' => 'FT 01P2025/1', 'amount' => '1150.00']])], $log));
        check(!$done[1]['ok'] && str_contains($done[1]['message'], 'ainda não foi importada'), json_encode($done));
    },

    'Vendus: chave errada, limite de pedidos e período inválido dão mensagens claras' => function () {
        [$db] = salesSetup();
        throws(fn() => new VendusClient(''), 'Cole a chave');
        throws(fn() => new VendusClient("abc def\n12345678"), 'não parece válida');
        throws(fn() => Vendus::connect($db, new VendusClient('chaveerrada', fn() => [401, [], ''])), 'não aceitou a chave');
        $log = [];
        $api = fakeVendus([vendusDoc(1, 'FT', '2025-04-03', [['A', 1, 1000, 15]])], $log);
        throws(fn() => Vendus::listing($db, $api, '2025-04-01', '2026-04-01'), 'mesmo ano');
        throws(fn() => Vendus::listing($db, $api, '2024-04-01', '2024-05-01'), 'exercício 2024');
        $todo = Vendus::listing($db, $api, '2025-04-01', '2025-04-30')['todo'];
        $r = Vendus::import($db, new VendusClient('chaveboa1', fn() => [429, ['rate-limit-reset' => '12'], '']), $todo);
        same([[], $todo, 12], [$r['done'], $r['left'], $r['wait']]);
    },

    'Vendus: a chave só se guarda a pedido, encriptada, fora da empresa e das cópias, e perde-se ao copiar a pasta' => function () {
        [$db] = salesSetup();
        $key = 'chaveguardada987';
        $dir = Companies::dataDir() . '/chaves';
        $file = $dir . '/vendus-' . basename($db->path, '.ideia') . '.json';
        same(null, VendusKey::read($db));
        same(false, VendusKey::status($db)['saved']);
        VendusKey::save($db, " $key ");
        same($key, VendusKey::read($db));
        check(VendusKey::status($db)['saved'] && !str_contains(json_encode(VendusKey::status($db)), $key), 'o estado não traz a chave');
        foreach ([$file, $dir . '/segredo'] as $f) {
            check(!str_contains((string) file_get_contents($f), $key), 'em claro: ' . basename($f));
            if (DIRECTORY_SEPARATOR === '/') {
                same('0600', substr(sprintf('%o', fileperms($f)), -4), 'só o dono lê');
            }
        }
        $backup = Companies::backup(basename($db->path, '.ideia'));
        check(!str_contains((string) file_get_contents($db->path), $key) && !str_contains((string) file_get_contents($backup), $key), 'fora da empresa e da cópia');
        check(!str_contains(json_encode($db->all('SELECT * FROM audit_log')), $key), 'fora do histórico');
        // outra empresa não abre a chave desta
        [$other] = salesSetup();
        copy($file, $dir . '/vendus-' . basename($other->path, '.ideia') . '.json');
        same(null, VendusKey::read($other));
        // o segredo copiado para outro ficheiro (pasta levada para outro disco) já não a abre
        if (DIRECTORY_SEPARATOR === '/') {
            copy($dir . '/segredo', $dir . '/segredo.copia');
            rename($dir . '/segredo.copia', $dir . '/segredo');
            same(null, VendusKey::read($db));
        }
        VendusKey::save($db, $key);
        same($key, VendusKey::read($db));
        VendusKey::forget($db);
        check(!is_file($file) && VendusKey::read($db) === null, 'esquecida');
        VendusKey::save($db, $key);
        try {
            Config::override(['mode' => 'servidor']);
            check(!VendusKey::status($db)['available'] && VendusKey::read($db) === null, 'no servidor não se usa');
            throws(fn() => VendusKey::save($db, $key), 'não pode ficar guardada');
        } finally {
            Config::override(['mode' => 'local']);
        }
        VendusKey::forget($db);
    },
];
