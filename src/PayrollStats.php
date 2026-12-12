<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Estatísticas do Pessoal (Estatísticas → Pessoal), a partir dos processamentos de salários lançados, das fichas dos
 * trabalhadores e das faltas e horas extra registadas. Os rascunhos de processamento não contam.
 *
 * Custo para a empresa = ilíquido + INPS da entidade patronal. Absentismo = horas de ausência (sem férias) sobre as horas
 * de trabalho previstas nos meses processados (horas semanais da ficha, ou 44 h, × 52 / 12, na proporção dos dias de contrato).
 */
final class PayrollStats
{
    private const FULL_TIME_HOURS = 44;

    public static function year(Db $db, int $year): array
    {
        $zero = array_fill(0, 12, 0);
        $monthly = ['gross' => $zero, 'net' => $zero, 'inps_employee' => $zero, 'inps_employer' => $zero, 'irps' => $zero,
            'employer_cost' => $zero, 'headcount' => $zero, 'absence_hours' => $zero, 'overtime_hours' => $zero, 'leave_days' => $zero];
        $planned = $zero; // minutos de trabalho previstos nos meses processados
        $lines = $db->all(
            "SELECT r.month, l.employee_id, l.gross_cents, l.net_cents, l.inps_employee_cents, l.inps_employer_cents, l.irps_cents,
                    l.days, l.month_days, e.weekly_hours, COALESCE(NULLIF(TRIM(e.role), ''), 'Sem função indicada') AS role
             FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id JOIN employees e ON e.id = l.employee_id
             WHERE r.year = ? AND r.status = 'lancado'",
            [$year]
        );
        $roles = [];
        $people = [];
        foreach ($lines as $l) {
            $i = (int) $l['month'] - 1;
            $cost = (int) $l['gross_cents'] + (int) $l['inps_employer_cents'];
            $monthly['gross'][$i] += (int) $l['gross_cents'];
            $monthly['net'][$i] += (int) $l['net_cents'];
            $monthly['inps_employee'][$i] += (int) $l['inps_employee_cents'];
            $monthly['inps_employer'][$i] += (int) $l['inps_employer_cents'];
            $monthly['irps'][$i] += (int) $l['irps_cents'];
            $monthly['employer_cost'][$i] += $cost;
            $monthly['headcount'][$i]++;
            $roles[$l['role']] = ($roles[$l['role']] ?? 0) + $cost;
            $people[(int) $l['employee_id']] = true;
            $share = $l['days'] && $l['month_days'] ? (int) $l['days'] / max(1, (int) $l['month_days']) : 1;
            $planned[$i] += (int) round(((int) ($l['weekly_hours'] ?: self::FULL_TIME_HOURS)) * 60 * 52 / 12 * $share);
        }
        $processed = array_keys(array_filter($monthly['headcount']));

        // faltas (pelo mês em que começam) e férias, à parte
        $byKind = [];
        $absenceMinutes = 0;
        foreach ($db->all('SELECT kind, date_from, workdays, total_minutes FROM employee_absences WHERE date_from BETWEEN ? AND ?', ["{$year}-01-01", "{$year}-12-31"]) as $a) {
            $i = (int) substr($a['date_from'], 5, 2) - 1;
            if ($a['kind'] === 'ferias') {
                $monthly['leave_days'][$i] += (int) $a['workdays'];
                continue;
            }
            $monthly['absence_hours'][$i] += (int) $a['total_minutes'];
            $label = Attendance::ABSENCE_KINDS[$a['kind']]['label'] ?? (string) $a['kind'];
            $byKind[$label] = ($byKind[$label] ?? 0) + (int) $a['total_minutes'];
            if (in_array($i, $processed, true)) {
                $absenceMinutes += (int) $a['total_minutes'];
            }
        }
        foreach ($db->all("SELECT CAST(strftime('%m', date) AS INTEGER) AS m, SUM(minutes) AS v FROM employee_overtime WHERE date BETWEEN ? AND ? GROUP BY m", ["{$year}-01-01", "{$year}-12-31"]) as $o) {
            $monthly['overtime_hours'][(int) $o['m'] - 1] = (int) $o['v'];
        }
        $toHours = static fn(int $min): float => round($min / 60, 1);
        $monthly['absence_hours'] = array_map($toHours, $monthly['absence_hours']);
        $monthly['overtime_hours'] = array_map($toHours, $monthly['overtime_hours']);
        arsort($roles);
        arsort($byKind);

        // quadro de pessoal: ativos no fim do ano, entradas e saídas no ano, tipo de contrato
        $end = "{$year}-12-31";
        $start = "{$year}-01-01";
        $active = $db->all(
            "SELECT contract_type FROM employees WHERE (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date = '' OR end_date > ?) AND (active = 1 OR (end_date IS NOT NULL AND end_date <> ''))",
            [$end, $end]
        );
        $contracts = ['sem_termo' => 0, 'termo' => 0, 'outro' => 0];
        foreach ($active as $e) {
            $k = isset($contracts[$e['contract_type']]) ? $e['contract_type'] : 'outro';
            $contracts[$k]++;
        }
        $hires = (int) $db->value('SELECT COUNT(*) FROM employees WHERE start_date BETWEEN ? AND ?', [$start, $end]);
        $exits = (int) $db->value("SELECT COUNT(*) FROM employees WHERE end_date BETWEEN ? AND ?", [$start, $end]);

        $months = count($processed);
        $avgHeadcount = $months ? array_sum($monthly['headcount']) / $months : 0.0;
        $cost = array_sum($monthly['employer_cost']);
        $sales = array_sum(Stats::monthly($db, $year)['vendas']);
        $prev = (int) $db->value(
            "SELECT COALESCE(SUM(l.gross_cents + l.inps_employer_cents), 0) FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id WHERE r.year = ? AND r.status = 'lancado'",
            [$year - 1]
        );
        $plannedTotal = 0;
        foreach ($processed as $i) {
            $plannedTotal += $planned[$i];
        }
        $ledger63 = (int) $db->value("SELECT COALESCE(SUM(debit_cents - credit_cents), 0) FROM v_movements WHERE fiscal_year = ? AND account LIKE '63%' AND journal_kind = 'normal'", [$year]);

        return [
            'year' => $year,
            'months_processed' => $months,
            'drafts' => (int) $db->value("SELECT COUNT(*) FROM payroll_runs WHERE year = ? AND status = 'rascunho'", [$year]),
            'totals' => [
                'gross' => array_sum($monthly['gross']), 'net' => array_sum($monthly['net']), 'irps' => array_sum($monthly['irps']),
                'inps_employee' => array_sum($monthly['inps_employee']), 'inps_employer' => array_sum($monthly['inps_employer']),
                'employer_cost' => $cost, 'employer_cost_prev' => $prev,
                'avg_headcount' => round($avgHeadcount, 1), 'people_paid' => count($people),
                'avg_cost_per_person' => $avgHeadcount > 0 ? (int) round($cost / $avgHeadcount / $months) : 0,
                'cost_on_sales_pct' => $months && $sales > 0 ? round($cost / $sales * 100, 1) : null,
                'absenteeism_pct' => $plannedTotal > 0 ? round($absenceMinutes / $plannedTotal * 100, 1) : null,
                'overtime_hours' => round(array_sum($monthly['overtime_hours']), 1),
                'leave_days' => array_sum($monthly['leave_days']),
                'ledger_63' => $ledger63,
            ],
            'monthly' => $monthly,
            'by_role' => array_map(static fn($k, $v) => ['label' => (string) $k, 'value' => $v, 'pct' => $cost ? round($v / $cost * 100, 1) : 0.0], array_keys($roles), $roles),
            'absences_by_kind' => array_map(static fn($k, $v) => ['label' => (string) $k, 'hours' => $toHours($v)], array_keys($byKind), $byKind),
            'staff' => [
                'active_end' => count($active), 'hires' => $hires, 'exits' => $exits,
                'turnover_pct' => count($active) ? round($exits / count($active) * 100, 1) : null,
                'contracts' => $contracts,
            ],
        ];
    }
}
