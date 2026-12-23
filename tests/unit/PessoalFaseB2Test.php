<?php
/**
 * Pessoal, fase B2 (v0.22, esquema v21): saldo de férias (arts. 52.º a 56.º, 61.º e 191.º) e 13.º mês pela assiduidade
 * (art. 206.º, n.os 5 a 7). Valores à mão (sem feriados gravados, segunda a sexta):
 *   direito 22 dias; 1.º ano admitido em março: 7 dias vencidos 6 meses depois; troca até 22 ÷ 3 = 7 dias;
 *   13.º mês de 88 000: até 3 faltas 88 000; 4 a 6 66 000; 7 a 10 44 000; mais de 10 nada; injustificada conta a dobrar.
 * Usa payrollSetup(), lineOf() e itemId() de PayrollTest.php e b1Setup()/b1Emp() de PessoalFaseB1Test.php.
 */
use Ideia\Attendance;
use Ideia\Db;
use Ideia\FiscalParams;
use Ideia\Leave;
use Ideia\Payroll;
use Ideia\PayrollImport;

function b2Emp(Db $db, string $name, array $extra = []): array
{
    Payroll::saveEmployee($db, ['name' => $name, 'nif' => '1' . str_pad((string) random_int(1, 99999999), 8, '0', STR_PAD_LEFT), 'inps_number' => (string) random_int(1000, 9999),
        'role' => 'Técnico', 'base' => '88 000'] + $extra);
    return $db->one('SELECT * FROM employees WHERE name = ?', [$name]);
}

/** .xlsx mínimo: 1.ª linha em texto partilhado, restantes com números e datas como no Excel (número de série). */
function b2Xlsx(array $rows): string
{
    $shared = [];
    $sheet = '';
    foreach ($rows as $r => $cells) {
        $sheet .= '<row r="' . ($r + 1) . '">';
        foreach (array_values($cells) as $i => $v) {
            $ref = chr(65 + $i) . ($r + 1);
            if (is_int($v) || is_float($v)) {
                $sheet .= "<c r=\"{$ref}\"><v>{$v}</v></c>";
            } elseif ($v !== '') {
                $shared[] = htmlspecialchars((string) $v, ENT_XML1);
                $sheet .= "<c r=\"{$ref}\" t=\"s\"><v>" . (count($shared) - 1) . '</v></c>';
            }
        }
        $sheet .= '</row>';
    }
    $tmp = tempnam(sys_get_temp_dir(), 'b2x');
    $z = new ZipArchive();
    $z->open($tmp, ZipArchive::OVERWRITE);
    $z->addFromString('xl/workbook.xml', '<workbook xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main" xmlns:r="http://schemas.openxmlformats.org/officeDocument/2006/relationships"><sheets><sheet name="Folha" sheetId="1" r:id="rId1"/></sheets></workbook>');
    $z->addFromString('xl/_rels/workbook.xml.rels', '<Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="worksheet" Target="worksheets/folha.xml"/></Relationships>');
    $z->addFromString('xl/sharedStrings.xml', '<sst xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main">' . implode('', array_map(fn($t) => "<si><t>{$t}</t></si>", $shared)) . '</sst>');
    $z->addFromString('xl/worksheets/folha.xml', '<worksheet xmlns="http://schemas.openxmlformats.org/spreadsheetml/2006/main"><sheetData>' . $sheet . '</sheetData></worksheet>');
    $z->close();
    $c = (string) file_get_contents($tmp);
    unlink($tmp);
    return $c;
}

