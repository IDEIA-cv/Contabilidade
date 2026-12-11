<?php
/**
 * Pessoal, fase B1 (v0.20, esquema v20): feriados com histórico, calendário de trabalho da empresa, prazos com feriados
 * guardados no lançamento, faltas (art. 186.º), baixa com complemento (art. 211.º), licenças parentais, horas extra
 * (arts. 207.º a 209.º, limites do art. 161.º) e acerto no mês seguinte.
 * Valores à mão (base 88 000, 44 h, segunda a sexta):
 *   valor-hora = 88 000 × 12 ÷ (52 × 44) = 461,538… → 461,54; um dia = 44 h ÷ 5 = 8 h 48 min = 528 min;
 *   2 dias de falta = 1 056 min × 461,54 ÷ 60 = 8 123,10; 3 h num feriado a 100% = 180 × 461,54 × 2 ÷ 60 = 2 769,24;
 *   complemento de 2 dias de baixa = (8 123,10 − 8,5% = 7 432,64) − subsídio de 2 000 = 5 432,64.
 * Usa payrollSetup(), lineOf() e itemId() de PayrollTest.php (carregado antes, por ordem alfabética).
 */
use Ideia\Attendance;
use Ideia\Calendar;
use Ideia\Db;
use Ideia\FiscalParams;
use Ideia\Holidays;
use Ideia\Payroll;

function b1Setup(): Db
{
    $db = payrollSetup();
    FiscalParams::save($db, ['work_week_hours' => '44', 'overtime_bp' => '35', 'overtime_rest_bp' => '100', 'night_bp' => '25']);
    Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'role' => 'Técnica', 'base' => '88 000']);
    return $db;
}

function b1Emp(Db $db, string $name = 'Ana Lopes'): int
{
    return (int) $db->value('SELECT id FROM employees WHERE name = ?', [$name]);
}

