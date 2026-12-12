<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Férias e 13.º mês (v0.22, Pessoal fase B2, Código Laboral).
 *
 * - Direito (arts. 52.º e 53.º): 22 dias úteis por ano (parâmetro leave_days), vencidos a 1 de janeiro. No ano de admissão:
 *   7 dias úteis se admitido no 1.º semestre (vencem após 6 meses de serviço); admitido no 2.º semestre não tem férias
 *   nesse ano e as do ano seguinte vencem após 6 meses de serviço. Contrato a termo de menos de 1 ano: proporcionais à
 *   duração, vencidos a meio do prazo.
 * - Saldo por trabalhador e ano = transitado + direito vencido + acertos + dias devolvidos por doença − gozado − marcado
 *   − faltas trocadas por férias (art. 191.º) − dias pagos em dinheiro (art. 54.º). O transitado é o saldo do ano anterior,
 *   a partir do primeiro ano em que a empresa marcou férias ou fez acertos (o que vem de antes entra pelo acerto
 *   "saldo inicial").
 * - Gozado e marcado: ausências do tipo "férias" (dias de trabalho da empresa, guardados no registo). Doença durante as
 *   férias (art. 61.º): uma baixa de mais de 5 dias de trabalho com atestado devolve os dias de férias que coincidem.
 * - Avisos: marcado acima do saldo, saldo acima de 44 dias (art. 56.º), transitado ainda por marcar, troca acima de 1/3
 *   e dinheiro acima de metade do direito do ano.
 * - 13.º mês (art. 206.º, n.os 5 a 7), só para quem o paga: percentagem pela assiduidade dos 12 meses (até 3 faltas 100%,
 *   4 a 6 75%, 7 a 10 50%, mais de 10 nada; injustificadas contam a dobrar; casamento, falecimento e férias não contam;
 *   as licenças parentais também não, até confirmação; uma falta trocada por férias passa a contar como férias).
 *   Proposto no processamento, editável.
 */
final class Leave
{
    public const DEFAULT_DAYS = 22;
    public const DEFAULT_MAX = 44;
    public const FIRST_YEAR_DAYS = 7;
    public const SICK_RETURN_MIN = 5;

    /** Ausências que não contam como faltas para o 13.º mês (art. 206.º, n.º 6; licenças parentais a confirmar). */
    public const CHRISTMAS_EXCLUDED = ['casamento', 'falecimento', 'falecimento_outro', 'ferias', 'maternidade', 'paternidade', 'amamentacao'];

    /** Escalões do 13.º mês: [até N faltas, percentagem em pontos base]; acima do último, nada. */
    public const CHRISTMAS_STEPS = [[3, 10000], [6, 7500], [10, 5000]];

    public const ADJUSTMENT_KINDS = [
        'inicial' => 'Saldo inicial (antes de usar o programa)',
        'gozado' => 'Dias já gozados antes do programa',
        'dinheiro' => 'Dias pagos em dinheiro (art. 54.º)',
        'ajuste' => 'Outro acerto',
    ];

    /** Dias de férias por ano e máximo acumulado em vigor no fim do ano (valores legais se ainda não definidos). */
    public static function params(Db $db, int $year): array
    {
        $fp = FiscalParams::all($db, "{$year}-12-31");
        $days = $fp['leave_days']['value'] ?? null;
        $max = $fp['leave_max_days']['value'] ?? null;
        return ['days' => $days === null ? self::DEFAULT_DAYS : (int) $days, 'max' => $max === null ? self::DEFAULT_MAX : (int) $max, 'defaults' => $days === null || $max === null];
    }

    private static function addMonths(string $date, int $months): string
    {
        return date('Y-m-d', strtotime($date . " +{$months} months"));
    }

