<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Faltas e horas extra (v0.20, Pessoal fase B1, Código Laboral).
 *
 * - Registo de ausências por tipo (art. 186.º e licenças parentais da Lei n.º 32/X/2023): guarda os dias de trabalho
 *   contados pelo calendário da empresa (Holidays::workdays) e os minutos em falta. Um registo que passa de um mês para o
 *   outro é dividido em dois (um por mês), porque cada mês entra no seu processamento.
 * - Valor-hora = retribuição mensal × 12 ÷ (52 × horas semanais) (art. 210.º); a retribuição inclui a base e os abonos
 *   fixos marcados "conta para o valor-hora" (art. 199.º). Um dia de falta = horas semanais ÷ dias de trabalho da semana.
 * - Descontam: injustificadas (art. 190.º), assistência à família e autorizadas sem retribuição (art. 189.º), e as baixas e
 *   a licença de maternidade (pagas pelo INPS). Na doença com atestado, a empresa paga os 3 primeiros dias de cada baixa,
 *   até 15 por ano, e um complemento (líquido − subsídio do INPS indicado) nos primeiros 90 dias (art. 211.º).
 * - Horas extra com o tipo de dia do calendário: dia útil ≥ 35% (art. 207.º), descanso ou feriado ≥ 100% (art. 208.º),
 *   não cumuláveis (vale o maior); nocturno ≥ 25% cumulável (art. 209.º). Avisos acima de 2 h/dia e 160 h/ano (art. 161.º).
 * - Os registos entram no processamento do seu mês (rascunho). Um registo de um mês já lançado entra no processamento
 *   seguinte como "acerto"; o lançado não muda. Cada registo fica ligado à linha onde entrou (line_id).
 */
final class Attendance
{
    /**
     * Tipos de ausência: rótulo, artigo, pagamento (paga | desconta | doenca | licenca | paga_confirmar), limite de dias,
     * unidade do limite (uteis | corridos), âmbito do limite (registo | ano) e se pode ser só parte de um dia.
     */
    public const ABSENCE_KINDS = [
        'injustificada' => ['label' => 'Falta injustificada', 'article' => 'art. 190.º', 'pay' => 'desconta', 'partial' => true],
        // v0.22: férias gozadas ou marcadas (contam para o saldo, Leave)
        'ferias' => ['label' => 'Férias', 'article' => 'arts. 52.º a 56.º', 'pay' => 'paga'],
        'casamento' => ['label' => 'Casamento', 'article' => 'art. 186.º (DL 1/2016)', 'pay' => 'paga', 'limit' => 6, 'unit' => 'uteis'],
        'falecimento' => ['label' => 'Falecimento de cônjuge, pais, filhos ou afins do 1.º grau', 'article' => 'art. 186.º (DL 1/2016)', 'pay' => 'paga', 'limit' => 8, 'unit' => 'uteis'],
        'falecimento_outro' => ['label' => 'Falecimento de outro parente (avós, netos, irmãos, cunhados)', 'article' => 'art. 186.º (DL 1/2016)', 'pay' => 'paga', 'limit' => 3, 'unit' => 'uteis'],
        'doenca' => ['label' => 'Doença ou acidente (baixa)', 'article' => 'arts. 186.º e 211.º', 'pay' => 'doenca', 'partial' => true],
        'provas' => ['label' => 'Provas de avaliação em estabelecimento de ensino', 'article' => 'art. 186.º', 'pay' => 'paga', 'partial' => true],
        'obrigacao' => ['label' => 'Cumprimento de obrigação legal', 'article' => 'art. 186.º', 'pay' => 'paga', 'partial' => true],
        'assistencia' => ['label' => 'Assistência inadiável a membro do agregado familiar', 'article' => 'arts. 186.º, n.º 2, i), e 189.º', 'pay' => 'desconta', 'limit' => 5, 'unit' => 'uteis', 'scope' => 'ano', 'partial' => true],
        'autorizada' => ['label' => 'Autorizada pela empresa, com retribuição', 'article' => 'art. 186.º', 'pay' => 'paga', 'partial' => true],
        'autorizada_sem' => ['label' => 'Autorizada pela empresa, sem retribuição', 'article' => 'arts. 186.º, n.º 2, k), e 189.º', 'pay' => 'desconta', 'partial' => true],
        'maternidade' => ['label' => 'Licença de maternidade (90 dias)', 'article' => 'art. 271.º, n.º 1 (Lei 32/X/2023); 212.º', 'pay' => 'licenca', 'limit' => 90, 'unit' => 'corridos'],
        'paternidade' => ['label' => 'Licença de paternidade (10 dias úteis)', 'article' => 'art. 271.º, n.º 2 (Lei 32/X/2023)', 'pay' => 'paga_confirmar', 'limit' => 10, 'unit' => 'uteis'],
        'amamentacao' => ['label' => 'Dispensa para amamentação (até 2 h por dia, 6 meses)', 'article' => 'art. 274.º (Lei 32/X/2023)', 'pay' => 'paga', 'partial' => true, 'only_partial' => true],
        'outra' => ['label' => 'Outra falta justificada por lei', 'article' => 'art. 186.º', 'pay' => 'paga', 'partial' => true],
    ];

    /** Mínimos legais dos acréscimos (pontos base), para os avisos. */
    public const LEGAL_MIN = ['overtime_bp' => 3500, 'overtime_rest_bp' => 10000, 'night_bp' => 2500];

    /** Limites de horas extra (art. 161.º), em minutos. */
    public const OVERTIME_DAY_MAX = 120;
    public const OVERTIME_YEAR_MAX = 160 * 60;

    /** Doença: dias pagos pela empresa em cada baixa e por ano; dias com complemento (art. 211.º). */
    public const SICK_PAID_DAYS = 3;
    public const SICK_PAID_YEAR = 15;
    public const SICK_COMPLEMENT_DAYS = 90;

    // ------------------------------------------------------------------ parâmetros e valor-hora

    /** Horas semanais e acréscimos em vigor numa data (copiados para cada processamento). */
    public static function labourParams(Db $db, string $date): array
    {
        $fp = FiscalParams::all($db, $date);
        return ['week_hours' => $fp['work_week_hours']['value'] ?? null, 'overtime_bp' => $fp['overtime_bp']['value'] ?? null,
            'overtime_rest_bp' => $fp['overtime_rest_bp']['value'] ?? null, 'night_bp' => $fp['night_bp']['value'] ?? null];
    }

