<?php
/** Pessoal v0.37: recibos de meses já lançados na contabilidade (histórico), sem criar nem alterar lançamentos. */
use Ideia\Db;
use Ideia\Dpr;
use Ideia\Ledger;
use Ideia\MonthClose;
use Ideia\Payroll;
use Ideia\PayrollAnnual;
use Ideia\PayrollHistory;

/** Empresa com duas fichas e os salários de janeiro de 2025 lançados fora do Pessoal. */
function historySetup(): Db
{
    [$db] = salesSetup();
    Payroll::saveEmployee($db, ['name' => 'Ana Sá', 'nif' => '123456789', 'base_cents' => '60 000', 'irps_mode' => 'tabela']);
    Payroll::saveEmployee($db, ['name' => 'Rui', 'base_cents' => '50 000', 'irps_mode' => 'tabela']);
    Ledger::saveEntry($db, ['date' => '2025-01-31', 'journal' => 'SAL', 'description' => 'Salários 01/2025', 'source' => 'csv', 'validate' => true, 'lines' => [
        ['account' => '632', 'debit' => '115000'], ['account' => '635', 'debit' => '17600'], ['account' => '245', 'credit' => '26950'],
        ['account' => '242', 'credit' => '5000'], ['account' => '231', 'credit' => '100650']]]);
    return $db;
}

function historyCsv(string ...$rows): string
{
    return "Mês;NIF;Nome;Vencimento base;Faltas;{ALIM};INPS trabalhador;IRPS;Outros descontos;Líquido;INPS entidade;Base INPS;Base IRPS\n" . implode("\n", $rows) . "\n";
}

function historyRun(Db $db, string $csv, bool $commit = true): array
{
    $name = (string) $db->value("SELECT name FROM payroll_items WHERE code = 'ALIM'");
    return PayrollHistory::run($db, str_replace('{ALIM}', $name, $csv), 'recibos.csv', $commit);
}

const HISTORY_OK = ['2025-01;123456789;;60000;;5000;5100;3000;;56900;9600;60000;65000', '01/2025;;rui;50000;;;4250;2000;0;43750,50;8000;;'];

