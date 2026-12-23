<?php
// Avisos do relatório de testes funcionais de 28/11/2026 (N4, H4, N5, D3, N10, N11).
use Ideia\Ledger;
use Ideia\Reports;
use Ideia\Sales;
use Ideia\Stats;
use Ideia\Vat;
use Ideia\Auth;

return [
    'N4: balanço separa clientes por terceiro (saldo credor de um cliente vai para o passivo)' => function () {
        $db = demoCompany();
        $a = Ledger::saveThirdParty($db, ['name' => 'Mercearia', 'nif' => '111111112', 'kind' => 'C']);
        $b = Ledger::saveThirdParty($db, ['name' => 'Hotel', 'nif' => '111111113', 'kind' => 'C']);
        Ledger::saveEntry($db, ['date' => '2025-05-02', 'journal' => 'VEN', 'description' => 'Venda Mercearia', 'validate' => true, 'lines' => [
            ['account' => '211', 'debit' => '23000', 'third_party' => $a['id']], ['account' => '721', 'credit' => '23000'],
        ]]);
        Ledger::saveEntry($db, ['date' => '2025-05-03', 'journal' => 'BCO', 'description' => 'Hotel paga a mais', 'validate' => true, 'lines' => [
            ['account' => '121', 'debit' => '11500'], ['account' => '211', 'credit' => '11500', 'third_party' => $b['id']],
        ]]);
        $bs = Reports::balanceSheet($db, 2025);
        $line = static function (string $sec, string $label) use ($bs): int {
            foreach ($bs['sections'] as $s) {
                foreach ($s['key'] === $sec ? $s['lines'] : [] as $l) {
                    if ($l['label'] === $label) {
                        return (int) $l['value'];
                    }
                }
            }
            return -1;
        };
        same(2300000, $line('ac', 'Clientes'), 'ativo mostra o que a Mercearia deve');
        same(1150000, $line('pc', 'Outras contas a pagar'), 'saldo a favor do Hotel no passivo');
        same(0, $bs['difference']);
    },
    'N4b: depois do apuramento do IVA, as contas do Estado contam por conta e não por terceiro' => function () {
        $db = demoCompany();
        $a = Ledger::saveThirdParty($db, ['name' => 'Mercearia', 'nif' => '111111112', 'kind' => 'C']);
        $f = Ledger::saveThirdParty($db, ['name' => 'Armazém', 'nif' => '111111114', 'kind' => 'F']);
        Ledger::saveEntry($db, ['date' => '2025-05-02', 'journal' => 'VEN', 'description' => 'Venda', 'validate' => true, 'lines' => [
            ['account' => '211', 'debit' => '23000', 'third_party' => $a['id']], ['account' => '721', 'credit' => '20000'],
            ['account' => '2433', 'credit' => '3000', 'third_party' => $a['id']]]]);
        Ledger::saveEntry($db, ['date' => '2025-05-03', 'journal' => 'COM', 'description' => 'Compra', 'validate' => true, 'lines' => [
            ['account' => '624', 'debit' => '10000'], ['account' => '2432', 'debit' => '1500', 'third_party' => $f['id']],
            ['account' => '221', 'credit' => '11500', 'third_party' => $f['id']]]]);
        $state = static function () use ($db): array {
            $out = [];
            foreach (Reports::balanceSheet($db, 2025)['sections'] as $s) {
                foreach ($s['lines'] as $l) {
                    if ($l['label'] === 'Estado e outros entes públicos') {
                        $out[$s['key']] = $l['value'];
                    }
                }
            }
            return $out;
        };
        $before = $state();
        $equity = Reports::balanceSheet($db, 2025)['total_capital_proprio'];
        Vat::postSettlement($db, 2025, 1, 12);
        $after = $state();
        $bal = array_column($db->all("SELECT SUM(debit_cents - credit_cents) AS b FROM v_movements WHERE fiscal_year = 2025 AND account LIKE '24%' GROUP BY account"), 'b');
        same(array_sum(array_map(static fn($b) => max((int) $b, 0), $bal)), $after['ac'], 'ativo: só contas a favor da empresa');
        same(array_sum(array_map(static fn($b) => max(-(int) $b, 0), $bal)), $after['pc'], 'passivo: só contas a pagar');
        same($before['pc'] - $before['ac'], $after['pc'] - $after['ac']);
        same($equity, Reports::balanceSheet($db, 2025)['total_capital_proprio']);
    },
    'N5: caixa negativa vai para o passivo e aparece como alerta no painel' => function () {
        $db = demoCompany();
        Ledger::saveEntry($db, ['date' => '2025-05-10', 'journal' => 'CXA', 'description' => 'Despesa em numerário', 'validate' => true, 'lines' => [
            ['account' => '622', 'debit' => '13800'], ['account' => '111', 'credit' => '13800'],
        ]]);
        $bs = Reports::balanceSheet($db, 2025);
        $pc = array_column(array_values(array_filter($bs['sections'], fn($s) => $s['key'] === 'pc'))[0]['lines'], 'value', 'label');
        same(1380000, (int) $pc['Caixa e bancos com saldo credor']);
        same(0, $bs['difference']);
        $neg = Stats::dashboard($db, 2025)['negative_cash'];
        same('111', $neg[0]['account'] ?? null);
        same(-1380000, (int) $neg[0]['balance']);
    },
    'H4: painel de vendas não abate documentos pagos a mais (igual à lista de dívidas)' => function () {
        [$db, $cli, $prod] = salesSetup();
        $other = Ledger::saveThirdParty($db, ['name' => 'Hotel', 'nif' => '111111113', 'kind' => 'C']);
        $ft1 = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '2']]]);
        $ft2 = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $other['id'], 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        $rc = Sales::pay($db, (int) $ft2['id'], ['date' => '2025-04-10', 'amount' => '977,50', 'payment_method' => 'TB']);
        // simula um documento com saldo negativo (pago a mais)
        $db->run('UPDATE sales_settlements SET amount_cents = amount_cents + 50000 WHERE receipt_id = ?', [$rc['id']]);
        $debt = array_sum(array_column(Sales::debtors($db)['rows'], 'open'));
        same(195500, $debt);
        same($debt, Sales::summary($db, 2025)['open']);
    },

    'D3: o crédito de IVA do período anterior (2437) aparece e abate ao imposto a pagar' => function () {
        $c = \Ideia\Companies::create(['name' => 'IVA ' . uniqid(), 'nif' => '200000001', 'year' => 2025]);
        $db = \Ideia\Companies::open($c['id']);
        Ledger::saveEntry($db, ['date' => '2025-01-15', 'journal' => 'COM', 'description' => 'Compra janeiro', 'validate' => true, 'lines' => [
            ['account' => '624', 'debit' => '100000'], ['account' => '2432', 'debit' => '15000', 'vat_code' => 'DED', 'vat_base' => '100000'], ['account' => '221', 'credit' => '115000'],
        ]]);
        Vat::postSettlement($db, 2025, 1, 1);
        Ledger::saveEntry($db, ['date' => '2025-02-10', 'journal' => 'VEN', 'description' => 'Venda fevereiro', 'validate' => true, 'lines' => [
            ['account' => '211', 'debit' => '46000'], ['account' => '721', 'credit' => '40000'], ['account' => '2433', 'credit' => '6000', 'vat_code' => 'NOR', 'vat_base' => '40000'],
        ]]);
        $feb = Vat::settlement($db, 2025, 2, 2);
        same(600000, $feb['resultado']);
        same(1500000, $feb['credito_anterior']);
        same(0, $feb['a_entregar']);
        same(900000, $feb['a_reportar']);
        $e = Vat::postSettlement($db, 2025, 2, 2);
        $lines = array_column(Ledger::getEntry($db, (int) $e['id'])['lines'], null, 'account');
        same(600000, (int) $lines['2437']['credit_cents'], 'crédito usado sai da 2437');
        check(!isset($lines['2436']), 'nada a pagar');
        same(900000, Vat::settlement($db, 2025, 3, 3)['credito_anterior'], 'sobra passa para março');
    },

    'N11: restauro com mensagem clara, cadeia quebrada assinalada e nome distinto' => function () {
        $db = demoCompany('Restauro');
        $file = $db->path;
        $tmp = tempnam(sys_get_temp_dir(), 'rst');
        $raw = (string) file_get_contents($file);
        file_put_contents($tmp, substr($raw, 0, intdiv(strlen($raw), 2)));
        throws(fn() => \Ideia\Companies::restore($tmp, 'cortada.ideia'), 'danificado');
        copy($file, $tmp);
        $r = \Ideia\Companies::restore($tmp, 'copia.ideia');
        check($r['chain_ok'] && $r['renamed'], 'cópia boa: cadeia ok e nome distinto');
        check(str_contains($r['name'], '(cópia de '));
        // adulteração: altera um valor de um lançamento validado diretamente no ficheiro
        $t = new \PDO('sqlite:' . $tmp);
        outsideEdit($t, 'UPDATE entry_lines SET debit_cents = 100 WHERE id = (SELECT MIN(id) FROM entry_lines WHERE debit_cents > 0)');
        $t = null;
        $r2 = \Ideia\Companies::restore($tmp, 'adulterada.ideia');
        same(false, $r2['chain_ok']);
        @unlink($tmp);
    },

    'N10: palavras-passe fáceis recusadas e acessos no registo' => function () {
        Auth::actAs(null);
        foreach (['123456', '12345678', 'abcdefgh', 'aaaaaaaa', 'Password', 'joana2025x'] as $weak) {
            throws(fn() => Auth::checkPassword($weak, 'joana'), '');
        }
        Auth::checkPassword('sal-e-mar-24', 'joana');
        Auth::setup('chefe', 'Chefe', 'segredo-forte');
        Auth::saveUser(['username' => 'rui', 'name' => 'Rui', 'role' => 'colaborador', 'password' => 'colab-123']);
        Auth::logout();
        try { Auth::login('rui', 'errada-000'); } catch (\Ideia\UserError) {}
        Auth::login('chefe', 'segredo-forte');
        $events = array_column(Auth::accessLog(), 'event');
        foreach (['acessos.ativados', 'utilizador.criado', 'saida', 'entrada.falhada', 'entrada'] as $ev) {
            check(in_array($ev, $events, true), "registo de acessos tem $ev");
        }
        same('entrada', $events[0]);
        Auth::disable('segredo-forte');
        Auth::actAs(null);
    },
];
