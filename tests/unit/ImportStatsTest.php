<?php
use Ideia\Companies;
use Ideia\Ledger;
use Ideia\Purchases;
use Ideia\Reports;
use Ideia\Stats;
use Ideia\Saft\Exporter;
use Ideia\Saft\Importer;
use Ideia\Import\Csv;

return [
    'SAF-T: exporta e reimporta noutra empresa com os mesmos saldos' => function () {
        $src = demoCompany('Origem');
        $xml = Exporter::export($src, 2025);
        check(str_contains($xml, '<GeneralLedgerEntries>'));
        $dst = Companies::open(Companies::create(['name' => 'Destino ' . uniqid(), 'nif' => '200000001', 'year' => 2025])['id']);
        $pre = Importer::preview($dst, $xml);
        check($pre['can_import'], 'pode importar: ' . implode(' ', $pre['warnings']));
        same(4, $pre['transactions']);
        $sum = Importer::commit($dst, $xml, ['create_opening' => false]);
        same(4, $sum['entries']);
        $a = Reports::trialBalance($src, 2025)['totals'];
        $b = Reports::trialBalance($dst, 2025)['totals'];
        same($a, $b);
        same(1, (int) $dst->value("SELECT COUNT(*) FROM third_parties WHERE nif = '123456789'"));
        // segunda importação no mesmo exercício é recusada
        check(!Importer::preview($dst, $xml)['can_import']);
    },
    'SAF-T de outro software: contas novas, abertura e mapeamento de conflitos' => function () {
        $xml = file_get_contents(__DIR__ . '/../fixtures/saft-primavera-exemplo.xml');
        $db = Companies::open(Companies::create(['name' => 'Migra ' . uniqid(), 'year' => 2024])['id']);
        $pre = Importer::preview($db, $xml);
        check($pre['suggest_opening'], 'sugere abertura');
        same(['62'], array_column($pre['conflicts'], 'code'));
        check(in_array('1211', array_column($pre['new_accounts'], 'code'), true));
        throws(fn() => Importer::commit($db, $xml, ['create_opening' => true]), 'conta de destino');
        $sum = Importer::commit($db, $xml, ['create_opening' => true, 'map' => ['62' => '6268']]);
        same(3, $sum['entries']); // abertura + 2 transações
        $bal = Reports::leafBalances($db, 2024);
        same(25000000 + 1000000 - 500000, $bal['1211']);
        same(500000, $bal['6268']);
        same(0, Reports::balanceSheet($db, 2024)['difference']);
    },
    'CSV de compras: nacionais e estrangeiras, IVA misto, câmbio, pagamento, repetição e tudo-ou-nada' => function () {
        $db = Companies::open(Companies::create(['name' => 'Compras ' . uniqid(), 'nif' => '200000001', 'year' => 2025])['id']);
        check(str_contains(Csv::template('compras'), 'meio_pagamento'));
        same([], Csv::import($db, 'compras', Csv::template('compras'), false)['errors'], 'o modelo importa-se sem erros');
        $head = "tipo;data;documento;fornecedor;nif;pais;total;iva;conta;moeda;cambio;pago_em;meio_pagamento;iud\n";
        $csv = $head
            . "fatura;20/02/2025;F2;Gráfica Inventada;234567891;;11.500,00;1.500,00;622;;;05/03/2025;TB;\n"      // toda tributada, paga depois
            . "fatura;10/02/2025;E1;Energia Inventada;234567892;;5.600,00;600,00;624;;;;;CV1ABC\n"              // 4 600 com IVA + 1 000 sem IVA
            . "fatura-recibo;11/02/2025;T1;Bomba Inventada;234567893;;1.000,00;130,43;624;;;;NU;\n"              // 1000 / 1,15: arredondamento
            . "fatura;12/02/2025;INV-1;Cloud Example;;US;20,00;3,00;622;USD;101,5;;;\n"                          // IVA estrangeiro faz parte do gasto
            . "fatura-recibo;13/02/2025;INV-2;Alojamento Exemplo;PT509000000;PT;10,00;;622;EUR;;;CC;\n";          // câmbio fixo do euro
        $pre = Csv::import($db, 'compras', $csv, false);
        same([], $pre['errors']);
        same([5, 5, 1], [$pre['imported'], $pre['suppliers'], $pre['paid']]);
        same(0, (int) $db->value('SELECT COUNT(*) FROM purchase_docs'), 'a pré-visualização não grava');
        same(0, (int) $db->value('SELECT COUNT(*) FROM third_parties'));
        $r = Csv::import($db, 'compras', $csv, true);
        same(true, $r['committed']);
        same(1150000 + 560000 + 100000 + 203000 + 110265, $r['total_cents']);
        $doc = fn(string $no) => $db->one('SELECT * FROM purchase_docs WHERE supplier_doc = ?', [$no]);
        same('FC 2025/1', $doc('E1')['doc_no'], 'numeração pela data, não pela ordem da folha');
        same([560000, 60000], [(int) $doc('E1')['total_cents'], (int) $doc('E1')['vat_cents']]);
        same('CV1ABC', $doc('E1')['iud']);
        same(['DED', 'ISE'], array_column($db->all('SELECT vat_code FROM purchase_doc_lines WHERE doc_id = ? ORDER BY line_no', [$doc('E1')['id']]), 'vat_code'));
        same(100000, (int) $doc('T1')['total_cents'], 'o total é o da folha');
        same(['USD', 2000, 0, 203000], [$doc('INV-1')['fx_currency'], (int) $doc('INV-1')['fx_total_cents'], (int) $doc('INV-1')['vat_cents'], (int) $doc('INV-1')['total_cents']]);
        same('110.265', $doc('INV-2')['fx_rate']);
        same(0, Purchases::openAmount($db, (int) $doc('F2')['id']), 'paga na data indicada');
        same(203000, Purchases::openAmount($db, (int) $doc('INV-1')['id']));
        $tb = Reports::trialBalance($db, 2025)['totals'];
        same($tb['debit'] ?? null, $tb['credit'] ?? null);
        // a mesma folha outra vez: tudo saltado
        $again = Csv::import($db, 'compras', $csv, true);
        same([0, 5], [$again['imported'], $again['skipped']]);
        // erros por linha e nada gravado
        $bad = Csv::import($db, 'compras', $head
            . "fatura;01/03/2025;N1;Novo;234567894;;100;;622;;;;;\n"
            . "fatura;01/03/2025;N1;Novo;234567894;;100;;622;;;;;\n"
            . "fatura;01/03/2025;N2;Sem Câmbio;;US;100;;622;USD;;;;\n"
            . "fatura;01/03/2025;N3;Sem País;;;100;;622;EUR;;;;\n"
            . "fatura;01/03/2025;N4;Novo;234567894;;1.000,00;500,00;622;;;;;\n"
            . "fatura;01/03/2024;N5;Novo;234567894;;100;;622;;;;;\n"
            . "nota;01/03/2025;N6;Novo;234567894;;100;;622;;;;;\n", true);
        same(false, $bad['committed']);
        same([3, 4, 5, 6, 7, 8], (function (array $l) { sort($l); return $l; })(array_column($bad['errors'], 'line')));
        same(0, (int) $db->value("SELECT COUNT(*) FROM purchase_docs WHERE supplier_doc LIKE 'N%'"));
        // em rascunho: não lança nem paga
        $draft = Csv::import($db, 'compras', $head . "fatura;01/04/2025;R1;Novo;234567894;;115,00;15,00;622;;;02/04/2025;;\n", true, ['validate' => false]);
        same([1, 0], [$draft['imported'], $draft['paid']]);
        same('rascunho', $doc('R1')['status']);
    },
    'CSV: modelos, contas, terceiros, saldos e lançamentos' => function () {
        $db = Companies::open(Companies::create(['name' => 'CSV ' . uniqid(), 'year' => 2025])['id']);
        check(str_contains(Csv::template('lancamentos'), 'codigo_iva'));
        $r = Csv::import($db, 'contas', "codigo;nome\n2111;Clientes nacionais\n", true);
        same(true, $r['committed']);
        $r = Csv::import($db, 'terceiros', "NIF;Nome;Tipo\n123456789;Cliente A;C\n", true);
        same(1, $r['imported']);
        $r = Csv::import($db, 'saldos', "conta;debito;credito\n121;1.000,00;\n51;;1.000,00\n", true, ['year' => 2025]);
        same(true, $r['committed']);
        $csv = "data;diario;documento;descricao;conta;debito;credito;nif\n"
             . "15/01/2025;VEN;F1;Venda;2111;115,00;;123456789\n"
             . "15/01/2025;VEN;F1;Venda;721;;100,00;\n"
             . "15/01/2025;VEN;F1;Venda;2433;;15,00;\n"
             . "16/01/2025;VEN;F2;Má;2111;10,00;;\n";
        $prev = Csv::import($db, 'lancamentos', $csv, false);
        same(1, count($prev['errors']), 'F2 desequilibrado');
        $r = Csv::import($db, 'lancamentos', $csv, true);
        same(false, $r['committed'], 'com erros nada é gravado');
        same(1, (int) $db->value('SELECT COUNT(*) FROM entries'));
        $ok = Csv::import($db, 'lancamentos', implode("\n", array_slice(explode("\n", $csv), 0, 4)), true);
        same(true, $ok['committed']);
        same(-10000, Reports::leafBalances($db, 2025)['721']);
        check(Csv::import($db, 'contas', mb_convert_encoding("codigo;nome\n2112;Clientes estrangeiros ção\n", 'Windows-1252', 'UTF-8'), true)['committed']);
        same('Clientes estrangeiros ção', $db->value("SELECT name FROM accounts WHERE code = '2112'"));
    },
    'estatísticas: painel, rácios, gastos, clientes, saldos e previsão' => function () {
        $db = demoCompany('Stats');
        $d = Stats::dashboard($db, 2025);
        same(3, $d['to']);
        same(10000000, $d['kpis'][0]['value']);
        same(8000000, $d['kpis'][3]['value']);
        same(111500000, $d['kpis'][4]['value']);
        $r = Stats::ratios($db, 2025);
        $byKey = array_column($r['ratios'], 'value', 'key');
        check($byKey['liq_geral'] > 1);
        same(round(108000000 / 111800000 * 100, 1), $byKey['autonomia']);
        $c = Stats::costs($db, 2025);
        same(2000000, $c['total']);
        same('62', $c['groups'][0]['code']);
        $top = Stats::topParties($db, 2025, 'C');
        same('Cliente Praia', $top['rows'][0]['name']);
        same(100.0, $top['rows'][0]['pct']);
        same(0, Stats::openBalances($db, 2025, 'C')['total']);
        $f = Stats::forecast($db, 2025);
        same(40000000, $f['items']['vendas']['projection']);
    },
    'estatísticas: orçamento contra real e indicadores personalizados' => function () {
        $db = demoCompany('Budget');
        Stats::saveBudget($db, 2025, '721', array_fill(0, 12, '50000'));
        $b = Stats::budgetVsActual($db, 2025, 3);
        same(15000000, $b['rows'][0]['budget_ytd']);
        same(10000000, $b['rows'][0]['actual_ytd']);
        check($b['rows'][0]['unfavorable']);
        same(80000.0, Stats::evaluate($db, 'C(7) - D(6)', 2025));
        same(0.2, Stats::evaluate($db, 'D(62) / C(72)', 2025));
        throws(fn() => Stats::evaluate($db, 'system("ls")', 2025), 'inválida');
        Stats::saveCustomIndicators($db, [['name' => 'Margem', 'formula' => '(C(72)-D(62))/C(72)*100', 'unit' => '%']]);
        same(80.0, Stats::customIndicators($db, 2025)[0]['value']);
    },
    'multiempresa: carteira com alertas' => function () {
        demoCompany('Carteira');
        $p = Stats::portfolio();
        check(count($p) >= 1);
        check(in_array('Sem cópia de segurança nos últimos 7 dias', $p[0]['alerts'], true));
    },
];
