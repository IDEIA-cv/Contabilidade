<?php
/**
 * Pessoal, fase C (v0.23, esquema v22): mapa anual por trabalhador com a conferência das contas 242, 245 e 231 do diário
 * SAL, declaração de rendimentos e fecho do mês (itens automáticos, manuais e livres).
 * Usa payrollSetup(), lineOf() de PayrollTest.php, b1Setup()/b1Emp() de PessoalFaseB1Test.php e bankCsv() de BankTest.php.
 */
use Ideia\Bank;
use Ideia\Db;
use Ideia\Ledger;
use Ideia\MonthClose;
use Ideia\Payroll;
use Ideia\PayrollAnnual;
use Ideia\Recurring;
use Ideia\Sales;
use Ideia\Vat;

/** Ano de 2025 com os 12 processamentos lançados (2 trabalhadores; o segundo entra em julho). */
function cYear(): Db
{
    $db = b1Setup();
    Payroll::saveEmployee($db, ['name' => 'Bruna Silva', 'nif' => '223456789', 'inps_number' => '1002', 'role' => 'Rececionista', 'base' => '45 000', 'start_date' => '2025-07-01']);
    for ($m = 1; $m <= 12; $m++) {
        Payroll::post($db, (int) Payroll::create($db, 2025, $m)['id']);
    }
    return $db;
}

