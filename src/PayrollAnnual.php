<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Mapa anual por trabalhador (v0.23, Pessoal fase C, ponto 3 do plano).
 *
 * - Só processamentos lançados do ano. Por trabalhador e mês: vencimento base, abonos, faltas, ilíquido, base e INPS do
 *   trabalhador e da entidade, base e IRPS retido, outros descontos e líquido; totais do ano e de cada mês.
 * - Conferência: o INPS (trabalhador + entidade), o IRPS e o líquido do mapa batem com o movimento líquido (crédito − débito)
 *   das contas de INPS, de retenções e de remunerações a pagar nos lançamentos do Pessoal no diário SAL desse ano (um
 *   lançamento do Pessoal alterado ou apagado aparece como diferença); os lançamentos feitos à mão nesse diário e nessas
 *   contas aparecem à parte, como aviso.
 * - Declaração de rendimentos e retenções de cada trabalhador (HTML para imprimir ou guardar em PDF e enviar por email).
 *   O modelo oficial da declaração anual da entidade empregadora não está confirmado: esta é de apoio, como a FOS.
 */
final class PayrollAnnual
{
    /** Colunas por mês: chave => [rótulo, coluna em payroll_lines (ou expressão)]. */
    public const COLUMNS = [
        'base' => ['Vencimento base', 'l.base_cents'],
        'allowances' => ['Abonos', 'l.allowance_cents + l.other_cents'],
        'absence' => ['Faltas', 'l.absence_cents'],
        'gross' => ['Ilíquido', 'l.gross_cents'],
        'inps_base' => ['Base do INPS', 'l.inps_base_cents'],
        'inps_employee' => ['INPS do trabalhador', 'l.inps_employee_cents'],
        'inps_employer' => ['INPS da entidade', 'l.inps_employer_cents'],
        'irps_base' => ['Base do IRPS', 'l.irps_base_cents + l.irps_separate_base_cents'],
        'irps' => ['IRPS retido', 'l.irps_cents'],
        'other_deductions' => ['Outros descontos', 'l.other_deductions_cents'],
        'net' => ['Líquido', 'l.net_cents'],
    ];