    /**
     * Direito a férias de um ano: dias, data em que vencem e a regra usada.
     * @return array{days:int, vests:?string, rule:string}
     */
    public static function entitlement(array $e, int $year, int $days): array
    {
        $start = (string) ($e['start_date'] ?? '');
        $startYear = $start !== '' ? (int) substr($start, 0, 4) : null;
        if ($startYear !== null && $year < $startYear) {
            return ['days' => 0, 'vests' => null, 'rule' => 'Ainda não estava admitido.'];
        }
        $end = (string) ($e['contract_end'] ?? '');
        if (($e['contract_type'] ?? '') === 'termo' && $start !== '' && $end !== '' && $end < self::addMonths($start, 12)) {
            $span = (int) round((strtotime($end . ' 12:00') - strtotime($start . ' 12:00')) / 86400) + 1;
            $mid = date('Y-m-d', (int) ((strtotime($start . ' 12:00') + strtotime($end . ' 12:00')) / 2));
            if ((int) substr($mid, 0, 4) !== $year) {
                return ['days' => 0, 'vests' => null, 'rule' => 'Contrato de menos de 1 ano: as férias vencem a ' . date('d/m/Y', strtotime($mid)) . ' (art. 53.º).'];
            }
            return ['days' => max(1, (int) round($days * $span / 365)), 'vests' => $mid, 'rule' => 'Contrato de menos de 1 ano: proporcionais à duração, vencidas a meio do prazo (art. 53.º).'];
        }
        if ($startYear === $year) {
            if (substr($start, 5) <= '06-30') {
                return ['days' => min($days, self::FIRST_YEAR_DAYS), 'vests' => self::addMonths($start, 6), 'rule' => 'Ano de admissão (1.º semestre): ' . self::FIRST_YEAR_DAYS . ' dias úteis, vencidos após 6 meses de serviço (art. 53.º).'];
            }
            return ['days' => 0, 'vests' => null, 'rule' => 'Admitido no 2.º semestre: sem férias neste ano; as do ano seguinte vencem após 6 meses de serviço (art. 53.º).'];
        }
        if ($startYear !== null && $startYear === $year - 1 && substr($start, 5) > '06-30') {
            return ['days' => $days, 'vests' => self::addMonths($start, 6), 'rule' => 'Admitido no 2.º semestre do ano anterior: vencem após 6 meses de serviço (art. 53.º).'];
        }
        return ['days' => $days, 'vests' => "{$year}-01-01", 'rule' => 'Vencem a 1 de janeiro (art. 53.º).'];
    }

    /**
     * Primeiro ano com saldo calculado: o primeiro em que a empresa marcou férias ou fez acertos (antes disso o programa não
     * sabe o que foi gozado), mas nunca antes da admissão. Sem registos nenhuns, o próprio ano pedido.
     */
    private static function baseYear(Db $db, array $e, int $year): int
    {
        $first = $db->value("SELECT MIN(y) FROM (SELECT MIN(CAST(substr(date_from, 1, 4) AS INTEGER)) AS y FROM employee_absences WHERE kind = 'ferias'
            UNION ALL SELECT MIN(year) FROM leave_adjustments)");
        $first = $first === null ? $year : (int) $first;
        $start = !empty($e['start_date']) ? (int) substr((string) $e['start_date'], 0, 4) : $first;
        return max($first, $start);
    }

