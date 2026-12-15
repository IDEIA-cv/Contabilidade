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
 * - DPR (v0.29): cada mês com salários lançados ou retenções a fornecedores/clientes e ainda sem exportação, até ao dia 15
 *   do mês seguinte (Dpr::calendarItems; só para quem tem acesso ao Pessoal, onde a DPR se exporta).
 * - IVA: meses já terminados com movimento nas contas de IVA (243…) e ainda sem apuramento. O prazo de entrega não está
 *   confirmado, por isso aparece sem data-limite.
 * - Contas anuais (v0.16): aprovar as contas do exercício anterior até 31/03 (art. 56.º do Código Comercial; arts. 71.º,
 *   n.º 5, e 448.º, n.º 1, do Código das Sociedades Comerciais) e, nas sociedades, depositá-las na conservatória depois de
 *   aprovadas (art. 76.º; prazo da lei do registo, ainda sem data). Saem quando a aprovação/depósito são registados em
 *   Exercícios e fecho (Company::saveAnnualAccounts).
 * - Dividendos (v0.19): deliberados na aplicação de resultados e ainda com saldo em 264, a pagar 30 dias depois da
 *   deliberação (arts. 183.º, n.º 2, e 252.º, n.º 2; Profits::unpaidDividends).
 * - TEU (v0.18, empresas no REMPE): cada trimestre terminado por lançar ou por pagar, até ao último dia útil de abril,
 *   julho, outubro e janeiro, e a declaração anual da micro isenta em janeiro (Teu::calendarItems).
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
                // a DPR sai de Dpr::calendarItems (também os meses sem salários, só com retenções a fornecedores)
                if ($o['kind'] === 'dpr' || !in_array($o['status'], ['atraso', 'por_pagar'], true) || ($o['due'] > $until)) {
                    continue;
                }
                $period = sprintf('%02d/%d', $o['month'], $o['year']);
                $items[] = ['kind' => $o['kind'], 'group' => 'pessoal', 'label' => self::obligationLabel($o['kind'], $period), 'period' => $period,
                    'amount' => (int) $o['amount'], 'due' => $o['due'], 'status' => $o['due'] < $today ? 'atraso' : $status($o['due']),
                    'link' => 'pessoal/processamento/' . $o['run_id'], 'run_id' => (int) $o['run_id']];
            }
            $items = array_merge($items, self::missingRuns($db, $today, $status));
            $items = array_merge($items, Dpr::calendarItems($db, $today, $until, $status));
        }
        $items = array_merge($items, self::vatPending($db, $today));
        $items = array_merge($items, self::annualAccounts($db, $today, $until, $status));
        $items = array_merge($items, Teu::calendarItems($db, $today, $until, $status));
        $order = ['atraso' => 0, 'proximo' => 1, 'futuro' => 2, 'sem_prazo' => 3];
        usort($items, static fn($a, $b) => [$order[$a['status']], $a['due'] ?? '9999', $a['kind']] <=> [$order[$b['status']], $b['due'] ?? '9999', $b['kind']]);
        return ['today' => $today, 'until' => $until, 'soon' => $soon, 'items' => $items];
    }

    /**
     * Contas anuais do exercício anterior (e do atual, quando já terminou) com lançamentos: aprovar até 31/03 do ano seguinte
     * (só entra quando a data-limite está dentro do período ou já passou) e, nas sociedades, depositar depois de aprovadas.
     */
    private static function annualAccounts(Db $db, string $today, string $until, callable $status): array
    {
        $out = [];
        $done = Company::annualAccounts($db);
        $society = Company::isSociety((string) ($db->meta('company_legal_form') ?? ''));
        $cur = (int) substr($today, 0, 4);
        foreach ($db->all('SELECT f.year FROM fiscal_years f WHERE f.end_date < ? AND f.year >= ? AND EXISTS (SELECT 1 FROM entries e WHERE e.fiscal_year = f.year)', [$today, $cur - 1]) as $fy) {
            $y = (int) $fy['year'];
            $a = $done[(string) $y] ?? [];
            if (empty($a['approved'])) {
                $due = ($y + 1) . '-03-31';
                if ($due > $until) {
                    continue;
                }
                $out[] = ['kind' => 'contas', 'group' => 'contas', 'label' => "Contas de {$y}: aprovar e assinar (relatório de gestão, balanço, DR e anexo)", 'period' => (string) $y,
                    'amount' => null, 'due' => $due, 'status' => $status($due), 'link' => 'exercicios', 'run_id' => null];
            } elseif ($society && empty($a['deposited'])) {
                $out[] = ['kind' => 'contas_deposito', 'group' => 'contas', 'label' => "Contas de {$y}: depositar na conservatória do registo comercial", 'period' => (string) $y,
                    'amount' => null, 'due' => null, 'status' => 'sem_prazo', 'link' => 'exercicios', 'run_id' => null];
            }
        }
        // v0.19: dividendos deliberados e ainda por pagar (vencem 30 dias depois da deliberação, arts. 183.º e 252.º)
        if ($society) {
            foreach (Profits::unpaidDividends($db) as $d) {
                if ($d['due'] !== null && $d['due'] > $until) {
                    continue;
                }
                $out[] = ['kind' => 'dividendos', 'group' => 'contas', 'label' => "Dividendos de {$d['year']}: pagar aos sócios", 'period' => (string) $d['year'],
                    'amount' => $d['amount'], 'due' => $d['due'], 'status' => $d['due'] !== null ? $status($d['due']) : 'sem_prazo', 'link' => 'socios', 'run_id' => null];
            }
        }
        return $out;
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
            $due = Payroll::salaryDueDate($y, $m, $db);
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
            // v0.17: meses em que a empresa estava no REMPE não têm apuramento de IVA (o TEU substitui o IVA)
            $open = array_values(array_filter($moved, static fn($m) => !isset($done[$m]) && !Regime::isRempe($db, date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $m))))));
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
