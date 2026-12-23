<?php
/**
 * Pessoal v0.10: IRPS pela tabela de retenção (fórmula), abonos com incidência de INPS/IRPS e retenção autónoma,
 * obrigações do dia 15 (INPS e IRPS) ligadas ao pagamento, avisos (salário mínimo, NIF, n.º de INPS) e migração v13 → v14.
 */
use Ideia\Db;
use Ideia\FiscalParams;
use Ideia\Ledger;
use Ideia\Payroll;

/** Empresa com as taxas de INPS e a tabela de IRPS publicadas, e o salário mínimo. */
function payrollSetup(): Db
{
    [$db] = salesSetup();
    $p = FiscalParams::published();
    FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16', 'irps_table' => json_encode($p['irps_table']), 'min_wage_cents' => '17 000']);
    return $db;
}

function lineOf(array $run, string $name): array
{
    return array_values(array_filter($run['lines'], fn($l) => $l['name'] === $name))[0];
}

function itemId(Db $db, string $code): int
{
    return (int) $db->value('SELECT id FROM payroll_items WHERE code = ?', [$code]);
}

return [
    'aviso: o mês já tem salários na contabilidade que não vieram do Pessoal' => function () {
        $db = payrollSetup();
        Payroll::saveEmployee($db, ['name' => 'Ana', 'nif' => '123456789', 'base_cents' => '50 000', 'irps_mode' => 'tabela']);
        $manual = fn(string $date) => Ledger::saveEntry($db, ['date' => $date, 'journal' => 'SAL', 'description' => 'Salários importados', 'source' => 'csv', 'validate' => true,
            'lines' => [['account' => '632', 'debit_cents' => 5000000, 'credit_cents' => 0], ['account' => '231', 'debit_cents' => 0, 'credit_cents' => 5000000]]]);
        $manual('2025-02-28');
        $run = Payroll::create($db, 2025, 3);
        same(null, $run['other_costs'], 'mês sem salários (os de fevereiro não contam)');
        same(null, Payroll::post($db, (int) $run['id'])['other_costs'], 'o próprio lançamento não avisa');
        same(null, Payroll::unpost($db, (int) $run['id'])['other_costs'], 'nem o lançamento anulado');
        $e = $manual('2025-03-22');
        $other = Payroll::get($db, (int) $run['id'])['other_costs'];
        same(5000000, $other['total']);
        same([(int) $e['id']], array_column($other['entries'], 'id'));
        same(5000000, Payroll::post($db, (int) $run['id'])['other_costs']['total'], 'depois de lançar continua a avisar, só pelo que veio de fora');
        Ledger::reverseEntry($db, (int) $e['id'], '2025-03-31');
        same(null, Payroll::get($db, (int) $run['id'])['other_costs'], 'o importado foi anulado');
    },
    'IRPS: fórmula de retenção (exemplos publicados, limiar, mínimo e continuidade)' => function () {
        $t = FiscalParams::published()['irps_table'];
        $w = fn(int $cve) => FiscalParams::irpsWithholding($t, $cve * 100);
        same(187500, $w(50000), '50 000 → 1 875');
        same(1027500, $w(100000), '100 000 → 10 275');
        same(3327500, $w(200000), '200 000 → 33 275');
        same(0, $w(36607), 'no limiar não há retenção');
        same(0, $w(20000), 'abaixo do limiar');
        same(10000, $w(36700), 'valor positivo abaixo de 100 → mínimo de 100');
        same(607500, $w(80000), 'limite do 1.º escalão');
        same(intdiv(8000001 * 2100 + 5000, 10000) - 1072500, FiscalParams::irpsWithholding($t, 8000001), '2.º escalão a partir de 80 000,01');
        same(2077500, $w(150000), 'limite do 2.º escalão');
        same(0, FiscalParams::irpsWithholding($t, 0));
    },
    'parâmetros: tabela de IRPS validada, salário mínimo, valores publicados nunca gravados sozinhos' => function () {
        [$db] = salesSetup();
        same(null, FiscalParams::get($db, 'irps_table'), 'começa em branco');
        same(null, FiscalParams::get($db, 'min_wage_cents'));
        throws(fn() => FiscalParams::irpsTable($db), 'Tabela de retenção de IRPS');
        throws(fn() => FiscalParams::save($db, ['irps_table' => json_encode(['brackets' => [['upto' => '150 000', 'rate' => '21', 'deduct' => '0'], ['upto' => '80 000', 'rate' => '14', 'deduct' => '0'], ['upto' => '', 'rate' => '25']]])]), 'crescentes');
        throws(fn() => FiscalParams::save($db, ['irps_table' => json_encode(['brackets' => [['upto' => '80 000', 'rate' => '14']]])]), 'último escalão');
        throws(fn() => FiscalParams::save($db, ['irps_table' => json_encode(['brackets' => [['upto' => '', 'rate' => '140']]])]), 'entre 0 e 100');
        throws(fn() => FiscalParams::save($db, ['min_wage_cents' => '0']), 'Valor inválido');
        // formato do ecrã (texto com vírgulas e espaços)
        FiscalParams::save($db, ['irps_table' => json_encode(['brackets' => [
            ['upto' => '80 000', 'rate' => '14', 'deduct' => '5 125'], ['upto' => '150 000', 'rate' => '21', 'deduct' => '10 725'], ['upto' => '', 'rate' => '25', 'deduct' => '16 725'], ['upto' => '', 'rate' => '', 'deduct' => '']], 'min' => '100'])]);
        same(FiscalParams::published()['irps_table'], FiscalParams::irpsTable($db), 'igual aos valores publicados');
        FiscalParams::save($db, ['min_wage_cents' => '17 000,00']);
        same(1700000, FiscalParams::get($db, 'min_wage_cents'));
        FiscalParams::save($db, ['irps_table' => '', 'min_wage_cents' => '']);
        same(null, FiscalParams::get($db, 'irps_table'), 'vazio apaga');
        same(null, FiscalParams::get($db, 'min_wage_cents'));
    },
    'processamento: IRPS pela tabela, taxa fixa ou manual; tabela copiada e "Atualizar taxas"' => function () {
        [$db] = salesSetup();
        FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16']);
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'base' => '100 000']);
        Payroll::saveEmployee($db, ['name' => 'Rui Tavares', 'nif' => '223456789', 'inps_number' => '1002', 'base' => '50 000', 'irps_mode' => 'taxa', 'irps' => '10']);
        throws(fn() => Payroll::create($db, 2025, 5), 'Tabela de retenção de IRPS');
        FiscalParams::save($db, ['irps_table' => json_encode(FiscalParams::published()['irps_table'])]);
        $r = Payroll::create($db, 2025, 5);
        $ana = lineOf($r, 'Ana Lopes');
        same(1027500, (int) $ana['irps_cents'], 'tabela: 21% × 100 000 − 10 725');
        same(850000, (int) $ana['inps_employee_cents'], 'INPS 8,5%');
        same(1600000, (int) $ana['inps_employer_cents'], 'INPS entidade 16%');
        same(10000000 - 850000 - 1027500, (int) $ana['net_cents']);
        same(500000, (int) lineOf($r, 'Rui Tavares')['irps_cents'], 'taxa fixa de 10%');
        same(FiscalParams::published()['irps_table'], $r['irps_table'], 'tabela copiada para o processamento');
        // mudar os parâmetros não muda o processamento até "Atualizar taxas"
        $t = FiscalParams::published()['irps_table'];
        $t['brackets'][1]['rate_bp'] = 2200;
        FiscalParams::save($db, ['irps_table' => json_encode($t), 'inps_employee_bp' => '9']);
        $r = Payroll::updateLine($db, (int) $ana['id'], ['absence' => '0']);
        same(1027500, (int) lineOf($r, 'Ana Lopes')['irps_cents'], 'continua com a tabela copiada');
        $r = Payroll::updateLine($db, (int) lineOf($r, 'Rui Tavares')['id'], ['irps' => '7 000']);
        $r = Payroll::refreshRates($db, (int) $r['id']);
        same(2200000 - 1072500, (int) lineOf($r, 'Ana Lopes')['irps_cents'], 'nova tabela depois de atualizar');
        same(900000, (int) lineOf($r, 'Ana Lopes')['inps_employee_cents'], 'nova taxa de INPS');
        same(700000, (int) lineOf($r, 'Rui Tavares')['irps_cents'], 'o IRPS manual mantém-se');
        // faltas reduzem as bases
        $r = Payroll::updateLine($db, (int) $ana['id'], ['absence' => '20 000']);
        $ana = lineOf($r, 'Ana Lopes');
        same(8000000, (int) $ana['irps_base_cents']);
        same(607500, (int) $ana['irps_cents'], '14% × 80 000 − 5 125');
        $r = Payroll::post($db, (int) $r['id']);
        throws(fn() => Payroll::refreshRates($db, (int) $r['id']), 'já foi lançado');
    },
    'abonos: incidência de INPS/IRPS por tipo e retenção autónoma (férias, Natal, prémios)' => function () {
        $db = payrollSetup();
        $food = Payroll::saveItem($db, ['name' => 'Subsídio de refeição (isento)', 'inps' => '0', 'irps' => '0']);
        $emp = Payroll::saveEmployee($db, ['name' => 'Maria Silva', 'nif' => '323456789', 'inps_number' => '1003', 'base' => '60 000',
            'items' => json_encode([['item_id' => $food['id'], 'amount' => '5 000'], ['item_id' => itemId($db, 'TRAN'), 'amount' => '3 000']])]);
        same(800000, (int) $emp['allowance_cents'], 'total dos abonos fixos na ficha');
        same(2, count($emp['items']));
        throws(fn() => Payroll::saveEmployee($db, ['id' => $emp['id'], 'name' => 'Maria Silva', 'base' => '60 000', 'items' => json_encode([['item_id' => itemId($db, 'TRAN'), 'amount' => '1'], ['item_id' => itemId($db, 'TRAN'), 'amount' => '2']])]), 'duas vezes');
        $r = Payroll::create($db, 2025, 6);
        $l = lineOf($r, 'Maria Silva');
        same(6800000, (int) $l['gross_cents']);
        same(6300000, (int) $l['inps_base_cents'], 'refeição fora do INPS');
        same(6300000, (int) $l['irps_base_cents'], 'refeição fora do IRPS');
        same(intdiv(6300000 * 850 + 5000, 10000), (int) $l['inps_employee_cents']);
        same(intdiv(6300000 * 1400 + 5000, 10000) - 512500, (int) $l['irps_cents']);
        // subsídio de férias no mês: retenção autónoma, não somada ao mês
        $items = array_map(fn($it) => ['item_id' => $it['item_id'], 'amount_cents' => $it['amount_cents']], $l['items']);
        $items[] = ['item_id' => itemId($db, 'FER'), 'amount' => '60 000'];
        $r = Payroll::updateLine($db, (int) $l['id'], ['items' => json_encode($items)]);
        $l = lineOf($r, 'Maria Silva');
        same(12800000, (int) $l['gross_cents']);
        same(12300000, (int) $l['inps_base_cents'], 'o subsídio de férias conta para o INPS');
        same(6300000, (int) $l['irps_base_cents'], 'base do mês sem o subsídio');
        same(6000000, (int) $l['irps_separate_base_cents']);
        $monthly = intdiv(6300000 * 1400 + 5000, 10000) - 512500;
        $separate = intdiv(6000000 * 1400 + 5000, 10000) - 512500;
        same($monthly + $separate, (int) $l['irps_cents'], 'retenção do mês + retenção autónoma');
        check($monthly + $separate < FiscalParams::irpsWithholding(FiscalParams::published()['irps_table'], 12300000), 'menor do que somar ao mês');
        // a incidência fica copiada na linha: mudar o tipo depois não altera o mês
        Payroll::saveItem($db, ['id' => itemId($db, 'TRAN'), 'name' => 'Subsídio de transporte', 'inps' => '0', 'irps' => '0']);
        $r = Payroll::updateLine($db, (int) $l['id'], ['other_deductions' => '0']);
        same(12300000, (int) lineOf($r, 'Maria Silva')['inps_base_cents'], 'cópia das marcas na linha');
        // retirar abonos
        $r = Payroll::updateLine($db, (int) $l['id'], ['items' => '[]']);
        same(6000000, (int) lineOf($r, 'Maria Silva')['gross_cents']);
        throws(fn() => Payroll::updateLine($db, (int) $l['id'], ['items' => json_encode([['item_id' => 999999, 'amount' => '10']])]), 'tipo de cada abono');
        throws(fn() => Payroll::saveItem($db, ['name' => '']), 'nome do abono');
        $sep = Payroll::saveItem($db, ['name' => 'Gratificação', 'irps' => '0', 'irps_separate' => '1']);
        same(0, (int) $sep['irps_separate'], 'sem IRPS não há retenção autónoma');
    },
    'obrigações do dia 15: datas, pagamento do INPS e do IRPS, anulação bloqueada' => function () {
        same('2025-05-15', Payroll::dueDate(2025, 4), 'quinta-feira');
        same('2025-03-17', Payroll::dueDate(2025, 2), 'sábado 15 → segunda 17');
        same('2025-06-16', Payroll::dueDate(2025, 5), 'domingo 15 → segunda 16');
        same('2025-08-18', Payroll::dueDate(2025, 7), '15 de agosto (feriado, sexta) → segunda 18');
        same('2026-01-15', Payroll::dueDate(2025, 12), 'dezembro → janeiro do ano seguinte');
        // salários: até ao último dia útil do mês a que respeitam (art. 200.º do Código Laboral)
        same('2025-04-30', Payroll::salaryDueDate(2025, 4), 'quarta-feira');
        same('2025-05-30', Payroll::salaryDueDate(2025, 5), 'sábado 31 → sexta 30');
        same('2025-08-29', Payroll::salaryDueDate(2025, 8), 'domingo 31 → sexta 29');
        same('2024-02-29', Payroll::salaryDueDate(2024, 2), 'fevereiro de ano bissexto');
        same('2025-02-28', Payroll::salaryDueDate(2025, 2), 'fevereiro');
        $db = payrollSetup();
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'base' => '100 000']);
        $r = Payroll::create($db, 2025, 4);
        same('rascunho', $r['obligations']['inps']['status']);
        same([], Payroll::obligations($db, 2025), 'rascunhos não entram');
        throws(fn() => Payroll::payObligation($db, (int) $r['id'], 'inps', []), 'Lance primeiro');
        $r = Payroll::post($db, (int) $r['id']);
        $ob = Payroll::obligations($db, 2025);
        same(4, count($ob), 'salários, INPS, IRPS e a DPR');
        same(['salarios', 'inps', 'irps', 'dpr'], array_column($ob, 'kind'));
        same('atraso', $ob[3]['status'], 'DPR por exportar depois do prazo');
        throws(fn() => Payroll::payObligation($db, (int) $r['id'], 'dpr', []), 'inválida');
        same('2025-04-30', $ob[0]['due'], 'salários: último dia útil do mês (art. 200.º)');
        same((int) $r['totals']['net'], $ob[0]['amount']);
        same(850000 + 1600000, $ob[1]['amount']);
        same('2025-05-15', $ob[1]['due']);
        same('atraso', $ob[1]['status'], 'data-limite já passou (hoje)');
        throws(fn() => Payroll::payObligation($db, (int) $r['id'], 'xpto', []), 'inválida');
        throws(fn() => Payroll::payObligation($db, (int) $r['id'], 'inps', ['date' => '2025-04-01']), 'anterior à do processamento');
        $r = Payroll::payObligation($db, (int) $r['id'], 'inps', ['date' => '2025-05-14', 'payment_method' => 'TB']);
        same(['121' => [0, 2450000], '245' => [2450000, 0]], entrySums($db, (int) $r['inps_payment_entry_id']));
        same('pago', $r['obligations']['inps']['status']);
        same(false, $r['obligations']['inps']['late']);
        throws(fn() => Payroll::payObligation($db, (int) $r['id'], 'inps', []), 'já foi registado');
        throws(fn() => Payroll::unpost($db, (int) $r['id']), 'INPS ou o IRPS');
        $r = Payroll::payObligation($db, (int) $r['id'], 'irps', ['date' => '2025-05-20', 'payment_method' => 'NU']);
        same(['111' => [0, 1027500], '242' => [1027500, 0]], entrySums($db, (int) $r['irps_payment_entry_id']));
        same(true, $r['obligations']['irps']['late'], 'pago depois do prazo');
        same(0, (int) $db->value("SELECT COALESCE(SUM(debit_cents - credit_cents), 0) FROM v_movements WHERE account IN ('245', '242')"), 'contas do Estado saldadas');
        same(['salarios' => 'atraso', 'dpr' => 'atraso', 'inps' => 'pago', 'irps' => 'pago'], array_column(Payroll::obligations($db, 2025), 'status', 'kind'), 'salários ainda por pagar; DPR por exportar');
        $r = Payroll::payObligation($db, (int) $r['id'], 'salarios', ['date' => '2025-04-30', 'payment_method' => 'TB']);
        check((int) $r['payment_entry_id'] > 0, 'pagar a obrigação dos salários regista o pagamento dos salários');
        same('pago', $r['obligations']['salarios']['status']);
        same(false, $r['obligations']['salarios']['late']);
        same(['atraso', 'pago', 'pago', 'pago'], array_column(Payroll::obligations($db, 2025), 'status'), 'tudo pago; a DPR continua por exportar');
        // um mês sem IRPS só tem a obrigação do INPS
        Payroll::saveEmployee($db, ['id' => 1, 'name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'base' => '30 000']);
        $r2 = Payroll::post($db, (int) Payroll::create($db, 2025, 5)['id']);
        same('sem_valor', $r2['obligations']['irps']['status']);
        throws(fn() => Payroll::payObligation($db, (int) $r2['id'], 'irps', []), 'Não há');
        check(Ledger::verifyChain($db)['ok']);
    },
    'avisos: salário mínimo, NIF e n.º de INPS (não bloqueiam)' => function () {
        [$db] = salesSetup();
        FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16']);
        $e = Payroll::saveEmployee($db, ['name' => 'Joana', 'base' => '15 000', 'irps_mode' => 'taxa']);
        same(['Falta o NIF.', 'Falta o n.º de INPS.', 'Falta a categoria profissional (obrigatória no recibo, art. 213.º do Código Laboral).'], $e['warnings'], 'sem salário mínimo definido não há aviso de mínimo');
        FiscalParams::save($db, ['min_wage_cents' => '17 000']);
        $list = Payroll::employees($db);
        same(4, count($list[0]['warnings']));
        check(str_contains($list[0]['warnings'][0], 'salário mínimo'));
        Payroll::saveEmployee($db, ['name' => 'Pedro', 'nif' => '423456789', 'inps_number' => '1009', 'role' => 'Técnico', 'base' => '17 000', 'irps_mode' => 'taxa']);
        $r = Payroll::create($db, 2025, 7);
        same(4, $r['warnings_count']);
        same([], lineOf($r, 'Pedro')['warnings'], 'no mínimo e com dados: sem avisos');
        same(true, $r['min_wage_set']);
        $r = Payroll::post($db, (int) $r['id']);
        same('lancado', $r['status'], 'os avisos não impedem o lançamento');
        Payroll::saveEmployee($db, ['id' => $e['id'], 'name' => 'Joana', 'base' => '15 000', 'irps_mode' => 'taxa', 'active' => '0']);
        same([], Payroll::employees($db)[1]['warnings'], 'inativos sem avisos');
    },
    'compatibilidade: subsídios e outros abonos como na v0.9; recibo com cada abono' => function () {
        $db = payrollSetup();
        $e = Payroll::saveEmployee($db, ['name' => 'Rui', 'nif' => '523456789', 'inps_number' => '1010', 'base' => '40 000', 'allowance' => '4 000', 'allowance_taxable' => '0', 'irps' => '5']);
        same('taxa', $e['irps_mode'], 'taxa indicada sem modo → taxa');
        same('Subsídios fixos (fora da base)', $e['items'][0]['name']);
        $r = Payroll::create($db, 2025, 8);
        $l = lineOf($r, 'Rui');
        same(4000000, (int) $l['inps_base_cents']);
        $r = Payroll::updateLine($db, (int) $l['id'], ['other' => '2 000']);
        $l = lineOf($r, 'Rui');
        same(4600000, (int) $l['gross_cents']);
        same(4200000, (int) $l['inps_base_cents'], 'outros abonos contam; subsídio fora da base não');
        $r = Payroll::updateLine($db, (int) $l['id'], ['other' => '']);
        same(4400000, (int) lineOf($r, 'Rui')['gross_cents'], 'vazio retira o abono');
        $html = Payroll::payslipHtml($db, (int) $l['id']);
        check(str_contains($html, 'Subsídios fixos (fora da base)') && str_contains($html, 'taxa de 5%') && str_contains($html, 'Base de incidência do INPS'), 'recibo com abonos, modo de IRPS e bases');
        $e = Payroll::saveEmployee($db, ['id' => $e['id'], 'name' => 'Rui', 'base' => '40 000']);
        same('taxa', $e['irps_mode'], 'alterar sem enviar o modo mantém o modo');
        same(1, count($e['items']), 'sem "items" nem "allowance" os abonos fixos ficam');
        throws(fn() => Payroll::saveEmployee($db, ['name' => 'X', 'irps_mode' => 'outro']), 'Modo');
        throws(fn() => Payroll::saveEmployee($db, ['name' => 'X', 'start_date' => '2025-05-01', 'end_date' => '2025-04-01']), 'anterior à de admissão');
    },
    'migração v13 → v14: subsídios e abonos em rascunho passam a abonos por tipo; lançados intactos' => function () {
        [$db] = salesSetup();
        FiscalParams::save($db, ['inps_employee_bp' => '8', 'inps_employer_bp' => '16']);
        // estado da v0.9 (v13): sem tabelas novas e sem colunas novas
        $a = Payroll::saveEmployee($db, ['name' => 'Ana', 'base' => '60 000', 'irps' => '10']);
        $b = Payroll::saveEmployee($db, ['name' => 'Rui', 'base' => '40 000', 'irps_mode' => 'taxa']);
        $posted = Payroll::post($db, (int) Payroll::create($db, 2025, 3)['id']);
        $draft = Payroll::create($db, 2025, 4);
        $db->run('DELETE FROM payroll_line_items');
        $db->run('DELETE FROM employee_items');
        $db->run("UPDATE employees SET allowance_cents = 500000, allowance_taxable = 1 WHERE id = ?", [$a['id']]);
        $db->run("UPDATE employees SET allowance_cents = 400000, allowance_taxable = 0 WHERE id = ?", [$b['id']]);
        $db->run('UPDATE payroll_lines SET allowance_cents = 500000, other_cents = 200000, gross_cents = gross_cents + 700000 WHERE run_id = ? AND employee_id = ?', [$draft['id'], $a['id']]);
        $grossPosted = (int) $db->value('SELECT SUM(gross_cents) FROM payroll_lines WHERE run_id = ?', [$posted['id']]);
        foreach (['payroll_line_items', 'employee_items', 'payroll_items'] as $t) {
            $db->run("DROP TABLE $t");
        }
        foreach (['employees' => ['irps_mode'], 'payroll_runs' => ['irps_table', 'inps_payment_entry_id', 'irps_payment_entry_id'], 'payroll_lines' => ['inps_base_cents', 'irps_base_cents', 'irps_separate_base_cents']] as $t => $cols) {
            foreach ($cols as $c) {
                $db->run("ALTER TABLE $t DROP COLUMN $c");
            }
        }
        $db->setMeta('schema_version', '13');
        $db2 = new Db($db->path);
        same((string) Db::SCHEMA_VERSION, $db2->meta('schema_version'));
        same(count(Payroll::DEFAULT_ITEMS) + 2, (int) $db2->value('SELECT COUNT(*) FROM payroll_items'), 'tipos por omissão + subsídios migrados');
        $emps = array_column(Payroll::employees($db2), null, 'name');
        same('taxa', $emps['Ana']['irps_mode']);
        same('tabela', $emps['Rui']['irps_mode'], 'sem taxa → tabela');
        same('Subsídios fixos', $emps['Ana']['items'][0]['name']);
        same(0, (int) $emps['Rui']['items'][0]['inps'], 'subsídio fora da base fica sem incidência');
        $d = Payroll::get($db2, (int) $draft['id']);
        $ana = lineOf($d, 'Ana');
        same(['Subsídios fixos', 'Outros abonos'], array_column($ana['items'], 'name'));
        same(700000, (int) $ana['allowance_cents']);
        same(0, (int) $ana['other_cents']);
        same($grossPosted, (int) $db2->value('SELECT SUM(gross_cents) FROM payroll_lines WHERE run_id = ?', [$posted['id']]), 'lançado intacto');
        same(0, (int) $db2->value('SELECT COUNT(*) FROM payroll_line_items li JOIN payroll_lines l ON l.id = li.line_id WHERE l.run_id = ?', [$posted['id']]), 'lançado sem abonos convertidos');
        check((int) lineOf(Payroll::get($db2, (int) $posted['id']), 'Ana')['inps_base_cents'] > 0, 'bases preenchidas para consulta');
        // o rascunho migrado recalcula (Ana: taxa 10% sobre 60 000 + 7 000)
        $d = Payroll::updateLine($db2, (int) $ana['id'], ['absence' => '0']);
        same(670000, (int) lineOf($d, 'Ana')['irps_cents']);
        check(Ledger::verifyChain($db2)['ok']);
    },
    'recibos e entrega: email e IBAN/NIB na ficha, todos os recibos, transferências em CSV' => function () {
        $db = payrollSetup();
        same(null, Payroll::normalizeIban(''));
        same('CV64000300004547069110176', Payroll::normalizeIban('cv64 0003 0000 4547 0691 1017 6'), 'IBAN CV válido');
        same('000300004547069110176', Payroll::normalizeIban('0003 0000 4547 0691 1017 6'), 'NIB de 21 algarismos');
        same('PT50000201231234567890154', Payroll::normalizeIban('PT50 0002 0123 1234 5678 9015 4'), 'IBAN estrangeiro');
        throws(fn() => Payroll::normalizeIban('CV65 0003 0000 4547 0691 1017 6'), 'dígitos de controlo');
        throws(fn() => Payroll::normalizeIban('CV64 0003 0000 4547'), '25 caracteres');
        throws(fn() => Payroll::normalizeIban('12345'), 'não parece válido');
        throws(fn() => Payroll::saveEmployee($db, ['name' => 'X', 'email' => 'sem-arroba']), 'email');
        $a = Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'base' => '100 000', 'email' => 'ana@exemplo.cv', 'iban' => 'CV64 0003 0000 4547 0691 1017 6']);
        same('ana@exemplo.cv', $a['email']);
        same('CV64000300004547069110176', $a['iban']);
        same('CV64 0003 0000 4547 0691 1017 6', Payroll::formatIban($a['iban']));
        Payroll::saveEmployee($db, ['name' => 'Rui "Tó" Tavares', 'nif' => '223456789', 'inps_number' => '1002', 'base' => '50 000', 'iban' => '000300004547069110176']);
        Payroll::saveEmployee($db, ['name' => 'Zé Sem Conta', 'nif' => '323456789', 'inps_number' => '1003', 'base' => '30 000']);
        $r = Payroll::create($db, 2025, 9);
        same('ana@exemplo.cv', lineOf($r, 'Ana Lopes')['email'], 'email da ficha no processamento');
        $t = Payroll::transfers($db, (int) $r['id']);
        same(2, $t['count']);
        same(['Ana Lopes', 'Rui "Tó" Tavares'], array_column($t['transfers'], 'name'));
        same([['name' => 'Zé Sem Conta', 'amount' => (int) lineOf($r, 'Zé Sem Conta')['net_cents']]], $t['missing'], 'sem IBAN fica de fora e é indicado');
        same((int) lineOf($r, 'Ana Lopes')['net_cents'] + (int) lineOf($r, 'Rui "Tó" Tavares')['net_cents'], $t['total']);
        same('Salario 09/2025', $t['reference']);
        $csv = Payroll::transfersCsv($db, (int) $r['id']);
        check(str_starts_with($csv, "\u{FEFF}Nome;NIF;IBAN/NIB;Valor;Descritivo\r\n"), 'cabeçalho com BOM');
        $ana = lineOf($r, 'Ana Lopes');
        check(str_contains($csv, '"Ana Lopes";"123456789";"CV64000300004547069110176";' . number_format($ana['net_cents'] / 100, 2, ',', '') . ';"Salario 09/2025"'), 'linha da Ana');
        check(str_contains($csv, '"Rui ""Tó"" Tavares"'), 'aspas escapadas');
        check(!str_contains($csv, 'Zé Sem Conta'), 'sem IBAN não entra no ficheiro');
        same(4, substr_count($csv, "\r\n"), 'cabeçalho + 2 transferências + total');
        $html = Payroll::payslipsHtml($db, (int) $r['id']);
        same(3, substr_count($html, '<section class="slip">'), 'um recibo por trabalhador');
        check(str_contains($html, 'break-before:page') && !str_contains($html, 'data-autoprint'), 'quebra de página, sem impressão automática');
        check(str_contains(Payroll::payslipsHtml($db, (int) $r['id'], true), 'window.print()'), 'impressão automática pedida');
        $one = Payroll::payslipHtml($db, (int) $ana['id'], true);
        check(str_contains($one, 'IBAN/NIB CV64 0003') && str_contains($one, 'window.print()') && str_contains($one, '<title>Recibo de vencimento Ana Lopes 09/2025</title>'), 'recibo com IBAN e impressão automática');
        check(str_contains(Payroll::payslipHtml($db, (int) lineOf($r, 'Rui "Tó" Tavares')['id']), 'Rui &quot;Tó&quot; Tavares'), 'nome escapado no recibo');
        $db->run('UPDATE employees SET iban = NULL');
        throws(fn() => Payroll::transfersCsv($db, (int) $r['id']), 'IBAN/NIB');
        throws(fn() => Payroll::payslipsHtml($db, 999999), 'não encontrado');
    },
];