return [
    'feriados: Páscoa, móveis e lista sugerida (gravada só ao preencher)' => function () {
        same('2025-04-20', Holidays::easter(2025));
        same('2026-04-05', Holidays::easter(2026));
        same('2024-03-31', Holidays::easter(2024));
        $s = array_column(Holidays::suggested(2026), 'name', 'date');
        same('Sexta-feira Santa', $s['2026-04-03'] ?? null);
        same('Quarta-feira de Cinzas', $s['2026-02-18'] ?? null);
        same('Dia da Independência Nacional', $s['2026-07-05'] ?? null);
        same(11, count($s));
        $db = payrollSetup();
        same([], Holidays::between($db, '2026-01-01', '2026-12-31'), 'nada gravado sozinho');
        $r = Holidays::fill($db, 2026);
        same(11, count($r['holidays']));
        same([], $r['missing']);
        same(11, count(Holidays::fill($db, 2026)['holidays']), 'preencher outra vez não duplica');
    },
    'feriados com histórico: alterar cria registo novo, retirar marca; consulta numa data passada responde como era' => function () {
        $db = payrollSetup();
        Holidays::fill($db, 2026);
        $id = (int) $db->value("SELECT id FROM holidays WHERE date = '2026-06-01'");
        $before = gmdate('Y-m-d H:i:s');
        sleep(1);
        $r = Holidays::save($db, ['id' => $id, 'date' => '2026-06-02', 'name' => 'Dia Mundial da Criança', 'reason' => 'Mudado por decreto']);
        check(isset(array_column($r['holidays'], 'name', 'date')['2026-06-02']));
        check(!isset(array_column($r['holidays'], 'name', 'date')['2026-06-01']));
        same(1, count($r['history']) >= 1 ? 1 : 0, 'o antigo fica no histórico');
        same('Mudado por decreto', $db->value('SELECT reason FROM holidays WHERE id = ?', [$id]));
        same((string) $id, (string) $db->value("SELECT replaces_id FROM holidays WHERE date = '2026-06-02' AND removed_at IS NULL"));
        // como estava antes da alteração
        same(['2026-06-01' => 'Dia Mundial da Criança'], Holidays::between($db, '2026-06-01', '2026-06-02', $before));
        same(['2026-06-02' => 'Dia Mundial da Criança'], Holidays::between($db, '2026-06-01', '2026-06-02'));
        throws(fn() => Holidays::save($db, ['date' => '2026-12-25', 'name' => 'Natal outra vez']), 'Já existe');
        $xmas = (int) $db->value("SELECT id FROM holidays WHERE date = '2026-12-25'");
        Holidays::remove($db, $xmas, 'teste');
        same([], Holidays::between($db, '2026-12-25', '2026-12-25'));
        check((bool) $db->value('SELECT 1 FROM holidays WHERE id = ?', [$xmas]), 'nada se apaga');
        throws(fn() => Holidays::remove($db, $xmas), 'não encontrado');
    },
    'prazos: com feriados gravados passam o feriado; sem feriados no ano mantém a regra antiga; o lançado guarda o prazo' => function () {
        $db = b1Setup();
        same('2025-07-15', Payroll::dueDate(2025, 6, $db), 'terça-feira, sem feriados gravados');
        Holidays::save($db, ['date' => '2025-07-15', 'name' => 'Feriado municipal de teste', 'scope' => 'municipal']);
        same('2025-07-16', Payroll::dueDate(2025, 6, $db), 'o feriado gravado passa para o dia seguinte');
        same('2025-07-15', Payroll::dueDate(2025, 6), 'sem a empresa: regra antiga');
        // sem feriados no ano: 15 de agosto continua a contar
        same('2027-08-16', Payroll::dueDate(2027, 7, $db));
        // salários: último dia útil
        Holidays::save($db, ['date' => '2025-06-30', 'name' => 'Feriado de teste']);
        same('2025-06-27', Payroll::salaryDueDate(2025, 6, $db), '30/06 é feriado (segunda): passa para sexta 27');
        $r = Payroll::create($db, 2025, 6);
        $r = Payroll::post($db, (int) $r['id']);
        same(['2025-06-27', '2025-07-16'], [$r['salary_due_date'], $r['inps_due_date']]);
        // retirar o feriado não muda o prazo do lançado
        Holidays::remove($db, (int) $db->value("SELECT id FROM holidays WHERE date = '2025-07-15'"), 'teste');
        $r = Payroll::get($db, (int) $r['id']);
        same('2025-07-16', $r['obligations']['inps']['due'], 'prazo guardado no lançamento');
        same('2025-07-15', Payroll::dueDate(2025, 6, $db), 'um mês novo já usa o calendário atual');
    },
    'calendário da empresa: segunda a sábado a partir de uma data; feriado em que trabalha conta como dia de trabalho' => function () {
        $db = payrollSetup();
        same(5, Holidays::workdays($db, '2025-06-02', '2025-06-08')['days'], 'segunda a domingo com a semana por omissão');
        Holidays::saveWorkweek($db, [1, 2, 3, 4, 5, 6], '2025-06-09');
        same(5, Holidays::workdays($db, '2025-06-02', '2025-06-08')['days'], 'antes da data, a versão antiga');
        same(6, Holidays::workdays($db, '2025-06-09', '2025-06-15')['days']);
        same('util', Holidays::dayType($db, '2025-06-14'), 'sábado passou a dia de trabalho');
        same('descanso', Holidays::dayType($db, '2025-06-15'));
        Holidays::save($db, ['date' => '2025-06-12', 'name' => 'Feriado de teste']);
        same(5, Holidays::workdays($db, '2025-06-09', '2025-06-15')['days'], 'o feriado não conta');
        Holidays::setHolidayWork($db, '2025-06-12', true);
        same(6, Holidays::workdays($db, '2025-06-09', '2025-06-15')['days'], 'a empresa trabalha nesse feriado');
        same('feriado', Holidays::dayType($db, '2025-06-12'), 'mas o acréscimo continua a ser de feriado');
        throws(fn() => Holidays::setHolidayWork($db, '2025-06-13', true), 'não é feriado');
        throws(fn() => Holidays::saveWorkweek($db, []), 'pelo menos um dia');
        $ex = Holidays::workdays($db, '2025-06-14', '2025-06-15')['excluded'];
        same('Descanso (domingo)', $ex[0]['reason']);
    },
    'faltas: injustificada desconta pelo valor-hora; doença com atestado paga 3 dias e complemento; horas extra num feriado a 100%' => function () {
        $db = b1Setup();
        $emp = b1Emp($db);
        Holidays::save($db, ['date' => '2025-06-01', 'name' => 'Dia Mundial da Criança']);
        same(46154, Attendance::hourlyCents($db, $db->one('SELECT * FROM employees WHERE id = ?', [$emp]), Attendance::labourParams($db, '2025-06-30')), 'valor-hora art. 210.º');
        $a = Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-06-03', 'date_to' => '2025-06-04']);
        same(1, $a['parts']);
        same([2, 1056], array_map('intval', array_values($db->one('SELECT workdays, total_minutes FROM employee_absences WHERE id = ?', [$a['ids'][0]]))));
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'doenca', 'date_from' => '2025-06-09', 'date_to' => '2025-06-13', 'certificate' => '1', 'inps_subsidy' => '2 000']);
        $o = Attendance::saveOvertime($db, ['employee_id' => $emp, 'date' => '2025-06-01', 'hours' => '3:00']);
        same('feriado', $o['day_type']);
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'casamento', 'date_from' => '2025-06-16', 'date_to' => '2025-06-17']);
        $r = Payroll::create($db, 2025, 6);
        $l = lineOf($r, 'Ana Lopes');
        same(46154, (int) $l['hourly_cents']);
        same(812310 + 812310, (int) $l['absence_cents'], '2 dias injustificados + 2 dias de baixa (os 3 primeiros paga a empresa); o casamento não desconta');
        same(0, (int) $l['absence_manual_cents']);
        $items = array_column($l['items'], null, 'source');
        same(276924, (int) $items['horas_extra']['amount_cents'], '3 h num feriado a 100%');
        same([180, 46154, 10000], [(int) $items['horas_extra']['minutes'], (int) $items['horas_extra']['hourly_cents'], (int) $items['horas_extra']['uplift_bp']]);
        same(543264, (int) $items['complemento']['amount_cents'], 'complemento = líquido de 2 dias − subsídio');
        $byKind = array_column($l['attendance']['absences'], null, 'kind');
        same(3, (int) $byKind['doenca']['paid_days']);
        same(0, (int) $byKind['casamento']['amount_cents']);
        same(8800000 - 1624620 + 276924 + 543264, (int) $l['gross_cents']);
        $html = Payroll::payslipHtml($db, (int) $l['id']);
        check(str_contains($html, 'Faltas: falta injustificada'), 'o recibo mostra cada falta');
        check(str_contains($html, '3h00 ×'), 'o recibo mostra as horas extra');
        check(str_contains($html, 'Valor-hora'), 'o recibo mostra o valor-hora');
        // faltas indicadas à mão somam-se às registadas e não as apagam
        $r = Payroll::updateLine($db, (int) $l['id'], ['absence' => '1 000']);
        $l = lineOf($r, 'Ana Lopes');
        same(1624620 + 100000, (int) $l['absence_cents']);
        same(100000, (int) $l['absence_manual_cents']);
        check((bool) array_filter($l['items'], fn($it) => $it['source'] === 'horas_extra'), 'as horas extra ficam');
        // apagar um registo atualiza o rascunho
        $abs = (int) $db->value("SELECT id FROM employee_absences WHERE kind = 'injustificada'");
        $d = Attendance::delete($db, 'absence', $abs);
        check(isset($d['runs'][(int) $r['id']]), 'o processamento em rascunho foi atualizado');
        same(812310 + 100000, (int) lineOf(Payroll::get($db, (int) $r['id']), 'Ana Lopes')['absence_cents']);
    },
    'nocturno soma-se; descanso usa o maior acréscimo; sem acréscimos definidos as horas não entram e há aviso' => function () {
        $db = b1Setup();
        $emp = b1Emp($db);
        Attendance::saveOvertime($db, ['employee_id' => $emp, 'date' => '2025-06-03', 'hours' => '2', 'night' => '1']);
        Attendance::saveOvertime($db, ['employee_id' => $emp, 'date' => '2025-06-07', 'hours' => '1:30']);
        $r = Payroll::create($db, 2025, 6);
        $ot = array_values(array_filter(lineOf($r, 'Ana Lopes')['items'], fn($it) => $it['source'] === 'horas_extra'));
        $byUplift = array_column($ot, 'uplift_bp', 'name');
        same(6000, (int) $byUplift['Horas extra em dia útil, nocturno'], '35% + 25%');
        same(10000, (int) $byUplift['Trabalho em dia de descanso'], 'sábado: 100%');
        $db2 = payrollSetup();
        Payroll::saveEmployee($db2, ['name' => 'Rui', 'nif' => '223456789', 'inps_number' => '1', 'role' => 'X', 'base' => '50 000']);
        Attendance::saveOvertime($db2, ['employee_id' => b1Emp($db2, 'Rui'), 'date' => '2025-06-03', 'hours' => '1']);
        $l = lineOf(Payroll::create($db2, 2025, 6), 'Rui');
        check(!array_filter($l['items'], fn($it) => $it['source'] === 'horas_extra'), 'sem acréscimo: não entra');
        check((bool) array_filter($l['warnings'], fn($w) => str_contains($w, 'sem acréscimo definido')), 'aviso');
    },
    'registo tardio: falta de um mês lançado entra no seguinte como acerto; o lançado não muda nem se altera' => function () {
        $db = b1Setup();
        $emp = b1Emp($db);
        $jun = Payroll::post($db, (int) Payroll::create($db, 2025, 6)['id']);
        $gross = (int) lineOf($jun, 'Ana Lopes')['gross_cents'];
        $a = Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-06-03', 'date_to' => '2025-06-04']);
        same([], $a['runs'], 'nenhum rascunho para atualizar');
        same($gross, (int) lineOf(Payroll::get($db, (int) $jun['id']), 'Ana Lopes')['gross_cents'], 'o lançado não muda');
        $jul = Payroll::create($db, 2025, 7);
        $l = lineOf($jul, 'Ana Lopes');
        same(812310, (int) $l['absence_cents']);
        same('Acerto de 06/2025', $l['attendance']['absences'][0]['period']);
        Payroll::post($db, (int) $jul['id']);
        throws(fn() => Attendance::delete($db, 'absence', $a['ids'][0]), 'processamento lançado de 07/2025');
        // uma falta que passa o fim do mês fica dividida em dois registos
        $s = Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'autorizada_sem', 'date_from' => '2025-08-28', 'date_to' => '2025-09-02']);
        same(2, $s['parts']);
    },
    'licenças: maternidade desconta (limitada à base) com complemento; paternidade e amamentação não descontam' => function () {
        $db = b1Setup();
        $emp = b1Emp($db);
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'maternidade', 'date_from' => '2025-06-01', 'date_to' => '2025-06-30']);
        $l = lineOf(Payroll::create($db, 2025, 6), 'Ana Lopes');
        same(8800000, (int) $l['absence_cents'], 'o desconto não passa a base do mês');
        check((bool) array_filter($l['warnings'], fn($w) => str_contains($w, 'subsídio do INPS')), 'pede o subsídio para o complemento');
        $db = b1Setup();
        $emp = b1Emp($db);
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'paternidade', 'date_from' => '2025-06-02', 'date_to' => '2025-06-13']);
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'amamentacao', 'date_from' => '2025-06-16', 'hours' => '2']);
        throws(fn() => Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'amamentacao', 'date_from' => '2025-06-17']), 'horas de dispensa');
        throws(fn() => Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'casamento', 'date_from' => '2025-06-17', 'hours' => '2']), 'dias completos');
        throws(fn() => Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-06-21', 'date_to' => '2025-06-22']), 'não há dias de trabalho');
        $l = lineOf(Payroll::create($db, 2025, 6), 'Ana Lopes');
        same(0, (int) $l['absence_cents']);
        same(10, (int) $l['attendance']['absences'][0]['workdays'], 'paternidade: 10 dias úteis');
    },
    'avisos: horas extra acima de 2 h/dia e 160 h/ano, limite do casamento, 10 faltas injustificadas seguidas' => function () {
        $db = b1Setup();
        $emp = b1Emp($db);
        Attendance::saveOvertime($db, ['employee_id' => $emp, 'date' => '2025-06-03', 'hours' => '3']);
        $w = array_column(Attendance::yearWarnings($db, 2025, $emp), 'text');
        check((bool) array_filter($w, fn($x) => str_contains($x, 'acima de 2 h')));
        for ($i = 0; $i < 80; $i++) {
            $db->insert('employee_overtime', ['employee_id' => $emp, 'date' => '2025-01-01', 'minutes' => 120, 'day_type' => 'util']);
        }
        $w = array_column(Attendance::yearWarnings($db, 2025, $emp), 'text');
        check((bool) array_filter($w, fn($x) => str_contains($x, '160 h')));
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'casamento', 'date_from' => '2025-07-01', 'date_to' => '2025-07-10']);
        $w = array_column(Attendance::yearWarnings($db, 2025, $emp), 'text');
        check((bool) array_filter($w, fn($x) => str_contains($x, 'Casamento') && str_contains($x, 'limite de 6')));
        // 10 seguidas com um fim de semana no meio (dois registos)
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-09-01', 'date_to' => '2025-09-05']);
        Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-09-08', 'date_to' => '2025-09-12']);
        $w = array_column(Attendance::yearWarnings($db, 2025, $emp), 'text');
        check((bool) array_filter($w, fn($x) => str_contains($x, '10 faltas injustificadas seguidas')), implode(' | ', $w));
    },
    'feriado novo afeta registos em aberto: lista, recalcula só quando pedido; os lançados não mudam' => function () {
        $db = b1Setup();
        $emp = b1Emp($db);
        $a = Attendance::saveAbsence($db, ['employee_id' => $emp, 'kind' => 'injustificada', 'date_from' => '2025-06-09', 'date_to' => '2025-06-13']);
        $r = Holidays::save($db, ['date' => '2025-06-11', 'name' => 'Feriado novo']);
        same(1, count($r['affected']));
        same([5, 4], [$r['affected'][0]['was'], $r['affected'][0]['now']]);
        same(5, (int) $db->value('SELECT workdays FROM employee_absences WHERE id = ?', [$a['ids'][0]]), 'não muda sozinho');
        Attendance::recalculate($db, $r['affected']);
        same(4, (int) $db->value('SELECT workdays FROM employee_absences WHERE id = ?', [$a['ids'][0]]));
        Payroll::post($db, (int) Payroll::create($db, 2025, 6)['id']);
        $r = Holidays::remove($db, (int) $db->value("SELECT id FROM holidays WHERE date = '2025-06-11'"), 'engano');
        same([], $r['affected'], 'o registo lançado não aparece');
        throws(fn() => Attendance::recalculate($db, [['type' => 'absence', 'id' => $a['ids'][0]]]), 'lançado');
    },
    'migração v20: faltas antigas passam a manuais; abonos não regulares fora do valor-hora; prazos e totais iguais' => function () {
        $db = b1Setup();
        $r = Payroll::create($db, 2025, 6);
        $l = lineOf($r, 'Ana Lopes');
        Payroll::updateLine($db, (int) $l['id'], ['absence' => '2 000']);
        $db->run('UPDATE payroll_lines SET absence_manual_cents = 0');
        $db->run("UPDATE payroll_items SET hourly = 1");
        Payroll::migrateV20($db);
        same(200000, (int) $db->value('SELECT absence_manual_cents FROM payroll_lines WHERE id = ?', [$l['id']]));
        same(0, (int) $db->value("SELECT hourly FROM payroll_items WHERE code = 'HEXT'"));
        same(1, (int) $db->value("SELECT hourly FROM payroll_items WHERE code = 'ALIM'"));
        check((bool) $db->value("SELECT 1 FROM payroll_items WHERE code = 'CBAI'"), 'tipo de abono do complemento');
        same(200000, (int) lineOf(Payroll::refreshRates($db, (int) $r['id']), 'Ana Lopes')['absence_cents'], 'atualizar taxas mantém as faltas manuais');
        same(Db::SCHEMA_VERSION, (int) $db->meta('schema_version'));
        check(Calendar::upcoming($db, 45, '2025-07-01', true)['items'] !== null);
    },
];