    public static function annual(Db $db, int $year): array
    {
        if ($year < 2000 || $year > 2100) {
            throw new UserError('Ano inválido.');
        }
        $cols = implode(', ', array_map(static fn($k, $c) => "SUM({$c[1]}) AS {$k}", array_keys(self::COLUMNS), self::COLUMNS));
        $rows = $db->all("SELECT l.employee_id, r.month, {$cols} FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id
            WHERE r.year = ? AND r.status = 'lancado' GROUP BY l.employee_id, r.month ORDER BY l.employee_id, r.month", [$year]);
        $zero = array_fill_keys(array_keys(self::COLUMNS), 0);
        $emps = [];
        $months = array_fill(1, 12, $zero);
        $total = $zero;
        foreach ($rows as $x) {
            $id = (int) $x['employee_id'];
            $m = (int) $x['month'];
            if (!isset($emps[$id])) {
                $e = $db->one('SELECT id, name, nif, inps_number, role, email, start_date, end_date, active FROM employees WHERE id = ?', [$id]);
                $emps[$id] = $e + ['months' => [], 'total' => $zero];
            }
            foreach (self::COLUMNS as $k => $_) {
                $v = (int) $x[$k];
                $emps[$id]['months'][$m][$k] = $v;
                $emps[$id]['total'][$k] += $v;
                $months[$m][$k] += $v;
                $total[$k] += $v;
            }
        }
        usort($emps, static fn($a, $b) => strcoll((string) $a['name'], (string) $b['name']));
        $posted = array_map('intval', array_column($db->all("SELECT month FROM payroll_runs WHERE year = ? AND status = 'lancado' ORDER BY month", [$year]), 'month'));
        return ['year' => $year, 'columns' => array_map(static fn($c) => $c[0], self::COLUMNS), 'employees' => $emps, 'months' => $months, 'total' => $total,
            'posted_months' => $posted, 'drafts' => array_map('intval', array_column($db->all("SELECT month FROM payroll_runs WHERE year = ? AND status = 'rascunho' ORDER BY month", [$year]), 'month')),
            'check' => self::check($db, $year, $total)];
    }

    /**
     * Conferência com a contabilidade, no diário SAL do ano (lançamentos validados): movimento líquido de cada conta nos
     * lançamentos do Pessoal (os dos processamentos e os seus estornos, por isso um processamento anulado soma zero) e,
     * à parte, nos lançamentos feitos à mão nesse diário (por exemplo, salários lançados antes de usar o Pessoal).
     * diff = Pessoal + histórico − mapa; manual (o lançado fora do Pessoal menos o histórico importado) ≠ 0 é só um aviso.
     */
    public static function check(Db $db, int $year, array $total): array
    {
        $net = static function (string $account, bool $fromPayroll) use ($db, $year): int {
            $mine = "(e.source = 'salarios' OR (e.source = 'estorno' AND e.reverses IN (SELECT id FROM entries WHERE source = 'salarios')))";
            return (int) $db->value("SELECT COALESCE(SUM(l.credit_cents - l.debit_cents), 0) FROM entry_lines l JOIN entries e ON e.id = l.entry_id
                WHERE e.journal = 'SAL' AND e.status = 'validado' AND e.fiscal_year = ? AND (l.account = ? OR l.account LIKE ?) AND " . ($fromPayroll ? $mine : "NOT {$mine}"),
                [$year, $account, $account . '%']);
        };
        // meses de histórico: estão no mapa, mas o seu lançamento não veio do Pessoal
        $h = $db->one("SELECT COALESCE(SUM(l.inps_employee_cents + l.inps_employer_cents), 0) AS inps, COALESCE(SUM(l.irps_cents), 0) AS irps, COALESCE(SUM(l.net_cents), 0) AS net
            FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id WHERE r.year = ? AND r.historic = 1", [$year]);
        $out = [];
        foreach ([
            'inps' => ['INPS (trabalhador e entidade)', FiscalParams::account($db, 'acc_inps'), $total['inps_employee'] + $total['inps_employer']],
            'irps' => ['IRPS retido', FiscalParams::account($db, 'acc_withholding_made'), $total['irps']],
            'net' => ['Remunerações líquidas a pagar', FiscalParams::account($db, 'acc_payroll_payable'), $total['net']],
        ] as $k => [$label, $account, $map]) {
            $ledger = $net($account, true);
            $out[$k] = ['label' => $label, 'account' => $account, 'map' => $map, 'ledger' => $ledger, 'historic' => (int) $h[$k], 'diff' => $ledger + (int) $h[$k] - $map,
                'manual' => $net($account, false) - (int) $h[$k]];
        }
        return $out;
    }

    /** Declaração de rendimentos e retenções de um trabalhador no ano (para imprimir ou guardar em PDF). */
    public static function declarationHtml(Db $db, int $employeeId, int $year, bool $autoprint = false): string
    {
        $a = self::annual($db, $year);
        $e = null;
        foreach ($a['employees'] as $x) {
            if ((int) $x['id'] === $employeeId) {
                $e = $x;
            }
        }
        if (!$e) {
            throw new UserError("Este trabalhador não tem processamentos lançados em {$year}.");
        }
        $h = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $m = static fn($c) => Money::format((int) $c);
        $keys = ['gross', 'inps_employee', 'irps_base', 'irps', 'net'];
        $rows = '';
        foreach ($e['months'] as $month => $v) {
            $rows .= '<tr><td>' . $h(ucfirst(Recurring::MONTHS[$month - 1])) . '</td>' . implode('', array_map(static fn($k) => '<td class=num>' . $m($v[$k]) . '</td>', $keys)) . '</tr>';
        }
        $rows .= '<tr class=tot><td>Total</td>' . implode('', array_map(static fn($k) => '<td class=num>' . $m($e['total'][$k]) . '</td>', $keys)) . '</tr>';
        $head = '<tr><td><b>Mês</b></td>' . implode('', array_map(static fn($k) => '<td class=num><b>' . $h(self::COLUMNS[$k][0]) . '</b></td>', $keys)) . '</tr>';
        $body = '<h1>Declaração de rendimentos e retenções · ' . $year . '</h1>
<p><b>' . $h(Company::firma($db)) . '</b> · NIF ' . $h($db->meta('company_nif')) . '</p>
<p>Declara-se, para os devidos efeitos, que <b>' . $h($e['name']) . '</b>' . ($e['nif'] ? ', NIF ' . $h($e['nif']) : '') . ($e['inps_number'] ? ', n.º de INPS ' . $h($e['inps_number']) : '')
            . ', recebeu desta entidade em ' . $year . ' os rendimentos do trabalho dependente (categoria A) abaixo, sobre os quais foram feitas as retenções de IRPS e os descontos para o INPS indicados.</p>
<table>' . $head . $rows . '</table>
<p class="muted">Ilíquido: ' . $m($e['total']['gross']) . ' · IRPS retido: ' . $m($e['total']['irps']) . ' · INPS do trabalhador: ' . $m($e['total']['inps_employee']) . ' (ECV). Valores dos processamentos lançados. Documento de apoio: o modelo oficial da declaração anual ainda não está confirmado.</p>
<p style="margin-top:48px">' . $h($db->meta('company_city') ?: '') . ($db->meta('company_city') ? ', ' : '') . date('d/m/Y') . '</p>
<p style="margin-top:36px">A entidade empregadora,&nbsp;&nbsp;________________________________</p>
' . Company::identityHtml($db);
        return '<!doctype html><html lang="pt"><head><meta charset="utf-8"><title>Declaração de rendimentos ' . $year . ' · ' . $h($e['name']) . '</title>
<style>body{font:13px system-ui,sans-serif;color:#1c2430;max-width:760px;margin:24px auto}h1{font-size:18px}table{width:100%;border-collapse:collapse}td{padding:5px 4px;border-bottom:1px solid #e3e7ec}.num{text-align:right}.tot td{font-weight:700;border-top:2px solid #1c2430}.muted{color:#5f6b7a;font-size:12px}.legal-id{margin-top:24px;padding-top:6px;border-top:1px solid #e3e7ec;color:#5f6b7a;font-size:11px}@media print{.np{display:none}}</style></head><body>
' . PrintPage::button() . '
' . $body . PrintPage::script($autoprint) . '</body></html>';
    }
}
