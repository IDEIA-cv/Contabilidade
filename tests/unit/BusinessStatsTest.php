<?php
use Ideia\BusinessStats;
use Ideia\Closing;
use Ideia\Ledger;
use Ideia\Purchases;
use Ideia\Reports;
use Ideia\Sales;
use Ideia\Stats;
use Ideia\Assets;

return [
    'estatísticas de vendas: por artigo, família e cliente, notas de crédito, margem pelo custo médio das compras' => function () {
        [$db, $cli, $prod, $serv] = salesSetup();
        $fam = Sales::saveFamily($db, ['name' => 'Construção']);
        Sales::saveItem($db, ['id' => $prod['id'], 'name' => $prod['name'], 'kind' => 'P', 'price' => '850,00', 'vat_code' => 'NOR', 'family_id' => $fam['id']]);
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-03-10', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '10'], ['item_id' => $serv['id'], 'qty' => '1']]]);
        Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '5', 'price' => '900,00']]]);
        $nc = Sales::derive($db, (int) $ft['id'], 'NC', 'credit');
        Sales::save($db, ['id' => $nc['id'], 'date' => '2025-04-05', 'issue_reason' => '2', 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '2']]]);
        Sales::save($db, ['type' => 'OR', 'date' => '2025-04-06', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '100']]]);
        $sup = Ledger::saveThirdParty($db, ['name' => 'Cimentos SA', 'nif' => '200000055', 'kind' => 'F', 'account' => '221']);
        Purchases::save($db, ['type' => 'FC', 'date' => '2025-02-01', 'due_date' => '2025-03-01', 'third_party' => $sup['id'], 'supplier_doc' => 'C1', 'register' => true,
            'lines' => [['item_id' => $prod['id'], 'description' => 'Cimento', 'qty' => '10', 'price' => '500,00', 'account' => '311'], ['item_id' => $prod['id'], 'description' => 'Cimento', 'qty' => '10', 'price' => '600,00', 'account' => '311']]]);

        $s = BusinessStats::sales($db, 2025);
        $p = array_values(array_filter($s['items'], fn($i) => (int) $i['item_id'] === (int) $prod['id']))[0];
        same(13.0, (float) $p['qty'], '10 + 5 − 2 (nota de crédito); o orçamento não conta');
        same(850000 + 450000 - 170000, $p['net']);
        same(55000, (int) round($p['unit_cost']), 'custo médio (500 e 600)');
        same(1130000 - 13 * 55000, $p['margin']);
        same(200000 + 1130000, $s['totals']['net'], 'cimento + transporte');
        same(2, $s['totals']['docs'], 'faturas (sem NC nem orçamento)');
        same(170000, $s['totals']['credit_notes']);
        same(1130000, $s['monthly'][2] + $s['monthly'][3] - 200000, 'série mensal');
        same('Construção', $s['families'][0]['family']);
        same(1, count($s['customers']));
        same(1130000, BusinessStats::sales($db, 2025, 1, 12, ['family' => $fam['id']])['totals']['net'], 'filtro por família');
        same(200000, BusinessStats::sales($db, 2025, 1, 12, ['family' => '0'])['totals']['net'], 'sem família');
        same(850000 + 200000, BusinessStats::sales($db, 2025, 3, 3)['totals']['net'], 'só março');
    },
    'painel: dívida atual de clientes (21) e a fornecedores (22) pelos lançamentos, com pagamentos parciais' => function () {
        [$db, $cli, $prod] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-05-01', 'due_date' => '2025-05-31', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '10']]]);
        $total = (int) Sales::get($db, (int) $ft['id'])['total_cents'];
        Sales::pay($db, (int) $ft['id'], ['date' => '2025-05-21', 'amount_cents' => 100000, 'payment_method' => 'NU']);
        $before = Stats::debts($db, 2025)['suppliers']['owed']; // o cenário base já tem fornecedores em dívida
        $sup = Ledger::saveThirdParty($db, ['name' => 'Fornecedor Dívida', 'nif' => '200000077', 'kind' => 'F', 'account' => '221']);
        Purchases::save($db, ['type' => 'FC', 'date' => '2025-05-10', 'due_date' => '2025-06-09', 'third_party' => $sup['id'], 'supplier_doc' => 'D1', 'register' => true,
            'lines' => [['description' => 'Renda', 'price' => '3.000,00', 'account' => '6261', 'vat_code' => 'ISE']]]);
        $d = Stats::debts($db, 2025);
        same($total - 100000, $d['clients']['owed'], 'fatura menos o recebido');
        same(1, $d['clients']['parties']);
        same($before + 300000, $d['suppliers']['owed']);
        same($d['clients']['owed'] - $before - 300000, $d['net']);
        same(0, $d['clients']['advances']);
    },
    'estatísticas de compras e prazos reais de recebimento e pagamento (também nos rácios)' => function () {
        [$db, $cli, $prod] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-05-01', 'due_date' => '2025-05-31', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '10']]]);
        $total = (int) Sales::get($db, (int) $ft['id'])['total_cents'];
        Sales::pay($db, (int) $ft['id'], ['date' => '2025-05-21', 'amount_cents' => intdiv($total, 2), 'payment_method' => 'NU']);   // 20 dias, a tempo
        Sales::pay($db, (int) $ft['id'], ['date' => '2025-06-30', 'amount_cents' => $total - intdiv($total, 2), 'payment_method' => 'NU']); // 60 dias, 30 de atraso
        $sup = Ledger::saveThirdParty($db, ['name' => 'Fornecedor Prazos', 'nif' => '200000066', 'kind' => 'F', 'account' => '221']);
        $fc = Purchases::save($db, ['type' => 'FC', 'date' => '2025-05-10', 'due_date' => '2025-06-09', 'third_party' => $sup['id'], 'supplier_doc' => 'P1', 'register' => true,
            'lines' => [['description' => 'Renda', 'price' => '10.000,00', 'account' => '6261', 'vat_code' => 'ISE']]]);
        Purchases::save($db, ['type' => 'FP', 'date' => '2025-05-12', 'third_party' => $sup['id'], 'supplier_doc' => 'VD1', 'payment_method' => 'NU', 'register' => true,
            'lines' => [['description' => 'Material', 'price' => '1.000,00', 'account' => '6268', 'vat_code' => 'ISE']]]);
        Purchases::pay($db, ['invoices' => [$fc['id']], 'date' => '2025-06-09', 'payment_method' => 'TB']); // 30 dias, a tempo

        $t = BusinessStats::terms($db, 2025);
        same(40, $t['receivable']['avg_days'], '(20 + 60) / 2');
        same(15, $t['receivable']['avg_late']);
        same(50.0, $t['receivable']['on_time_pct']);
        same((int) round((1000000 * 30 + 100000 * 0) / 1100000), $t['payable']['avg_days'], 'despesa paga conta 0 dias');
        same(100.0, $t['payable']['on_time_pct']);
        same(0, $t['receivable']['open']);
        $ratios = array_column(Stats::ratios($db, 2025)['ratios'], null, 'key');
        same(40.0, $ratios['pmr']['value'], 'o rácio usa o prazo real');
        check(str_contains($ratios['pmr']['formula'], 'recibo'));

        $p = BusinessStats::purchases($db, 2025);
        same(1100000, $p['totals']['net']);
        same(2, $p['totals']['docs']);
        same('62', $p['accounts'][0]['code']);
        same(1000000, $p['accounts'][0]['detail'][0]['net']);
        same(1100000, $p['suppliers'][0]['net']);
    },
    'painel e rácios: saldos de anos ainda sem abertura somam-se, e ficam iguais depois de fechar e abrir' => function () {
        $db = demoCompany();
        $cli = (int) $db->value("SELECT id FROM third_parties WHERE name = 'Cliente Praia'");
        $cash25 = Stats::monthly($db, 2025)['tesouraria'][11];
        same([2025], Reports::balanceYears($db, 2025));
        Ledger::createFiscalYear($db, 2026);
        Ledger::saveEntry($db, ['date' => '2026-02-10', 'journal' => 'BCO', 'description' => 'Recebimento', 'validate' => true, 'lines' => [
            ['account' => '121', 'debit' => '1.000,00'], ['account' => '211', 'credit' => '1.000,00', 'third_party' => $cli]]]);
        same([2025, 2026], Reports::balanceYears($db, 2026));
        $snap = static function () use ($db): array {
            $r = Stats::ratios($db, 2026, 12);
            return ['cash' => Stats::monthly($db, 2026)['tesouraria'], 'kpi' => array_column(Stats::dashboard($db, 2026, 12)['kpis'], 'value', 'key')['mfl'],
                'owed' => [Stats::debts($db, 2026)['clients']['owed'], Stats::debts($db, 2026)['suppliers']['owed']],
                'base' => $r['base'], 'negative' => Reports::negativeCash($db, 2026)];
        };
        $before = $snap();
        same($cash25, $before['cash'][0], 'janeiro começa com o saldo de dezembro');
        same($cash25 + 100000, $before['cash'][1]);
        same([2025], Stats::dashboard($db, 2026)['carried_years']);
        same(0, Reports::balanceSheet($db, 2026, 12, true)['difference'], 'o balanço com transporte fecha');
        same(100000, Reports::balanceSheet($db, 2026)['sections'][1]['lines'][6]['value'], 'o Balanço oficial não muda');
        // três anos seguidos sem abertura
        Ledger::createFiscalYear($db, 2027);
        same([2025, 2026, 2027], Reports::balanceYears($db, 2027));
        same($cash25 + 100000, Stats::monthly($db, 2027)['tesouraria'][0]);

        Closing::closeYear($db, 2025);
        same($before, $snap(), 'fechado mas ainda sem abertura');
        Closing::openNextYear($db, 2025);
        same([2026], Reports::balanceYears($db, 2026));
        same([2026, 2027], Reports::balanceYears($db, 2027), 'para no ano com abertura');
        same($before, $snap(), 'a abertura não conta duas vezes');
        same($cash25 + 100000, Stats::monthly($db, 2027)['tesouraria'][0]);
    },
    'painel: imobilizado (investimento e depreciações do ano) só quando há bens' => function () {
        $db = demoCompany();
        same(null, BusinessStats::assets($db, 2025));
        Assets::save($db, ['category' => 'informatica', 'description' => 'Portátil', 'acquisition_date' => '2025-07-01', 'cost' => '120.000,00']);
        $a = Stats::dashboard($db, 2025)['assets'];
        same(12000000, $a['investment']);
        same(1, $a['acquired']);
        same((int) round(12000000 * 0.3333 / 12 * 6), $a['depreciation'], 'seis meses a 33,33%');
        same(1, $a['pending']);
    },
    'painel: vendas do mês vs mês anterior e ano anterior, dívidas vencidas por antiguidade, orçamentos e prazos médios' => function () {
        [$db, $cli, $prod, $serv] = salesSetup();
        $fm = Sales::save($db, ['type' => 'FT', 'date' => '2025-03-03', 'due_date' => '2025-03-31', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '10']]]);
        Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'due_date' => '2025-05-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '20']]]);
        $cli2 = (int) Ledger::saveThirdParty($db, ['name' => 'Cliente Mindelo', 'nif' => '200000088', 'kind' => 'C', 'account' => '211'])['id'];
        Sales::save($db, ['type' => 'FT', 'date' => '2025-04-20', 'due_date' => '2025-04-20', 'third_party' => $cli2, 'issue' => true, 'lines' => [['item_id' => $serv['id'], 'qty' => '1']]]);

        // mês completo: abril (850 × 20 + 2 000) contra março (850 × 10)
        $p = BusinessStats::panel($db, 2025, 4, '2025-12-31');
        $m = $p['month_sales'];
        same(false, $m['partial']);
        same(1700000 + 200000, $m['value']);
        same(3, $m['previous_month']['month']);
        same(850000, $m['previous_month']['value']);
        same(round((1900000 - 850000) / 850000 * 100, 1), $m['previous_month']['change']);
        // mês em curso: só os mesmos dias (1 a 5) dos meses comparados
        $m = BusinessStats::panel($db, 2025, 4, '2025-04-05')['month_sales'];
        same(true, $m['partial']);
        same(5, $m['until_day']);
        same(1700000, $m['value']);
        same(850000, $m['previous_month']['value'], 'a fatura de 3 de março entra');
        // janeiro compara com dezembro do ano anterior
        same(12, BusinessStats::panel($db, 2025, 1, '2025-12-31')['month_sales']['previous_month']['month']);

        // dívidas vencidas a 15 de maio: março (45 dias) em 31-60, abril (13 dias) em 1-30, a de 20/4 (25 dias) em 1-30
        $totalMar = (int) Sales::get($db, (int) $fm['id'])['total_cents'];
        $o = BusinessStats::panel($db, 2025, 5, '2025-05-15')['overdue'];
        $b = array_column($o['buckets'], 'value', 'key');
        same($totalMar, $b['d60']);
        same(0, $b['mais90']);
        same($o['total'], array_sum($b));
        same(2, $o['customers'], 'dois clientes');
        same('Cliente Praia', $o['top'][0]['name'], 'o maior devedor primeiro');
        same(45, $o['top'][0]['max_days']);

        // orçamentos: um convertido, um caducado, um em aberto; a taxa conta só os decididos
        $or1 = Sales::save($db, ['type' => 'OR', 'date' => '2025-04-01', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        $ft = Sales::derive($db, (int) $or1['id'], 'FT');
        Sales::save($db, ['id' => $ft['id'], 'date' => '2025-04-25', 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        Sales::save($db, ['type' => 'OR', 'date' => '2025-04-01', 'due_date' => '2025-04-30', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '3']]]);
        Sales::save($db, ['type' => 'OR', 'date' => '2025-05-01', 'due_date' => '2025-06-30', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '2']]]);
        $q = BusinessStats::panel($db, 2025, 5, '2025-05-15')['quotes'];
        same(3, $q['issued']['count']);
        same(1, $q['converted']['count']);
        same(1, $q['expired']['count']);
        same(1, $q['open']['count']);
        same(50.0, $q['rate_count']);
        same(25.0, $q['rate_value'], '1 em 4 unidades do mesmo artigo');

        // prazos médios: recibo 20 dias depois da fatura de março
        Sales::pay($db, (int) $fm['id'], ['date' => '2025-03-23', 'amount_cents' => $totalMar, 'payment_method' => 'NU']);
        $t = BusinessStats::panel($db, 2025, 5, '2025-05-15')['terms'];
        check($t['receivable']['avg_days'] !== null && $t['receivable']['avg_days'] <= 20, 'PMR ponderado (fatura de março 20 dias; faturas em aberto não conta)');
        same(null, $t['receivable']['previous_avg_days']);
    },
];