    /**
     * Saldo de férias de um trabalhador num ano, à data $today.
     * @return array<string,mixed>
     */
    public static function balance(Db $db, array $e, int $year, ?string $today = null, int $depth = 0): array
    {
        $today ??= date('Y-m-d');
        $p = self::params($db, $year);
        $ent = self::entitlement($e, $year, $p['days']);
        $emp = (int) $e['id'];
        $base = self::baseYear($db, $e, $year);
        $carried = 0;
        if ($year > $base && $depth < 40) {
            $carried = self::balance($db, $e, $year - 1, "{$year}-01-01", $depth + 1)['end'];
        }
        $taken = 0;
        $scheduled = 0;
        $returned = 0;
        $periods = [];
        foreach ($db->all("SELECT * FROM employee_absences WHERE employee_id = ? AND kind = 'ferias' AND substr(date_from, 1, 4) = ? ORDER BY date_from", [$emp, (string) $year]) as $a) {
            $at = (string) $a['created_at'];
            $dates = $a['minutes'] === null ? Holidays::workdays($db, $a['date_from'], $a['date_to'], $at)['dates'] : [];
            $past = count(array_filter($dates, static fn($d) => $d <= $today));
            $back = self::sickReturn($db, $emp, $dates);
            $taken += max(0, $past - count(array_filter($back, static fn($d) => $d <= $today)));
            $scheduled += max(0, (count($dates) - $past) - count(array_filter($back, static fn($d) => $d > $today)));
            $returned += count($back);
            $periods[] = ['id' => (int) $a['id'], 'from' => $a['date_from'], 'to' => $a['date_to'], 'days' => count($dates), 'returned' => count($back), 'notes' => $a['notes']];
        }
        $swapped = (int) $db->value("SELECT COALESCE(SUM(workdays), 0) FROM employee_absences WHERE employee_id = ? AND leave_swap = 1 AND substr(date_from, 1, 4) = ?", [$emp, (string) $year]);
        $adj = ['inicial' => 0, 'gozado' => 0, 'dinheiro' => 0, 'ajuste' => 0];
        foreach ($db->all('SELECT kind, SUM(days) AS d FROM leave_adjustments WHERE employee_id = ? AND year = ? GROUP BY kind', [$emp, $year]) as $r) {
            $adj[$r['kind']] = (int) $r['d'];
        }
        $cash = $adj['dinheiro'];
        $taken += $adj['gozado'];
        $vested = $ent['vests'] !== null && $ent['vests'] <= $today;
        $plus = $carried + $adj['inicial'] + $adj['ajuste'];
        $minus = $taken + $scheduled + $swapped + $cash;
        $available = $plus + ($vested ? $ent['days'] : 0) - $minus;
        $end = $plus + $ent['days'] - $minus;
        $w = [];
        if ($available < 0) {
            $w[] = 'Férias gozadas ou marcadas acima do saldo (' . abs($available) . ' dias a mais' . ($vested || !$ent['days'] ? '' : '; as deste ano só vencem a ' . date('d/m/Y', strtotime($ent['vests']))) . ').';
        }
        if ($end > $p['max']) {
            $w[] = "Saldo de {$end} dias, acima do máximo de {$p['max']} dias úteis acumulados (art. 56.º).";
        }
        if ($carried > 0 && $carried > $taken + $scheduled) {
            $w[] = ($carried - $taken - $scheduled) . ' dia(s) de ' . ($year - 1) . " ainda por marcar: as férias gozam-se no prazo de 1 ano (art. 56.º).";
        }
        if ($ent['days'] > 0 && $swapped * 3 > $ent['days']) {
            $w[] = "Faltas trocadas por férias ({$swapped} dias) acima de 1/3 das férias do ano (art. 191.º).";
        }
        if ($ent['days'] > 0 && $cash * 2 > $ent['days']) {
            $w[] = "Férias pagas em dinheiro ({$cash} dias) acima de metade das férias do ano (art. 54.º).";
        }
        $exit = null;
        if (!empty($e['end_date']) && substr((string) $e['end_date'], 0, 4) === (string) $year) {
            // na saída: as vencidas por gozar e as proporcionais ao tempo de serviço do ano (a confirmar com o contabilista)
            $months = (int) substr((string) $e['end_date'], 5, 2);
            $prop = (int) round($p['days'] * $months / 12);
            $exit = ['available' => max(0, $plus + ((string) $ent['vests'] !== '' && $ent['vests'] <= $e['end_date'] ? $ent['days'] : 0) - $minus), 'proportional' => $prop];
        }
        return ['year' => $year, 'entitled' => $ent['days'], 'vests' => $ent['vests'], 'vested' => $vested, 'rule' => $ent['rule'], 'carried' => $carried,
            'initial' => $adj['inicial'], 'adjust' => $adj['ajuste'], 'taken' => $taken, 'scheduled' => $scheduled, 'returned' => $returned,
            'swapped' => $swapped, 'cash' => $cash, 'available' => $available, 'end' => $end, 'max' => $p['max'], 'warnings' => $w, 'periods' => $periods, 'exit' => $exit];
    }

