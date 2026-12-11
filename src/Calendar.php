<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Calendário fiscal da empresa: prazos dos próximos dias e o que ficou para trás. É a fonte do alerta do Painel, do ecrã
 * "Calendário" e da notificação do Pessoal, para não haver duas contas diferentes.
 *
 * - Pessoal (só para quem tem acesso): salários por pagar até ao último dia útil do mês (art. 200.º do Código Laboral),
 *   INPS e IRPS do mês até ao dia 15 do mês seguinte, e o processamento do mês ainda não criado ou não lançado
 *   (a partir do dia 25, e o do mês anterior).
 * - IVA: meses já terminados com movimento nas contas de IVA (243…) e ainda sem apuramento. O prazo de entrega não está
 *   confirmado, por isso aparece sem data-limite.
 */
final class Calendar
{
    /** Dias da lista "próximos" no Painel (os restantes só aparecem no Calendário). */
    public const SOON_DAYS = 10;

    /**
     * @return array{today:string, until:string, items:list<array{kind:string, group:string, label:string, period:string, amount:?int, due:?string, status:string, link:string, run_id:?int}>}
     * status: atraso | proximo (até SOON_DAYS) | futuro | sem_prazo
     */
    public static function upcoming(Db $db, int $days = 45, ?string $today = null, ?bool $payroll = null): array
    {
        $today ??= date('Y-m-d');
        $until = date('Y-m-d', strtotime($today . " +{$days} days"));
        $soon = date('Y-m-d', strtotime($today . ' +' . self::SOON_DAYS . ' days'));
        $payroll ??= Auth::canPayroll();
        $items = [];
        $status = static fn(?string $due) => $due === null ? 'sem_prazo' : ($due < $today ? 'atraso' : ($due <= $soon ? 'proximo' : 'futuro'));
        if ($payroll) {
            foreach (Payroll::obligations($db) as $o) {
                if (!in_array($o['status'], ['atraso', 'por_pagar'], true) || ($o['due'] > $until)) {
                    continue;
                }
                $period = sprintf('%02d/%d', $o['month'], $o['year']);
                $items[] = ['kind' => $o['kind'], 'group' => 'pessoal', 'label' => self::obligationLabel($o['kind'], $period), 'period' => $period,
                    'amount' => (int) $o['amount'], 'due' => $o['due'], 'status' => $o['due'] < $today ? 'atraso' : $status($o['due']),
                    'link' => 'pessoal/processamento/' . $o['run_id'], 'run_id' => (int) $o['run_id']];
            }
            $items = array_merge($items, self::missingRuns($db, $today, $status));
        }
        $items = array_merge($items, self::vatPending($db, $today));
        $order = ['atraso' => 0, 'proximo' => 1, 'futuro' => 2, 'sem_prazo' => 3];
        usort($items, static fn($a, $b) => [$order[$a['status']], $a['due'] ?? '9999', $a['kind']] <=> [$order[$b['status']], $b['due'] ?? '9999', $b['kind']]);
        return ['today' => $today, 'until' => $until, 'soon' => $soon, 'items' => $items];
    }

    private static function obligationLabel(string $kind, string $period): string
    {
        return match ($kind) {
            'salarios' => "Salários de {$period}: pagar aos trabalhadores",
            'inps' => "INPS de {$period}: entregar",
            'irps' => "IRPS retido de {$period}: entregar",
            default => "{$kind} de {$period}",
        };
    }