    /** Horas semanais de um trabalhador: as da ficha (tempo parcial ou horário próprio), senão o parâmetro, senão 44. */
    public static function weekHours(array $e, ?array $labour): int
    {
        $h = (int) ($e['weekly_hours'] ?? 0);
        if ($h > 0) {
            return $h;
        }
        $p = (int) ($labour['week_hours'] ?? 0);
        return $p > 0 ? $p : Payroll::FULL_TIME_HOURS;
    }

    /** Minutos de um dia de trabalho: horas semanais ÷ dias de trabalho da semana da empresa. */
    public static function dayMinutes(Db $db, array $e, ?array $labour, string $date, ?string $at = null): int
    {
        $days = max(1, count(Holidays::weekdays($db, $date, $at)));
        return (int) round(self::weekHours($e, $labour) * 60 / $days);
    }

    /**
     * Valor-hora em centavos (art. 210.º): (base + abonos fixos que contam) × 12 ÷ (52 × horas semanais).
     * Usa os valores do contrato (não os proporcionais do mês).
     */
    public static function hourlyCents(Db $db, array $e, ?array $labour): int
    {
        $r = (int) $e['base_cents'] + (int) $db->value('SELECT COALESCE(SUM(ei.amount_cents), 0) FROM employee_items ei JOIN payroll_items i ON i.id = ei.item_id
            WHERE ei.employee_id = ? AND i.hourly = 1 AND i.active = 1', [(int) $e['id']]);
        $div = 52 * self::weekHours($e, $labour);
        return intdiv($r * 12 * 2 + $div, 2 * $div);
    }

    /** "2h30" a partir de minutos. */
    public static function hm(int $minutes): string
    {
        return intdiv($minutes, 60) . 'h' . sprintf('%02d', $minutes % 60);
    }

    /** Minutos a partir de "2:30", "2h30", "2,5" ou "2.5" (horas). */
    public static function parseMinutes(mixed $raw): ?int
    {
        $s = strtolower(trim((string) $raw));
        if ($s === '') {
            return null;
        }
        if (preg_match('/^(\d{1,3})\s*[:h]\s*(\d{1,2})?\s*(m|min)?$/', $s, $m)) {
            $min = (int) ($m[2] ?? 0);
            if ($min >= 60) {
                throw new UserError('Minutos inválidos (0 a 59).');
            }
            return (int) $m[1] * 60 + $min;
        }
        $n = str_replace(',', '.', $s);
        if (is_numeric($n) && (float) $n >= 0) {
            return (int) round((float) $n * 60);
        }
        throw new UserError('Horas inválidas: escreva, por exemplo, 2:30 ou 2,5.');
    }

    private static function date(mixed $raw, string $what): string
    {
        $d = trim((string) $raw);
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $d, $m)) {
            $d = "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))) {
            throw new UserError("{$what} inválida.");
        }
        return $d;
    }

    // ------------------------------------------------------------------ registos

    /** Faltas e horas extra de um ano (todos os trabalhadores ou um), com o estado de cada registo. */
    public static function list(Db $db, int $year, ?int $employeeId = null): array
    {
        $args = [(string) $year];
        $emp = '';
        if ($employeeId) {
            $emp = ' AND x.employee_id = ?';
            $args[] = $employeeId;
        }
        $state = 'r.year AS run_year, r.month AS run_month, r.status AS run_status, r.id AS run_id';
        $abs = $db->all("SELECT x.*, e.name, $state FROM employee_absences x JOIN employees e ON e.id = x.employee_id
            LEFT JOIN payroll_lines l ON l.id = x.line_id LEFT JOIN payroll_runs r ON r.id = l.run_id
            WHERE substr(x.date_from, 1, 4) = ?{$emp} ORDER BY x.date_from DESC, x.id DESC", $args);
        foreach ($abs as &$a) {
            $k = self::ABSENCE_KINDS[$a['kind']] ?? null;
            $a['label'] = $k['label'] ?? $a['kind'];
            $a['article'] = $k['article'] ?? '';
            $a['pay'] = $k['pay'] ?? 'paga';
            $a['excluded'] = $a['excluded'] ? json_decode((string) $a['excluded'], true) : [];
            $a['locked'] = ($a['run_status'] ?? null) === 'lancado';
        }
        unset($a);
        $ot = $db->all("SELECT x.*, e.name, $state FROM employee_overtime x JOIN employees e ON e.id = x.employee_id
            LEFT JOIN payroll_lines l ON l.id = x.line_id LEFT JOIN payroll_runs r ON r.id = l.run_id
            WHERE substr(x.date, 1, 4) = ?{$emp} ORDER BY x.date DESC, x.id DESC", $args);
        foreach ($ot as &$o) {
            $o['locked'] = ($o['run_status'] ?? null) === 'lancado';
        }
        unset($o);
        $kinds = [];
        foreach (self::ABSENCE_KINDS as $k => $v) {
            $kinds[] = ['kind' => $k] + $v;
        }
        // totais do ano por trabalhador (horas extra e faltas injustificadas), para os avisos do ecrã
        $totals = [];
        foreach ($db->all('SELECT employee_id, SUM(minutes) AS m FROM employee_overtime WHERE substr(date, 1, 4) = ? GROUP BY employee_id', [(string) $year]) as $t) {
            $totals[(int) $t['employee_id']]['overtime_minutes'] = (int) $t['m'];
        }
        return ['year' => $year, 'absences' => $abs, 'overtime' => $ot, 'kinds' => $kinds, 'totals' => $totals,
            'labour' => self::labourParams($db, "{$year}-12-31"), 'warnings' => self::yearWarnings($db, $year, $employeeId)];
    }

    /**
     * Grava uma ausência (nova ou alterada). Um intervalo que passa de um mês para o outro fica dividido por mês.
     * Devolve os registos gravados e os processamentos em rascunho atualizados.
     */
    public static function saveAbsence(Db $db, array $d): array
    {
        $id = !empty($d['id']) ? (int) $d['id'] : null;
        $old = $id ? self::editable($db, 'employee_absences', $id) : null;
        $e = self::employee($db, (int) ($d['employee_id'] ?? ($old['employee_id'] ?? 0)));
        $kind = (string) ($d['kind'] ?? '');
        $k = self::ABSENCE_KINDS[$kind] ?? null;
        if (!$k) {
            throw new UserError('Escolha o tipo de ausência.');
        }
        $from = self::date($d['date_from'] ?? '', 'Data de início');
        $to = trim((string) ($d['date_to'] ?? '')) === '' ? $from : self::date($d['date_to'], 'Data de fim');
        if ($to < $from) {
            throw new UserError('A data de fim é anterior à de início.');
        }
        if ((strtotime($to) - strtotime($from)) / 86400 > 366) {
            throw new UserError('Registe ausências de no máximo um ano de cada vez.');
        }
        $minutes = self::parseMinutes($d['hours'] ?? '');
        if ($minutes !== null && $minutes <= 0) {
            $minutes = null;
        }
        if (!empty($k['only_partial']) && $minutes === null) {
            throw new UserError('Indique as horas de dispensa nesse dia.');
        }
        if ($minutes !== null) {
            if (empty($k['partial'])) {
                throw new UserError('Este tipo de ausência é por dias completos.');
            }
            if ($from !== $to) {
                throw new UserError('Uma ausência de parte do dia é só num dia: deixe a data de fim igual à de início.');
            }
            if ($minutes >= 24 * 60) {
                throw new UserError('Horas inválidas.');
            }
        }
        if ($e['start_date'] && $from < $e['start_date'] || $e['end_date'] && $to > $e['end_date']) {
            throw new UserError('As datas estão fora do contrato do trabalhador (admissão ou saída).');
        }
        $subsidy = trim((string) ($d['inps_subsidy'] ?? '')) === '' ? null : Money::toCents((string) $d['inps_subsidy']);
        if ($subsidy !== null && $subsidy < 0) {
            throw new UserError('O subsídio do INPS não pode ser negativo.');
        }
        $base = ['employee_id' => (int) $e['id'], 'kind' => $kind, 'minutes' => $minutes,
            'certificate' => !empty($d['certificate']) && !in_array($d['certificate'], ['0', 'false'], true) ? 1 : 0,
            'inps_subsidy_cents' => in_array($k['pay'], ['doenca', 'licenca'], true) ? $subsidy : null,
            // a troca por férias (art. 191.º) mantém-se ao corrigir o registo, se continuar a ser uma falta de dias que desconta
            'leave_swap' => $old && (int) ($old['leave_swap'] ?? 0) && $k['pay'] === 'desconta' && $minutes === null ? 1 : 0,
            'notes' => trim((string) ($d['notes'] ?? '')) ? mb_substr(trim((string) $d['notes']), 0, 300) : null, 'created_by' => Auth::author()];
        // um registo por mês
        $parts = [];
        $cur = $from;
        while ($cur <= $to) {
            $end = min($to, date('Y-m-t', strtotime($cur)));
            $parts[] = [$cur, $end];
            $cur = date('Y-m-d', strtotime($end . ' +1 day'));
        }
        $labour = self::labourParams($db, $from);
        $rows = [];
        foreach ($parts as [$f, $t]) {
            $wd = Holidays::workdays($db, $f, $t);
            if ($minutes !== null) {
                $total = $minutes;
                $days = 0;
            } else {
                $days = $wd['days'];
                $total = $days * self::dayMinutes($db, $e, $labour, $f);
            }
            if ($minutes === null && $days === 0 && count($parts) === 1 && ($k['unit'] ?? null) !== 'corridos') {
                throw new UserError('Nesse período não há dias de trabalho da empresa (descanso ou feriado): não há falta a registar.');
            }
            $rows[] = $base + ['date_from' => $f, 'date_to' => $t, 'workdays' => $days, 'excluded' => $wd['excluded'] ? json_encode($wd['excluded'], JSON_UNESCAPED_UNICODE) : null,
                'total_minutes' => $total];
        }
        $lines = [];
        $ids = $db->transaction(static function () use ($db, $old, $rows, &$lines) {
            if ($old) {
                $db->run('DELETE FROM employee_absences WHERE id = ?', [$old['id']]);
                if ($old['line_id']) {
                    $lines[] = (int) $old['line_id'];
                }
            }
            $ids = [];
            foreach ($rows as $r) {
                $ids[] = $db->insert('employee_absences', $r);
            }
            $db->audit($old ? 'pessoal.falta_alterada' : 'pessoal.falta', ['trabalhador' => $rows[0]['employee_id'], 'tipo' => $rows[0]['kind'],
                'de' => $rows[0]['date_from'], 'ate' => end($rows)['date_to']] + ($old ? ['antes' => $old['date_from'] . '…' . $old['date_to'] . ' ' . $old['kind']] : []));
            return $ids;
        });
        $synced = self::syncAfterChange($db, (int) $e['id'], array_merge(array_column($rows, 'date_from'), $old ? [$old['date_from']] : []), $lines);
        return ['ids' => $ids, 'parts' => count($rows), 'runs' => $synced, 'warnings' => self::recordWarnings($db, (int) $e['id'], $from)];
    }

    /** Grava horas extra de um dia (o tipo de dia vem do calendário e fica guardado). */
    public static function saveOvertime(Db $db, array $d): array
    {
        $id = !empty($d['id']) ? (int) $d['id'] : null;
        $old = $id ? self::editable($db, 'employee_overtime', $id) : null;
        $e = self::employee($db, (int) ($d['employee_id'] ?? ($old['employee_id'] ?? 0)));
        $date = self::date($d['date'] ?? '', 'Data');
        $minutes = self::parseMinutes($d['hours'] ?? '');
        if (!$minutes || $minutes <= 0) {
            throw new UserError('Indique as horas extra (por exemplo, 2:00).');
        }
        if ($minutes > 16 * 60) {
            throw new UserError('Horas extra inválidas (mais de 16 horas num dia).');
        }
        if ($e['start_date'] && $date < $e['start_date'] || $e['end_date'] && $date > $e['end_date']) {
            throw new UserError('A data está fora do contrato do trabalhador (admissão ou saída).');
        }
        $row = ['employee_id' => (int) $e['id'], 'date' => $date, 'minutes' => $minutes,
            'night' => !empty($d['night']) && !in_array($d['night'], ['0', 'false'], true) ? 1 : 0, 'day_type' => Holidays::dayType($db, $date),
            'notes' => trim((string) ($d['notes'] ?? '')) ? mb_substr(trim((string) $d['notes']), 0, 300) : null, 'created_by' => Auth::author()];
        $lines = [];
        $newId = $db->transaction(static function () use ($db, $old, $row, &$lines) {
            if ($old) {
                $db->run('DELETE FROM employee_overtime WHERE id = ?', [$old['id']]);
                if ($old['line_id']) {
                    $lines[] = (int) $old['line_id'];
                }
            }
            $id = $db->insert('employee_overtime', $row);
            $db->audit($old ? 'pessoal.horas_extra_alteradas' : 'pessoal.horas_extra', ['trabalhador' => $row['employee_id'], 'data' => $row['date'], 'minutos' => $row['minutes'], 'dia' => $row['day_type']]);
            return $id;
        });
        $synced = self::syncAfterChange($db, (int) $e['id'], array_filter([$date, $old['date'] ?? null]), $lines);
        return ['id' => $newId, 'day_type' => $row['day_type'], 'runs' => $synced, 'warnings' => self::recordWarnings($db, (int) $e['id'], $date)];
    }

    /** Apaga uma falta ou horas extra (recusado se já entrou num processamento lançado). */
    public static function delete(Db $db, string $what, int $id): array
    {
        $table = $what === 'overtime' ? 'employee_overtime' : 'employee_absences';
        $r = self::editable($db, $table, $id);
        $db->run("DELETE FROM {$table} WHERE id = ?", [$id]);
        $db->audit($what === 'overtime' ? 'pessoal.horas_extra_apagadas' : 'pessoal.falta_apagada', ['id' => $id, 'trabalhador' => $r['employee_id']]);
        $date = $r['date'] ?? $r['date_from'];
        return ['runs' => self::syncAfterChange($db, (int) $r['employee_id'], [$date], $r['line_id'] ? [(int) $r['line_id']] : [])];
    }

    private static function employee(Db $db, int $id): array
    {
        $e = $db->one('SELECT * FROM employees WHERE id = ?', [$id]);
        if (!$e) {
            throw new UserError('Escolha o trabalhador.');
        }
        return $e;
    }

    /** Registo que ainda se pode alterar (não entrou num processamento lançado). */
    private static function editable(Db $db, string $table, int $id): array
    {
        $r = $db->one("SELECT x.*, r.status, r.year, r.month FROM {$table} x LEFT JOIN payroll_lines l ON l.id = x.line_id LEFT JOIN payroll_runs r ON r.id = l.run_id WHERE x.id = ?", [$id]);
        if (!$r) {
            throw new UserError('Registo não encontrado.');
        }
        if (($r['status'] ?? null) === 'lancado') {
            throw new UserError(sprintf('Este registo já entrou no processamento lançado de %02d/%d: anule esse lançamento para o alterar, ou registe a correção num registo novo.', $r['month'], $r['year']));
        }
        return $r;
    }

    /** Atualiza o processamento em rascunho de um registo depois de uma alteração feita fora deste módulo (ex.: troca por férias). */
    public static function resync(Db $db, int $employeeId, string $date, ?int $lineId): array
    {
        return self::syncAfterChange($db, $employeeId, [$date], $lineId ? [$lineId] : []);
    }

    /**
     * Depois de gravar ou apagar: atualiza as linhas em rascunho onde o registo estava e o processamento em rascunho do mês
     * (ou o seguinte em rascunho, se o mês já estiver lançado). Devolve os processamentos atualizados.
     */
    private static function syncAfterChange(Db $db, int $employeeId, array $dates, array $lineIds): array
    {
        foreach ($dates as $date) {
            $y = (int) substr($date, 0, 4);
            $m = (int) substr($date, 5, 2);
            $l = $db->one("SELECT l.id FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id WHERE l.employee_id = ? AND r.status = 'rascunho'
                AND (r.year > ? OR (r.year = ? AND r.month >= ?)) ORDER BY r.year, r.month LIMIT 1", [$employeeId, $y, $y, $m]);
            if ($l) {
                $lineIds[] = (int) $l['id'];
            }
        }
        $runs = [];
        foreach (array_unique($lineIds) as $lid) {
            $st = $db->one('SELECT r.id, r.status, r.year, r.month FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id WHERE l.id = ?', [$lid]);
            if ($st && $st['status'] === 'rascunho') {
                self::syncLine($db, $lid);
                $runs[(int) $st['id']] = sprintf('%02d/%d', $st['month'], $st['year']);
            }
        }
        return $runs;
    }

    // ------------------------------------------------------------------ processamento

    /** Atualiza todas as linhas de um processamento em rascunho com as faltas e horas extra registadas. */
    public static function syncRun(Db $db, int $runId): void
    {
        $status = $db->value('SELECT status FROM payroll_runs WHERE id = ?', [$runId]);
        if ($status === null) {
            throw new UserError('Processamento não encontrado.');
        }
        if ($status !== 'rascunho') {
            throw new UserError('O processamento já foi lançado: anule o lançamento para o alterar.');
        }
        $db->transaction(static function () use ($db, $runId) {
            foreach ($db->all('SELECT id FROM payroll_lines WHERE run_id = ?', [$runId]) as $l) {
                self::syncLine($db, (int) $l['id']);
            }
        });
    }

    /**
     * Recalcula uma linha em rascunho: liga os registos do mês (e os de meses já lançados ainda sem processamento, como
     * acerto), calcula o valor-hora, as faltas que descontam, o complemento de baixa e as horas extra, e grava.
     */
    public static function syncLine(Db $db, int $lineId): void
    {
        $l = $db->one('SELECT l.*, r.year, r.month, r.status, r.inps_employee_bp, r.inps_employer_bp, r.irps_table, r.labour FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id WHERE l.id = ?', [$lineId]);
        if (!$l || $l['status'] !== 'rascunho') {
            return;
        }
        $e = $db->one('SELECT * FROM employees WHERE id = ?', [(int) $l['employee_id']]);
        $y = (int) $l['year'];
        $m = (int) $l['month'];
        $first = sprintf('%04d-%02d-01', $y, $m);
        $last = date('Y-m-t', strtotime($first));
        $labour = $l['labour'] ? json_decode((string) $l['labour'], true) : self::labourParams($db, $last);
        $emp = (int) $e['id'];
        $db->transaction(static function () use ($db, $lineId, $l, $e, $emp, $first, $last, $labour) {
            $db->run('UPDATE employee_absences SET line_id = NULL WHERE line_id = ?', [$lineId]);
            $db->run('UPDATE employee_overtime SET line_id = NULL WHERE line_id = ?', [$lineId]);
            // registos deste mês e, como acerto, os de meses anteriores que ficaram de fora (mês lançado ou sem processamento
            // deste trabalhador); os de um mês anterior ainda em rascunho ficam para esse processamento
            $own = static fn(string $t, string $col) => "{$t}.employee_id = ? AND {$t}.line_id IS NULL AND {$t}.{$col} <= ? AND ({$t}.{$col} >= ? OR NOT EXISTS (
                SELECT 1 FROM payroll_lines l2 JOIN payroll_runs r2 ON r2.id = l2.run_id WHERE l2.employee_id = {$t}.employee_id AND r2.status = 'rascunho'
                AND r2.year = CAST(substr({$t}.{$col}, 1, 4) AS INTEGER) AND r2.month = CAST(substr({$t}.{$col}, 6, 2) AS INTEGER)))";
            $db->run('UPDATE employee_absences SET line_id = ? WHERE ' . $own('employee_absences', 'date_from'), [$lineId, $emp, $last, $first]);
            $db->run('UPDATE employee_overtime SET line_id = ? WHERE ' . $own('employee_overtime', 'date'), [$lineId, $emp, $last, $first]);
            $hourly = self::hourlyCents($db, $e, $labour);
            $detail = self::lineDetail($db, $lineId, $e, $labour, $hourly, $first, (int) $l['inps_employee_bp']);
            // as faltas registadas não passam o vencimento base do mês (com as manuais)
            $room = max(0, (int) $l['base_cents'] - (int) $l['absence_manual_cents']);
            // mês inteiro em falta (os dias que descontam cobrem todos os dias de trabalho do contrato no mês): desconta a base
            // do mês toda, e não as horas × valor-hora (que dão um pouco menos ou mais, conforme o mês)
            $cFrom = !empty($e['start_date']) && $e['start_date'] > $first ? (string) $e['start_date'] : $first;
            $cTo = !empty($e['end_date']) && $e['end_date'] < $last ? (string) $e['end_date'] : $last;
            $monthWork = Holidays::workdays($db, $cFrom, $cTo)['days'] * self::dayMinutes($db, $e, $labour, $first);
            $own = array_keys(array_filter($detail['absences'], static fn($a) => $a['period'] === null && $a['amount_cents'] > 0));
            $ownMinutes = array_sum(array_map(static fn($i) => (int) $detail['absences'][$i]['deducted_minutes'], $own));
            if ($own && $monthWork > 0 && $ownMinutes >= $monthWork) {
                $ownAmount = array_sum(array_map(static fn($i) => (int) $detail['absences'][$i]['amount_cents'], $own));
                $detail['absences'][end($own)]['amount_cents'] += (int) $l['base_cents'] - $ownAmount;
                $detail['full_month'] = true;
            }
            $registered = array_sum(array_column($detail['absences'], 'amount_cents'));
            if ($registered > $room) {
                $detail['warnings'][] = 'As faltas registadas (' . Money::format($registered) . ') passam o vencimento base do mês: o desconto ficou limitado a ' . Money::format($room) . '.';
                $registered = $room;
            }
            $manualItems = $db->all('SELECT item_id, name, amount_cents, inps, irps, irps_separate, source, minutes, hourly_cents, uplift_bp FROM payroll_line_items WHERE line_id = ? AND source IS NULL ORDER BY id', [$lineId]);
            $items = array_merge($manualItems, $detail['items']);
            $run = ['inps_employee_bp' => $l['inps_employee_bp'], 'inps_employer_bp' => $l['inps_employer_bp'], 'irps_table' => $l['irps_table'] ? json_decode((string) $l['irps_table'], true) : null];
            $in = ['base_cents' => (int) $l['base_cents'], 'absence_cents' => (int) $l['absence_manual_cents'] + $registered,
                'other_deductions_cents' => (int) $l['other_deductions_cents'], 'irps_cents' => (int) $l['irps_manual'] ? (int) $l['irps_cents'] : null];
            $row = Payroll::compute($in, $items, $e, $run);
            unset($detail['items']);
            $row += ['hourly_cents' => $hourly, 'absence_detail' => ($detail['absences'] || $detail['overtime'] || $detail['warnings']) ? json_encode($detail, JSON_UNESCAPED_UNICODE) : null];
            $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
            $db->run("UPDATE payroll_lines SET $sets WHERE id = ?", [...array_values($row), $lineId]);
            $db->run('DELETE FROM payroll_line_items WHERE line_id = ? AND source IS NOT NULL', [$lineId]);
            foreach (array_slice($items, count($manualItems)) as $it) {
                $db->insert('payroll_line_items', ['line_id' => $lineId] + $it);
            }
        });
    }

    /**
     * Valores dos registos ligados a uma linha.
     * @return array{absences:list<array>, overtime:list<array>, items:list<array>, warnings:list<string>}
     */
    private static function lineDetail(Db $db, int $lineId, array $e, ?array $labour, int $hourly, string $first, int $inpsEmpBp): array
    {
        $out = ['absences' => [], 'overtime' => [], 'items' => [], 'warnings' => []];
        $period = static fn(string $date) => $date < $first ? 'Acerto de ' . substr($date, 5, 2) . '/' . substr($date, 0, 4) : null;
        $complementItem = $db->one("SELECT * FROM payroll_items WHERE code = 'CBAI'");
        foreach ($db->all('SELECT * FROM employee_absences WHERE line_id = ? ORDER BY date_from, id', [$lineId]) as $a) {
            $k = self::ABSENCE_KINDS[$a['kind']] ?? ['label' => $a['kind'], 'pay' => 'paga'];
            $total = (int) $a['total_minutes'];
            $days = (int) $a['workdays'];
            $perDay = $days > 0 ? intdiv($total, $days) : $total;
            $paidDays = 0;
            $complementDays = 0;
            $deducted = 0;
            switch ($k['pay']) {
                case 'desconta':
                    // v0.22: trocada por dias de férias a pedido do trabalhador (art. 191.º): não desconta
                    $deducted = (int) ($a['leave_swap'] ?? 0) ? 0 : $total;
                    break;
                case 'doenca':
                    if ($a['minutes'] !== null) {
                        break; // consulta ou tratamento em parte do dia: justificada, sem desconto
                    }
                    [$paidDays, $complementDays] = self::sickDays($db, $a);
                    $deducted = max(0, $days - $paidDays) * $perDay;
                    if (!(int) $a['certificate']) {
                        $out['warnings'][] = 'Baixa de ' . date('d/m', strtotime($a['date_from'])) . ' sem atestado ou declaração: sem os dias pagos pela empresa (art. 211.º).';
                    }
                    break;
                case 'licenca':
                    $deducted = $total;
                    $complementDays = $days;
                    break;
            }
            $amount = intdiv($deducted * $hourly * 2 + 60, 120);
            $complement = 0;
            if ($complementDays > 0 && $a['inps_subsidy_cents'] !== null && $complementItem) {
                // complemento = líquido que receberia nesses dias − subsídio do INPS indicado (art. 211.º; 212.º na maternidade)
                $gross = intdiv(min($complementDays, max(0, $days - $paidDays)) * $perDay * $hourly * 2 + 60, 120);
                $net = $gross - intdiv($gross * $inpsEmpBp + 5000, 10000);
                $complement = max(0, $net - (int) $a['inps_subsidy_cents']);
            } elseif ($complementDays > 0 && $a['inps_subsidy_cents'] === null && $deducted > 0) {
                $out['warnings'][] = 'Indique o subsídio do INPS da ausência de ' . date('d/m', strtotime($a['date_from'])) . ' para calcular o complemento a pagar pela empresa.';
            }
            $out['absences'][] = ['id' => (int) $a['id'], 'kind' => $a['kind'], 'label' => $k['label'], 'from' => $a['date_from'], 'to' => $a['date_to'],
                'workdays' => $days, 'minutes' => $total, 'deducted_minutes' => $deducted, 'paid_days' => $paidDays, 'amount_cents' => $amount,
                'complement_cents' => $complement, 'period' => $period($a['date_from'])];
            if ($complement > 0) {
                $out['items'][] = ['item_id' => (int) $complementItem['id'], 'name' => $complementItem['name'] . ($period($a['date_from']) ? ' · ' . mb_strtolower($period($a['date_from'])) : ''),
                    'amount_cents' => $complement, 'inps' => (int) $complementItem['inps'], 'irps' => (int) $complementItem['irps'], 'irps_separate' => (int) $complementItem['irps_separate'],
                    'source' => 'complemento', 'minutes' => null, 'hourly_cents' => null, 'uplift_bp' => null];
            }
        }
        // horas extra agrupadas por tipo de dia, nocturno e mês (acerto)
        $hext = $db->one("SELECT * FROM payroll_items WHERE code = 'HEXT'");
        $groups = [];
        foreach ($db->all('SELECT * FROM employee_overtime WHERE line_id = ? ORDER BY date, id', [$lineId]) as $o) {
            $out['overtime'][] = ['id' => (int) $o['id'], 'date' => $o['date'], 'minutes' => (int) $o['minutes'], 'night' => (int) $o['night'], 'day_type' => $o['day_type'], 'period' => $period($o['date'])];
            $key = $o['day_type'] . '|' . $o['night'] . '|' . ($period($o['date']) ?? '');
            $groups[$key] = ($groups[$key] ?? 0) + (int) $o['minutes'];
        }
        $missing = false;
        foreach ($groups as $key => $minutes) {
            [$type, $night, $per] = explode('|', $key);
            $base = $type === 'util' ? ($labour['overtime_bp'] ?? null) : ($labour['overtime_rest_bp'] ?? null);
            if ($base === null || ($night && ($labour['night_bp'] ?? null) === null)) {
                $missing = true;
                continue;
            }
            // descanso/feriado e extra não se somam: vale o maior (art. 209.º); o nocturno soma-se
            $uplift = $type === 'util' ? (int) $base : max((int) $base, (int) ($labour['overtime_bp'] ?? 0));
            $uplift += $night ? (int) $labour['night_bp'] : 0;
            $amount = intdiv($minutes * $hourly * (10000 + $uplift) * 2 + 600000, 1200000);
            $name = ['util' => 'Horas extra em dia útil', 'descanso' => 'Trabalho em dia de descanso', 'feriado' => 'Trabalho em feriado'][$type] ?? 'Horas extra';
            $out['items'][] = ['item_id' => $hext ? (int) $hext['id'] : null, 'name' => $name . ($night ? ', nocturno' : '') . ($per ? ' · ' . mb_strtolower($per) : ''),
                'amount_cents' => $amount, 'inps' => (int) ($hext['inps'] ?? 1), 'irps' => (int) ($hext['irps'] ?? 1), 'irps_separate' => (int) ($hext['irps_separate'] ?? 0),
                'source' => 'horas_extra', 'minutes' => $minutes, 'hourly_cents' => $hourly, 'uplift_bp' => $uplift];
        }
        if ($missing) {
            $out['warnings'][] = 'Há horas extra registadas sem acréscimo definido: preencha os acréscimos em Empresa e cópias → Parâmetros fiscais e carregue em "Atualizar taxas". Essas horas ainda não entraram.';
        }
        foreach (self::LEGAL_MIN as $key => $min) {
            if ($groups && isset($labour[$key]) && $labour[$key] !== null && (int) $labour[$key] < $min) {
                $out['warnings'][] = 'O acréscimo "' . FiscalParams::DEFS[$key][0] . '" está abaixo do mínimo legal.';
            }
        }
        return $out;
    }

    /**
     * Doença (art. 211.º): dias desta ausência pagos pela empresa (3 primeiros dias de cada baixa, até 15 por ano, só com
     * atestado ou declaração) e dias dentro dos primeiros 90 da baixa (com complemento). Registos seguidos (um mês e o
     * seguinte) contam como a mesma baixa.
     * @return array{0:int,1:int}
     */
    public static function sickDays(Db $db, array $a): array
    {
        $year = substr($a['date_from'], 0, 4);
        $all = $db->all("SELECT * FROM employee_absences WHERE employee_id = ? AND kind = 'doenca' AND minutes IS NULL AND date_from <= ? AND date_from >= ? ORDER BY date_from, id",
            [(int) $a['employee_id'], $a['date_from'], ((int) $year - 1) . '-01-01']);
        $usedYear = 0;
        $leaveStart = null;
        $leaveCert = 0;
        $leavePaid = 0;
        $prevEnd = null;
        foreach ($all as $x) {
            $continues = $prevEnd !== null && $x['date_from'] === date('Y-m-d', strtotime($prevEnd . ' +1 day'));
            if (!$continues) {
                $leaveStart = $x['date_from'];
                $leaveCert = (int) $x['certificate'];
                $leavePaid = 0;
            } elseif ((int) $x['certificate']) {
                $leaveCert = 1;
            }
            $paid = 0;
            if ($leaveCert && substr($x['date_from'], 0, 4) === $year) {
                $paid = min((int) $x['workdays'], self::SICK_PAID_DAYS - $leavePaid, self::SICK_PAID_YEAR - $usedYear);
                $paid = max(0, $paid);
            }
            if ((int) $x['id'] === (int) $a['id']) {
                // dias desta parte dentro dos primeiros 90 dias (de calendário) da baixa
                $limit = date('Y-m-d', strtotime($leaveStart . ' +' . (self::SICK_COMPLEMENT_DAYS - 1) . ' days'));
                $within = 0;
                if ($x['date_from'] <= $limit) {
                    $within = Holidays::workdays($db, $x['date_from'], min($x['date_to'], $limit), (string) $x['created_at'])['days'];
                }
                return [$paid, (int) $x['certificate'] || $leaveCert ? max(0, $within - $paid) : 0];
            }
            $leavePaid += $paid;
            if (substr($x['date_from'], 0, 4) === $year) {
                $usedYear += $paid;
            }
            $prevEnd = $x['date_to'];
        }
        return [0, 0];
    }

    // ------------------------------------------------------------------ avisos

    /** Avisos dos registos de um trabalhador à volta de uma data (para mostrar logo ao gravar). */
    public static function recordWarnings(Db $db, int $employeeId, string $date): array
    {
        return self::yearWarnings($db, (int) substr($date, 0, 4), $employeeId);
    }

    /**
     * Avisos legais de um ano: horas extra acima de 2 h num dia ou 160 h no ano (art. 161.º), ausências acima do limite do
     * tipo, faltas injustificadas a chegar a 10 seguidas ou 20 interpoladas em 12 meses (justa causa), amamentação acima de
     * 2 h por dia. Não bloqueiam.
     * @return list<array{employee_id:int,name:string,text:string}>
     */
    public static function yearWarnings(Db $db, int $year, ?int $employeeId = null, ?string $until = null, ?string $since = null): array
    {
        $out = [];
        $until ??= "{$year}-12-31";
        $since ??= "{$year}-01-01"; // avisos de um dia só a partir desta data (o processamento de um mês só mostra os desse mês)
        $args = [(string) $year, $until];
        $emp = '';
        if ($employeeId) {
            $emp = ' AND x.employee_id = ?';
            $args[] = $employeeId;
        }
        $names = array_column($db->all('SELECT id, name FROM employees'), 'name', 'id');
        $add = static function (int $id, string $text) use (&$out, $names) {
            $out[] = ['employee_id' => $id, 'name' => (string) ($names[$id] ?? ''), 'text' => $text];
        };
        foreach ($db->all("SELECT x.employee_id, x.date, SUM(x.minutes) AS m FROM employee_overtime x WHERE substr(x.date, 1, 4) = ? AND x.date <= ?{$emp} GROUP BY x.employee_id, x.date HAVING m > " . self::OVERTIME_DAY_MAX, $args) as $r) {
            if ($r['date'] < $since) {
                continue;
            }
            $add((int) $r['employee_id'], 'Horas extra acima de 2 h a ' . date('d/m/Y', strtotime($r['date'])) . ' (' . self::hm((int) $r['m']) . '; art. 161.º).');
        }
        foreach ($db->all("SELECT x.employee_id, SUM(x.minutes) AS m FROM employee_overtime x WHERE substr(x.date, 1, 4) = ? AND x.date <= ?{$emp} GROUP BY x.employee_id HAVING m > " . self::OVERTIME_YEAR_MAX, $args) as $r) {
            $add((int) $r['employee_id'], "Horas extra acima de 160 h em {$year} (" . self::hm((int) $r['m']) . '; art. 161.º: até 300 h só com acordo escrito).');
        }
        $abs = $db->all("SELECT x.* FROM employee_absences x WHERE substr(x.date_from, 1, 4) = ? AND x.date_from <= ?{$emp} ORDER BY x.employee_id, x.date_from, x.id", $args);
        $yearUse = [];
        $prev = [];
        foreach ($abs as $a) {
            $k = self::ABSENCE_KINDS[$a['kind']] ?? null;
            $eid = (int) $a['employee_id'];
            if ($a['kind'] === 'amamentacao' && (int) $a['total_minutes'] > 120 && $a['date_from'] >= $since) {
                $add($eid, 'Dispensa para amamentação acima de 2 h a ' . date('d/m/Y', strtotime($a['date_from'])) . ' (art. 274.º).');
            }
            if (!$k || empty($k['limit'])) {
                continue;
            }
            $amount = ($k['unit'] ?? 'uteis') === 'corridos'
                ? (int) round((strtotime($a['date_to'] . ' 12:00') - strtotime($a['date_from'] . ' 12:00')) / 86400) + 1
                : (int) $a['workdays'];
            if (($k['scope'] ?? 'registo') === 'ano') {
                $yearUse[$eid][$a['kind']] = ($yearUse[$eid][$a['kind']] ?? 0) + $amount;
                if ($yearUse[$eid][$a['kind']] > $k['limit'] && ($yearUse[$eid][$a['kind']] - $amount) <= $k['limit']) {
                    $add($eid, "{$k['label']}: mais de {$k['limit']} dias em {$year} ({$k['article']}).");
                }
                continue;
            }
            // o mesmo acontecimento dividido por mês (registos seguidos do mesmo tipo) conta junto
            $p = $prev[$eid][$a['kind']] ?? null;
            $total = $p && $a['date_from'] === date('Y-m-d', strtotime($p['to'] . ' +1 day')) ? $p['total'] + $amount : $amount;
            $prev[$eid][$a['kind']] = ['to' => $a['date_to'], 'total' => $total];
            if ($total > $k['limit'] && $a['date_from'] >= $since) {
                $unit = ($k['unit'] ?? 'uteis') === 'corridos' ? 'dias' : 'dias de trabalho';
                $add($eid, "{$k['label']} a " . date('d/m/Y', strtotime($a['date_from'])) . ": {$total} {$unit}, acima do limite de {$k['limit']} ({$k['article']}).");
            }
        }
        // faltas injustificadas nos 12 meses até $until: 10 seguidas ou 20 interpoladas (justa causa de despedimento)
        $since = date('Y-m-d', strtotime($until . ' -12 months +1 day'));
        $uArgs = [$since, $until];
        if ($employeeId) {
            $uArgs[] = $employeeId;
        }
        $byEmp = [];
        foreach ($db->all("SELECT x.* FROM employee_absences x WHERE x.kind = 'injustificada' AND x.minutes IS NULL AND x.date_to >= ? AND x.date_from <= ?{$emp} ORDER BY x.date_from", $uArgs) as $a) {
            $byEmp[(int) $a['employee_id']][] = $a;
        }
        foreach ($byEmp as $eid => $list) {
            $days = array_sum(array_map('intval', array_column($list, 'workdays')));
            $run = 0;
            $best = 0;
            $prevTo = null;
            foreach ($list as $a) {
                $run = $prevTo !== null && self::nextWorkdayAfter($db, $prevTo) === $a['date_from'] ? $run + (int) $a['workdays'] : (int) $a['workdays'];
                $best = max($best, $run);
                $prevTo = $a['date_to'];
            }
            if ($best >= 10) {
                $add($eid, "{$best} faltas injustificadas seguidas: pode ser justa causa de despedimento. Confirme com o jurista antes de agir.");
            } elseif ($days >= 20) {
                $add($eid, "{$days} faltas injustificadas em 12 meses: pode ser justa causa de despedimento. Confirme com o jurista antes de agir.");
            } elseif ($best >= 8 || $days >= 16) {
                $add($eid, "{$days} faltas injustificadas em 12 meses (" . ($best >= 8 ? "{$best} seguidas" : 'interpoladas') . '): perto do limite de justa causa (10 seguidas ou 20 interpoladas).');
            }
        }
        return $out;
    }

    /** Primeiro dia de trabalho da empresa depois de uma data (para juntar faltas seguidas com um fim de semana no meio). */
    private static function nextWorkdayAfter(Db $db, string $date): string
    {
        $t = strtotime($date . ' 12:00');
        for ($i = 0; $i < 30; $i++) {
            $t += 86400;
            $d = date('Y-m-d', $t);
            if (Holidays::workdays($db, $d, $d)['days']) {
                return $d;
            }
        }
        return date('Y-m-d', $t);
    }

    // ------------------------------------------------------------------ feriados alterados

    /**
     * Registos em aberto (sem processamento ou num rascunho) que incluem alguma das datas, ou posteriores a $since (mudança
     * do calendário de trabalho): o utilizador decide se os recalcula. Os lançados nunca mudam.
     */
    public static function affected(Db $db, array $dates, ?string $since = null): array
    {
        if (!$dates && $since === null) {
            return [];
        }
        $open = "(x.line_id IS NULL OR EXISTS (SELECT 1 FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id WHERE l.id = x.line_id AND r.status = 'rascunho'))";
        $out = [];
        $conds = [];
        $args = [];
        foreach ($dates as $d) {
            $conds[] = '(? BETWEEN x.date_from AND x.date_to)';
            $args[] = $d;
        }
        if ($since !== null) {
            $conds[] = 'x.date_to >= ?';
            $args[] = $since;
        }
        foreach ($db->all('SELECT x.id, x.employee_id, x.kind, x.date_from, x.date_to, x.workdays, e.name FROM employee_absences x JOIN employees e ON e.id = x.employee_id
            WHERE x.minutes IS NULL AND ' . $open . ' AND (' . implode(' OR ', $conds) . ') ORDER BY x.date_from', $args) as $a) {
            $now = Holidays::workdays($db, $a['date_from'], $a['date_to'])['days'];
            if ($now !== (int) $a['workdays']) {
                $out[] = ['type' => 'absence', 'id' => (int) $a['id'], 'name' => $a['name'], 'label' => self::ABSENCE_KINDS[$a['kind']]['label'] ?? $a['kind'],
                    'date' => $a['date_from'], 'to' => $a['date_to'], 'was' => (int) $a['workdays'], 'now' => $now];
            }
        }
        $oConds = [];
        $oArgs = [];
        foreach ($dates as $d) {
            $oConds[] = 'x.date = ?';
            $oArgs[] = $d;
        }
        if ($since !== null) {
            $oConds[] = 'x.date >= ?';
            $oArgs[] = $since;
        }
        foreach ($db->all('SELECT x.id, x.date, x.day_type, e.name FROM employee_overtime x JOIN employees e ON e.id = x.employee_id WHERE ' . $open . ' AND (' . implode(' OR ', $oConds) . ') ORDER BY x.date', $oArgs) as $o) {
            $now = Holidays::dayType($db, $o['date']);
            if ($now !== $o['day_type']) {
                $out[] = ['type' => 'overtime', 'id' => (int) $o['id'], 'name' => $o['name'], 'label' => 'Horas extra', 'date' => $o['date'], 'to' => $o['date'], 'was' => $o['day_type'], 'now' => $now];
            }
        }
        return $out;
    }

    /** Recalcula os registos em aberto indicados com o calendário atual (só quando o utilizador pede). */
    public static function recalculate(Db $db, array $refs): array
    {
        $lines = [];
        $n = 0;
        $db->transaction(static function () use ($db, $refs, &$lines, &$n) {
            foreach ($refs as $ref) {
                $type = (string) ($ref['type'] ?? '');
                $id = (int) ($ref['id'] ?? 0);
                $table = $type === 'overtime' ? 'employee_overtime' : 'employee_absences';
                $r = self::editable($db, $table, $id);
                if ($type === 'overtime') {
                    $db->run('UPDATE employee_overtime SET day_type = ? WHERE id = ?', [Holidays::dayType($db, $r['date']), $id]);
                } elseif ($r['minutes'] === null) {
                    $e = $db->one('SELECT * FROM employees WHERE id = ?', [(int) $r['employee_id']]);
                    $wd = Holidays::workdays($db, $r['date_from'], $r['date_to']);
                    $db->run('UPDATE employee_absences SET workdays = ?, excluded = ?, total_minutes = ? WHERE id = ?', [$wd['days'],
                        $wd['excluded'] ? json_encode($wd['excluded'], JSON_UNESCAPED_UNICODE) : null,
                        $wd['days'] * self::dayMinutes($db, $e, self::labourParams($db, $r['date_from']), $r['date_from']), $id]);
                }
                if ($r['line_id']) {
                    $lines[] = (int) $r['line_id'];
                }
                $n++;
            }
            foreach (array_unique($lines) as $lid) {
                self::syncLine($db, $lid);
            }
            $db->audit('calendario.recalculo', ['registos' => $n]);
        });
        return ['recalculated' => $n];
    }
}