    /**
     * Dias de férias devolvidos por doença (art. 61.º): os que coincidem com uma baixa de mais de 5 dias de trabalho
     * com atestado (registos seguidos contam juntos).
     * @param list<string> $dates dias de férias
     * @return list<string>
     */
    private static function sickReturn(Db $db, int $emp, array $dates): array
    {
        if (!$dates) {
            return [];
        }
        $from = $dates[0];
        $to = end($dates);
        $rows = $db->all("SELECT * FROM employee_absences WHERE employee_id = ? AND kind = 'doenca' AND minutes IS NULL AND date_to >= ? AND date_from <= ? ORDER BY date_from",
            [$emp, date('Y-m-d', strtotime($from . ' -400 days')), date('Y-m-d', strtotime($to . ' +400 days'))]);
        // juntar registos seguidos numa só baixa
        $leaves = [];
        foreach ($rows as $r) {
            $n = count($leaves);
            if ($n && $r['date_from'] === date('Y-m-d', strtotime($leaves[$n - 1]['to'] . ' +1 day'))) {
                $leaves[$n - 1]['to'] = $r['date_to'];
                $leaves[$n - 1]['days'] += (int) $r['workdays'];
                $leaves[$n - 1]['cert'] = $leaves[$n - 1]['cert'] || (int) $r['certificate'];
            } else {
                $leaves[] = ['from' => $r['date_from'], 'to' => $r['date_to'], 'days' => (int) $r['workdays'], 'cert' => (bool) (int) $r['certificate']];
            }
        }
        $out = [];
        foreach ($leaves as $l) {
            if (!$l['cert'] || $l['days'] <= self::SICK_RETURN_MIN) {
                continue;
            }
            foreach ($dates as $d) {
                if ($d >= $l['from'] && $d <= $l['to']) {
                    $out[$d] = true;
                }
            }
        }
        return array_keys($out);
    }

