<?php
/**
 * v0.19: Código das Sociedades Comerciais, fase 2: sócios e capital, operações de capital, aplicação de resultados
 * (reserva legal, art. 40.º, dividendo mínimo), dividendos no Calendário e movimentos com sócios.
 * Usa legalLda() e confirmSociedadesPack() de SociedadesTest.php (carregado antes, por ordem alfabética).
 */
use Ideia\Auth;
use Ideia\Calendar;
use Ideia\Closing;
use Ideia\Company;
use Ideia\Ledger;
use Ideia\Partners;
use Ideia\Profits;

/** demoCompany (lucro de 80.000 em 2025) com a Lda, as regras confirmadas, 2025 fechado e 2026 aberto. */
function closedLda(bool $reserveFull = false): \Ideia\Db
{
    $db = demoCompany();
    legalLda($db);
    Company::saveLegal($db, ['capital_paid' => '']);
    confirmSociedadesPack($db);
    if ($reserveFull) {
        // reserva legal já constituída (200.000 = 1/5 do capital e o mínimo da Lda)
        Ledger::saveEntry($db, ['date' => '2025-01-03', 'journal' => 'DIV', 'description' => 'Reserva legal inicial', 'validate' => true, 'lines' => [
            ['account' => '121', 'debit' => '200000'], ['account' => '551', 'credit' => '200000']]]);
    }
    Closing::closeYear($db, 2025);
    Closing::openNextYear($db, 2025);
    return $db;
}