    /**
     * Processamentos em falta: o do mês anterior (se ainda não estiver lançado) e o do mês corrente a partir do dia 25.
     * Só para meses com trabalhadores ativos e exercício aberto.
     */
    private static function missingRuns(Db $db, string $today, callable $status): array
    {
        $out = [];
        $t = strtotime($today);
        $months = [[(int) date('Y', strtotime('first day of last month', $t)), (int) date('n', strtotime('first day of last month', $t))]];
        if ((int) date('j', $t) >= 25) {
            $months[] = [(int) date('Y', $t), (int) date('n', $t)];
        }
        foreach ($months as [$y, $m]) {
            $first = sprintf('%04d-%02d-01', $y, $m);
            $last = date('Y-m-t', strtotime($first));
            if (!$db->value("SELECT 1 FROM fiscal_years WHERE year = ? AND status <> 'fechado'", [$y])) {
                continue;
            }
            if (!$db->value('SELECT 1 FROM employees WHERE active = 1 AND (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date >= ?)', [$last, $first])) {
                continue;
            }
            $run = $db->one('SELECT id, status FROM payroll_runs WHERE year = ? AND month = ?', [$y, $m]);
            if ($run && $run['status'] === 'lancado') {
                continue;
            }
            $period = sprintf('%02d/%d', $m, $y);
            $due = Payroll::salaryDueDate($y, $m);
            $out[] = ['kind' => 'processamento', 'group' => 'pessoal', 'label' => $run ? "Salários de {$period}: lançar o processamento (está em rascunho)" : "Salários de {$period}: criar o processamento",
                'period' => $period, 'amount' => null, 'due' => $due, 'status' => $status($due), 'link' => $run ? 'pessoal/processamento/' . $run['id'] : 'pessoal', 'run_id' => $run ? (int) $run['id'] : null];
        }
        return $out;
    }

    /**
     * Meses terminados (dos exercícios abertos) com movimento nas contas de IVA e ainda sem apuramento, agrupados em
     * períodos seguidos. O apuramento sai das contas 2432/2433/2434; o próprio lançamento de apuramento não conta.
     */
    private static function vatPending(Db $db, string $today): array
    {
        $out = [];
        $cur = (int) substr($today, 0, 4);
        $curMonth = (int) substr($today, 5, 2);
        foreach ($db->all("SELECT year FROM fiscal_years WHERE status <> 'fechado' AND year <= ? ORDER BY year", [$cur]) as $fy) {
            $year = (int) $fy['year'];
            $lastMonth = $year < $cur ? 12 : $curMonth - 1;
            if ($lastMonth < 1) {
                continue;
            }
            $moved = array_map('intval', array_column($db->all("SELECT DISTINCT CAST(substr(e.date, 6, 2) AS INTEGER) AS m FROM entry_lines l JOIN entries e ON e.id = l.entry_id
                WHERE e.fiscal_year = ? AND e.status = 'validado' AND COALESCE(e.source, '') <> 'apuramento_iva' AND l.account LIKE '243%'
                AND CAST(substr(e.date, 6, 2) AS INTEGER) <= ?", [$year, $lastMonth]), 'm'));
            if (!$moved) {
                continue;
            }
            $done = [];
            foreach (Vat::postedPeriods($db, $year) as [$f, $t]) {
                for ($m = $f; $m <= $t; $m++) {
                    $done[$m] = true;
                }
            }
            $open = array_values(array_filter($moved, static fn($m) => !isset($done[$m])));
            sort($open);
            // períodos seguidos: 1,2,3 → "01 a 03/2026"
            $groups = [];
            foreach ($open as $m) {
                $n = count($groups);
                if ($n && $groups[$n - 1][1] === $m - 1) {
                    $groups[$n - 1][1] = $m;
                } else {
                    $groups[] = [$m, $m];
                }
            }
            foreach ($groups as [$f, $t]) {
                $period = $f === $t ? sprintf('%02d/%d', $f, $year) : sprintf('%02d a %02d/%d', $f, $t, $year);
                $out[] = ['kind' => 'iva', 'group' => 'iva', 'label' => "IVA de {$period}: fazer o apuramento e a declaração", 'period' => $period,
                    'amount' => null, 'due' => null, 'status' => 'sem_prazo', 'link' => 'iva', 'run_id' => null];
            }
        }
        return $out;
    }
}