return [
    'férias: direito no ano de admissão, 2.º semestre, contrato de menos de 1 ano e anos seguintes (art. 53.º)' => function () {
        $first = Leave::entitlement(['start_date' => '2024-03-10'], 2024, 22);
        same([7, '2024-09-10'], [$first['days'], $first['vests']], '1.º semestre: 7 dias após 6 meses');
        same([22, '2025-01-01'], array_values(array_slice(Leave::entitlement(['start_date' => '2024-03-10'], 2025, 22), 0, 2)), 'ano seguinte: 22 a 1 de janeiro');
        same(0, Leave::entitlement(['start_date' => '2024-08-01'], 2024, 22)['days'], '2.º semestre: nada no ano de admissão');
        same([22, '2025-02-01'], array_values(array_slice(Leave::entitlement(['start_date' => '2024-08-01'], 2025, 22), 0, 2)), 'e no ano seguinte após 6 meses');
        same(0, Leave::entitlement(['start_date' => '2026-01-05'], 2025, 22)['days'], 'antes da admissão');
        $t = Leave::entitlement(['start_date' => '2025-03-01', 'contract_type' => 'termo', 'contract_end' => '2025-08-31'], 2025, 22);
        same(11, $t['days'], 'proporcionais: 22 × 184 ÷ 365');
        check($t['vests'] > '2025-05-30' && $t['vests'] < '2025-06-02', 'vencidas a meio do prazo');
        same(22, Leave::entitlement(['start_date' => '2025-03-01', 'contract_type' => 'termo', 'contract_end' => '2026-08-31'], 2026, 22)['days'], 'contrato de mais de 1 ano: regra geral');
        $db = payrollSetup();
        same(['days' => 22, 'max' => 44, 'defaults' => true], Leave::params($db, 2025), 'valores legais por omissão');
        FiscalParams::save($db, ['leave_days' => '25', 'leave_max_days' => '50']);
        same(['days' => 25, 'max' => 50, 'defaults' => false], Leave::params($db, 2025));
        $pub = FiscalParams::published();
        same([22, 44], [$pub['leave_days'] ?? null, $pub['leave_max_days'] ?? null], 'valores publicados no pacote do Código Laboral');
    },
    'férias: saldo com saldo inicial, gozado, marcado, transitado e máximo acumulado (art. 56.º)' => function () {
        $db = b1Setup();
        $e = b2Emp($db, 'Rui Tavares', ['start_date' => '2020-01-06']);
        Leave::saveAdjustment($db, ['employee_id' => $e['id'], 'year' => 2025, 'kind' => 'inicial', 'days' => '5']);
        Attendance::saveAbsence($db, ['employee_id' => $e['id'], 'kind' => 'ferias', 'date_from' => '2025-03-03', 'date_to' => '2025-03-07']);
        Attendance::saveAbsence($db, ['employee_id' => $e['id'], 'kind' => 'ferias', 'date_from' => '2025-08-04', 'date_to' => '2025-08-08']);
        $b = Leave::balance($db, $e, 2025, '2025-06-30');
        same([22, 0, 5, 5, 5, 17, 17], [$b['entitled'], $b['carried'], $b['initial'], $b['taken'], $b['scheduled'], $b['available'], $b['end']]);
        same([], $b['warnings']);
        same(2, count($b['periods']));
        $n = Leave::balance($db, $e, 2026, '2026-02-01');
        same([17, 39], [$n['carried'], $n['end']], 'o saldo de 2025 transita');
        check((bool) array_filter($n['warnings'], fn($w) => str_contains($w, 'ainda por marcar')), 'transitado por marcar');
        Leave::saveAdjustment($db, ['employee_id' => $e['id'], 'year' => 2026, 'kind' => 'ajuste', 'days' => '10', 'notes' => 'Acordo']);
        $n = Leave::balance($db, $e, 2026, '2026-02-01');
        same(49, $n['end']);
        check((bool) array_filter($n['warnings'], fn($w) => str_contains($w, 'art. 56.º') && str_contains($w, '44')), 'acima de 44 dias');
        // marcado acima do saldo
        Attendance::saveAbsence($db, ['employee_id' => $e['id'], 'kind' => 'ferias', 'date_from' => '2025-09-01', 'date_to' => '2025-09-30']);
        $b = Leave::balance($db, $e, 2025, '2025-06-30');
        same(-5, $b['available']);
        check((bool) array_filter($b['warnings'], fn($w) => str_contains($w, 'acima do saldo')));
        throws(fn() => Leave::saveAdjustment($db, ['employee_id' => $e['id'], 'year' => 2025, 'kind' => 'ajuste', 'days' => '3']), 'notas');
        throws(fn() => Leave::saveAdjustment($db, ['employee_id' => $e['id'], 'year' => 2025, 'kind' => 'inicial', 'days' => '0']), 'dias');
        throws(fn() => Leave::saveAdjustment($db, ['employee_id' => $e['id'], 'year' => 2025, 'kind' => 'x', 'days' => '1']), 'tipo');
        // as férias não descontam no processamento
        $r = Payroll::create($db, 2025, 3);
        same(0, (int) lineOf($r, 'Rui Tavares')['absence_cents']);
        // apagar um acerto
        $id = (int) $db->value("SELECT id FROM leave_adjustments WHERE kind = 'ajuste'");
        Leave::deleteAdjustment($db, $id);
        same(1, (int) $db->value('SELECT COUNT(*) FROM leave_adjustments'));
        same(17, Leave::balance($db, $e, 2026, '2026-02-01')['end'], 'transita −5 (marcado a mais) + 22');
    },
    'férias: admitido no 1.º semestre só pode gozar depois de vencidas; na saída, vencidas e proporcionais pagas no último mês (art. 62.º)' => function () {
        $db = b1Setup();
        $e = b2Emp($db, 'Nova Admissão', ['start_date' => '2025-02-03']);
        $b = Leave::balance($db, $e, 2025, '2025-05-01');
        same([7, '2025-08-03', false, 0, 7], [$b['entitled'], $b['vests'], $b['vested'], $b['available'], $b['end']]);
        same(7, Leave::balance($db, $e, 2025, '2025-08-03')['available']);
        $x = b2Emp($db, 'Sai em Setembro', ['start_date' => '2020-01-06', 'end_date' => '2025-09-30']);
        $b = Leave::balance($db, $x, 2025, '2025-09-30');
        same(['available' => 22, 'proportional' => 17], $b['exit'], '22 × 9 ÷ 12 = 16,5 → 17 (a confirmar)');
        check(Leave::balance($db, $e, 2025)['exit'] === null);
        // proposta no processamento de setembro: 39 dias × valor do dia (461,54 × 8 h 48 = 4 061,55)
        same(406155, Leave::dayValueCents($db, $x, '2025-09-30'));
        $r = Payroll::create($db, 2025, 9);
        $p = Leave::proposeExit($db, (int) $r['id']);
        same(1, count($p['proposals']), 'só quem sai nesse mês');
        same(['Sai em Setembro', 22, 17, 15840045], [$p['proposals'][0]['name'], $p['proposals'][0]['available'], $p['proposals'][0]['proportional'], $p['proposals'][0]['amount_cents']]);
        $l = lineOf($p['run'], 'Sai em Setembro');
        same(15840045, (int) $db->value('SELECT amount_cents FROM payroll_line_items WHERE line_id = ? AND item_id = ?', [$l['id'], itemId($db, 'FERC')]));
        Leave::proposeExit($db, (int) $r['id']);
        same(1, (int) $db->value('SELECT COUNT(*) FROM payroll_line_items WHERE line_id = ? AND item_id = ?', [$l['id'], itemId($db, 'FERC')]), 'não duplica');
        $o = Payroll::create($db, 2025, 10);
        throws(fn() => Leave::proposeExit($db, (int) $o['id']), 'Ninguém sai');
    },
    'férias: troca de faltas que descontam até 1/3 (art. 191.º) deixa de descontar no processamento' => function () {
        $db = b1Setup();
        $emp = b1Emp($db);
        $r = Payroll::create($db, 2025, 4);
        $a = Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-04-07', 'date_to' => '2025-04-09']);
        $before = (int) lineOf(Payroll::get($db, (int) $r['id']), 'Ana Lopes')['absence_cents'];
        check($before > 0, 'a falta desconta');
        $s = Leave::swap($db, $a['ids'][0], true);
        same(3, $s['balance']['swapped']);
        same(19, $s['balance']['end']);
        same(0, (int) lineOf(Payroll::get($db, (int) $r['id']), 'Ana Lopes')['absence_cents'], 'trocada: não desconta');
        $b = Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-04-14', 'date_to' => '2025-04-18']);
        throws(fn() => Leave::swap($db, $b['ids'][0], true), '1/3');
        // corrigir o registo mantém a troca
        Attendance::saveAbsence($db, ['id' => $a['ids'][0], 'employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-04-07', 'date_to' => '2025-04-08']);
        same(1, (int) $db->value("SELECT leave_swap FROM employee_absences WHERE date_from = '2025-04-07'"));
        $id = (int) $db->value("SELECT id FROM employee_absences WHERE date_from = '2025-04-07'");
        Leave::swap($db, $id, false);
        check((int) lineOf(Payroll::get($db, (int) $r['id']), 'Ana Lopes')['absence_cents'] > 0, 'desfeita: volta a descontar');
        $c = Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'casamento', 'date_from' => '2025-05-05', 'date_to' => '2025-05-06']);
        throws(fn() => Leave::swap($db, $c['ids'][0], true), 'descontam');
        $p = Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-05-07', 'hours' => '2:00']);
        throws(fn() => Leave::swap($db, $p['ids'][0], true), 'dias completos');
        Payroll::post($db, (int) $r['id']);
        throws(fn() => Leave::swap($db, $id, true), 'lançado');
    },
    'férias: dias em dinheiro acima de metade avisam (art. 54.º); doença de mais de 5 dias com atestado devolve os dias (art. 61.º)' => function () {
        $db = b1Setup();
        $emp = b1Emp($db);
        $e = $db->one('SELECT * FROM employees WHERE id = ?', [$emp]);
        Leave::saveAdjustment($db, ['employee_id' => $emp, 'year' => 2025, 'kind' => 'dinheiro', 'days' => '-12']);
        $b = Leave::balance($db, $e, 2025, '2025-06-30');
        same([12, 10], [$b['cash'], $b['end']], 'guardados como positivos e tirados ao saldo');
        check((bool) array_filter($b['warnings'], fn($w) => str_contains($w, 'art. 54.º')));
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'ferias', 'date_from' => '2025-03-03', 'date_to' => '2025-03-14']);
        same(10, Leave::balance($db, $e, 2025, '2025-06-30')['taken']);
        // 5 dias de baixa: não chega
        $s = Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'doenca', 'certificate' => '1', 'date_from' => '2025-03-05', 'date_to' => '2025-03-11']);
        same(0, Leave::balance($db, $e, 2025, '2025-06-30')['returned']);
        Attendance::delete($db, 'absence', $s['ids'][0]);
        // 6 dias sem atestado: não devolve; com atestado: devolve os 6
        $s = Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'doenca', 'date_from' => '2025-03-05', 'date_to' => '2025-03-12']);
        same(0, Leave::balance($db, $e, 2025, '2025-06-30')['returned']);
        Attendance::saveAbsence($db, ['id' => $s['ids'][0], 'employee_id' => $emp, 'kind' => 'doenca', 'certificate' => '1', 'date_from' => '2025-03-05', 'date_to' => '2025-03-12']);
        $b = Leave::balance($db, $e, 2025, '2025-06-30');
        same([6, 4, 0], [$b['returned'], $b['taken'], $b['scheduled']]);
        same(6, $b['end'], '22 − 12 em dinheiro − 4 gozados');
    },
    '13.º mês: escalões pela assiduidade, injustificadas a dobrar, casamento e férias não contam (art. 206.º)' => function () {
        $db = b1Setup();
        $emp = b1Emp($db);
        $e = fn() => $db->one('SELECT * FROM employees WHERE id = ?', [$emp]);
        $c = fn() => Leave::christmas($db, $e(), '2025-12-31');
        same([0.0, 10000, 8800000], [$c()['absences'], $c()['percent_bp'], $c()['amount_cents']]);
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'autorizada_sem', 'date_from' => '2025-02-03', 'date_to' => '2025-02-05']);
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'casamento', 'date_from' => '2025-03-03', 'date_to' => '2025-03-07']);
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'ferias', 'date_from' => '2025-08-04', 'date_to' => '2025-08-15']);
        same([3.0, 10000], [$c()['absences'], $c()['percent_bp']], 'até 3: 100%');
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-04-07']);
        same([5.0, 7500, 6600000], [$c()['absences'], $c()['percent_bp'], $c()['amount_cents']], 'injustificada conta 2: 75%');
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'outra', 'date_from' => '2025-05-05', 'date_to' => '2025-05-09']);
        same([10.0, 5000, 4400000], [$c()['absences'], $c()['percent_bp'], $c()['amount_cents']], '10: 50%');
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-06-02', 'hours' => '2:12']);
        same([10.5, 0, 0], [$c()['absences'], $c()['percent_bp'], $c()['amount_cents']], 'parte do dia: 132 ÷ 528 × 2 = 0,5; mais de 10: nada');
        same(10.0, Leave::christmas($db, $e(), '2025-06-01')['absences'], 'janela de 12 meses: sem a de junho');
        $id = (int) $db->value("SELECT id FROM employee_absences WHERE kind = 'injustificada' AND minutes IS NULL");
        Leave::swap($db, $id, true);
        same([8.5, 5000], [$c()['absences'], $c()['percent_bp']], 'trocada por férias já não conta');
    },
    '13.º mês: proposto no processamento em rascunho (abono Subsídio de Natal), editável; lançado não muda' => function () {
        $db = b1Setup();
        $emp = b1Emp($db);
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-04-07', 'date_to' => '2025-04-08']);
        $r = Payroll::create($db, 2025, 12);
        $p = Leave::proposeChristmas($db, (int) $r['id']);
        same([['name' => 'Ana Lopes', 'absences' => 4.0, 'percent_bp' => 7500, 'amount_cents' => 6600000]], $p['proposals']);
        $nat = itemId($db, 'NAT');
        $l = lineOf($p['run'], 'Ana Lopes');
        same(6600000, (int) $db->value('SELECT amount_cents FROM payroll_line_items WHERE line_id = ? AND item_id = ?', [$l['id'], $nat]));
        check((int) $l['gross_cents'] >= 8800000 + 6600000 - (int) $l['absence_cents'], 'soma ao ilíquido');
        // propor outra vez não duplica
        Leave::proposeChristmas($db, (int) $r['id']);
        same(1, (int) $db->value('SELECT COUNT(*) FROM payroll_line_items WHERE line_id = ? AND item_id = ?', [$l['id'], $nat]));
        Payroll::post($db, (int) $r['id']);
        throws(fn() => Leave::proposeChristmas($db, (int) $r['id']), 'lançado');
    },
    'férias: ecrã (overview) e migração v21' => function () {
        $db = b1Setup();
        $emp = b1Emp($db);
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'ferias', 'date_from' => '2025-07-07', 'date_to' => '2025-07-11', 'notes' => 'Verão']);
        $o = Leave::overview($db, 2025, '2025-06-30');
        same(1, count($o['employees']));
        same([22, 5, 17], [$o['employees'][0]['entitled'], $o['employees'][0]['scheduled'], $o['employees'][0]['available']]);
        same('Verão', $o['employees'][0]['periods'][0]['notes']);
        same(10000, $o['employees'][0]['christmas']['percent_bp']);
        check(Db::SCHEMA_VERSION >= 21);
        same(Db::SCHEMA_VERSION, (int) $db->meta('schema_version'));
        check((bool) $db->value("SELECT 1 FROM pragma_table_info('employee_absences') WHERE name = 'leave_swap'"));
        check($db->value("SELECT name FROM sqlite_master WHERE name = 'leave_adjustments'") === 'leave_adjustments');
    },
    'importar: CSV de outro programa, colunas pelo nome, erros por linha e nada gravado; corrigido grava tudo' => function () {
        $db = b1Setup();
        $csv = "Funcionário;Contribuinte;Salário;Data admissão;Categoria;Saldo férias;Dias gozados\n"
            . "Bia Santos;234567890;45.000,00;01/03/2022;Técnica;5;2\n"
            . "Carlos Mendes;12345;60 000;15/09/2024;Motorista;;\n"
            . "Bia Santos;234567890;45000;01/03/2022;Técnica;;\n";
        $p = PayrollImport::run($db, $csv, 'pessoal.csv', null, 2025, false);
        same(0, $p['map']['name']);
        same(2, $p['map']['base']);
        same(5, $p['map']['leave_carried']);
        same(['novo', 'erro', 'erro'], array_column($p['rows'], 'action'));
        check(str_contains($p['rows'][1]['errors'][0], 'NIF'), 'NIF com 4 dígitos');
        check(str_contains($p['rows'][2]['errors'][0], 'Repetido'), 'repetido no ficheiro');
        same(1, (int) $db->value('SELECT COUNT(*) FROM employees'), 'pré-visualizar não grava');
        $r = PayrollImport::run($db, $csv, 'pessoal.csv', null, 2025, true);
        same(false, $r['saved']);
        same(1, (int) $db->value('SELECT COUNT(*) FROM employees'), 'com erros não grava nada');
        $csv = str_replace(['12345;', "Bia Santos;234567890;45000;01/03/2022;Técnica;;\n"], ['123456780;', ''], $csv);
        $r = PayrollImport::run($db, $csv, 'pessoal.csv', null, 2025, true);
        same(true, $r['saved']);
        same(['novo' => 2, 'atualiza' => 0, 'erro' => 0], $r['counts']);
        $bia = $db->one("SELECT * FROM employees WHERE nif = '234567890'");
        same([4500000, '2022-03-01', 'Técnica', 'tabela'], [(int) $bia['base_cents'], $bia['start_date'], $bia['role'], $bia['irps_mode']]);
        $b = Leave::balance($db, $bia, 2025, '2025-06-30');
        same([5, 2, 25], [$b['initial'], $b['taken'], $b['end']], '5 por gozar + 22 − 2 gozadas');
        // segunda importação: atualiza pelo NIF só o que vem, substitui os saldos importados
        $csv2 = "NIF;Vencimento base;Férias por gozar (transitadas)\n234567890;50 000,00;3\n";
        $r = PayrollImport::run($db, $csv2, 'b.csv', null, 2025, true);
        same(['atualiza'], array_column($r['rows'], 'action'));
        check($r['rows'][0]['name'] === 'Bia Santos');
        $bia = $db->one("SELECT * FROM employees WHERE nif = '234567890'");
        same([5000000, 'Técnica', '2022-03-01'], [(int) $bia['base_cents'], $bia['role'], $bia['start_date']], 'campos sem coluna mantêm-se');
        same(3, Leave::balance($db, $bia, 2025, '2025-06-30')['initial'], 'saldo importado substituído');
        same(1, (int) $db->value("SELECT COUNT(*) FROM leave_adjustments WHERE employee_id = ? AND kind = 'inicial'", [$bia['id']]));
        check((bool) $db->value("SELECT 1 FROM audit_log WHERE action = 'pessoal.importacao'"));
    },
    'ficheiro temporário: sem escrita na pasta do PHP usa a pasta de dados; sem nenhuma, mensagem clara' => function () {
        $f = \Ideia\TempFile::create('tst');
        same('', file_get_contents($f), 'criado e vazio');
        unlink($f);
        $f = \Ideia\TempFile::create('tst', ['', '/pasta-que-nao-existe']);
        same(realpath(\Ideia\Companies::dataDir() . '/temp'), realpath(dirname($f)));
        same(5, file_put_contents($f, 'teste'));
        unlink($f);
        rmdir(dirname($f));
        touch(\Ideia\Companies::dataDir() . '/temp'); // um ficheiro no lugar da pasta: não há onde escrever
        try {
            throws(fn() => \Ideia\TempFile::create('tst', []), 'ficheiro temporário');
        } finally {
            unlink(\Ideia\Companies::dataDir() . '/temp');
        }
    },
    'nenhum ficheiro temporário fora de TempFile' => function () {
        foreach (glob(IDEIA_ROOT . '/src/{,*/}*.php', GLOB_BRACE) as $f) {
            if (basename($f) !== 'TempFile.php') {
                same(false, str_contains((string) file_get_contents($f), 'tempnam('), basename($f));
            }
        }
    },
    'importar: .xlsx com números e datas do Excel, coluna escolhida à mão e guardada; 50 trabalhadores em menos de 5 s' => function () {
        $db = b1Setup();
        $rows = [['Lista do pessoal', '', '', '', '', ''], ['Nome', 'NIF', 'Vencimento base', 'Admissão', 'Remuneração', 'Taxa de IRPS (%)']];
        for ($i = 1; $i <= 50; $i++) {
            $rows[] = ["Trabalhador {$i}", (string) (300000000 + $i), 40000 + $i * 100.5, 44621 + $i, 1, $i === 1 ? 0.1 : ''];
        }
        $x = b2Xlsx($rows);
        $p = PayrollImport::run($db, $x, 'lista.xlsx', null, 2025, false);
        same(['Nome', 'NIF', 'Vencimento base', 'Admissão', 'Remuneração', 'Taxa de IRPS (%)'], $p['headers'], 'cabeçalho depois do título');
        same(50, $p['counts']['novo']);
        // escolher outra coluna para o vencimento (só para ver que a escolha conta) e voltar à certa
        $map = $p['map'];
        $map['base'] = 4;
        same(100, (int) (PayrollImport::run($db, $x, 'lista.xlsx', $map, 2025, false)['counts']['novo'] * 2));
        $map['base'] = 2;
        $map['inps_number'] = 4; // coluna "Remuneração" usada como n.º INPS: fica guardada pelo nome
        $t = microtime(true);
        $r = PayrollImport::run($db, $x, 'lista.xlsx', $map, 2025, true);
        check(microtime(true) - $t < 5, '50 trabalhadores em menos de 5 segundos');
        same(true, $r['saved']);
        $e = $db->one("SELECT * FROM employees WHERE name = 'Trabalhador 1'");
        same([4010050, '2022-03-02', 'taxa', 1000, '1'], [(int) $e['base_cents'], $e['start_date'], $e['irps_mode'], (int) $e['irps_bp'], $e['inps_number']], 'número, data de série e 10% do Excel');
        same(4, PayrollImport::guessMap($db, $p['headers'])['inps_number'], 'a escolha fica guardada');
        throws(fn() => PayrollImport::run($db, '', 'x.csv', null, 2025, false), 'vazio');
        throws(fn() => PayrollImport::run($db, "a;b\n1;2\n", 'x.csv', ['name' => ''], 2025, false), 'nome');
    },
];