return [
    'histórico: recibos com os valores do ficheiro, sem mexer na contabilidade; mapa anual e obrigações' => function () {
        $db = historySetup();
        $before = array_merge($db->all("SELECT * FROM entries"), $db->all("SELECT * FROM entry_lines"));
        $p = historyRun($db, historyCsv(...HISTORY_OK), false);
        same([0, false, 2], [$p['errors'], $p['saved'], count($p['rows'])]);
        same(0, (int) $db->value('SELECT COUNT(*) FROM payroll_runs'), 'pré-visualizar não grava');
        same(['month' => '2025-01', 'employees' => 2, 'gross' => 11500000, 'ledger' => 11500000, 'replaces' => false], $p['months'][0]);
        same(true, historyRun($db, historyCsv(...HISTORY_OK))['saved']);
        same($before, array_merge($db->all("SELECT * FROM entries"), $db->all("SELECT * FROM entry_lines")), 'diário intacto');
        $r = Payroll::get($db, (int) $db->value('SELECT id FROM payroll_runs'));
        same([1, null, 'lancado'], [(int) $r['historic'], $r['entry_id'], $r['status']]);
        $ana = array_values(array_filter($r['lines'], fn($l) => $l['name'] === 'Ana Sá'))[0];
        same([6500000, 510000, 300000, 5690000, 960000, 6000000, 6500000], array_map(fn($k) => (int) $ana[$k . '_cents'], ['gross', 'inps_employee', 'irps', 'net', 'inps_employer', 'inps_base', 'irps_base']), 'valores do recibo, sem recalcular');
        same(4375050, (int) array_values(array_filter($r['lines'], fn($l) => $l['name'] === 'Rui'))[0]['net_cents'], 'arredondamento do recibo mantém-se');
        same(['historico'], array_values(array_unique(array_column($r['obligations'], 'status'))));
        same([], Payroll::obligations($db, 2025), 'nada por pagar');
        same(false, Dpr::hasContent($db, 2025, 1), 'nem DPR por entregar');
        $a = PayrollAnnual::annual($db, 2025);
        same(11500000, $a['total']['gross']);
        same([0, 0], [$a['check']['inps']['diff'], $a['check']['irps']['diff']], 'a conferência bate');
        same(0, $a['check']['irps']['manual'], 'o lançado fora do Pessoal já está no mapa');
        check(str_contains(Payroll::payslipHtml($db, (int) $ana['id']), '56 900,00'), 'recibo');
        $items = array_column(MonthClose::get($db, 2025, 1)['items'], null, 'key');
        same(['pendente', false], [$items['salarios']['status'], $items['salarios']['auto']], 'o programa não sabe se estão pagos: pede confirmação');
        $next = fn() => array_column(MonthClose::get($db, 2025, 2)['items'], null, 'key')['inps_irps'];
        same('pendente', $next()['status'], 'nem se o INPS e o IRPS foram entregues');
        check(str_contains((string) $next()['detail'], '01/2025 foi lançado fora do Pessoal'));
        MonthClose::mark($db, 2025, 2, 'inps_irps', true);
        same('manual', $next()['status']);
    },
    'histórico: não se paga, não se anula, não se lança; apaga-se e substitui-se' => function () {
        $db = historySetup();
        historyRun($db, historyCsv(...HISTORY_OK));
        $id = (int) $db->value('SELECT id FROM payroll_runs');
        throws(fn() => Payroll::pay($db, $id, []), 'histórico');
        throws(fn() => Payroll::payObligation($db, $id, 'inps', []), 'histórico');
        throws(fn() => Payroll::unpost($db, $id), 'histórico');
        throws(fn() => Payroll::post($db, $id), 'já foi lançado');
        $r = historyRun($db, historyCsv(HISTORY_OK[0]));
        same([true, true], [$r['saved'], $r['months'][0]['replaces']]);
        same(1, (int) $db->value('SELECT COUNT(*) FROM payroll_lines'), 'o mês é substituído');
        Payroll::delete($db, (int) $db->value('SELECT id FROM payroll_runs'));
        same([0, 0], [(int) $db->value('SELECT COUNT(*) FROM payroll_runs'), (int) $db->value('SELECT COUNT(*) FROM payroll_lines')]);
    },
    'histórico: erros por linha e nada gravado; colunas desconhecidas; mês sem salários ou já processado' => function () {
        $db = historySetup();
        $err = fn(string $row) => historyRun($db, historyCsv(HISTORY_OK[0], $row))['rows'][1]['error'];
        check(str_contains($err('2025-01;;Rui;50000;;;4250;2000;0;40000;8000;;'), 'líquido não bate'));
        check(str_contains($err('2025-01;;Desconhecido;50000;;;0;0;0;50000;0;;'), 'Não há ficha'));
        check(str_contains($err('2025-02;;Rui;50000;;;4250;2000;0;43750;8000;;'), 'não tem salários na contabilidade'));
        check(str_contains($err('2025-01;;Rui;50000;;;;2000;0;43750;8000;;'), 'Falta o valor de INPS trabalhador'));
        check(str_contains($err('janeiro;;Rui;50000;;;4250;2000;0;43750;8000;;'), 'Mês ilegível'));
        check(str_contains($err(HISTORY_OK[0]), 'Repetido'));
        same(0, (int) $db->value('SELECT COUNT(*) FROM payroll_runs'), 'nada gravado');
        throws(fn() => historyRun($db, str_replace(';Líquido', ';Prémio mistério;Líquido', historyCsv('2025-01;;Rui;50000;;;4250;2000;0;99;43750;8000;;'))), 'Prémio mistério');
        throws(fn() => historyRun($db, "Mês;Nome\n2025-01;Rui\n"), 'Faltam colunas');
        \Ideia\FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16', 'irps_table' => json_encode(\Ideia\FiscalParams::published()['irps_table'])]);
        Payroll::create($db, 2025, 1);
        check(str_contains(historyRun($db, historyCsv(HISTORY_OK[0]))['rows'][0]['error'], 'já tem um processamento'));
    },
];