    /** Ecrã Pessoal → Férias: saldo de cada trabalhador do ano, 13.º mês proposto e o mapa de férias. */
    public static function overview(Db $db, int $year, ?string $today = null): array
    {
        $today ??= date('Y-m-d');
        $rows = [];
        // ativos, e os desativados que saíram nesse ano (para as férias da saída)
        foreach ($db->all("SELECT * FROM employees WHERE (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date >= ?)
            AND (active = 1 OR substr(end_date, 1, 4) = ?) ORDER BY name", ["{$year}-12-31", "{$year}-01-01", (string) $year]) as $e) {
            $b = self::balance($db, $e, $year, $today);
            $rows[] = ['employee_id' => (int) $e['id'], 'name' => $e['name'], 'active' => (int) $e['active'], 'start_date' => $e['start_date'], 'end_date' => $e['end_date'],
                'christmas' => self::christmas($db, $e, "{$year}-12-31")] + $b;
        }
        return ['year' => $year, 'today' => $today, 'params' => self::params($db, $year), 'employees' => $rows,
            'adjustments' => $db->all('SELECT a.*, e.name FROM leave_adjustments a JOIN employees e ON e.id = a.employee_id WHERE a.year = ? ORDER BY e.name, a.id', [$year]),
            'adjustment_kinds' => self::ADJUSTMENT_KINDS];
    }

    /** Acerto do saldo (saldo inicial, dias pagos em dinheiro, outro). */
    public static function saveAdjustment(Db $db, array $d): array
    {
        $e = $db->one('SELECT * FROM employees WHERE id = ?', [(int) ($d['employee_id'] ?? 0)]);
        if (!$e) {
            throw new UserError('Escolha o trabalhador.');
        }
        $kind = (string) ($d['kind'] ?? '');
        if (!isset(self::ADJUSTMENT_KINDS[$kind])) {
            throw new UserError('Escolha o tipo de acerto.');
        }
        $year = (int) ($d['year'] ?? 0);
        if ($year < 2000 || $year > 2100) {
            throw new UserError('Ano inválido.');
        }
        $raw = trim((string) ($d['days'] ?? ''));
        if (!preg_match('/^-?\d{1,3}$/', $raw) || (int) $raw === 0) {
            throw new UserError('Indique os dias (número inteiro, diferente de zero).');
        }
        $days = (int) $raw;
        if ($kind === 'dinheiro' || $kind === 'gozado') {
            $days = abs($days); // dias pagos ou já gozados: tiram ao saldo (guardados positivos e subtraídos no cálculo)
        }
        $notes = trim((string) ($d['notes'] ?? ''));
        if ($kind === 'ajuste' && $notes === '') {
            throw new UserError('Explique o acerto nas notas.');
        }
        $id = $db->insert('leave_adjustments', ['employee_id' => (int) $e['id'], 'year' => $year, 'kind' => $kind, 'days' => $days,
            'notes' => $notes !== '' ? mb_substr($notes, 0, 300) : null, 'created_by' => Auth::author()]);
        $db->audit('pessoal.ferias_acerto', ['id' => $id, 'trabalhador' => (int) $e['id'], 'ano' => $year, 'tipo' => $kind, 'dias' => $days]);
        return self::balance($db, $e, $year);
    }

    public static function deleteAdjustment(Db $db, int $id): void
    {
        $a = $db->one('SELECT * FROM leave_adjustments WHERE id = ?', [$id]);
        if (!$a) {
            throw new UserError('Acerto não encontrado.');
        }
        $db->run('DELETE FROM leave_adjustments WHERE id = ?', [$id]);
        $db->audit('pessoal.ferias_acerto_apagado', ['id' => $id, 'trabalhador' => (int) $a['employee_id'], 'ano' => (int) $a['year'], 'dias' => (int) $a['days']]);
    }

    /**
     * Troca uma falta que desconta por dias de férias, a pedido do trabalhador (art. 191.º): deixa de descontar e tira os
     * dias ao saldo, até 1/3 das férias do ano. $on = false desfaz a troca.
     */
    public static function swap(Db $db, int $absenceId, bool $on): array
    {
        $a = $db->one('SELECT x.*, r.status FROM employee_absences x LEFT JOIN payroll_lines l ON l.id = x.line_id LEFT JOIN payroll_runs r ON r.id = l.run_id WHERE x.id = ?', [$absenceId]);
        if (!$a) {
            throw new UserError('Registo não encontrado.');
        }
        if (($a['status'] ?? null) === 'lancado') {
            throw new UserError('Esta falta já entrou num processamento lançado: anule esse lançamento para a trocar.');
        }
        if ((Attendance::ABSENCE_KINDS[$a['kind']]['pay'] ?? '') !== 'desconta') {
            throw new UserError('Só se trocam por férias as faltas que descontam na retribuição (art. 191.º).');
        }
        if ($a['minutes'] !== null) {
            throw new UserError('Só se trocam por férias faltas de dias completos.');
        }
        $e = $db->one('SELECT * FROM employees WHERE id = ?', [(int) $a['employee_id']]);
        $year = (int) substr($a['date_from'], 0, 4);
        if ($on && !(int) $a['leave_swap']) {
            $b = self::balance($db, $e, $year);
            $cap = intdiv($b['entitled'], 3);
            if ($b['swapped'] + (int) $a['workdays'] > $cap) {
                throw new UserError("A troca passa 1/3 das férias do ano ({$cap} dias; já trocados {$b['swapped']}; art. 191.º).");
            }
        }
        $db->run('UPDATE employee_absences SET leave_swap = ? WHERE id = ?', [$on ? 1 : 0, $absenceId]);
        $db->audit($on ? 'pessoal.falta_trocada_ferias' : 'pessoal.troca_ferias_desfeita', ['id' => $absenceId, 'trabalhador' => (int) $a['employee_id'], 'dias' => (int) $a['workdays']]);
        $runs = Attendance::resync($db, (int) $a['employee_id'], $a['date_from'], $a['line_id'] ? (int) $a['line_id'] : null);
        return ['runs' => $runs, 'balance' => self::balance($db, $e, $year)];
    }

    // ------------------------------------------------------------------ 13.º mês

    /**
     * 13.º mês pela assiduidade dos 12 meses até $until (art. 206.º, n.os 5 a 7): faltas em dias (as de parte do dia somadas
     * em dias de trabalho), injustificadas a dobrar; percentagem e valor proposto sobre o vencimento base do contrato.
     * @return array{absences:float, percent_bp:int, amount_cents:int, from:string, until:string}
     */
    public static function christmas(Db $db, array $e, string $until): array
    {
        $from = date('Y-m-d', strtotime($until . ' -12 months +1 day'));
        $labour = Attendance::labourParams($db, $until);
        $count = 0.0;
        foreach ($db->all('SELECT * FROM employee_absences WHERE employee_id = ? AND date_to >= ? AND date_from <= ?', [(int) $e['id'], $from, $until]) as $a) {
            if (in_array($a['kind'], self::CHRISTMAS_EXCLUDED, true) || (int) ($a['leave_swap'] ?? 0)) {
                continue;
            }
            if ($a['minutes'] !== null) {
                $days = (int) $a['minutes'] / max(1, Attendance::dayMinutes($db, $e, $labour, $a['date_from']));
            } elseif ($a['date_from'] >= $from && $a['date_to'] <= $until) {
                $days = (int) $a['workdays'];
            } else {
                $days = Holidays::workdays($db, max($a['date_from'], $from), min($a['date_to'], $until), (string) $a['created_at'])['days'];
            }
            $count += $a['kind'] === 'injustificada' ? 2 * $days : $days;
        }
        $count = round($count, 2);
        $pct = 0;
        foreach (self::CHRISTMAS_STEPS as [$max, $bp]) {
            if ($count <= $max) {
                $pct = $bp;
                break;
            }
        }
        return ['absences' => $count, 'percent_bp' => $pct, 'amount_cents' => intdiv((int) $e['base_cents'] * $pct + 5000, 10000), 'from' => $from, 'until' => $until];
    }

    /**
     * Propõe o 13.º mês num processamento em rascunho: em cada linha, o abono "Subsídio de Natal" passa ao valor proposto
     * pela assiduidade (substitui o que lá estivesse; 0% retira-o). Só para empresas que o pagam: não é obrigatório.
     */
    public static function proposeChristmas(Db $db, int $runId): array
    {
        $r = $db->one('SELECT * FROM payroll_runs WHERE id = ?', [$runId]);
        if (!$r) {
            throw new UserError('Processamento não encontrado.');
        }
        if ($r['status'] !== 'rascunho') {
            throw new UserError('O processamento já foi lançado: anule o lançamento para o alterar.');
        }
        $nat = (int) $db->value("SELECT id FROM payroll_items WHERE code = 'NAT'");
        if (!$nat) {
            throw new UserError('Falta o tipo de abono "Subsídio de Natal".');
        }
        $until = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', (int) $r['year'], (int) $r['month'])));
        $out = [];
        $db->transaction(static function () use ($db, $runId, $nat, $until, &$out) {
            foreach ($db->all('SELECT l.id, l.employee_id FROM payroll_lines l WHERE l.run_id = ?', [$runId]) as $l) {
                $e = $db->one('SELECT * FROM employees WHERE id = ?', [(int) $l['employee_id']]);
                $c = self::christmas($db, $e, $until);
                $items = array_map(static fn($it) => ['item_id' => (int) $it['item_id'], 'amount_cents' => (int) $it['amount_cents']],
                    array_filter($db->all('SELECT item_id, amount_cents FROM payroll_line_items WHERE line_id = ? AND source IS NULL ORDER BY id', [(int) $l['id']]), static fn($it) => (int) $it['item_id'] !== $nat));
                if ($c['amount_cents'] > 0) {
                    $items[] = ['item_id' => $nat, 'amount_cents' => $c['amount_cents']];
                }
                Payroll::updateLine($db, (int) $l['id'], ['items' => array_values($items)]);
                $out[] = ['name' => $e['name'], 'absences' => $c['absences'], 'percent_bp' => $c['percent_bp'], 'amount_cents' => $c['amount_cents']];
            }
            $db->audit('pessoal.13_proposto', ['processamento' => $runId]);
        });
        return ['proposals' => $out, 'run' => Payroll::get($db, $runId)];
    }

    // ------------------------------------------------------------------ saída

    /**
     * Valor de um dia de férias: o de um dia de trabalho (valor-hora do art. 210.º × horas do dia), porque a retribuição
     * das férias não pode ser menor do que a de serviço (art. 55.º). A confirmar com o contabilista.
     */
    public static function dayValueCents(Db $db, array $e, string $date): int
    {
        $labour = Attendance::labourParams($db, $date);
        return (int) round(Attendance::hourlyCents($db, $e, $labour) * Attendance::dayMinutes($db, $e, $labour, $date) / 60);
    }

    /**
     * Propõe, no processamento em rascunho do mês da saída, as férias vencidas e não gozadas e as proporcionais do ano da
     * cessação (art. 62.º), no abono "Férias pagas na cessação". Só nas linhas de quem sai nesse mês; substitui o valor
     * que lá estiver.
     */
    public static function proposeExit(Db $db, int $runId): array
    {
        $r = $db->one('SELECT * FROM payroll_runs WHERE id = ?', [$runId]);
        if (!$r) {
            throw new UserError('Processamento não encontrado.');
        }
        if ($r['status'] !== 'rascunho') {
            throw new UserError('O processamento já foi lançado: anule o lançamento para o alterar.');
        }
        $item = (int) $db->value("SELECT id FROM payroll_items WHERE code = 'FERC'");
        $from = sprintf('%04d-%02d-01', (int) $r['year'], (int) $r['month']);
        $until = date('Y-m-t', strtotime($from));
        $out = [];
        $db->transaction(static function () use ($db, $runId, $item, $from, $until, &$out) {
            foreach ($db->all('SELECT l.id AS line_id, l.employee_id FROM payroll_lines l JOIN employees e ON e.id = l.employee_id WHERE l.run_id = ? AND e.end_date BETWEEN ? AND ? ORDER BY e.name',
                [$runId, $from, $until]) as $row) {
                $lineId = (int) $row['line_id'];
                $e = $db->one('SELECT * FROM employees WHERE id = ?', [(int) $row['employee_id']]);
                $b = self::balance($db, $e, (int) substr((string) $e['end_date'], 0, 4), (string) $e['end_date']);
                $days = $b['exit']['available'] + $b['exit']['proportional'];
                $day = self::dayValueCents($db, $e, (string) $e['end_date']);
                $amount = $days * $day;
                $items = array_map(static fn($it) => ['item_id' => (int) $it['item_id'], 'amount_cents' => (int) $it['amount_cents']],
                    array_filter($db->all('SELECT item_id, amount_cents FROM payroll_line_items WHERE line_id = ? AND source IS NULL ORDER BY id', [$lineId]), static fn($it) => (int) $it['item_id'] !== $item));
                if ($amount > 0) {
                    $items[] = ['item_id' => $item, 'amount_cents' => $amount];
                }
                Payroll::updateLine($db, $lineId, ['items' => array_values($items)]);
                $out[] = ['name' => $e['name'], 'end_date' => $e['end_date'], 'available' => $b['exit']['available'], 'proportional' => $b['exit']['proportional'],
                    'day_cents' => $day, 'amount_cents' => $amount];
            }
            if ($out) {
                $db->audit('pessoal.ferias_saida_propostas', ['processamento' => $runId, 'trabalhadores' => count($out)]);
            }
        });
        if (!$out) {
            throw new UserError('Ninguém sai neste mês (data de saída na ficha do trabalhador).');
        }
        return ['proposals' => $out, 'run' => Payroll::get($db, $runId)];
    }
}
