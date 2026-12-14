<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Feriados e dias de trabalho (v0.20, Pessoal fase B1). Há dois calendários:
 *
 * - **Oficial** (tabela holidays): feriados nacionais e municipais. Serve para os prazos legais (salários, INPS, IRPS),
 *   que não dependem do horário da empresa. O Código Laboral não fixa os feriados (art. 208.º, n.º 2: "feriados fixados
 *   por lei"): a lista sugerida (resources/feriados/cv.json) só é gravada quando o utilizador a confirma.
 * - **Da empresa** (work_calendar + holiday_work): dias da semana em que a empresa trabalha, por versões com data de
 *   início, e os feriados em que trabalha. Serve para contar dias de trabalho nas faltas (e, na fase B2, nas férias).
 *
 * Histórico: nada se apaga. Retirar um feriado marca removed_at; mudar a data cria um registo novo que aponta para o
 * antigo (replaces_id). As consultas aceitam uma data de referência ($at): respondem com os feriados que estavam em vigor
 * nesse momento, para refazer um cálculo antigo tal como foi feito. Quem usa o calendário guarda o resultado (a falta
 * guarda os dias contados; o processamento guarda os prazos no lançamento), por isso uma alteração posterior não muda
 * o que já foi calculado. Os registos em aberto afetados por uma alteração são devolvidos para o utilizador decidir
 * se os recalcula (Attendance::recalculate).
 */
final class Holidays
{
    /** Dias de trabalho por omissão (segunda a sexta). */
    public const DEFAULT_WEEKDAYS = [1, 2, 3, 4, 5];

    public const WEEKDAY_NAMES = [1 => 'segunda', 2 => 'terça', 3 => 'quarta', 4 => 'quinta', 5 => 'sexta', 6 => 'sábado', 7 => 'domingo'];

    /** Pasta da lista sugerida (os testes podem apontar para outra). */
    public static ?string $listFile = null;

    /** Domingo de Páscoa (calendário gregoriano, algoritmo de Meeus/Jones/Butcher). */
    public static function easter(int $year): string
    {
        $a = $year % 19;
        $b = intdiv($year, 100);
        $c = $year % 100;
        $d = intdiv($b, 4);
        $e = $b % 4;
        $f = intdiv($b + 8, 25);
        $g = intdiv($b - $f + 1, 3);
        $h = (19 * $a + $b - $d - $g + 15) % 30;
        $i = intdiv($c, 4);
        $k = $c % 4;
        $l = (32 + 2 * $e + 2 * $i - $h - $k) % 7;
        $m = intdiv($a + 11 * $h + 22 * $l, 451);
        $month = intdiv($h + $l - 7 * $m + 114, 31);
        $day = (($h + $l - 7 * $m + 114) % 31) + 1;
        return sprintf('%04d-%02d-%02d', $year, $month, $day);
    }

    /** Lista sugerida (fonte e feriados do ficheiro publicado). */
    private static function list(): array
    {
        $p = json_decode((string) @file_get_contents(self::$listFile ?? IDEIA_ROOT . '/resources/feriados/cv.json'), true);
        return is_array($p) ? $p : ['titulo' => '', 'fonte' => '', 'fixos' => [], 'moveis' => []];
    }

    /**
     * Feriados nacionais sugeridos para um ano (fixos e móveis, com a Páscoa calculada).
     * @return list<array{date:string,name:string,note:?string}>
     */
    public static function suggested(int $year): array
    {
        $p = self::list();
        $out = [];
        foreach ($p['fixos'] ?? [] as $f) {
            if (preg_match('/^\d{2}-\d{2}$/', (string) ($f['dia'] ?? '')) && checkdate((int) substr($f['dia'], 0, 2), (int) substr($f['dia'], 3, 2), $year)) {
                $out[] = ['date' => "{$year}-{$f['dia']}", 'name' => (string) $f['nome'], 'note' => $f['nota'] ?? null];
            }
        }
        $easter = strtotime(self::easter($year) . ' 12:00');
        foreach ($p['moveis'] ?? [] as $f) {
            $out[] = ['date' => date('Y-m-d', $easter + (int) $f['pascoa'] * 86400), 'name' => (string) $f['nome'], 'note' => $f['nota'] ?? null];
        }
        usort($out, static fn($a, $b) => strcmp($a['date'], $b['date']));
        return $out;
    }

    /** Condição SQL "em vigor no momento $at" (criado até $at e não removido até $at). */
    private static function activeAt(?string $at): array
    {
        if ($at === null) {
            return ['removed_at IS NULL', []];
        }
        return ['created_at <= ? AND (removed_at IS NULL OR removed_at > ?)', [$at, $at]];
    }

    /**
     * Feriados oficiais entre duas datas, como estavam no momento $at (agora, se null): [data => nome].
     * @return array<string,string>
     */
    public static function between(Db $db, string $from, string $to, ?string $at = null): array
    {
        [$cond, $args] = self::activeAt($at);
        $out = [];
        foreach ($db->all("SELECT date, name FROM holidays WHERE date BETWEEN ? AND ? AND $cond ORDER BY date, id", [$from, $to, ...$args]) as $h) {
            $out[$h['date']] ??= $h['name'];
        }
        return $out;
    }

    /** Há feriados gravados (em vigor) nesse ano? Sem nenhum, os prazos usam a regra antiga (só o 15 de agosto). */
    public static function yearHasHolidays(Db $db, int $year, ?string $at = null): bool
    {
        return (bool) self::between($db, "{$year}-01-01", "{$year}-12-31", $at);
    }

    /** Dia útil para prazos legais (calendário oficial, independente do horário da empresa). */
    public static function isLegalWorkday(Db $db, string $date, ?string $at = null): bool
    {
        if ((int) date('N', strtotime($date . ' 12:00')) >= 6) {
            return false;
        }
        $year = (int) substr($date, 0, 4);
        if (!self::yearHasHolidays($db, $year, $at)) {
            return substr($date, 5) !== '08-15'; // sem feriados gravados: a regra das versões anteriores
        }
        return !self::between($db, $date, $date, $at);
    }

    // ------------------------------------------------------------------ calendário de trabalho da empresa

    /** Dias da semana em que a empresa trabalha numa data (1 = segunda … 7 = domingo). */
    public static function weekdays(Db $db, string $date, ?string $at = null): array
    {
        $args = [$date];
        $cond = '';
        if ($at !== null) {
            $cond = ' AND created_at <= ?';
            $args[] = $at;
        }
        $v = $db->value("SELECT weekdays FROM work_calendar WHERE valid_from <= ?{$cond} ORDER BY valid_from DESC LIMIT 1", $args);
        if (!$v) {
            return self::DEFAULT_WEEKDAYS;
        }
        return array_values(array_filter(array_map('intval', explode(',', (string) $v)), static fn($d) => $d >= 1 && $d <= 7));
    }

    /** Feriados em que a empresa trabalha (entre duas datas), como estavam no momento $at. */
    private static function holidayWorkDays(Db $db, string $from, string $to, ?string $at): array
    {
        [$cond, $args] = self::activeAt($at);
        return array_flip(array_column($db->all("SELECT date FROM holiday_work WHERE date BETWEEN ? AND ? AND $cond", [$from, $to, ...$args]), 'date'));
    }

    /**
     * Tipo de um dia para a empresa: feriado (oficial, mesmo que a empresa trabalhe nele: o acréscimo de feriado mantém-se),
     * descanso (dia da semana em que a empresa não trabalha) ou util.
     */
    public static function dayType(Db $db, string $date, ?string $at = null): string
    {
        if (self::between($db, $date, $date, $at)) {
            return 'feriado';
        }
        return in_array((int) date('N', strtotime($date . ' 12:00')), self::weekdays($db, $date, $at), true) ? 'util' : 'descanso';
    }

    /**
     * Dias de trabalho da empresa entre duas datas (inclusive), como o calendário estava no momento $at: os dias da semana
     * de trabalho, sem os feriados oficiais (exceto aqueles em que a empresa trabalha).
     * @return array{days:int, dates:list<string>, excluded:list<array{date:string,reason:string}>}
     */
    public static function workdays(Db $db, string $from, string $to, ?string $at = null): array
    {
        $hol = self::between($db, $from, $to, $at);
        $works = self::holidayWorkDays($db, $from, $to, $at);
        $dates = [];
        $excluded = [];
        $t = strtotime($from . ' 12:00');
        $end = strtotime($to . ' 12:00');
        $week = null;
        $weekFrom = null;
        for ($i = 0; $t <= $end && $i < 1000; $t += 86400, $i++) {
            $d = date('Y-m-d', $t);
            $week = self::weekdays($db, $d, $at); // a versão do calendário pode mudar a meio do intervalo
            if (isset($hol[$d]) && !isset($works[$d])) {
                $excluded[] = ['date' => $d, 'reason' => 'Feriado: ' . $hol[$d]];
            } elseif (!in_array((int) date('N', $t), $week, true)) {
                $excluded[] = ['date' => $d, 'reason' => 'Descanso (' . self::WEEKDAY_NAMES[(int) date('N', $t)] . ')'];
            } else {
                $dates[] = $d;
            }
        }
        return ['days' => count($dates), 'dates' => $dates, 'excluded' => $excluded];
    }

    // ------------------------------------------------------------------ ecrã e alterações

    /** Tudo o que o ecrã "Feriados e calendário" mostra para um ano. */
    public static function overview(Db $db, int $year): array
    {
        $rows = $db->all('SELECT * FROM holidays WHERE substr(date, 1, 4) = ? ORDER BY date, id', [(string) $year]);
        $active = array_values(array_filter($rows, static fn($h) => $h['removed_at'] === null));
        $works = self::holidayWorkDays($db, "{$year}-01-01", "{$year}-12-31", null);
        foreach ($active as &$h) {
            $h['company_works'] = isset($works[$h['date']]);
            $h['weekday'] = self::WEEKDAY_NAMES[(int) date('N', strtotime($h['date'] . ' 12:00'))];
        }
        unset($h);
        $have = array_flip(array_column($active, 'date'));
        $list = self::list();
        $missing = array_values(array_filter(self::suggested($year), static fn($s) => !isset($have[$s['date']])));
        return [
            'year' => $year, 'holidays' => $active,
            'history' => array_values(array_filter($rows, static fn($h) => $h['removed_at'] !== null || $h['replaces_id'] !== null)),
            'suggested' => self::suggested($year), 'missing' => $missing, 'source' => (string) ($list['fonte'] ?? ''),
            'weekdays' => self::weekdays($db, date('Y-m-d')),
            'workweek_versions' => array_map(static fn($w) => $w + ['valid_from' => $w['valid_from'] === FiscalParams::ALWAYS ? null : $w['valid_from']],
                $db->all('SELECT * FROM work_calendar ORDER BY valid_from DESC')),
            'legal_rule' => $active ? 'feriados' : 'antiga',
        ];
    }

    private static function checkDate(string $d, string $what = 'Data'): string
    {
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $d, $m)) {
            $d = "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))) {
            throw new UserError("{$what} inválida.");
        }
        return $d;
    }

    /** Hora do registo (igual à de created_at/removed_at, para as consultas por data de referência). */
    private static function now(): string
    {
        return (string) gmdate('Y-m-d H:i:s');
    }

    /**
     * Acrescenta um feriado ou muda um existente (id): mudar a data ou o nome marca o antigo como removido e cria um
     * registo novo que o substitui. Devolve o resumo do ano e os registos em aberto afetados.
     */
    public static function save(Db $db, array $d): array
    {
        $id = !empty($d['id']) ? (int) $d['id'] : null;
        $date = self::checkDate(trim((string) ($d['date'] ?? '')));
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new UserError('Indique o nome do feriado.');
        }
        $scope = (string) (($d['scope'] ?? '') ?: 'nacional');
        if (!in_array($scope, ['nacional', 'municipal'], true)) {
            throw new UserError('Âmbito inválido (nacional ou municipal).');
        }
        $reason = trim((string) ($d['reason'] ?? '')) ?: null;
        $old = $id ? $db->one('SELECT * FROM holidays WHERE id = ? AND removed_at IS NULL', [$id]) : null;
        if ($id && !$old) {
            throw new UserError('Feriado não encontrado (pode já ter sido alterado ou retirado).');
        }
        if ($db->value('SELECT 1 FROM holidays WHERE date = ? AND removed_at IS NULL AND id <> ?', [$date, $id ?? 0])) {
            throw new UserError('Já existe um feriado a ' . date('d/m/Y', strtotime($date)) . '.');
        }
        if ($old && $old['date'] === $date && $old['name'] === $name && $old['scope'] === $scope) {
            return self::result($db, (int) substr($date, 0, 4), []);
        }
        $now = self::now();
        $who = Auth::author();
        $db->transaction(static function () use ($db, $old, $date, $name, $scope, $reason, $now, $who) {
            if ($old) {
                $db->run('UPDATE holidays SET removed_at = ?, removed_by = ?, reason = ? WHERE id = ?', [$now, $who, $reason ?? 'Alterado', $old['id']]);
            }
            $new = $db->insert('holidays', ['date' => $date, 'name' => mb_substr($name, 0, 80), 'scope' => $scope, 'origin' => 'manual',
                'created_at' => $now, 'created_by' => $who, 'replaces_id' => $old['id'] ?? null]);
            $db->audit($old ? 'calendario.feriado_alterado' : 'calendario.feriado', ['id' => $new, 'data' => $date, 'nome' => $name] + ($old ? ['antes' => $old['date'] . ' ' . $old['name'], 'motivo' => $reason] : []));
        });
        $dates = array_unique(array_filter([$date, $old['date'] ?? null]));
        return self::result($db, (int) substr($date, 0, 4), $dates);
    }

    /** Retira um feriado (fica no histórico com o motivo). */
    public static function remove(Db $db, int $id, string $reason = ''): array
    {
        $h = $db->one('SELECT * FROM holidays WHERE id = ? AND removed_at IS NULL', [$id]);
        if (!$h) {
            throw new UserError('Feriado não encontrado (pode já ter sido retirado).');
        }
        $db->run('UPDATE holidays SET removed_at = ?, removed_by = ?, reason = ? WHERE id = ?', [self::now(), Auth::author(), trim($reason) ?: 'Retirado', $id]);
        $db->audit('calendario.feriado_retirado', ['id' => $id, 'data' => $h['date'], 'nome' => $h['name'], 'motivo' => trim($reason) ?: null]);
        return self::result($db, (int) substr($h['date'], 0, 4), [$h['date']]);
    }

    /** Grava os feriados sugeridos que faltam num ano (só quando o utilizador carrega no botão). */
    public static function fill(Db $db, int $year): array
    {
        if ($year < 2000 || $year > 2100) {
            throw new UserError('Ano inválido.');
        }
        $missing = self::overview($db, $year)['missing'];
        $now = self::now();
        $who = Auth::author();
        $db->transaction(static function () use ($db, $missing, $now, $who, $year) {
            foreach ($missing as $s) {
                $db->insert('holidays', ['date' => $s['date'], 'name' => $s['name'], 'scope' => 'nacional', 'origin' => 'sugerido', 'created_at' => $now, 'created_by' => $who]);
            }
            $db->audit('calendario.feriados_preenchidos', ['ano' => $year, 'feriados' => count($missing)]);
        });
        return self::result($db, $year, array_column($missing, 'date'));
    }

    /** Marca ou desmarca "a empresa trabalha neste feriado" (muda os dias de trabalho, não o acréscimo de feriado). */
    public static function setHolidayWork(Db $db, string $date, bool $works): array
    {
        $date = self::checkDate($date);
        if (!self::between($db, $date, $date)) {
            throw new UserError('Esse dia não é feriado.');
        }
        $cur = $db->one('SELECT * FROM holiday_work WHERE date = ? AND removed_at IS NULL', [$date]);
        if ($works && !$cur) {
            $db->insert('holiday_work', ['date' => $date, 'created_at' => self::now(), 'created_by' => Auth::author()]);
        } elseif (!$works && $cur) {
            $db->run('UPDATE holiday_work SET removed_at = ?, removed_by = ? WHERE id = ?', [self::now(), Auth::author(), $cur['id']]);
        }
        $db->audit('calendario.trabalho_feriado', ['data' => $date, 'trabalha' => $works]);
        return self::result($db, (int) substr($date, 0, 4), [$date]);
    }

    /**
     * Dias da semana em que a empresa trabalha, a partir de uma data (sem data: desde sempre, ou corrige a versão em vigor).
     * Uma versão nova não muda faltas já contadas.
     */
    public static function saveWorkweek(Db $db, mixed $weekdays, string $from = ''): array
    {
        $list = is_array($weekdays) ? $weekdays : preg_split('/[,\s]+/', (string) $weekdays, -1, PREG_SPLIT_NO_EMPTY);
        $days = array_values(array_unique(array_map('intval', (array) $list)));
        sort($days);
        if (!$days) {
            throw new UserError('Escolha pelo menos um dia da semana de trabalho.');
        }
        if (array_filter($days, static fn($x) => $x < 1 || $x > 7)) {
            throw new UserError('Dia da semana inválido: use 1 (segunda-feira) a 7 (domingo).');
        }
        $from = trim($from) === '' ? FiscalParams::ALWAYS : self::checkDate(trim($from), 'Data de início');
        $db->run('INSERT INTO work_calendar (valid_from, weekdays, created_at, created_by) VALUES (?, ?, ?, ?)
            ON CONFLICT(valid_from) DO UPDATE SET weekdays = excluded.weekdays, created_at = excluded.created_at, created_by = excluded.created_by',
            [$from, implode(',', $days), self::now(), Auth::author()]);
        $db->audit('calendario.semana', ['desde' => $from === FiscalParams::ALWAYS ? null : $from, 'dias' => implode(',', $days)]);
        $year = $from === FiscalParams::ALWAYS ? (int) date('Y') : (int) substr($from, 0, 4);
        return self::result($db, $year, [], $from === FiscalParams::ALWAYS ? null : $from);
    }

    /** Resumo do ano e os registos em aberto que a alteração afeta (para o utilizador decidir recalcular). */
    private static function result(Db $db, int $year, array $dates, ?string $since = null): array
    {
        return self::overview($db, $year) + ['affected' => Attendance::affected($db, $dates, $since)];
    }
}