return [
    'mapa anual: 12 meses lançados por trabalhador; totais iguais aos dos processamentos; confere com 245, 242 e 231' => function () {
        $db = cYear();
        $a = PayrollAnnual::annual($db, 2025);
        same(range(1, 12), $a['posted_months']);
        same(['Ana Lopes', 'Bruna Silva'], array_column($a['employees'], 'name'));
        same(12, count($a['employees'][0]['months']));
        same(6, count($a['employees'][1]['months']), 'Bruna só a partir de julho');
        same(12 * 8800000, $a['employees'][0]['total']['base']);
        $sum = ['gross' => 0, 'irps' => 0, 'net' => 0, 'inps' => 0];
        foreach (Payroll::runs($db, 2025) as $r) {
            $g = Payroll::get($db, (int) $r['id'])['totals'];
            $sum['gross'] += $g['gross'];
            $sum['irps'] += $g['irps'];
            $sum['net'] += $g['net'];
            $sum['inps'] += $g['inps_employee'] + $g['inps_employer'];
        }
        same([$sum['gross'], $sum['irps'], $sum['net']], [$a['total']['gross'], $a['total']['irps'], $a['total']['net']]);
        same($sum['inps'], $a['check']['inps']['map']);
        same([0, 0, 0], [$a['check']['inps']['diff'], $a['check']['irps']['diff'], $a['check']['net']['diff']], 'bate com a contabilidade');
        same($a['total']['gross'], array_sum(array_column($a['months'], 'gross')), 'totais por mês');
        // processamento anulado: sai do mapa e o estorno no diário SAL mantém a conferência certa
        $dec = (int) $db->value('SELECT id FROM payroll_runs WHERE year = 2025 AND month = 12');
        Payroll::unpost($db, $dec);
        $a = PayrollAnnual::annual($db, 2025);
        same(range(1, 11), $a['posted_months']);
        same([12], $a['drafts']);
        same(0, $a['check']['irps']['diff']);
        // lançamento à mão no diário SAL na conta 245: aparece à parte (aviso), sem mudar a diferença do Pessoal
        Ledger::saveEntry($db, ['date' => '2025-12-20', 'journal' => 'SAL', 'description' => 'Acerto INPS à mão', 'validate' => true, 'lines' => [
            ['account' => \Ideia\FiscalParams::account($db, 'acc_payroll_charges'), 'debit' => '1 000,00'], ['account' => '245', 'credit' => '1 000,00']]]);
        $k = PayrollAnnual::annual($db, 2025)['check']['inps'];
        same([0, 100000], [$k['diff'], $k['manual']]);
        // um lançamento do Pessoal alterado à mão (linha de 245 reduzida): diferença
        $entry = (int) $db->value("SELECT entry_id FROM payroll_runs WHERE year = 2025 AND month = 1");
        outsideEdit($db, "UPDATE entry_lines SET credit_cents = credit_cents - 500 WHERE entry_id = ? AND account = '245'", [$entry]);
        same(-500, PayrollAnnual::annual($db, 2025)['check']['inps']['diff']);
        same([], PayrollAnnual::annual($db, 2024)['employees'], 'ano sem processamentos');
        throws(fn() => PayrollAnnual::annual($db, 1990), 'Ano inválido');
    },
    'mapa anual: declaração de rendimentos e retenções do trabalhador' => function () {
        $db = cYear();
        $a = PayrollAnnual::annual($db, 2025);
        $bruna = $a['employees'][1];
        $html = PayrollAnnual::declarationHtml($db, (int) $bruna['id'], 2025);
        check(str_contains($html, 'Declaração de rendimentos e retenções · 2025'));
        check(str_contains($html, 'Bruna Silva') && str_contains($html, '223456789'));
        check(str_contains($html, 'Julho') && !str_contains($html, '<td>Junho</td>'), 'só os meses com rendimentos');
        check(str_contains($html, \Ideia\Money::format($bruna['total']['gross'])) && str_contains($html, \Ideia\Money::format($bruna['total']['irps'])), 'totais');
        throws(fn() => PayrollAnnual::declarationHtml($db, (int) $bruna['id'], 2024), 'não tem processamentos');
    },
    'fecho do mês: salários, INPS e IRPS e IVA pelos dados; marcar à mão com nota; itens livres' => function () {
        $db = cYear();
        $m = static fn(Db $db, int $month) => array_column(MonthClose::get($db, 2025, $month, true)['items'], null, 'key');
        $i = $m($db, 2);
        same('pendente', $i['salarios']['status']);
        same('Salários por pagar.', $i['salarios']['detail']);
        same('pendente', $i['inps_irps']['status']);
        check(str_contains($i['inps_irps']['detail'], '01/2025'));
        same('pendente', $i['efatura']['status']);
        same(false, $i['efatura']['auto']);
        same('na', $i['avencas']['status'], 'sem avenças');
        $feb = (int) $db->value('SELECT id FROM payroll_runs WHERE year = 2025 AND month = 2');
        $jan = (int) $db->value('SELECT id FROM payroll_runs WHERE year = 2025 AND month = 1');
        Payroll::pay($db, $feb, ['date' => '2025-02-28', 'payment_method' => 'TB']);
        Payroll::payObligation($db, $jan, 'inps', ['date' => '2025-02-14', 'payment_method' => 'TB']);
        $i = $m($db, 2);
        same('feito', $i['salarios']['status']);
        same('IRPS de 01/2025 por entregar.', $i['inps_irps']['detail']);
        Payroll::payObligation($db, $jan, 'irps', ['date' => '2025-02-14', 'payment_method' => 'TB']);
        same('feito', $m($db, 2)['inps_irps']['status']);
        same('na', $m($db, 1)['inps_irps']['status'], 'dezembro de 2024: antes do primeiro exercício');
        // IVA: fevereiro apurado no trimestre
        same('pendente', $m($db, 2)['iva']['status']);
        Vat::postSettlement($db, 2025, 1, 3);
        same('feito', $m($db, 2)['iva']['status']);
        // manual: e-Fatura com nota; desmarcar
        $g = MonthClose::mark($db, 2025, 2, 'efatura', true, 'Importadas a 05/03');
        $e = array_column($g['items'], null, 'key')['efatura'];
        same(['manual', 'Importadas a 05/03'], [$e['status'], $e['mark']['note']]);
        check((bool) $db->value("SELECT 1 FROM audit_log WHERE action = 'fecho_mes.marcado'"));
        same('pendente', array_column(MonthClose::mark($db, 2025, 2, 'efatura', false)['items'], null, 'key')['efatura']['status']);
        throws(fn() => MonthClose::mark($db, 2025, 2, 'xpto', true), 'desconhecido');
        throws(fn() => MonthClose::mark($db, 2025, 13, 'efatura', true), 'inválido');
        // itens livres
        $c = MonthClose::saveCustomItems($db, ['Enviar documentos ao contabilista', '', 'Enviar documentos ao contabilista', 'Arquivar faturas']);
        same(['Enviar documentos ao contabilista', 'Arquivar faturas'], array_column($c, 'label'));
        $key = $c[0]['key'];
        same($key, MonthClose::saveCustomItems($db, "Arquivar faturas\nEnviar documentos ao contabilista")[1]['key'], 'a chave mantém-se');
        MonthClose::mark($db, 2025, 2, $key, true);
        $g = MonthClose::get($db, 2025, 2, true);
        same('manual', array_column($g['items'], null, 'key')[$key]['status']);
        // sem acesso ao Pessoal: os itens de salários não aparecem
        check(!in_array('salarios', array_column(MonthClose::get($db, 2025, 2, false)['items'], 'key'), true));
        $y = MonthClose::year($db, 2025, '2025-03-10', true);
        same([false, false, false, true], array_column(array_slice($y['months'], 0, 4), 'future'));
    },
    'fecho do mês: vendas sem rascunhos, avenças faturadas e bancos conciliados até ao fim do mês' => function () {
        [$db, $cli, $prod] = salesSetup();
        $m = static fn(int $month) => array_column(MonthClose::get($db, 2025, $month, true)['items'], null, 'key');
        $doc = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-10', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '2']]]);
        same('pendente', $m(4)['vendas']['status']);
        same('1 documento(s) do mês em rascunho.', $m(4)['vendas']['detail']);
        Sales::issue($db, (int) $doc['id']);
        same('feito', $m(4)['vendas']['status']);
        // avença mensal desde abril, por faturar
        Recurring::save($db, ['name' => 'Avença', 'third_party' => $cli, 'next_date' => '2025-04-01', 'frequency' => 1, 'lines' => [['description' => 'Assistência {mes}', 'price' => '5 000,00']]]);
        same('pendente', $m(4)['avencas']['status']);
        same('feito', $m(3)['avencas']['status'], 'março: nada por faturar');
        Recurring::generate($db, ['date' => '2025-04-30']);
        Recurring::issueDrafts($db);
        same('feito', $m(4)['avencas']['status']);
        // bancos: sem extratos, manual; com extrato até 31/03 e a comissão por conciliar
        same(false, $m(3)['bancos']['auto']);
        Bank::import($db, '121', bankCsv(), true, 'extrato.csv');
        Bank::autoMatch($db, '121');
        check(str_contains($m(3)['bancos']['detail'], 'por conciliar'), 'comissão de 31/03 por conciliar');
        check(str_contains($m(4)['bancos']['detail'], 'extrato só até 31/03/2025'), 'abril sem extrato');
        $line = (int) $db->value("SELECT id FROM bank_lines WHERE amount_cents = -35000");
        Bank::createEntry($db, $line, '698', 'Comissão bancária');
        same('feito', $m(3)['bancos']['status']);
        same('na', $m(3)['salarios']['status'], 'sem trabalhadores');
    },
];
