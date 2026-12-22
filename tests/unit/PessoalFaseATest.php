<?php
/**
 * Pessoal, fase A (v0.15, esquema v18): proporcional na admissão e saída, descontos por tipo e limite de 1/3 (art. 203.º),
 * abonos com mínimo legal, salário mínimo em tempo parcial, tipo de contrato, calendário fiscal, assistente e simulador.
 * Usa payrollSetup(), lineOf() e itemId() de PayrollTest.php (carregado antes, por ordem alfabética).
 */
use Ideia\Calendar;
use Ideia\Db;
use Ideia\Ledger;
use Ideia\Payroll;
use Ideia\Vat;

return [
    'proporcional: admissão a 16 de um mês de 30 dias paga metade da base e dos abonos proporcionais; o prémio não' => function () {
        $db = payrollSetup();
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'role' => 'Técnica', 'base' => '100 000', 'start_date' => '2025-06-16',
            'items' => [['item_id' => itemId($db, 'ALIM'), 'amount' => '10 000'], ['item_id' => itemId($db, 'PREM'), 'amount' => '5 000']]]);
        Payroll::saveEmployee($db, ['name' => 'Rui Tavares', 'nif' => '223456789', 'inps_number' => '1002', 'role' => 'Motorista', 'base' => '60 000', 'start_date' => '2024-01-01', 'end_date' => '2025-06-10']);
        Payroll::saveEmployee($db, ['name' => 'Eva Gomes', 'nif' => '323456789', 'inps_number' => '1003', 'role' => 'Rececionista', 'base' => '40 000']);
        $r = Payroll::create($db, 2025, 6);
        $ana = lineOf($r, 'Ana Lopes');
        same(5000000, (int) $ana['base_cents'], 'metade da base (15 de 30 dias)');
        same([15, 30], [(int) $ana['days'], (int) $ana['month_days']]);
        $amounts = array_column($ana['items'], 'amount_cents', 'name');
        same(500000, (int) $amounts['Subsídio de alimentação'], 'subsídio de alimentação proporcional');
        same(500000, (int) $amounts['Prémio de produtividade'], 'o prémio não é proporcional');
        $rui = lineOf($r, 'Rui Tavares');
        same(2000000, (int) $rui['base_cents'], 'saída a 10: 10 de 30 dias');
        same(10, (int) $rui['days']);
        $eva = lineOf($r, 'Eva Gomes');
        same(null, $eva['days'], 'mês completo: sem dias');
        same(4000000, (int) $eva['base_cents']);
        same([null, 28], Payroll::contractDays(['start_date' => '2020-01-01'], 2025, 2));
        same([1, 31], Payroll::contractDays(['start_date' => '2025-01-31'], 2025, 1));
        check(str_contains(Payroll::payslipHtml($db, (int) $ana['id']), '15 de 30 dias de contrato'), 'o recibo mostra os dias');
    },
    'descontos por tipo: 3 tipos dão 3 linhas no lançamento; o aviso de 1/3 só conta judiciais, indemnizações e multas' => function () {
        $db = payrollSetup();
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'role' => 'Técnica', 'base' => '60 000']);
        $r = Payroll::create($db, 2025, 7);
        $id = (int) lineOf($r, 'Ana Lopes')['id'];
        throws(fn() => Payroll::updateLine($db, $id, ['deductions' => json_encode([['kind' => 'adiantamento', 'amount' => '1 000']])]), 'referência');
        throws(fn() => Payroll::updateLine($db, $id, ['deductions' => json_encode([['kind' => 'outro', 'amount' => '1 000']])]), 'Descreva');
        throws(fn() => Payroll::updateLine($db, $id, ['deductions' => json_encode([['kind' => 'xpto', 'amount' => '1 000']])]), 'tipo de cada desconto');
        throws(fn() => Payroll::updateLine($db, $id, ['deductions' => json_encode([['kind' => 'multa', 'amount' => '0']])]), 'valor de cada desconto');
        // dentro do limite: 10 000 + 5 000 = 15 000 < 20 000 (1/3 de 60 000); a refeição não conta
        $r = Payroll::updateLine($db, $id, ['deductions' => json_encode([['kind' => 'judicial', 'amount' => '10 000', 'reference' => 'Penhora 12/2025'],
            ['kind' => 'multa', 'amount' => '5 000'], ['kind' => 'servico', 'description' => 'Refeições', 'amount' => '30 000']])]);
        $l = lineOf($r, 'Ana Lopes');
        same(4500000, (int) $l['other_deductions_cents']);
        same(3, count($l['deductions']));
        check(!array_filter($l['warnings'], fn($w) => str_contains($w, '1/3')), 'sem aviso de 1/3');
        // acima: 20 000 + 5 000 = 25 000 > 20 000
        $r = Payroll::updateLine($db, $id, ['deductions' => json_encode([['kind' => 'judicial', 'amount' => '20 000'], ['kind' => 'multa', 'amount' => '5 000'], ['kind' => 'servico', 'description' => 'Refeições', 'amount' => '3 000']])]);
        $l = lineOf($r, 'Ana Lopes');
        check((bool) array_filter($l['warnings'], fn($w) => str_contains($w, '1/3 da retribuição base')), 'aviso de 1/3');
        check(!array_filter($l['warnings'], fn($w) => str_contains($w, 'art. 374.º')), 'a multa de 5 000 não passa 10 dias');
        $r = Payroll::post($db, (int) $r['id']);
        $lines = $db->all("SELECT description, credit_cents FROM entry_lines WHERE entry_id = ? AND account LIKE '238%' ORDER BY credit_cents DESC", [$r['entry_id']]);
        same(3, count($lines), 'uma linha por tipo na conta 238');
        same(2000000, (int) $lines[0]['credit_cents']);
        check(str_contains($lines[0]['description'], 'penhora'), 'descrição do tipo');
        $html = Payroll::payslipHtml($db, $id);
        check(str_contains($html, 'Multa disciplinar') && str_contains($html, 'Refeições'), 'o recibo mostra cada desconto');
    },
    'descontos: o campo antigo "outros descontos" fica um desconto do tipo "outro"; a migração v18 faz o mesmo' => function () {
        $db = payrollSetup();
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'role' => 'Técnica', 'base' => '60 000']);
        $r = Payroll::create($db, 2025, 8);
        $id = (int) lineOf($r, 'Ana Lopes')['id'];
        $l = lineOf(Payroll::updateLine($db, $id, ['other_deductions' => '2 500']), 'Ana Lopes');
        same([['outro', 250000]], array_map(fn($d) => [$d['kind'], (int) $d['amount_cents']], $l['deductions']));
        same(250000, (int) $l['other_deductions_cents']);
        $l = lineOf(Payroll::updateLine($db, $id, ['other_deductions' => '']), 'Ana Lopes');
        same([], $l['deductions']);
        // linha antiga: valor sem descontos por tipo
        $db->run('UPDATE payroll_lines SET other_deductions_cents = 120000 WHERE id = ?', [$id]);
        $db->run("UPDATE payroll_items SET prorate = 1 WHERE code = 'FER'");
        Payroll::migrateV18($db);
        same(120000, (int) $db->value("SELECT amount_cents FROM payroll_deductions WHERE line_id = ? AND kind = 'outro'", [$id]));
        same(0, (int) $db->value("SELECT prorate FROM payroll_items WHERE code = 'FER'"), 'subsídio de férias não proporcional');
        same(2000, (int) $db->value("SELECT min_base_bp FROM payroll_items WHERE code = 'ISEN'"), 'isenção de horário com mínimo de 20%');
        Payroll::migrateV18($db);
        same(1, (int) $db->value('SELECT COUNT(*) FROM payroll_deductions WHERE line_id = ?', [$id]), 'a migração não duplica');
        same(Db::SCHEMA_VERSION, (int) $db->meta('schema_version'));
    },
    'abonos legais, tempo parcial e contrato: avisos' => function () {
        $db = payrollSetup();
        $e = Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'role' => 'Técnica', 'base' => '100 000',
            'items' => [['item_id' => itemId($db, 'ISEN'), 'amount' => '15 000']]]);
        check((bool) array_filter($e['warnings'], fn($w) => str_contains($w, 'Isenção de horário abaixo do mínimo legal de 20%') && str_contains($w, 'art. 158.º')), 'isenção abaixo de 20%');
        $e = Payroll::saveEmployee($db, ['id' => $e['id'], 'name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'role' => 'Técnica', 'base' => '100 000',
            'items' => [['item_id' => itemId($db, 'ISEN'), 'amount' => '20 000']]]);
        same([], $e['warnings'], '20% chega');
        // tempo parcial: 22 h → mínimo 8 500
        $p = Payroll::saveEmployee($db, ['name' => 'Rui Tavares', 'nif' => '223456789', 'inps_number' => '1002', 'role' => 'Limpeza', 'base' => '9 000', 'weekly_hours' => '22']);
        same([], $p['warnings'], '9 000 a 22 h está acima do mínimo proporcional');
        same(22, (int) $p['weekly_hours']);
        $p = Payroll::saveEmployee($db, ['id' => $p['id'], 'name' => 'Rui Tavares', 'nif' => '223456789', 'inps_number' => '1002', 'role' => 'Limpeza', 'base' => '8 000', 'weekly_hours' => '22']);
        check(str_contains(implode(' ', $p['warnings']), 'proporcional às 22 h semanais (' . \Ideia\Money::format(850000)), 'abaixo do mínimo proporcional: ' . implode(' ', $p['warnings']));
        $p = Payroll::saveEmployee($db, ['id' => $p['id'], 'name' => 'Rui Tavares', 'nif' => '223456789', 'inps_number' => '1002', 'role' => 'Limpeza', 'base' => '8 000', 'weekly_hours' => '44']);
        same(null, $p['weekly_hours'], '44 h = tempo inteiro');
        throws(fn() => Payroll::saveEmployee($db, ['name' => 'X', 'base' => '1', 'weekly_hours' => '70']), 'Horas semanais');
        throws(fn() => Payroll::saveEmployee($db, ['name' => 'X', 'base' => '1', 'contract_type' => 'xpto']), 'Tipo de contrato');
        // contrato a termo
        $w = fn(array $e) => Payroll::warnings($e + ['base_cents' => 2000000, 'nif' => '123456789', 'inps_number' => '1', 'role' => 'x'], null, [], null, '2025-06-01');
        check(str_contains(implode(' ', $w(['contract_type' => 'termo'])), 'sem data de fim'));
        check(str_contains(implode(' ', $w(['contract_type' => 'termo', 'contract_end' => '2025-06-20'])), 'termina a 20/06/2025'));
        same([], $w(['contract_type' => 'termo', 'contract_end' => '2025-09-20']), 'mais de 30 dias: sem aviso');
        check(str_contains(implode(' ', $w(['contract_type' => 'termo', 'contract_end' => '2025-05-20'])), 'terminou'));
        same([], $w(['contract_type' => 'termo', 'contract_end' => '2025-05-20', 'end_date' => '2025-05-20']), 'saída registada');
        $t = Payroll::saveEmployee($db, ['name' => 'Eva Gomes', 'base' => '40 000', 'contract_type' => 'sem_termo', 'contract_end' => '2025-12-31']);
        same(null, $t['contract_end'], 'só o contrato a termo guarda o fim');
        // abono novo com mínimo indicado à mão
        $it = Payroll::saveItem($db, ['name' => 'Subsídio de risco', 'min_base' => '10', 'prorate' => '0']);
        same([1000, 0], [(int) $it['min_base_bp'], (int) $it['prorate']]);
        throws(fn() => Payroll::saveItem($db, ['name' => 'X', 'min_base' => '150']), 'entre 0 e 100');
    },
    'calendário: salários, INPS e IRPS por pagar, processamento em falta e IVA por apurar' => function () {
        $db = payrollSetup();
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'role' => 'Técnica', 'base' => '100 000', 'start_date' => '2025-01-01']);
        $r = Payroll::post($db, (int) Payroll::create($db, 2025, 4)['id']);
        $cal = Calendar::upcoming($db, 45, '2025-05-10', true);
        $by = [];
        foreach ($cal['items'] as $o) {
            $by[$o['kind'] . ' ' . $o['period']] = $o;
        }
        same('atraso', $by['salarios 04/2025']['status'] ?? null, 'salários de abril em atraso a 10/05 (prazo 30/04)');
        same('proximo', $by['inps 04/2025']['status'] ?? null, 'INPS até 15/05: próximos 10 dias');
        same('2025-05-15', $by['irps 04/2025']['due'] ?? null);
        check(isset($by['iva 02/2025']) && $by['iva 02/2025']['status'] === 'sem_prazo', 'IVA de fevereiro por apurar, sem prazo');
        check(!isset($by['processamento 04/2025']), 'abril está lançado');
        // fim de maio: processamento de maio por criar (a partir do dia 25)
        $cal = Calendar::upcoming($db, 45, '2025-05-26', true);
        $kinds = array_map(fn($o) => $o['kind'] . ' ' . $o['period'], $cal['items']);
        check(in_array('processamento 05/2025', $kinds, true), 'processamento de maio por criar');
        // pagar resolve; apurar o IVA também
        Payroll::pay($db, (int) $r['id'], ['date' => '2025-04-30']);
        Payroll::payObligation($db, (int) $r['id'], 'inps', ['date' => '2025-05-12']);
        Payroll::payObligation($db, (int) $r['id'], 'irps', ['date' => '2025-05-12']);
        Vat::postSettlement($db, 2025, 1, 3);
        $cal = Calendar::upcoming($db, 45, '2025-05-10', true);
        $kinds = array_map(fn($o) => $o['kind'] . ' ' . $o['period'], $cal['items']);
        check(!array_filter($kinds, fn($k) => str_contains($k, '04/2025') && !str_starts_with($k, 'processamento') && !str_starts_with($k, 'dpr')), 'pagos: saem do calendário');
        check(in_array('dpr 04/2025', $kinds, true), 'a DPR de abril continua por exportar (não é um pagamento)');
        check(!array_filter($kinds, fn($k) => str_starts_with($k, 'iva')), 'IVA apurado: sai do calendário');
        // sem acesso ao Pessoal só fica o IVA
        same([], array_filter(Calendar::upcoming($db, 45, '2025-05-10', false)['items'], fn($o) => $o['group'] === 'pessoal'));
    },
    'assistente: o que falta, "Fazer mais tarde" e quem pode gravar' => function () {
        [$db] = salesSetup();
        $s = Payroll::setupStatus($db);
        same(true, $s['needed']);
        same(['inps_employee_bp', 'inps_employer_bp', 'irps_table', 'min_wage_cents'], $s['missing']);
        same(false, $s['later']);
        same(true, $s['can_save'], 'sem utilizadores pode gravar');
        $db->setMeta('payroll_setup_later', '2025-01-01 10:00:00');
        same(true, Payroll::setupStatus($db)['later']);
        $db = payrollSetup();
        $s = Payroll::setupStatus($db);
        same([false, []], [$s['needed'], $s['missing']]);
    },
    'simulador: o ilíquido dá o mesmo líquido que o processamento; o líquido pretendido acerta a 1 centavo nos três escalões' => function () {
        $db = payrollSetup();
        $prem = itemId($db, 'PREM');
        $cases = [['30 000', []], ['60 000', []], ['120 000', []], ['300 000', []], ['70 000', [['item_id' => $prem, 'amount' => '10 000']]]];
        foreach ($cases as $i => [$base, $items]) {
            $e = Payroll::saveEmployee($db, ['name' => "Caso $i", 'nif' => '12345678' . $i, 'inps_number' => "10$i", 'role' => 'x', 'base' => $base, 'items' => $items]);
        }
        $run = Payroll::create($db, 2025, 9);
        foreach ($cases as $i => [$base, $items]) {
            $sim = Payroll::simulate($db, ['date' => '2025-09-30', 'mode' => 'gross', 'base' => $base, 'items' => json_encode($items)]);
            $l = lineOf($run, "Caso $i");
            same((int) $l['net_cents'], $sim['net_cents'], "caso $i: líquido igual ao processamento");
            same((int) $l['inps_employer_cents'], $sim['inps_employer_cents']);
            same($sim['gross_cents'] + $sim['inps_employer_cents'], $sim['month_cost_cents']);
        }
        foreach (['30 000', '36 000', '62 000', '100 000', '250 000'] as $net) {
            $sim = Payroll::simulate($db, ['date' => '2025-09-30', 'mode' => 'net', 'net' => $net]);
            $diff = $sim['net_cents'] - \Ideia\Money::toCents($net);
            check($diff >= 0 && $diff <= 1, "líquido {$net}: diferença {$diff} centavo(s)");
            $below = Payroll::simulate($db, ['date' => '2025-09-30', 'mode' => 'gross', 'base' => \Ideia\Money::format($sim['base_cents'] - 1)]);
            check($below['net_cents'] < \Ideia\Money::toCents($net), "líquido {$net}: é o menor vencimento base");
        }
        $sim = Payroll::simulate($db, ['date' => '2025-09-30', 'mode' => 'gross', 'base' => '50 000', 'holiday' => '1', 'christmas' => '1']);
        same(12 * $sim['month_cost_cents'] + 2 * (5000000 + 800000), $sim['year_cost_cents'], 'custo anual com os dois subsídios');
        $sim = Payroll::simulate($db, ['date' => '2025-09-30', 'mode' => 'gross', 'base' => '50 000', 'irps_mode' => 'taxa', 'irps' => '10']);
        same(500000, $sim['irps_cents'], 'taxa fixa');
        throws(fn() => Payroll::simulate($db, ['mode' => 'net', 'net' => '']), 'líquido pretendido');
        throws(fn() => Payroll::simulate($db, ['mode' => 'gross', 'base' => '']), 'vencimento base');
        [$empty] = salesSetup();
        throws(fn() => Payroll::simulate($empty, ['mode' => 'gross', 'base' => '50 000']), 'Defina primeiro');
        same(0, (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'pessoal.sim%'"), 'não grava nada');
    },
];
