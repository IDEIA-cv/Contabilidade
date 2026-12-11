<?php
use Ideia\Assets;
use Ideia\Companies;
use Ideia\DocExport;
use Ideia\FiscalParams;
use Ideia\Ledger;
use Ideia\Money;
use Ideia\Payroll;
use Ideia\Sales;
use Ideia\Stats;
use Ideia\Vat;

// Regras acrescentadas na revisão de qualidade v0.11.2 (docs/13-avaliacao-qualidade.md).
return [
    'valores e quantidades demasiado grandes são recusados com mensagem (antes: erro interno)' => function () {
        [$db, $cli, $prod] = salesSetup();
        throws(fn() => Money::toCents('99999999999999999999'), 'demasiado grande');
        same(99999999999999999, Money::toCents('999 999 999 999 999,99'), 'o maior valor aceite');
        throws(fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '999999999999999']]]), 'Quantidade demasiado grande');
        throws(fn() => Sales::lineAmounts(999_999_999_000, 99_999_999_999_00, 0, 1500), 'demasiado grande');
        throws(fn() => Ledger::saveEntry($db, ['date' => '2025-06-02', 'journal' => 'DIV', 'description' => 'X', 'lines' => [
            ['account' => '121', 'debit' => '99999999999999999999'], ['account' => '51', 'credit' => '99999999999999999999']]]), 'demasiado grande');
    },
    'terceiros: email, NIF com letras, NIF repetido ao alterar e terceiro inexistente' => function () {
        $db = demoCompany();
        throws(fn() => Ledger::saveThirdParty($db, ['name' => 'X', 'kind' => 'C', 'email' => 'nao-e-email']), 'email');
        throws(fn() => Ledger::saveThirdParty($db, ['name' => 'X', 'kind' => 'C', 'nif' => '1234A56789']), 'só tem algarismos');
        $a = Ledger::saveThirdParty($db, ['name' => 'A', 'nif' => '311111111', 'kind' => 'C', 'email' => ' a@a.cv ']);
        same('a@a.cv', $a['email'], 'email sem espaços');
        Ledger::saveThirdParty($db, ['name' => 'B', 'nif' => '322222222', 'kind' => 'C']);
        throws(fn() => Ledger::saveThirdParty($db, ['id' => $a['id'], 'name' => 'A', 'nif' => '322222222', 'kind' => 'C']), 'Já existe');
        same('A2', Ledger::saveThirdParty($db, ['id' => $a['id'], 'name' => 'A2', 'nif' => '311111111', 'kind' => 'C'])['name'], 'alterar mantendo o próprio NIF');
        throws(fn() => Ledger::saveThirdParty($db, ['id' => 987654, 'name' => 'Fantasma', 'kind' => 'C']), 'não encontrado');
        // NIF estrangeiro pode ter letras
        same('PT', Ledger::saveThirdParty($db, ['name' => 'Estrangeiro', 'kind' => 'F', 'country' => 'PT', 'nif' => 'PT500000000'])['country']);
    },
    'exercícios: anos fora do intervalo, anos não seguidos e data de bloqueio inválida' => function () {
        $db = demoCompany();
        throws(fn() => Ledger::createFiscalYear($db, 1800), 'entre 1990 e 2100');
        throws(fn() => Ledger::createFiscalYear($db, 2027), 'seguidos');
        Ledger::createFiscalYear($db, 2026);
        Ledger::createFiscalYear($db, 2024);
        same(true, (bool) Ledger::createFiscalYear($db, 2020, true), 'importação de SAF-T pode trazer um ano isolado');
        throws(fn() => Ledger::lockPeriod($db, 2025, '2025-02-31'), 'inválida');
        throws(fn() => Ledger::lockPeriod($db, 2025, '2026-01-31'), 'dentro do exercício');
        Ledger::lockPeriod($db, 2025, '');
        same(null, $db->value('SELECT locked_until FROM fiscal_years WHERE year = 2025'), 'vazio desbloqueia');
    },
    'imobilizado: taxa negativa recusada, vazia usa a da categoria' => function () {
        $db = demoCompany();
        throws(fn() => Assets::save($db, ['category' => 'informatica', 'description' => 'PC', 'acquisition_date' => '2025-04-10', 'cost' => '1000', 'rate' => '-5']), 'negativa');
        same(3333, (int) Assets::save($db, ['category' => 'informatica', 'description' => 'PC', 'acquisition_date' => '2025-04-10', 'cost' => '1000', 'rate' => ''])['rate_bp']);
    },
    'pessoal: processamento só em exercício existente e aberto' => function () {
        $db = demoCompany();
        FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16']);
        Payroll::saveEmployee($db, ['name' => 'Ana', 'base' => '60 000', 'irps_mode' => 'taxa', 'irps' => '10']);
        throws(fn() => Payroll::create($db, 2031, 1), 'não existe');
        $db->run("UPDATE fiscal_years SET status = 'fechado' WHERE year = 2025");
        throws(fn() => Payroll::create($db, 2025, 11), 'fechado');
    },
    'CSV: texto que o Excel leria como fórmula leva apóstrofo; números ficam iguais' => function () {
        same("'=HYPERLINK(\"x\")", DocExport::csvCell('=HYPERLINK("x")'));
        same("'+351 1", DocExport::csvCell('+351 1'));
        same("'@SUM(A1)", DocExport::csvCell('@SUM(A1)'));
        same('-1234,50', DocExport::csvCell('-1234,50'));
        same('Cliente', DocExport::csvCell('Cliente'));
        $db = demoCompany();
        FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16']);
        Payroll::saveEmployee($db, ['name' => '=1+1', 'base' => '60 000', 'irps_mode' => 'taxa', 'irps' => '10', 'iban' => 'CV84000500000020101234567']);
        $run = Payroll::create($db, 2025, 3);
        check(str_contains(Payroll::transfersCsv($db, (int) $run['id']), "\"'=1+1\""), 'nome do trabalhador protegido no CSV das transferências');
    },
    'painel: IVA só com totais igual ao apuramento completo' => function () {
        $db = demoCompany();
        $full = Vat::settlement($db, 2025, 1, 12);
        $short = Vat::settlement($db, 2025, 1, 12, false);
        foreach (['liquidado', 'dedutivel', 'regularizacoes', 'resultado'] as $k) {
            same($full[$k], $short[$k], $k);
        }
        same($full['resultado'], Stats::dashboard($db, 2025)['kpis'][5]['value']);
    },
    'API: meses fora de 1–12 e parâmetros com tipo errado dão mensagem e não erro interno' => function () {
        $db = demoCompany();
        $c = basename($db->path, '.ideia');
        $r = callApi('stats.dashboard', ['c' => $c, 'to' => 'y']);
        same(true, $r['ok'], 'mês inválido passa ao valor por omissão');
        same('O mês inicial não pode ser depois do mês final.', callApi('reports.income', ['c' => $c, 'from' => '9', 'to' => '3'])['error']);
        $r = callApi('reminders.preview', ['c' => $c, 'party' => '1', 'date' => ['x']]);
        same('Pedido com dados inválidos.', $r['error'], 'lista no endereço');
        $r = callApi('payroll.create', ['c' => $c], 'POST', ['year' => '2025', 'month' => '3', 'date' => ['x']], ['HTTP_X_REQUESTED_WITH' => 'IDEIA']);
        same('Pedido com dados inválidos.', $r['error']);
    },
];