return [
    'plano: subcontas de sócios 253, 262, 263 e 265 nas empresas novas e na migração' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        foreach (['253', '262', '263', '265'] as $c) {
            check(Ledger::isMovementAccount($db, $c), "conta {$c}");
        }
        $db->run("DELETE FROM accounts WHERE code IN ('262', '265')");
        Partners::migrateV19($db);
        same('Quotas não liberadas', $db->value("SELECT name FROM accounts WHERE code = '262'"));
        same('26', $db->value("SELECT parent FROM accounts WHERE code = '265'"));
        // conta-mãe de movimento (sem subcontas): não se acrescenta nada debaixo dela
        $db->run("DELETE FROM accounts WHERE code IN ('262', '265')");
        $db->run("UPDATE accounts SET parent = NULL WHERE parent = '26'");
        Partners::migrateV19($db);
        same(null, $db->value("SELECT 1 FROM accounts WHERE code = '262'"), 'não transforma 26 em conta-mãe');
        same(\Ideia\Db::SCHEMA_VERSION, (int) $db->meta('schema_version'));
    },

    'sócios: terceiro parte relacionada, percentagens e avisos legais' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        legalLda($db);
        same([], Partners::warnings($db), 'sem sócios, sem avisos');
        $a = Partners::save($db, ['name' => 'Ana Lopes', 'nif' => '111222333', 'nominal' => '600 000', 'paid' => '600 000', 'since' => '2019-11-01']);
        $tp = $db->one('SELECT * FROM third_parties WHERE id = (SELECT third_party FROM partners WHERE id = ?)', [$a['id']]);
        same(1, (int) $tp['related']);
        same('O', $tp['kind']);
        // sócio com NIF de um terceiro que já existe: usa esse terceiro
        $cli = $db->value("SELECT id FROM third_parties WHERE nif = '123456789'");
        $b = Partners::save($db, ['name' => 'Cliente Praia', 'nif' => '123456789', 'nominal' => '399 999,50', 'paid' => '100 000', 'since' => '2020-01-01']);
        same((int) $cli, (int) $db->value('SELECT third_party FROM partners WHERE id = ?', [$b['id']]));
        same(1, (int) $db->value('SELECT related FROM third_parties WHERE id = ?', [$cli]));
        $list = Partners::list($db);
        same(6000, (int) $list[0]['share_bp']);
        // sem as regras confirmadas: só o que não depende delas (divisível por 1$, soma vs capital)
        $w = implode(' | ', Partners::warnings($db));
        check(str_contains($w, 'divisível por 1$00'), $w);
        check(str_contains($w, 'é diferente do capital social'), $w);
        check(!str_contains($w, 'mais do que'), 'diferimento só com a regra');
        confirmSociedadesPack($db);
        $w = implode(' | ', Partners::warnings($db));
        check(str_contains($w, 'Cliente Praia: falta realizar 299 999,50, mais do que 50%'), $w);
        check(str_contains($w, 'há mais de 3 anos'), $w);
        Partners::save($db, ['id' => $b['id'], 'name' => 'Cliente Praia', 'nif' => '123456789', 'nominal' => '50', 'paid' => '50']);
        check(str_contains(implode(' | ', Partners::warnings($db)), 'inferior ao mínimo de 100,00'), 'quota mínima');
        // unipessoal com dois sócios
        Company::saveLegal($db, ['legal_form' => 'unipessoal']);
        check(str_contains(implode(' | ', Partners::warnings($db)), 'um único sócio'), 'unipessoal');
        // SA: ações com o mesmo valor nominal, mínimo 1.000$
        Company::saveLegal($db, ['legal_form' => 'sa']);
        Partners::save($db, ['id' => $a['id'], 'name' => 'Ana Lopes', 'nif' => '111222333', 'nominal' => '600 000', 'paid' => '600 000', 'shares' => '1000']);
        check(str_contains(implode(' | ', Partners::warnings($db)), 'abaixo do mínimo de 1 000,00'), implode(' | ', Partners::warnings($db)));
        throws(fn() => Partners::save($db, ['name' => 'X', 'nominal' => '100', 'paid' => '200']), 'entre 0 e o valor nominal');
        throws(fn() => Partners::save($db, ['name' => '', 'nominal' => '100']), 'nome do sócio');
        throws(fn() => Partners::save($db, ['name' => 'X', 'nominal' => '100', 'since' => '2025-02-01', 'until' => '2024-01-01']), 'anterior');
        Partners::delete($db, $b['id']);
        same(1, count(Partners::list($db)));
    },

    'capital: subscrição, realização e incorporação de reservas atualizam a contabilidade e os dados legais' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        Company::saveLegal($db, ['legal_form' => 'lda', 'capital' => '1 000 000']);
        $a = Partners::save($db, ['name' => 'Ana Lopes', 'nominal' => '1 000 000']);
        $c = Partners::ledgerCapital($db, 2025);
        same([1000000_00, 0, 1000000_00], [$c['subscribed'], $c['unpaid'], $c['paid']]);
        // aumento de 500.000 subscrito pela Ana, realizado em metade
        $r = Partners::capitalOperation($db, ['kind' => 'subscricao', 'date' => '2025-06-01', 'amount' => '500 000', 'partner_id' => $a['id'], 'document' => 'Ata 3']);
        same([1500000_00, 1000000_00], [$r['capital'], $r['capital_paid']]);
        same(1500000_00, Company::legal($db)['capital']);
        same(1000000_00, Company::legal($db)['capital_paid']);
        throws(fn() => Partners::capitalOperation($db, ['kind' => 'realizacao', 'date' => '2025-06-10', 'amount' => '600 000', 'cash_account' => '121']), 'por realizar na conta 261');
        throws(fn() => Partners::capitalOperation($db, ['kind' => 'realizacao', 'date' => '2025-06-10', 'amount' => '100', 'cash_account' => '721']), 'conta bancária');
        Partners::capitalOperation($db, ['kind' => 'realizacao', 'date' => '2025-06-10', 'amount' => '250 000', 'cash_account' => '121', 'partner_id' => $a['id']]);
        $c = Partners::ledgerCapital($db, 2025);
        same([1500000_00, 250000_00, 1250000_00], [$c['subscribed'], $c['unpaid'], $c['paid']]);
        same(1250000_00, Company::legal($db)['capital_paid']);
        $p = $db->one('SELECT * FROM partners WHERE id = ?', [$a['id']]);
        same([1500000_00, 1250000_00], [(int) $p['nominal_cents'], (int) $p['paid_cents']]);
        check(str_contains(Company::identityText($db), 'Capital social 1 500 000 ECV (realizado 1 250 000 ECV)'), Company::identityText($db));
        // incorporação: só com reservas disponíveis
        throws(fn() => Partners::capitalOperation($db, ['kind' => 'incorporacao', 'date' => '2025-07-01', 'amount' => '10 000', 'from_account' => '552']), 'disponível para incorporar');
        Ledger::saveEntry($db, ['date' => '2025-07-01', 'journal' => 'DIV', 'description' => 'Reservas livres', 'validate' => true, 'lines' => [
            ['account' => '121', 'debit' => '50000'], ['account' => '552', 'credit' => '50000']]]);
        Partners::capitalOperation($db, ['kind' => 'incorporacao', 'date' => '2025-07-02', 'amount' => '50 000', 'from_account' => '552']);
        same([1550000_00, 1300000_00], [Company::legal($db)['capital'], Company::legal($db)['capital_paid']]);
        same(3, (int) $db->value("SELECT COUNT(*) FROM entries WHERE source = 'capital'"));
        // empresário em nome individual: não há operações de capital
        Company::saveLegal($db, ['legal_form' => 'ei', 'capital' => '']);
        throws(fn() => Partners::capitalOperation($db, ['kind' => 'subscricao', 'date' => '2025-08-01', 'amount' => '1']), 'são para sociedades');
    },

    'aplicação de resultados: reserva legal por preencher impede dividendos (art. 254.º)' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        legalLda($db);
        confirmSociedadesPack($db);
        throws(fn() => Profits::preview($db, 2025), 'Feche primeiro');
        Closing::closeYear($db, 2025);
        throws(fn() => Profits::preview($db, 2025), 'Abra primeiro o exercício 2026');
        Closing::openNextYear($db, 2025);
        $p = Profits::preview($db, 2025);
        same(80000_00, $p['profit']);
        same(200000_00, $p['target'], 'Lda: 1/5 do capital (200.000) e mínimo 200.000');
        same(4000_00, $p['reserve_min'], '1/20 do lucro');
        same(false, $p['reserve_full']);
        same([0, 0], [$p['max_dividends'], $p['min_dividends']]);
        same(['legal_reserve' => 4000_00, 'other_reserves' => 0, 'dividends' => 0, 'retained' => 76000_00], $p['proposal']);
        throws(fn() => Profits::post($db, 2025, ['date' => '2026-03-20', 'minutes' => 'Ata 5', 'legal_reserve' => '3 000']), 'nula (art. 75.º');
        throws(fn() => Profits::post($db, 2025, ['date' => '2026-03-20', 'minutes' => 'Ata 5', 'legal_reserve' => '4 000', 'dividends' => '10 000']), 'art. 254.º, n.º 3');
        throws(fn() => Profits::post($db, 2025, ['date' => '2026-03-20', 'legal_reserve' => '4 000']), 'ata');
        throws(fn() => Profits::post($db, 2025, ['date' => '2025-12-31', 'minutes' => 'Ata 5', 'legal_reserve' => '4 000']), 'depois de 31/12/2025');
        throws(fn() => Profits::post($db, 2025, ['date' => '2026-03-20', 'minutes' => 'Ata 5', 'legal_reserve' => '50 000', 'other_reserves' => '40 000']), 'maior do que o lucro');
        $r = Profits::post($db, 2025, ['date' => '2026-03-20', 'minutes' => 'Ata 5', 'legal_reserve' => '10 000', 'other_reserves' => '20 000']);
        $e = Ledger::getEntry($db, $r['entry']);
        same(['56' => [30000_00, 0], '551' => [0, 10000_00], '552' => [0, 20000_00]], array_combine(array_column($e['lines'], 'account'), array_map(fn($l) => [(int) $l['debit_cents'], (int) $l['credit_cents']], $e['lines'])));
        same(50000_00, (int) Profits::active($db, 2025)['retained_cents']);
        throws(fn() => Profits::post($db, 2025, ['date' => '2026-03-21', 'minutes' => 'Ata 6', 'legal_reserve' => '4 000']), 'já está registada');
        throws(fn() => Ledger::reverseManual($db, $r['entry']), 'Aplicação de resultados');
        Profits::undo($db, 2025, '2026-03-25');
        same(null, Profits::active($db, 2025));
        Profits::post($db, 2025, ['date' => '2026-03-26', 'minutes' => 'Ata 6', 'legal_reserve' => '4 000']);
        same(4000_00, (int) Profits::active($db, 2025)['legal_reserve_cents']);
    },

    'aplicação de resultados: dividendo mínimo, art. 40.º, dividendos por sócio e prazo de 30 dias no Calendário' => function () {
        Auth::actAs(null);
        $db = closedLda(true);
        $a = Partners::save($db, ['name' => 'Ana Lopes', 'nif' => '111222333', 'nominal' => '750 000']);
        $b = Partners::save($db, ['name' => 'Bruno Silva', 'nif' => '444555666', 'nominal' => '250 000']);
        $p = Profits::preview($db, 2025);
        same(true, $p['reserve_full']);
        same([0, 80000_00, 80000_00, 40000_00], [$p['reserve_min'], $p['distributable'], $p['max_dividends'], $p['min_dividends']]);
        same(80000_00, $p['art40_limit'], 'capital próprio 1.280.000 − capital 1.000.000 − reserva 200.000');
        throws(fn() => Profits::post($db, 2025, ['date' => '2026-03-20', 'minutes' => 'Ata 5', 'dividends' => '30 000']), 'metade do lucro distribuível');
        throws(fn() => Profits::post($db, 2025, ['date' => '2026-03-20', 'minutes' => 'Ata 5', 'other_reserves' => '0', 'dividends' => '80 000,01']), 'maior do que o lucro');
        $r = Profits::post($db, 2025, ['date' => '2026-03-20', 'minutes' => 'Ata 5', 'dividends' => '40 000,01', 'other_reserves' => '10 000']);
        $lines = array_values(array_filter(Ledger::getEntry($db, $r['entry'])['lines'], fn($l) => $l['account'] === '264'));
        same([3000000, 1000001], array_map(fn($l) => (int) $l['credit_cents'], $lines), '75% / 25%, resto no último');
        same((int) $db->value('SELECT third_party FROM partners WHERE id = ?', [$a['id']]), (int) $lines[0]['third_party']);
        // Calendário: dividendos a pagar até 19/04/2026 (30 dias)
        $cal = Calendar::upcoming($db, 45, '2026-04-10');
        $d = array_values(array_filter($cal['items'], fn($o) => $o['kind'] === 'dividendos'));
        same(1, count($d));
        same(['2026-04-19', 4000001, 'proximo'], [$d[0]['due'], $d[0]['amount'], $d[0]['status']]);
        // pago ao Bruno: fica só o da Ana
        Ledger::saveEntry($db, ['date' => '2026-04-01', 'journal' => 'BCO', 'description' => 'Dividendos Bruno', 'validate' => true, 'lines' => [
            ['account' => '264', 'debit' => '10000,01', 'third_party' => $lines[1]['third_party']], ['account' => '121', 'credit' => '10000,01']]]);
        $d = array_values(array_filter(Calendar::upcoming($db, 45, '2026-04-25')['items'], fn($o) => $o['kind'] === 'dividendos'));
        same([30000_00, 'atraso'], [$d[0]['amount'], $d[0]['status']]);
        Ledger::saveEntry($db, ['date' => '2026-04-26', 'journal' => 'BCO', 'description' => 'Dividendos Ana', 'validate' => true, 'lines' => [
            ['account' => '264', 'debit' => '30000', 'third_party' => $lines[0]['third_party']], ['account' => '121', 'credit' => '30000']]]);
        same([], array_values(array_filter(Calendar::upcoming($db, 45, '2026-04-27')['items'], fn($o) => $o['kind'] === 'dividendos')));
        // dividendo abaixo do mínimo com a cláusula indicada
        Profits::undo($db, 2025, '2026-04-27');
        Profits::post($db, 2025, ['date' => '2026-04-28', 'minutes' => 'Ata 7', 'dividends' => '10 000', 'below_min_reason' => 'Cláusula 12.ª do contrato']);
        same('Cláusula 12.ª do contrato', Profits::active($db, 2025)['below_min_reason']);
    },

    'aplicação de resultados: prejuízo, lucro que só cobre prejuízos e art. 40.º com capital próprio curto' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        legalLda($db);
        confirmSociedadesPack($db);
        Ledger::saveEntry($db, ['date' => '2025-05-01', 'journal' => 'DIV', 'description' => 'Gastos', 'validate' => true, 'lines' => [
            ['account' => '624', 'debit' => '100000'], ['account' => '121', 'credit' => '100000']]]);
        Closing::closeYear($db, 2025);
        Closing::openNextYear($db, 2025);
        $p = Profits::preview($db, 2025);
        same(true, $p['nothing']);
        check(str_contains($p['message'], 'não teve lucro'), $p['message']);
        throws(fn() => Profits::post($db, 2025, ['date' => '2026-03-20', 'minutes' => 'Ata 1']), 'não teve lucro');
        // 2026: lucro de 15.000 cobre só os 20.000 de prejuízos transitados
        Ledger::saveEntry($db, ['date' => '2026-05-01', 'journal' => 'DIV', 'description' => 'Venda', 'validate' => true, 'lines' => [
            ['account' => '121', 'debit' => '15000'], ['account' => '721', 'credit' => '15000']]]);
        Closing::closeYear($db, 2026);
        Closing::openNextYear($db, 2026);
        $p = Profits::preview($db, 2026);
        same([15000_00, 20000_00, 15000_00, true], [$p['profit'], $p['losses'], $p['covered'], $p['nothing']]);
        check(str_contains($p['message'], 'só cobre prejuízos'), $p['message']);
        // sociedade anónima: mínimo de 2.500.000
        Company::saveLegal($db, ['legal_form' => 'sa']);
        Ledger::saveEntry($db, ['date' => '2027-05-01', 'journal' => 'DIV', 'description' => 'Venda', 'validate' => true, 'lines' => [
            ['account' => '121', 'debit' => '100000'], ['account' => '721', 'credit' => '100000']]]);
        Closing::closeYear($db, 2027);
        Closing::openNextYear($db, 2027);
        $p = Profits::preview($db, 2027);
        same([100000_00, 5000_00, 95000_00, 2500000_00, 5000_00], [$p['profit'], $p['covered'], $p['base'], $p['target'], $p['reserve_min']]);
    },

    'movimentos com sócios: lista do exercício e documento escrito em falta na unipessoal (art. 230.º)' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        legalLda($db);
        $a = Partners::save($db, ['name' => 'Ana Lopes', 'nif' => '111222333', 'nominal' => '1 000 000']);
        $tp = (int) $db->value('SELECT third_party FROM partners WHERE id = ?', [$a['id']]);
        $e = Ledger::saveEntry($db, ['date' => '2025-04-01', 'journal' => 'BCO', 'description' => 'Suprimento da sócia', 'validate' => true, 'lines' => [
            ['account' => '121', 'debit' => '300000'], ['account' => '253', 'credit' => '300000', 'third_party' => $tp]]]);
        $m = Partners::relatedMovements($db, 2025);
        same(1, count($m['rows']));
        same(['Ana Lopes', 300000_00, false], [$m['rows'][0]['party'], (int) $m['rows'][0]['credit_cents'], $m['rows'][0]['missing_document']]);
        Company::saveLegal($db, ['legal_form' => 'unipessoal']);
        $m = Partners::relatedMovements($db, 2025);
        same([true, 1], [$m['rows'][0]['missing_document'], $m['missing']]);
        \Ideia\Attachments::add($db, (int) $e['id'], 'contrato-suprimento.pdf', '%PDF-1.4 teste');
        same(0, Partners::relatedMovements($db, 2025)['missing']);
        // a marca também se muda na ficha do terceiro (e não se perde quando a ficha é gravada sem ela)
        $cli = (int) $db->value("SELECT id FROM third_parties WHERE nif = '123456789'");
        Ledger::saveThirdParty($db, ['id' => $cli, 'name' => 'Cliente Praia', 'nif' => '123456789', 'kind' => 'C', 'related' => '1']);
        Ledger::saveThirdParty($db, ['id' => $cli, 'name' => 'Cliente Praia', 'nif' => '123456789', 'kind' => 'C']);
        same(1, (int) $db->value('SELECT related FROM third_parties WHERE id = ?', [$cli]));
        Ledger::saveThirdParty($db, ['id' => $cli, 'name' => 'Cliente Praia', 'nif' => '123456789', 'kind' => 'C', 'related' => '0']);
        same(0, (int) $db->value('SELECT related FROM third_parties WHERE id = ?', [$cli]));
    },

    'API: sócios e resultados só para o administrador; leitura para todos' => function () {
        $db = closedLda(true);
        $id = basename($db->path, '.ideia');
        $r = callApi('profits.preview', ['c' => $id, 'year' => '2025']);
        same(80000_00, $r['data']['profit'] ?? null, json_encode($r));
        $r = callApi('partners.save', ['c' => $id], 'POST', ['name' => 'Ana Lopes', 'nominal' => '1 000 000'], ['HTTP_X_REQUESTED_WITH' => 'IDEIA']);
        check(($r['ok'] ?? false) === true, json_encode($r));
        $r = callApi('partners.list', ['c' => $id, 'year' => '2026']);
        same(1, count($r['data']['partners']));
        same(1000000_00, $r['data']['capital']['subscribed']);
    },
];
