<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Pessoal — processamento salarial.
 *
 * - Fichas dos trabalhadores: vencimento base, abonos fixos (por tipo), modo de retenção de IRPS (tabela ou taxa fixa), NIF e n.º de INPS.
 * - Tipos de abono com a incidência de INPS e de IRPS e a retenção autónoma (subsídios de férias e de Natal, prémios).
 * - Processamento mensal: uma linha por trabalhador ativo; ilíquido = base + abonos − faltas;
 *   INPS do trabalhador e da entidade pelas taxas dos Parâmetros fiscais (obrigatórias, sem valores sugeridos) sobre a base de INPS;
 *   IRPS pela tabela de retenção (fórmula taxa × R − parcela a abater, copiada para o processamento), pela taxa fixa da ficha
 *   ou indicado à mão no mês. Os abonos com retenção autónoma são retidos à parte, pela mesma tabela.
 * - Lançamento (diário SAL): débito 632 (ilíquido) e 635 (INPS entidade); crédito 245 (INPS), 242 (IRPS),
 *   238 (outros descontos) e 231 (líquido a pagar). Pagamento: débito 231, crédito caixa/banco.
 * - Obrigações do dia 15 (INPS e IRPS do mês, a entregar até ao dia 15 do mês seguinte): débito 245 ou 242, crédito caixa/banco.
 * - Avisos: vencimento abaixo do salário mínimo, NIF ou n.º de INPS em falta.
 * - Recibo de vencimento, mapa INPS/IRPS e folha de remunerações (FOS) de apoio.
 */
final class Payroll
{
    /** Tipos de abono criados em cada empresa: [código, nome, INPS, IRPS, retenção autónoma]. Incidência a confirmar com o contabilista. */
    public const DEFAULT_ITEMS = [
        ['ALIM', 'Subsídio de alimentação', 1, 1, 0],
        ['TRAN', 'Subsídio de transporte', 1, 1, 0],
        ['HEXT', 'Horas extra', 1, 1, 0],
        ['PREM', 'Prémio de produtividade', 1, 1, 1],
        ['FER', 'Subsídio de férias', 1, 1, 1],
        ['NAT', 'Subsídio de Natal', 1, 1, 1],
        ['OUTR', 'Outros abonos', 1, 1, 0],
        // v18: abonos com mínimo legal (Código Laboral)
        ['ISEN', 'Isenção de horário', 1, 1, 0],
        ['NOCT', 'Subsídio nocturno', 1, 1, 0],
        ['TURN', 'Subsídio de turno', 1, 1, 0],
        // v20: complemento da empresa nas baixas e na maternidade (arts. 211.º e 212.º); incidência a confirmar
        ['CBAI', 'Complemento de baixa (art. 211.º)', 1, 1, 0],
        // v21: férias vencidas e proporcionais pagas na saída (art. 62.º); incidência a confirmar
        ['FERC', 'Férias pagas na cessação (art. 62.º)', 1, 1, 0],
    ];

    /**
     * v18: marcas dos tipos de abono criados pela aplicação. prorate 0 = não proporcional aos dias na admissão e saída
     * (valores do mês: horas extra, prémios, subsídios de férias e de Natal); min_base_bp = mínimo legal em % da base.
     */
    public const ITEM_DEFAULTS = [
        'HEXT' => ['prorate' => 0, 'hourly' => 0], 'PREM' => ['prorate' => 0, 'hourly' => 0], 'FER' => ['prorate' => 0, 'hourly' => 0], 'NAT' => ['prorate' => 0, 'hourly' => 0],
        'ISEN' => ['min_base_bp' => 2000], 'NOCT' => ['min_base_bp' => 2500], 'CBAI' => ['prorate' => 0, 'hourly' => 0],
        'FERC' => ['prorate' => 0, 'hourly' => 0],
    ];

    /** v25: linha da DPR dos abonos criados pela aplicação com retenção autónoma. */
    public const ITEM_DPR = ['NAT' => '13', 'PREM' => '14', 'FER' => '15'];

    /** Artigo do Código Laboral de cada mínimo legal, para os avisos. */
    public const ITEM_MIN_ARTICLE = ['ISEN' => 'art. 158.º', 'NOCT' => 'art. 169.º'];

    /** Tipos de desconto permitidos (art. 203.º do Código Laboral). Os três primeiros contam para o limite de 1/3 da base. */
    public const DEDUCTION_KINDS = [
        'judicial' => 'Penhora ou desconto por decisão judicial',
        'indemnizacao' => 'Indemnização devida à empresa (decisão judicial)',
        'multa' => 'Multa disciplinar',
        'servico' => 'Refeição, habitação ou serviço pedido pelo trabalhador',
        'adiantamento' => 'Adiantamento por conta do salário',
        // v25: retenções a favor de terceiros que a DPR declara na coluna "Outras retenções"
        'sindicato' => 'Quota sindical',
        'seguro' => 'Seguro pago pelo trabalhador',
        'outro' => 'Outro desconto autorizado pelo trabalhador',
    ];

    /** v25: descontos que entram na coluna "outros" do anexo de salários da DPR (retenções entregues a terceiros). */
    public const DPR_OTHER_DEDUCTIONS = ['judicial', 'sindicato', 'seguro'];

    /** v25: tipologias da categoria A na DPR. */
    public const DPR_TYPES = [
        'A.1' => 'Trabalhador dependente',
        'A.2' => 'Pensionista',
        'A.3' => 'Trabalhador isento',
        'A.4' => 'Não residente',
        'A.5' => 'Retenções especiais',
    ];

    /** v25: períodos especiais do anexo de salários (retenção autónoma em linha própria). */
    public const DPR_PERIODS = ['13' => 'Subsídio de Natal', '14' => 'Prémio de produtividade', '15' => 'Subsídio de férias'];

    /** Descontos que, somados, não podem passar 1/3 da retribuição base (art. 203.º). */
    public const DEDUCTION_CAPPED = ['judicial', 'indemnizacao', 'multa'];

    /** Horas semanais de tempo inteiro (art. 149.º). */
    public const FULL_TIME_HOURS = 44;

    // ------------------------------------------------------------------ tipos de abono

    /** Cria os tipos de abono por omissão que faltem (não altera os existentes). */
    public static function seedItems(Db $db): void
    {
        // corre em cada abertura do ficheiro: só escreve quando falta algum (escrever sempre fazia esperar pela vez de
        // gravar quem só abre a empresa, e com vários utilizadores a gravar dava "database is locked")
        $have = array_flip(array_column($db->all('SELECT code FROM payroll_items'), 'code'));
        if (!array_diff(array_column(self::DEFAULT_ITEMS, 0), array_keys($have))) {
            return;
        }
        // as colunas das marcas (v18) só existem depois dessa migração: a v14 também chama esta função
        $marks = in_array('prorate', array_column($db->all('PRAGMA table_info(payroll_items)'), 'name'), true);
        foreach (self::DEFAULT_ITEMS as $i => [$code, $name, $inps, $irps, $sep]) {
            if (isset($have[$code])) {
                continue;
            }
            $db->run('INSERT OR IGNORE INTO payroll_items (code, name, inps, irps, irps_separate, sort) VALUES (?, ?, ?, ?, ?, ?)', [$code, $name, $inps, $irps, $sep, $i + 1]);
            if ($marks && isset(self::ITEM_DEFAULTS[$code])) {
                $d = self::ITEM_DEFAULTS[$code];
                $db->run('UPDATE payroll_items SET prorate = ?, min_base_bp = ? WHERE code = ?', [$d['prorate'] ?? 1, $d['min_base_bp'] ?? null, $code]);
                if (isset($d['hourly']) && in_array('hourly', array_column($db->all('PRAGMA table_info(payroll_items)'), 'name'), true)) {
                    $db->run('UPDATE payroll_items SET hourly = ? WHERE code = ?', [$d['hourly'], $code]);
                }
            }
            if (isset(self::ITEM_DPR[$code]) && in_array('dpr_period', array_column($db->all('PRAGMA table_info(payroll_items)'), 'name'), true)) {
                $db->run('UPDATE payroll_items SET dpr_period = ? WHERE code = ?', [self::ITEM_DPR[$code], $code]);
            }
        }
    }

    /**
     * Migração v17 → v18: marcas dos tipos de abono que já existiam (não proporcionais), tipos novos com mínimo legal e
     * os "outros descontos" de cada linha passam a um desconto do tipo "outro" (os valores não mudam).
     */
    public static function migrateV18(Db $db): void
    {
        foreach (self::ITEM_DEFAULTS as $code => $d) {
            $db->run('UPDATE payroll_items SET prorate = ?, min_base_bp = ? WHERE code = ?', [$d['prorate'] ?? 1, $d['min_base_bp'] ?? null, $code]);
        }
        self::seedItems($db);
        foreach ($db->all('SELECT id, other_deductions_cents FROM payroll_lines WHERE other_deductions_cents > 0 AND id NOT IN (SELECT line_id FROM payroll_deductions)') as $l) {
            $db->insert('payroll_deductions', ['line_id' => $l['id'], 'kind' => 'outro', 'description' => 'Outros descontos', 'amount_cents' => (int) $l['other_deductions_cents']]);
        }
    }

    /**
     * Migração v19 → v20: as faltas já indicadas em valor passam a "faltas manuais" (as registadas somam-se a elas);
     * os abonos que não são retribuição regular (horas extra, prémios, subsídios de férias e de Natal) não contam para o
     * valor-hora; tipo de abono novo para o complemento de baixa. Os processamentos lançados não mudam de valor.
     */
    public static function migrateV20(Db $db): void
    {
        $db->run('UPDATE payroll_lines SET absence_manual_cents = absence_cents WHERE absence_manual_cents = 0 AND absence_cents > 0');
        foreach (self::ITEM_DEFAULTS as $code => $d) {
            if (isset($d['hourly'])) {
                $db->run('UPDATE payroll_items SET hourly = ? WHERE code = ?', [$d['hourly'], $code]);
            }
        }
        self::seedItems($db);
    }

    /**
     * Migração v13 → v14: subsídios das fichas e abonos dos processamentos passam a abonos por tipo; o modo de IRPS
     * fica "taxa" para quem tinha taxa na ficha e "tabela" para os restantes; bases de incidência preenchidas.
     * Os processamentos lançados mantêm os valores (só ganham as bases, para consulta).
     */
    public static function migrateV14(Db $db): void
    {
        $db->run("UPDATE employees SET irps_mode = CASE WHEN irps_bp > 0 THEN 'taxa' ELSE 'tabela' END");
        $itemFor = static function (int $taxable) use ($db): int {
            [$code, $name, $flag] = $taxable ? ['SUBF', 'Subsídios fixos', 1] : ['SUBN', 'Subsídios fixos (fora da base)', 0];
            $db->run('INSERT OR IGNORE INTO payroll_items (code, name, inps, irps, irps_separate, sort) VALUES (?, ?, ?, ?, 0, 50)', [$code, $name, $flag, $flag]);
            return (int) $db->value('SELECT id FROM payroll_items WHERE code = ?', [$code]);
        };
        foreach ($db->all('SELECT id, allowance_cents, allowance_taxable FROM employees WHERE allowance_cents > 0') as $e) {
            $db->run('INSERT OR IGNORE INTO employee_items (employee_id, item_id, amount_cents) VALUES (?, ?, ?)', [$e['id'], $itemFor((int) $e['allowance_taxable']), $e['allowance_cents']]);
        }
        $other = (int) $db->value("SELECT id FROM payroll_items WHERE code = 'OUTR'");
        $lines = $db->all('SELECT l.*, r.status, e.allowance_taxable FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id JOIN employees e ON e.id = l.employee_id');
        foreach ($lines as $l) {
            $taxable = (int) $l['allowance_taxable'];
            $outside = $taxable ? 0 : (int) $l['allowance_cents'];
            $base = (int) $l['gross_cents'] - $outside;
            $db->run('UPDATE payroll_lines SET inps_base_cents = ?, irps_base_cents = ? WHERE id = ?', [$base, $base, $l['id']]);
            if ($l['status'] !== 'rascunho' || $db->value('SELECT 1 FROM payroll_line_items WHERE line_id = ?', [$l['id']])) {
                continue;
            }
            if ((int) $l['allowance_cents'] > 0) {
                $it = $db->one('SELECT * FROM payroll_items WHERE id = ?', [$itemFor($taxable)]);
                $db->insert('payroll_line_items', ['line_id' => $l['id'], 'item_id' => $it['id'], 'name' => $it['name'], 'amount_cents' => $l['allowance_cents'], 'inps' => $it['inps'], 'irps' => $it['irps'], 'irps_separate' => 0]);
            }
            if ((int) $l['other_cents'] > 0) {
                $db->insert('payroll_line_items', ['line_id' => $l['id'], 'item_id' => $other, 'name' => 'Outros abonos', 'amount_cents' => $l['other_cents'], 'inps' => 1, 'irps' => 1, 'irps_separate' => 0]);
            }
            $db->run('UPDATE payroll_lines SET allowance_cents = ?, other_cents = 0 WHERE id = ?', [(int) $l['allowance_cents'] + (int) $l['other_cents'], $l['id']]);
        }
    }

    public static function items(Db $db, bool $all = true): array
    {
        return $db->all('SELECT * FROM payroll_items' . ($all ? '' : ' WHERE active = 1') . ' ORDER BY active DESC, sort, name');
    }

    /** Cria ou altera um tipo de abono (nome, incidência, retenção autónoma, ativo). Não se apagam: desativam-se. */
    public static function saveItem(Db $db, array $d): array
    {
        $id = !empty($d['id']) ? (int) $d['id'] : null;
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new UserError('Indique o nome do abono.');
        }
        $flag = static fn(string $k, int $def) => isset($d[$k]) ? (in_array($d[$k], [false, 0, '0', 'false', ''], true) ? 0 : 1) : $def;
        $old = $id ? $db->one('SELECT * FROM payroll_items WHERE id = ?', [$id]) : null;
        $min = $old['min_base_bp'] ?? null;
        if (array_key_exists('min_base', $d)) {
            $raw = str_replace([',', '%', ' '], ['.', '', ''], trim((string) $d['min_base']));
            if ($raw !== '' && (!is_numeric($raw) || (float) $raw < 0 || (float) $raw > 100)) {
                throw new UserError('O mínimo legal é uma percentagem da base entre 0 e 100.');
            }
            $min = $raw === '' || (float) $raw == 0 ? null : (int) round((float) $raw * 100);
        }
        $row = ['name' => mb_substr($name, 0, 80), 'inps' => $flag('inps', 1), 'irps' => $flag('irps', 1), 'irps_separate' => $flag('irps_separate', 0), 'active' => $flag('active', 1),
            'prorate' => $flag('prorate', (int) ($old['prorate'] ?? 1)), 'min_base_bp' => $min, 'hourly' => $flag('hourly', (int) ($old['hourly'] ?? 1))];
        if ($row['irps_separate'] && !$row['irps']) {
            $row['irps_separate'] = 0; // a retenção autónoma só faz sentido se o abono contar para o IRPS
        }
        // v25: linha própria na DPR (13 Natal, 14 prémio, 15 férias), só para abonos com retenção autónoma
        $dpr = array_key_exists('dpr_period', $d) ? (trim((string) $d['dpr_period']) ?: null) : ($old['dpr_period'] ?? null);
        if ($dpr !== null && !isset(self::DPR_PERIODS[$dpr])) {
            throw new UserError('Linha da DPR inválida: escolha Natal (13), prémio de produtividade (14) ou férias (15).');
        }
        $row['dpr_period'] = $row['irps_separate'] ? $dpr : null;
        if ($id) {
            if (!$db->value('SELECT 1 FROM payroll_items WHERE id = ?', [$id])) {
                throw new UserError('Abono não encontrado.');
            }
            $db->run('UPDATE payroll_items SET name = ?, inps = ?, irps = ?, irps_separate = ?, active = ?, prorate = ?, min_base_bp = ?, hourly = ?, dpr_period = ? WHERE id = ?', [...array_values($row), $id]);
        } else {
            $id = $db->insert('payroll_items', $row + ['code' => 'U' . bin2hex(random_bytes(3)), 'sort' => 100]);
        }
        $db->audit('pessoal.abono', ['id' => $id] + $row);
        return $db->one('SELECT * FROM payroll_items WHERE id = ?', [$id]);
    }

    // ------------------------------------------------------------------ trabalhadores

    /**
     * IBAN (ex.: CV64 0003 …, com verificação dos dígitos de controlo, ISO 13616) ou NIB nacional de 21 algarismos (sem verificação:
     * o algoritmo do NIB cabo-verdiano não foi confirmado). Devolve o valor sem espaços, ou null se vazio.
     */
    public static function normalizeIban(string $raw): ?string
    {
        $v = strtoupper(preg_replace('/[\s.-]/', '', $raw) ?? '');
        if ($v === '') {
            return null;
        }
        if (preg_match('/^\d{21}$/', $v)) {
            return $v;
        }
        if (!preg_match('/^[A-Z]{2}\d{2}[A-Z0-9]{10,30}$/', $v)) {
            throw new UserError('O IBAN/NIB não parece válido: indique o IBAN (ex.: CV64 0003 0000 1234 5678 9012 3) ou o NIB de 21 algarismos.');
        }
        if ($v[0] . $v[1] === 'CV' && strlen($v) !== 25) {
            throw new UserError('O IBAN cabo-verdiano tem 25 caracteres (CV + 2 dígitos de controlo + NIB de 21 algarismos).');
        }
        $num = '';
        foreach (str_split(substr($v, 4) . substr($v, 0, 4)) as $ch) {
            $num .= ctype_alpha($ch) ? (string) (ord($ch) - 55) : $ch;
        }
        $mod = 0;
        foreach (str_split($num, 7) as $part) {
            $mod = (int) (($mod . $part)) % 97;
        }
        if ($mod !== 1) {
            throw new UserError('O IBAN tem um erro (os dígitos de controlo não conferem). Confirme-o com o trabalhador.');
        }
        return $v;
    }

    /** IBAN/NIB formatado em grupos de 4 para leitura. */
    public static function formatIban(?string $v): string
    {
        return $v ? trim(chunk_split($v, 4, ' ')) : '';
    }

    public static function employees(Db $db, bool $all = true): array
    {
        $rows = $db->all('SELECT * FROM employees' . ($all ? '' : ' WHERE active = 1') . ' ORDER BY active DESC, name');
        $min = FiscalParams::get($db, 'min_wage_cents');
        $items = self::employeeItems($db);
        foreach ($rows as &$e) {
            $e['items'] = $items[(int) $e['id']] ?? [];
            $e['warnings'] = (int) $e['active'] ? self::warnings($e, $min === null ? null : (int) $min) : [];
            if ((int) $e['active'] && ($dup = self::sameNif($db, $e))) {
                $e['warnings'][] = $dup;
            }
        }
        return $rows;
    }

    /** v0.27: aviso quando outro trabalhador ativo tem o mesmo NIF (normalmente um erro de digitação). */
    public static function sameNif(Db $db, array $e): ?string
    {
        if (empty($e['nif'])) {
            return null;
        }
        $names = array_column($db->all('SELECT name FROM employees WHERE nif = ? AND id <> ? AND active = 1 ORDER BY name', [(string) $e['nif'], (int) ($e['id'] ?? 0)]), 'name');
        return $names ? 'O NIF ' . $e['nif'] . ' é igual ao de ' . implode(', ', $names) . ': confirme-o.' : null;
    }

    /** Abonos fixos de todos os trabalhadores, agrupados por trabalhador. */
    private static function employeeItems(Db $db, ?int $employeeId = null): array
    {
        $out = [];
        $rows = $db->all('SELECT ei.employee_id, ei.item_id, ei.amount_cents, i.code, i.name, i.inps, i.irps, i.irps_separate, i.active, i.prorate, i.min_base_bp FROM employee_items ei JOIN payroll_items i ON i.id = ei.item_id'
            . ($employeeId ? ' WHERE ei.employee_id = ?' : '') . ' ORDER BY i.sort, i.name', $employeeId ? [$employeeId] : []);
        foreach ($rows as $r) {
            $out[(int) $r['employee_id']][] = $r;
        }
        return $out;
    }

    /**
     * Avisos de uma ficha (não bloqueiam): vencimento base abaixo do salário mínimo (proporcional às horas em tempo parcial,
     * art. 178.º), NIF, n.º de INPS ou categoria em falta, abonos abaixo do mínimo legal, contrato a termo sem fim ou a terminar.
     * Com $deductions (descontos de uma linha do mês): limite de 1/3 da base (art. 203.º) e multa acima de 10 dias (art. 374.º).
     * @return list<string>
     */
    public static function warnings(array $e, ?int $minWage, array $deductions = [], ?int $lineBase = null, ?string $today = null): array
    {
        $w = [];
        $hours = (int) ($e['weekly_hours'] ?? 0);
        $partTime = $hours > 0 && $hours < self::FULL_TIME_HOURS;
        if ($minWage !== null) {
            $min = $partTime ? intdiv($minWage * $hours + intdiv(self::FULL_TIME_HOURS, 2), self::FULL_TIME_HOURS) : $minWage;
            if ((int) $e['base_cents'] < $min) {
                $w[] = $partTime
                    ? "Vencimento base abaixo do salário mínimo proporcional às {$hours} h semanais (" . Money::format($min) . ', art. 178.º).'
                    : 'Vencimento base abaixo do salário mínimo (' . Money::format($minWage) . '). Se for tempo parcial, indique as horas semanais na ficha.';
            }
        }
        $ref = $lineBase ?? (int) $e['base_cents'];
        foreach ($e['items'] ?? [] as $it) {
            $bp = (int) ($it['min_base_bp'] ?? 0);
            if ($bp > 0 && $ref > 0) {
                $floor = intdiv($ref * $bp + 5000, 10000);
                if ((int) $it['amount_cents'] < $floor) {
                    $art = self::ITEM_MIN_ARTICLE[$it['code'] ?? ''] ?? null;
                    $w[] = "{$it['name']} abaixo do mínimo legal de " . rtrim(rtrim(number_format($bp / 100, 2, ',', ''), '0'), ',') . '% da base (' . Money::format($floor) . ($art ? ", {$art}" : '') . ').';
                }
            }
        }
        $today ??= date('Y-m-d');
        if (($e['contract_type'] ?? '') === 'termo') {
            $end = (string) ($e['contract_end'] ?? '');
            $exit = (string) ($e['end_date'] ?? '');
            if ($exit !== '' && $end !== '' && $exit <= $end) {
                // a saída já está registada: nada a avisar sobre o fim do contrato
            } elseif ($end === '') {
                $w[] = 'Contrato a termo sem data de fim: indique-a na ficha.';
            } elseif ($end < $today) {
                $w[] = 'O contrato a termo terminou a ' . date('d/m/Y', strtotime($end)) . ': registe a renovação ou a saída.';
            } elseif ($end <= date('Y-m-d', strtotime($today . ' +30 days'))) {
                $w[] = 'O contrato a termo termina a ' . date('d/m/Y', strtotime($end)) . '.';
            }
        }
        if ($deductions) {
            $base = $lineBase ?? (int) $e['base_cents'];
            $capped = array_sum(array_map(static fn($d) => in_array($d['kind'], self::DEDUCTION_CAPPED, true) ? (int) $d['amount_cents'] : 0, $deductions));
            $fine = array_sum(array_map(static fn($d) => $d['kind'] === 'multa' ? (int) $d['amount_cents'] : 0, $deductions));
            if ($capped > 0 && $capped * 3 > $base) {
                // 1/3 de um mês = 10 dias: uma multa acima disto também passa o limite por infração (art. 374.º)
                $w[] = 'Os descontos judiciais, indemnizações e multas (' . Money::format($capped) . ') passam 1/3 da retribuição base (' . Money::format(intdiv($base, 3)) . ', art. 203.º).'
                    . ($fine * 3 > $base ? ' A multa disciplinar passa também 10 dias de retribuição (art. 374.º).' : '');
            }
        }
        if (empty($e['nif'])) {
            $w[] = 'Falta o NIF.';
        } elseif (!Dpr::validNif((string) $e['nif'])) {
            $w[] = 'NIF inválido: o primeiro algarismo tem de ser de 1 a 5 (a DPR recusa-o).';
        }
        if (empty($e['inps_number'])) {
            $w[] = 'Falta o n.º de INPS.';
        }
        if (array_key_exists('role', $e) && trim((string) $e['role']) === '') {
            $w[] = 'Falta a categoria profissional (obrigatória no recibo, art. 213.º do Código Laboral).';
        }
        return $w;
    }

    public static function saveEmployee(Db $db, array $d): array
    {
        $id = !empty($d['id']) ? (int) $d['id'] : null;
        $old = $id ? $db->one('SELECT * FROM employees WHERE id = ?', [$id]) : null;
        if ($id && !$old) {
            throw new UserError('Trabalhador não encontrado.');
        }
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new UserError('Indique o nome do trabalhador.');
        }
        $nif = preg_replace('/\D/', '', (string) ($d['nif'] ?? '')) ?: null;
        if ($nif !== null && strlen($nif) !== 9) {
            throw new UserError('O NIF deve ter 9 dígitos.');
        }
        $cents = static fn(string $k) => isset($d[$k . '_cents']) ? (int) $d[$k . '_cents'] : (($d[$k] ?? '') !== '' ? Money::toCents((string) $d[$k]) : 0);
        $base = $cents('base');
        if ($base < 0) {
            throw new UserError('Os valores não podem ser negativos.');
        }
        $irpsGiven = ($d['irps'] ?? '') !== '' || isset($d['irps_bp']);
        $irps = ($d['irps'] ?? '') !== '' ? (int) round(((float) str_replace(',', '.', (string) $d['irps'])) * 100) : (int) ($d['irps_bp'] ?? 0);
        if ($irps < 0 || $irps > 10000) {
            throw new UserError('A taxa de IRPS tem de estar entre 0 e 100%.');
        }
        // modo de IRPS: indicado; ou, para quem não o envia (versões anteriores), taxa se houver taxa, senão tabela
        $mode = (string) ($d['irps_mode'] ?? '');
        if ($mode === '') {
            $mode = $irpsGiven && $irps > 0 ? 'taxa' : ($old['irps_mode'] ?? 'tabela');
        }
        if (!in_array($mode, ['tabela', 'taxa'], true)) {
            throw new UserError('Modo de retenção de IRPS inválido.');
        }
        foreach (['start_date', 'end_date', 'contract_end'] as $k) {
            $v = (string) ($d[$k] ?? '');
            if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                throw new UserError('Data inválida.');
            }
        }
        if (($d['start_date'] ?? '') && ($d['end_date'] ?? '') && $d['end_date'] < $d['start_date']) {
            throw new UserError('A data de saída é anterior à de admissão.');
        }
        // abonos fixos: lista [{item_id, amount}] (JSON ou array); ou, como na v0.9, "allowance" + "allowance_taxable"
        $items = null;
        if (array_key_exists('items', $d)) {
            $raw = is_array($d['items']) ? $d['items'] : json_decode((string) $d['items'], true);
            if (!is_array($raw)) {
                throw new UserError('Lista de abonos inválida.');
            }
            $items = [];
            foreach ($raw as $it) {
                $amount = isset($it['amount_cents']) ? (int) $it['amount_cents'] : Money::toCents((string) ($it['amount'] ?? ''));
                $itemId = (int) ($it['item_id'] ?? 0);
                if ($amount === 0 && !$itemId) {
                    continue;
                }
                if (!$db->value('SELECT 1 FROM payroll_items WHERE id = ?', [$itemId])) {
                    throw new UserError('Escolha o tipo de cada abono.');
                }
                if ($amount < 0) {
                    throw new UserError('Os valores não podem ser negativos.');
                }
                if (isset($items[$itemId])) {
                    throw new UserError('O mesmo tipo de abono aparece duas vezes na ficha.');
                }
                if ($amount > 0) {
                    $items[$itemId] = $amount;
                }
            }
        } elseif (array_key_exists('allowance', $d) || array_key_exists('allowance_cents', $d)) {
            $amount = $cents('allowance');
            if ($amount < 0) {
                throw new UserError('Os valores não podem ser negativos.');
            }
            $taxable = isset($d['allowance_taxable']) ? (in_array($d['allowance_taxable'], [false, 0, '0', 'false'], true) ? 0 : 1) : 1;
            [$code, $label] = $taxable ? ['SUBF', 'Subsídios fixos'] : ['SUBN', 'Subsídios fixos (fora da base)'];
            $db->run('INSERT OR IGNORE INTO payroll_items (code, name, inps, irps, irps_separate, sort) VALUES (?, ?, ?, ?, 0, 50)', [$code, $label, $taxable, $taxable]);
            $items = $amount > 0 ? [(int) $db->value('SELECT id FROM payroll_items WHERE code = ?', [$code]) => $amount] : [];
        }
        // v18: tipo de contrato e horas semanais (ausentes = ficam como estavam)
        $ctype = (string) (($d['contract_type'] ?? '') ?: ($old['contract_type'] ?? 'sem_termo'));
        if (!in_array($ctype, ['sem_termo', 'termo', 'outro'], true)) {
            throw new UserError('Tipo de contrato inválido.');
        }
        $cend = array_key_exists('contract_end', $d) ? (((string) $d['contract_end']) ?: null) : ($old['contract_end'] ?? null);
        if ($ctype !== 'termo') {
            $cend = null;
        }
        if ($cend !== null && ($d['start_date'] ?? '') && $cend < $d['start_date']) {
            throw new UserError('O fim do contrato é anterior à admissão.');
        }
        $hours = $old['weekly_hours'] ?? null;
        if (array_key_exists('weekly_hours', $d)) {
            $raw = trim(str_replace(',', '.', (string) $d['weekly_hours']));
            if ($raw !== '' && (!is_numeric($raw) || (int) $raw != (float) $raw || (int) $raw < 1 || (int) $raw > 60)) {
                throw new UserError('Horas semanais: indique um número inteiro de 1 a 60 (vazio = tempo inteiro, 44 h).');
            }
            $hours = $raw === '' || (int) $raw === self::FULL_TIME_HOURS ? null : (int) $raw;
        }
        // v25: tipologia na DPR (ausente = fica como estava; A.1 por omissão)
        $dprType = (string) (($d['dpr_type'] ?? '') ?: ($old['dpr_type'] ?? 'A.1'));
        if (!isset(self::DPR_TYPES[$dprType])) {
            throw new UserError('Tipologia da DPR inválida (A.1 a A.5).');
        }
        $email = trim((string) ($d['email'] ?? ''));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new UserError('O email do trabalhador não parece válido.');
        }
        $iban = self::normalizeIban((string) ($d['iban'] ?? ''));
        $flag = static fn(string $k, int $def) => isset($d[$k]) ? (in_array($d[$k], [false, 0, '0', 'false'], true) ? 0 : 1) : $def;
        $row = [
            'name' => mb_substr($name, 0, 120), 'nif' => $nif, 'inps_number' => trim((string) ($d['inps_number'] ?? '')) ?: null,
            'role' => trim((string) ($d['role'] ?? '')) ?: null, 'base_cents' => $base,
            'irps_mode' => $mode, 'irps_bp' => $mode === 'taxa' ? $irps : 0,
            'start_date' => ($d['start_date'] ?? '') ?: null, 'end_date' => ($d['end_date'] ?? '') ?: null,
            'iban' => $iban, 'email' => $email ?: null, 'active' => $flag('active', 1), 'notes' => trim((string) ($d['notes'] ?? '')) ?: null,
            'contract_type' => $ctype, 'contract_end' => $cend, 'weekly_hours' => $hours, 'dpr_type' => $dprType,
        ];
        return $db->transaction(static function () use ($db, $id, $row, $items) {
            if ($id) {
                $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
                $db->run("UPDATE employees SET $sets WHERE id = ?", [...array_values($row), $id]);
            } else {
                $id = $db->insert('employees', $row);
            }
            if ($items !== null) {
                $db->run('DELETE FROM employee_items WHERE employee_id = ?', [$id]);
                foreach ($items as $itemId => $amount) {
                    $db->insert('employee_items', ['employee_id' => $id, 'item_id' => $itemId, 'amount_cents' => $amount]);
                }
            }
            // total dos abonos fixos (para listas e versões anteriores); allowance_taxable deixa de ser usado (v14)
            $db->run('UPDATE employees SET allowance_cents = (SELECT COALESCE(SUM(amount_cents), 0) FROM employee_items WHERE employee_id = ?) WHERE id = ?', [$id, $id]);
            $db->audit('pessoal.trabalhador', ['id' => $id, 'nome' => $row['name']]);
            $e = $db->one('SELECT * FROM employees WHERE id = ?', [$id]);
            $min = FiscalParams::get($db, 'min_wage_cents');
            $e['items'] = self::employeeItems($db, (int) $id)[(int) $id] ?? [];
            $e['warnings'] = self::warnings($e, $min === null ? null : (int) $min);
            if ((int) $e['active'] && ($dup = self::sameNif($db, $e))) {
                $e['warnings'][] = $dup;
            }
            return $e;
        });
    }

    // ------------------------------------------------------------------ processamentos

    public static function runs(Db $db, ?int $year = null): array
    {
        return $db->all('SELECT r.*, (SELECT COUNT(*) FROM payroll_lines WHERE run_id = r.id) AS employees,
            (SELECT COALESCE(SUM(gross_cents),0) FROM payroll_lines WHERE run_id = r.id) AS gross,
            (SELECT COALESCE(SUM(net_cents),0) FROM payroll_lines WHERE run_id = r.id) AS net
            FROM payroll_runs r' . ($year ? ' WHERE r.year = ?' : '') . ' ORDER BY r.year DESC, r.month DESC', $year ? [$year] : []);
    }

    public static function get(Db $db, int $id): array
    {
        $r = $db->one('SELECT * FROM payroll_runs WHERE id = ?', [$id]);
        if (!$r) {
            throw new UserError('Processamento não encontrado.');
        }
        $r['irps_table'] = $r['irps_table'] ? json_decode((string) $r['irps_table'], true) : null;
        $r['labour'] = !empty($r['labour']) ? json_decode((string) $r['labour'], true) : null;
        $r['lines'] = $db->all('SELECT l.*, e.name, e.nif, e.inps_number, e.role, e.iban, e.email, e.base_cents AS contract_base_cents, e.irps_mode, e.irps_bp,
            e.start_date, e.end_date, e.contract_type, e.contract_end, e.weekly_hours
            FROM payroll_lines l JOIN employees e ON e.id = l.employee_id WHERE l.run_id = ? ORDER BY e.name', [$id]);
        $items = [];
        foreach ($db->all('SELECT li.*, i.code, i.min_base_bp FROM payroll_line_items li JOIN payroll_lines l ON l.id = li.line_id LEFT JOIN payroll_items i ON i.id = li.item_id WHERE l.run_id = ? ORDER BY li.id', [$id]) as $it) {
            $items[(int) $it['line_id']][] = $it;
        }
        $deductions = [];
        foreach ($db->all('SELECT d.* FROM payroll_deductions d JOIN payroll_lines l ON l.id = d.line_id WHERE l.run_id = ? ORDER BY d.id', [$id]) as $d) {
            $d['label'] = self::DEDUCTION_KINDS[$d['kind']] ?? $d['kind'];
            $deductions[(int) $d['line_id']][] = $d;
        }
        $monthEnd = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', (int) $r['year'], (int) $r['month'])));
        $min = FiscalParams::get($db, 'min_wage_cents', date('Y-m-t', strtotime(sprintf('%04d-%02d-01', (int) $r['year'], (int) $r['month']))));
        $t = ['gross' => 0, 'inps_employee' => 0, 'irps' => 0, 'other_deductions' => 0, 'net' => 0, 'inps_employer' => 0, 'inps_base' => 0];
        $warnCount = 0;
        // avisos das faltas e horas extra do ano até ao fim do mês (os de um dia só no mês desse dia)
        $attWarn = [];
        foreach (Attendance::yearWarnings($db, (int) $r['year'], null, $monthEnd, sprintf('%04d-%02d-01', (int) $r['year'], (int) $r['month'])) as $w) {
            $attWarn[$w['employee_id']][] = $w['text'];
        }
        foreach ($r['lines'] as &$l) {
            $l['items'] = $items[(int) $l['id']] ?? [];
            $l['attendance'] = !empty($l['absence_detail']) ? json_decode((string) $l['absence_detail'], true) : null;
            unset($l['absence_detail']);
            $l['deductions'] = $deductions[(int) $l['id']] ?? [];
            // avisos à data do fim do mês processado (o contrato a termo que acaba no mês seguinte já avisa)
            $l['warnings'] = self::warnings(['base_cents' => $l['contract_base_cents'], 'nif' => $l['nif'], 'inps_number' => $l['inps_number'], 'role' => $l['role'],
                'weekly_hours' => $l['weekly_hours'], 'contract_type' => $l['contract_type'], 'contract_end' => $l['contract_end'], 'end_date' => $l['end_date'], 'items' => $l['items']],
                $min === null ? null : (int) $min, $l['deductions'], (int) $l['base_cents'], $monthEnd);
            $l['warnings'] = array_merge($l['warnings'], $l['attendance']['warnings'] ?? [], $attWarn[(int) $l['employee_id']] ?? []);
            $warnCount += count($l['warnings']);
            foreach ($t as $k => $_) {
                $t[$k] += (int) $l[$k . '_cents'];
            }
        }
        unset($l);
        $r['totals'] = $t;
        $r['warnings_count'] = $warnCount;
        $r['min_wage_set'] = $min !== null;
        $entry = static fn($eid) => $eid ? $db->one('SELECT id, journal, number, date FROM entries WHERE id = ?', [$eid]) : null;
        $r['entry'] = $entry($r['entry_id']);
        $r['payment_entry'] = $entry($r['payment_entry_id']);
        $r['obligations'] = self::runObligations($db, $r);
        $r['other_costs'] = self::otherCosts($db, (int) $r['year'], (int) $r['month']);
        return $r;
    }

    /**
     * Salários do mês que já estão na contabilidade sem virem do Pessoal (lançados à mão ou importados): lançar o
     * processamento por cima contava-os a dobrar. Soma os gastos com remunerações (631, 632 e a conta dos Parâmetros
     * fiscais) dos lançamentos com data desse mês; um lançamento anulado e o seu estorno ficam de fora.
     * @return array{total:int,entries:list<array<string,mixed>>}|null null quando não há nenhum
     */
    public static function otherCosts(Db $db, int $year, int $month): ?array
    {
        $first = sprintf('%04d-%02d-01', $year, $month);
        $account = FiscalParams::account($db, 'acc_payroll_cost');
        $rows = $db->all("SELECT e.id, e.journal, e.number, e.date, e.description, e.status, SUM(l.debit_cents - l.credit_cents) AS amount
            FROM entries e JOIN entry_lines l ON l.entry_id = e.id
            WHERE e.date BETWEEN ? AND ? AND (l.account = ? OR l.account LIKE '631%' OR l.account LIKE '632%')
              AND e.source NOT IN ('salarios', 'estorno', 'abertura', 'resultados', 'fecho') AND e.reversed_by IS NULL
            GROUP BY e.id HAVING SUM(l.debit_cents - l.credit_cents) <> 0 ORDER BY e.date, e.id", [$first, date('Y-m-t', strtotime($first)), $account]);
        $rows = array_map(static fn($e) => ['id' => (int) $e['id'], 'amount' => (int) $e['amount']] + $e, $rows);
        $total = array_sum(array_column($rows, 'amount'));
        return $total > 0 ? ['total' => $total, 'entries' => $rows] : null;
    }

    /** Cria o processamento de um mês com uma linha por trabalhador ativo nesse mês (taxas de INPS e tabela de IRPS dos Parâmetros fiscais). */
    public static function create(Db $db, int $year, int $month, ?string $date = null): array
    {
        if ($month < 1 || $month > 12) {
            throw new UserError('Mês inválido.');
        }
        if ($db->value('SELECT 1 FROM payroll_runs WHERE year = ? AND month = ?', [$year, $month])) {
            throw new UserError(sprintf('Já existe o processamento de %02d/%d.', $month, $year));
        }
        $fyStatus = $db->value('SELECT status FROM fiscal_years WHERE year = ?', [$year]);
        if (!$fyStatus) {
            throw new UserError("O exercício {$year} não existe. Crie-o primeiro em Exercícios e fecho.");
        }
        if ($fyStatus === 'fechado') {
            throw new UserError("O exercício {$year} está fechado.");
        }
        $first = sprintf('%04d-%02d-01', $year, $month);
        $last = date('Y-m-t', strtotime($first));
        $date = $date ?: $last;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new UserError('Data inválida.');
        }
        // regras em vigor no último dia do mês processado (e não na data de hoje): dezembro processado em janeiro usa as de dezembro
        $emp = FiscalParams::rate($db, 'inps_employee_bp', $last);
        $er = self::employerRate($db, $last);
        $staff = $db->all('SELECT * FROM employees WHERE active = 1 AND (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date >= ?) ORDER BY name', [$last, $first]);
        if (!$staff) {
            throw new UserError('Não há trabalhadores ativos neste mês. Registe-os primeiro em Pessoal → Trabalhadores.');
        }
        $needsTable = (bool) array_filter($staff, static fn($e) => $e['irps_mode'] === 'tabela');
        $table = $needsTable ? FiscalParams::irpsTable($db, $last) : FiscalParams::get($db, 'irps_table', $last);
        $fixed = self::employeeItems($db);
        $labour = Attendance::labourParams($db, $last);
        return $db->transaction(static function () use ($db, $year, $month, $date, $emp, $er, $staff, $table, $fixed, $labour) {
            $run = ['year' => $year, 'month' => $month, 'date' => $date, 'inps_employee_bp' => $emp, 'inps_employer_bp' => $er, 'irps_table' => $table ? json_encode($table) : null,
                'labour' => json_encode($labour)];
            $id = $db->insert('payroll_runs', $run);
            $run['irps_table'] = $table ?: null;
            foreach ($staff as $e) {
                // admissão ou saída a meio do mês: base e abonos proporcionais aos dias de contrato (dias de calendário)
                [$days, $monthDays] = self::contractDays($e, $year, $month);
                $part = static fn(int $v) => $days === null ? $v : intdiv($v * $days * 2 + $monthDays, 2 * $monthDays);
                $items = array_map(static fn($it) => ['item_id' => (int) $it['item_id'], 'name' => $it['name'],
                    'amount_cents' => (int) ($it['prorate'] ?? 1) ? $part((int) $it['amount_cents']) : (int) $it['amount_cents'],
                    'inps' => (int) $it['inps'], 'irps' => (int) $it['irps'], 'irps_separate' => (int) $it['irps_separate']], $fixed[(int) $e['id']] ?? []);
                $items = array_values(array_filter($items, static fn($it) => $it['amount_cents'] > 0));
                $line = self::compute(['base_cents' => $part((int) $e['base_cents']), 'absence_cents' => 0, 'other_deductions_cents' => 0, 'irps_cents' => null], $items, $e, $run);
                $lineId = $db->insert('payroll_lines', ['run_id' => $id, 'employee_id' => (int) $e['id'], 'days' => $days, 'month_days' => $days === null ? null : $monthDays] + $line);
                foreach ($items as $it) {
                    $db->insert('payroll_line_items', ['line_id' => $lineId] + $it);
                }
                // v20: faltas e horas extra registadas (deste mês e acertos de meses já lançados)
                Attendance::syncLine($db, $lineId);
            }
            $db->audit('pessoal.processamento_criado', ['id' => $id, 'mes' => sprintf('%02d/%d', $month, $year)]);
            return self::get($db, $id);
        });
    }

    /**
     * Dias de contrato de um trabalhador num mês (admissão ou saída nesse mês): [dias, dias do mês]; [null, dias do mês]
     * quando trabalha o mês todo. Conta dias de calendário (a confirmar se deve ser pelas horas do art. 210.º).
     * @return array{0:?int,1:int}
     */
    public static function contractDays(array $e, int $year, int $month): array
    {
        $first = sprintf('%04d-%02d-01', $year, $month);
        $last = date('Y-m-t', strtotime($first));
        $monthDays = (int) date('t', strtotime($first));
        $from = !empty($e['start_date']) && $e['start_date'] > $first ? (string) $e['start_date'] : $first;
        $to = !empty($e['end_date']) && $e['end_date'] < $last ? (string) $e['end_date'] : $last;
        if ($from === $first && $to === $last) {
            return [null, $monthDays];
        }
        $days = max(0, (int) round((strtotime($to . ' 12:00') - strtotime($from . ' 12:00')) / 86400) + 1);
        return [$days, $monthDays];
    }

    /**
     * Cálculo de uma linha.
     * - Base de INPS = base − faltas + abonos que contam para o INPS.
     * - Base de IRPS do mês = base − faltas + abonos que contam para o IRPS sem retenção autónoma; base autónoma = os restantes abonos com IRPS.
     * - IRPS: tabela (fórmula aplicada a cada base em separado) ou taxa fixa da ficha (sobre as duas bases); irps_cents não nulo = indicado à mão.
     * @param list<array{item_id?:?int,amount_cents:int,inps:int,irps:int,irps_separate:int}> $items
     */
    public static function compute(array $l, array $items, array $e, array $run): array
    {
        $sum = static fn(callable $f) => array_sum(array_map(static fn($it) => $f($it) ? (int) $it['amount_cents'] : 0, $items));
        $itemsTotal = $sum(static fn() => true);
        $worked = $l['base_cents'] - $l['absence_cents'];
        $gross = $worked + $itemsTotal;
        if ($gross < 0) {
            throw new UserError("As faltas de {$e['name']} são maiores do que o vencimento.");
        }
        $inpsBase = max(0, $worked + $sum(static fn($it) => (int) $it['inps']));
        $irpsBase = max(0, $worked + $sum(static fn($it) => (int) $it['irps'] && !(int) $it['irps_separate']));
        $sepBase = $sum(static fn($it) => (int) $it['irps'] && (int) $it['irps_separate']);
        $empBp = (int) $run['inps_employee_bp'];
        $erBp = (int) $run['inps_employer_bp'];
        $inpsEmp = intdiv($inpsBase * $empBp + 5000, 10000);
        $inpsEr = intdiv($inpsBase * $erBp + 5000, 10000);
        // v25: retenção autónoma por tipo de abono (art. 70.º, n.os 9 e 10, do CIRPS; FAQ da DPR v6): Natal, prémio e férias
        // têm cada um a sua fórmula, sobre o valor total desse abono, e linha própria na DPR. Antes somavam-se numa só base.
        $groups = [];
        foreach ($items as $it) {
            if ((int) $it['irps'] && (int) $it['irps_separate'] && (int) $it['amount_cents'] > 0) {
                $k = (int) ($it['item_id'] ?? 0);
                $groups[$k] ??= ['item_id' => $k ?: null, 'amount_cents' => 0, 'irps_cents' => 0, 'inps_cents' => 0, 'inps_base_cents' => 0];
                $groups[$k]['amount_cents'] += (int) $it['amount_cents'];
                $groups[$k]['inps_base_cents'] += (int) $it['inps'] ? (int) $it['amount_cents'] : 0;
            }
        }
        $mode = ($e['irps_mode'] ?? 'taxa') === 'tabela' ? 'tabela' : 'taxa';
        $table = $run['irps_table'] ?? null;
        if ($mode === 'tabela' && $l['irps_cents'] === null && (!is_array($table) || empty($table['brackets']))) {
            throw new UserError('Este processamento não tem tabela de retenção de IRPS. Defina-a em Empresa e cópias → Parâmetros fiscais e carregue em "Atualizar taxas".');
        }
        $withhold = static fn(int $base): int => $mode === 'tabela'
            ? (is_array($table) && !empty($table['brackets']) ? FiscalParams::irpsWithholding($table, $base) : 0)
            : intdiv($base * (int) $e['irps_bp'] + 5000, 10000);
        $mainIrps = $withhold($irpsBase);
        foreach ($groups as &$g) {
            $g['irps_cents'] = $withhold($g['amount_cents']);
            $g['inps_cents'] = intdiv($g['inps_base_cents'] * $empBp + 5000, 10000);
            unset($g['inps_base_cents']);
        }
        unset($g);
        $irps = $mainIrps + array_sum(array_column($groups, 'irps_cents'));
        if ($l['irps_cents'] !== null) {
            // indicado à mão: o total manda; a parte de cada abono autónomo fica na proporção do cálculo
            $manual = (int) $l['irps_cents'];
            $left = $manual;
            foreach ($groups as &$g) {
                $g['irps_cents'] = $irps > 0 ? intdiv($g['irps_cents'] * $manual * 2 + $irps, 2 * $irps) : 0;
                $left -= $g['irps_cents'];
            }
            unset($g);
            if ($left < 0) { // arredondamentos: a diferença tira-se ao último abono
                $last = array_key_last($groups);
                $groups[$last]['irps_cents'] += $left;
            }
            $irps = $manual;
        }
        $net = $gross - $inpsEmp - $irps - $l['other_deductions_cents'];
        if ($net < 0) {
            throw new UserError("Os descontos de {$e['name']} são maiores do que o ilíquido.");
        }
        return ['base_cents' => $l['base_cents'], 'allowance_cents' => $itemsTotal, 'other_cents' => 0, 'absence_cents' => $l['absence_cents'],
            'gross_cents' => $gross, 'inps_employee_cents' => $inpsEmp, 'irps_cents' => $irps, 'other_deductions_cents' => $l['other_deductions_cents'],
            'net_cents' => $net, 'inps_employer_cents' => $inpsEr, 'irps_manual' => $l['irps_cents'] === null ? 0 : 1,
            'inps_base_cents' => $inpsBase, 'irps_base_cents' => $irpsBase, 'irps_separate_base_cents' => $sepBase,
            'separate_detail' => $groups ? json_encode(array_values($groups)) : null];
    }

    /** Linha em rascunho com o processamento, para alterar. */
    private static function draftLine(Db $db, int $lineId): array
    {
        $l = $db->one('SELECT l.*, r.status, r.inps_employee_bp, r.inps_employer_bp, r.irps_table FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id WHERE l.id = ?', [$lineId]);
        if (!$l) {
            throw new UserError('Linha não encontrada.');
        }
        if ($l['status'] !== 'rascunho') {
            throw new UserError('O processamento já foi lançado: anule o lançamento para o alterar.');
        }
        $l['irps_table'] = $l['irps_table'] ? json_decode((string) $l['irps_table'], true) : null;
        return $l;
    }

    private static function lineItems(Db $db, int $lineId): array
    {
        return $db->all('SELECT item_id, name, amount_cents, inps, irps, irps_separate, source, minutes, hourly_cents, uplift_bp FROM payroll_line_items WHERE line_id = ? ORDER BY id', [$lineId]);
    }

    /**
     * Altera a linha de um trabalhador num processamento em rascunho: base, faltas, IRPS, outros descontos, notas e abonos.
     * - "items": lista completa dos abonos do mês [{item_id, amount}] (substitui a anterior).
     * - "allowance"/"other" (como na v0.9): substituem os abonos de subsídios fixos / outros abonos.
     */
    public static function updateLine(Db $db, int $lineId, array $d): array
    {
        $l = self::draftLine($db, $lineId);
        $e = $db->one('SELECT * FROM employees WHERE id = ?', [(int) $l['employee_id']]);
        $c = static fn(string $k, ?int $def) => array_key_exists($k, $d) ? (trim((string) $d[$k]) === '' ? $def : Money::toCents((string) $d[$k])) : $def;
        // v20: "absence" são as faltas indicadas em valor; as registadas (Faltas e horas extra) somam-se
        $registered = (int) $l['absence_cents'] - (int) $l['absence_manual_cents'];
        $in = ['base_cents' => $c('base', (int) $l['base_cents']), 'absence_cents' => $c('absence', (int) $l['absence_manual_cents']),
            'other_deductions_cents' => $c('other_deductions', (int) $l['other_deductions_cents']),
            // IRPS: só passa a manual quando o campo é enviado; vazio volta ao cálculo; ausente mantém o estado anterior
            'irps_cents' => array_key_exists('irps', $d)
                ? (trim((string) $d['irps']) === '' ? null : Money::toCents((string) $d['irps']))
                : ((int) $l['irps_manual'] ? (int) $l['irps_cents'] : null)];
        foreach ($in as $k => $v) {
            if ($v !== null && $v < 0) {
                throw new UserError('Os valores não podem ser negativos.');
            }
        }
        $items = self::lineItems($db, $lineId);
        $auto = array_values(array_filter($items, static fn($it) => $it['source'] !== null));
        $items = array_values(array_filter($items, static fn($it) => $it['source'] === null));
        if (array_key_exists('items', $d)) {
            $raw = is_array($d['items']) ? $d['items'] : json_decode((string) $d['items'], true);
            if (!is_array($raw)) {
                throw new UserError('Lista de abonos inválida.');
            }
            $items = [];
            foreach ($raw as $it) {
                $amount = isset($it['amount_cents']) ? (int) $it['amount_cents'] : Money::toCents((string) ($it['amount'] ?? ''));
                if ($amount === 0) {
                    continue;
                }
                if ($amount < 0) {
                    throw new UserError('Os valores não podem ser negativos.');
                }
                $cat = $db->one('SELECT * FROM payroll_items WHERE id = ?', [(int) ($it['item_id'] ?? 0)]);
                if (!$cat) {
                    throw new UserError('Escolha o tipo de cada abono.');
                }
                $items[] = ['item_id' => (int) $cat['id'], 'name' => $cat['name'], 'amount_cents' => $amount, 'inps' => (int) $cat['inps'], 'irps' => (int) $cat['irps'], 'irps_separate' => (int) $cat['irps_separate']];
            }
        }
        foreach (['allowance' => ['SUBF', 'SUBN'], 'other' => ['OUTR']] as $field => $codes) {
            if (!array_key_exists($field, $d)) {
                continue;
            }
            $amount = trim((string) $d[$field]) === '' ? 0 : Money::toCents((string) $d[$field]);
            if ($amount < 0) {
                throw new UserError('Os valores não podem ser negativos.');
            }
            $ids = array_map('intval', array_column($db->all('SELECT id FROM payroll_items WHERE code IN (' . implode(',', array_fill(0, count($codes), '?')) . ')', $codes), 'id'));
            $existing = array_values(array_filter($items, static fn($it) => in_array((int) $it['item_id'], $ids, true)));
            $items = array_values(array_filter($items, static fn($it) => !in_array((int) $it['item_id'], $ids, true)));
            if ($amount > 0) {
                $tpl = $existing[0] ?? null;
                if (!$tpl) {
                    $cat = $db->one('SELECT * FROM payroll_items WHERE code = ?', [$field === 'other' ? 'OUTR' : ((int) $e['allowance_taxable'] ? 'SUBF' : 'SUBN')])
                        ?? $db->one("SELECT * FROM payroll_items WHERE code = 'OUTR'");
                    $tpl = ['item_id' => (int) $cat['id'], 'name' => $cat['name'], 'inps' => (int) $cat['inps'], 'irps' => (int) $cat['irps'], 'irps_separate' => (int) $cat['irps_separate']];
                }
                $items[] = ['amount_cents' => $amount] + $tpl;
            }
        }
        // descontos por tipo (art. 203.º): "deductions" substitui a lista; "other_deductions" (versões anteriores) fica um desconto "outro"
        $deductions = null;
        if (array_key_exists('deductions', $d)) {
            $deductions = self::parseDeductions($d['deductions']);
            $in['other_deductions_cents'] = array_sum(array_column($deductions, 'amount_cents'));
        } elseif (array_key_exists('other_deductions', $d)) {
            if (trim((string) $d['other_deductions']) === '') {
                $in['other_deductions_cents'] = 0; // campo apagado = sem descontos
            }
            $deductions = $in['other_deductions_cents'] > 0 ? [['kind' => 'outro', 'description' => 'Outros descontos', 'reference' => null, 'amount_cents' => $in['other_deductions_cents']]] : [];
        }
        $run = ['inps_employee_bp' => $l['inps_employee_bp'], 'inps_employer_bp' => $l['inps_employer_bp'], 'irps_table' => $l['irps_table']];
        $manualAbsence = $in['absence_cents'];
        $in['absence_cents'] = $manualAbsence + $registered;
        $items = array_merge($items, $auto); // horas extra e complementos gerados dos registos mantêm-se
        $row = self::compute($in, $items, $e, $run) + ['notes' => trim((string) ($d['notes'] ?? $l['notes'] ?? '')) ?: null, 'absence_manual_cents' => $manualAbsence];
        $db->transaction(static function () use ($db, $lineId, $row, $items, $deductions) {
            if ($deductions !== null) {
                $db->run('DELETE FROM payroll_deductions WHERE line_id = ?', [$lineId]);
                foreach ($deductions as $x) {
                    $db->insert('payroll_deductions', ['line_id' => $lineId] + $x);
                }
            }
            $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
            $db->run("UPDATE payroll_lines SET $sets WHERE id = ?", [...array_values($row), $lineId]);
            $db->run('DELETE FROM payroll_line_items WHERE line_id = ?', [$lineId]);
            foreach ($items as $it) {
                $db->insert('payroll_line_items', ['line_id' => $lineId, 'item_id' => $it['item_id'] ?? null, 'name' => $it['name'], 'amount_cents' => (int) $it['amount_cents'],
                    'inps' => (int) $it['inps'], 'irps' => (int) $it['irps'], 'irps_separate' => (int) $it['irps_separate'],
                    'source' => $it['source'] ?? null, 'minutes' => $it['minutes'] ?? null, 'hourly_cents' => $it['hourly_cents'] ?? null, 'uplift_bp' => $it['uplift_bp'] ?? null]);
            }
        });
        return self::get($db, (int) $l['run_id']);
    }

    /**
     * Lista de descontos de uma linha [{kind, description, reference, amount}] (JSON ou array), validada.
     * O adiantamento pede a referência do documento assinado pelo trabalhador.
     * @return list<array{kind:string,description:?string,reference:?string,amount_cents:int}>
     */
    public static function parseDeductions(mixed $raw): array
    {
        $list = is_array($raw) ? $raw : json_decode((string) $raw, true);
        if (!is_array($list)) {
            throw new UserError('Lista de descontos inválida.');
        }
        $out = [];
        foreach ($list as $x) {
            if (!is_array($x)) {
                throw new UserError('Lista de descontos inválida.');
            }
            $amount = isset($x['amount_cents']) ? (int) $x['amount_cents'] : (trim((string) ($x['amount'] ?? '')) === '' ? 0 : Money::toCents((string) $x['amount']));
            $kind = (string) ($x['kind'] ?? '');
            $desc = trim((string) ($x['description'] ?? '')) ?: null;
            $ref = trim((string) ($x['reference'] ?? '')) ?: null;
            if ($amount === 0 && $kind === '' && !$desc) {
                continue;
            }
            if (!isset(self::DEDUCTION_KINDS[$kind])) {
                throw new UserError('Escolha o tipo de cada desconto.');
            }
            if ($amount <= 0) {
                throw new UserError('Indique o valor de cada desconto (maior do que zero).');
            }
            if ($kind === 'adiantamento' && !$ref) {
                throw new UserError('Indique a referência do documento do adiantamento assinado pelo trabalhador.');
            }
            if ($kind === 'outro' && !$desc) {
                throw new UserError('Descreva o "outro desconto" (o trabalhador tem de o ter autorizado por escrito).');
            }
            $out[] = ['kind' => $kind, 'description' => $desc ? mb_substr($desc, 0, 120) : null, 'reference' => $ref ? mb_substr($ref, 0, 80) : null, 'amount_cents' => $amount];
        }
        return $out;
    }

    // ------------------------------------------------------------------ assistente dos parâmetros

    /**
     * Estado do assistente dos Parâmetros fiscais do Pessoal: o que falta (taxas de INPS, tabela de IRPS, salário mínimo),
     * se o utilizador escolheu "Fazer mais tarde" nesta empresa (não volta a abrir sozinho) e se pode gravar (administrador).
     */
    /**
     * Taxa de INPS da entidade empregadora em vigor numa data. No REMPE é 0: essa contribuição está incluída no Tributo
     * Especial Unificado (art. 24.º, n.º 3 da Lei n.º 70/VIII/2014); a do trabalhador e o IRPS continuam.
     */
    public static function employerRate(Db $db, string $date): int
    {
        return Regime::isRempe($db, $date) ? 0 : FiscalParams::rate($db, 'inps_employer_bp', $date);
    }

    public static function setupStatus(Db $db): array
    {
        $fp = FiscalParams::all($db);
        $keys = Regime::isRempe($db) ? ['inps_employee_bp', 'irps_table', 'min_wage_cents'] : ['inps_employee_bp', 'inps_employer_bp', 'irps_table', 'min_wage_cents'];
        $missing = array_values(array_filter($keys, static fn($k) => $fp[$k]['value'] === null));
        return ['missing' => $missing, 'needed' => (bool) array_intersect($missing, ['inps_employee_bp', 'inps_employer_bp', 'irps_table']),
            'later' => $db->meta('payroll_setup_later') !== null, 'can_save' => !Auth::enabled() || Auth::role() === 'admin', 'rempe' => Regime::isRempe($db)];
    }

    // ------------------------------------------------------------------ simulador

    /**
     * Simulador "quanto custa contratar": não grava nada. Usa o mesmo cálculo do processamento (compute) com os parâmetros
     * fiscais em vigor na data indicada (hoje, por omissão).
     * - mode "gross": a partir do vencimento base ("base") e dos abonos ("items": [{item_id, amount}]).
     * - mode "net": procura o vencimento base que dá o líquido pretendido ("net"), com os mesmos abonos; o resultado fica a
     *   menos de 1 centavo acima do pretendido (o IRPS tem escalões, por isso procura-se por aproximações sucessivas).
     * - "irps_mode" tabela | taxa (com "irps" em %); "holiday"/"christmas" = somar subsídio de férias/de Natal ao custo anual
     *   (não são obrigatórios por lei), cada um igual ao vencimento base, com o INPS da entidade.
     */
    public static function simulate(Db $db, array $d): array
    {
        $date = (string) (($d['date'] ?? '') ?: date('Y-m-d'));
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new UserError('Data inválida.');
        }
        $mode = (string) (($d['irps_mode'] ?? '') ?: 'tabela');
        if (!in_array($mode, ['tabela', 'taxa'], true)) {
            throw new UserError('Modo de retenção de IRPS inválido.');
        }
        $rate = trim(str_replace([',', '%'], ['.', ''], (string) ($d['irps'] ?? '')));
        if ($mode === 'taxa' && ($rate === '' || !is_numeric($rate) || (float) $rate < 0 || (float) $rate > 100)) {
            throw new UserError('Indique a taxa de IRPS (entre 0 e 100%).');
        }
        $run = ['inps_employee_bp' => FiscalParams::rate($db, 'inps_employee_bp', $date), 'inps_employer_bp' => self::employerRate($db, $date),
            'irps_table' => $mode === 'tabela' ? FiscalParams::irpsTable($db, $date) : null];
        $e = ['name' => 'a simulação', 'irps_mode' => $mode, 'irps_bp' => $mode === 'taxa' ? (int) round((float) $rate * 100) : 0];
        $items = [];
        $raw = $d['items'] ?? [];
        $raw = is_array($raw) ? $raw : (json_decode((string) $raw, true) ?? []);
        foreach ($raw as $it) {
            $amount = isset($it['amount_cents']) ? (int) $it['amount_cents'] : (trim((string) ($it['amount'] ?? '')) === '' ? 0 : Money::toCents((string) $it['amount']));
            if ($amount === 0) {
                continue;
            }
            $cat = $db->one('SELECT * FROM payroll_items WHERE id = ?', [(int) ($it['item_id'] ?? 0)]);
            if (!$cat) {
                throw new UserError('Escolha o tipo de cada abono.');
            }
            if ($amount < 0) {
                throw new UserError('Os valores não podem ser negativos.');
            }
            $items[] = ['item_id' => (int) $cat['id'], 'name' => $cat['name'], 'amount_cents' => $amount, 'inps' => (int) $cat['inps'], 'irps' => (int) $cat['irps'], 'irps_separate' => (int) $cat['irps_separate']];
        }
        $calc = static fn(int $base) => self::compute(['base_cents' => $base, 'absence_cents' => 0, 'other_deductions_cents' => 0, 'irps_cents' => null], $items, $e, $run);
        $direction = (string) (($d['mode'] ?? '') ?: 'gross');
        if ($direction === 'net') {
            $target = trim((string) ($d['net'] ?? '')) === '' ? 0 : Money::toCents((string) $d['net']);
            if ($target <= 0) {
                throw new UserError('Indique o líquido pretendido.');
            }
            if ($calc(0)['net_cents'] >= $target) {
                throw new UserError('Os abonos já dão este líquido sem vencimento base: reduza os abonos ou aumente o líquido.');
            }
            $lo = 0;
            $hi = max(100, $target * 2);
            while ($calc($hi)['net_cents'] < $target) {
                $hi *= 2;
                if ($hi > 10 ** 13) {
                    throw new UserError('Não foi possível chegar a este líquido.');
                }
            }
            while ($hi - $lo > 1) { // o menor vencimento base com líquido >= pretendido
                $mid = intdiv($lo + $hi, 2);
                if ($calc($mid)['net_cents'] >= $target) {
                    $hi = $mid;
                } else {
                    $lo = $mid;
                }
            }
            $base = $hi;
        } elseif ($direction === 'gross') {
            $base = trim((string) ($d['base'] ?? '')) === '' ? 0 : Money::toCents((string) $d['base']);
            if ($base < 0) {
                throw new UserError('Os valores não podem ser negativos.');
            }
            if ($base === 0 && !$items) {
                throw new UserError('Indique o vencimento base.');
            }
        } else {
            throw new UserError('Sentido da simulação inválido.');
        }
        $l = $calc($base);
        $erOn = static fn(int $v) => intdiv($v * (int) $run['inps_employer_bp'] + 5000, 10000);
        $flag = static fn(string $k) => !empty($d[$k]) && !in_array($d[$k], ['0', 'false'], true);
        $monthCost = $l['gross_cents'] + $l['inps_employer_cents'];
        $extras = [];
        foreach (['holiday' => 'Subsídio de férias', 'christmas' => 'Subsídio de Natal (13.º mês)'] as $k => $label) {
            if ($flag($k)) {
                $extras[] = ['label' => $label, 'amount_cents' => $base, 'inps_employer_cents' => $erOn($base), 'cost_cents' => $base + $erOn($base)];
            }
        }
        return ['date' => $date, 'mode' => $direction, 'target_net_cents' => $direction === 'net' ? $target : null, 'irps_mode' => $mode,
            'inps_employee_bp' => (int) $run['inps_employee_bp'], 'inps_employer_bp' => (int) $run['inps_employer_bp'], 'items' => $items]
            + $l + ['month_cost_cents' => $monthCost, 'extras' => $extras, 'year_cost_cents' => 12 * $monthCost + array_sum(array_column($extras, 'cost_cents'))];
    }

    /** Volta a copiar as taxas de INPS e a tabela de IRPS dos Parâmetros fiscais para um processamento em rascunho e recalcula (o IRPS manual mantém-se). */
    public static function refreshRates(Db $db, int $id): array
    {
        $r = self::get($db, $id);
        if ($r['status'] !== 'rascunho') {
            throw new UserError('O processamento já foi lançado: anule o lançamento para o alterar.');
        }
        $last = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', (int) $r['year'], (int) $r['month'])));
        $emp = FiscalParams::rate($db, 'inps_employee_bp', $last);
        $er = self::employerRate($db, $last);
        $needsTable = (bool) array_filter($r['lines'], static fn($l) => $l['irps_mode'] === 'tabela' && !(int) $l['irps_manual']);
        $table = $needsTable ? FiscalParams::irpsTable($db, $last) : FiscalParams::get($db, 'irps_table', $last);
        $labour = Attendance::labourParams($db, $last);
        return $db->transaction(static function () use ($db, $id, $r, $emp, $er, $table, $labour) {
            $db->run('UPDATE payroll_runs SET inps_employee_bp = ?, inps_employer_bp = ?, irps_table = ?, labour = ? WHERE id = ?', [$emp, $er, $table ? json_encode($table) : null, json_encode($labour), $id]);
            // v20: recalcula cada linha com as faltas e horas extra registadas (valor-hora e acréscimos novos)
            foreach ($r['lines'] as $l) {
                Attendance::syncLine($db, (int) $l['id']);
            }
            $db->audit('pessoal.taxas_atualizadas', ['id' => $id]);
            return self::get($db, $id);
        });
    }

    /** Lança o processamento (diário SAL). */
    public static function post(Db $db, int $id): array
    {
        return $db->transaction(static function () use ($db, $id) {
            $r = self::get($db, $id);
            if ($r['status'] !== 'rascunho') {
                throw new UserError('Este processamento já foi lançado.');
            }
            $t = $r['totals'];
            if ($t['gross'] <= 0) {
                throw new UserError('O processamento não tem valores.');
            }
            $lines = [
                ['account' => FiscalParams::account($db, 'acc_payroll_cost'), 'debit_cents' => $t['gross'], 'credit_cents' => 0, 'description' => 'Remunerações (ilíquido)'],
                ['account' => FiscalParams::account($db, 'acc_payroll_charges'), 'debit_cents' => $t['inps_employer'], 'credit_cents' => 0, 'description' => 'INPS a cargo da entidade'],
                ['account' => FiscalParams::account($db, 'acc_inps'), 'debit_cents' => 0, 'credit_cents' => $t['inps_employee'] + $t['inps_employer'], 'description' => 'INPS (trabalhadores e entidade)'],
                ['account' => FiscalParams::account($db, 'acc_withholding_made'), 'debit_cents' => 0, 'credit_cents' => $t['irps'], 'description' => 'IRPS retido'],
            ];
            // descontos: uma linha por tipo (art. 203.º), todas na conta de outros descontos ao pessoal
            $other = FiscalParams::account($db, 'acc_payroll_other');
            $byKind = [];
            foreach ($r['lines'] as $l) {
                foreach ($l['deductions'] as $x) {
                    $byKind[$x['kind']] = ($byKind[$x['kind']] ?? 0) + (int) $x['amount_cents'];
                }
            }
            foreach (self::DEDUCTION_KINDS as $k => $label) {
                if (($byKind[$k] ?? 0) > 0) {
                    $lines[] = ['account' => $other, 'debit_cents' => 0, 'credit_cents' => $byKind[$k], 'description' => 'Descontos: ' . mb_strtolower(mb_substr($label, 0, 1)) . mb_substr($label, 1)];
                }
            }
            $rest = $t['other_deductions'] - array_sum($byKind); // linhas sem descontos por tipo (não devia acontecer depois da v18)
            if ($rest !== 0) {
                $lines[] = ['account' => $other, 'debit_cents' => 0, 'credit_cents' => $rest, 'description' => 'Outros descontos'];
            }
            $lines[] = ['account' => FiscalParams::account($db, 'acc_payroll_payable'), 'debit_cents' => 0, 'credit_cents' => $t['net'], 'description' => 'Remunerações líquidas a pagar'];
            $lines = array_values(array_filter($lines, static fn($l) => $l['debit_cents'] > 0 || $l['credit_cents'] > 0));
            $e = Ledger::saveEntry($db, ['date' => $r['date'], 'journal' => 'SAL', 'description' => sprintf('Processamento de salários %02d/%d', $r['month'], $r['year']),
                'document' => sprintf('SAL %d-%02d', $r['year'], $r['month']), 'source' => 'salarios', 'lines' => $lines, 'validate' => true]);
            // v20: prazos guardados no lançamento (um feriado alterado depois não os muda)
            $due = self::dueDate((int) $r['year'], (int) $r['month'], $db);
            $db->run("UPDATE payroll_runs SET status = 'lancado', entry_id = ?, salary_due_date = ?, inps_due_date = ?, irps_due_date = ? WHERE id = ?",
                [$e['id'], self::salaryDueDate((int) $r['year'], (int) $r['month'], $db), $due, $due, $id]);
            $db->audit('pessoal.processamento_lancado', ['id' => $id, 'lancamento' => $e['id']]);
            return self::get($db, $id);
        });
    }

    /** Regista o pagamento dos salários líquidos (débito 231, crédito caixa/banco). */
    public static function pay(Db $db, int $id, array $d): array
    {
        return $db->transaction(static function () use ($db, $id, $d) {
            $r = self::get($db, $id);
            if ($r['status'] !== 'lancado') {
                throw new UserError('Lance primeiro o processamento.');
            }
            if ((int) $r['historic']) {
                throw new UserError('Este mês é histórico: os salários e os pagamentos já estão na contabilidade.');
            }
            if ($r['payment_entry_id']) {
                throw new UserError('O pagamento destes salários já foi registado.');
            }
            $method = (string) (($d['payment_method'] ?? '') ?: 'TB');
            $cash = Sales::cashAccount($db, $method, preg_replace('/\D/', '', (string) ($d['cash_account'] ?? '')) ?: null);
            $date = (string) (($d['date'] ?? '') ?: $r['date']);
            $e = Ledger::saveEntry($db, ['date' => $date, 'journal' => $method === 'NU' ? 'CXA' : 'BCO', 'description' => sprintf('Pagamento de salários %02d/%d', $r['month'], $r['year']),
                'document' => sprintf('SAL %d-%02d', $r['year'], $r['month']), 'source' => 'salarios', 'validate' => true, 'lines' => [
                    ['account' => FiscalParams::account($db, 'acc_payroll_payable'), 'debit_cents' => $r['totals']['net'], 'credit_cents' => 0],
                    ['account' => $cash, 'debit_cents' => 0, 'credit_cents' => $r['totals']['net']],
                ]]);
            $db->run('UPDATE payroll_runs SET payment_entry_id = ? WHERE id = ?', [$e['id'], $id]);
            return self::get($db, $id);
        });
    }

    // ------------------------------------------------------------------ obrigações do dia 15 (INPS e IRPS)

    /**
     * Data-limite das obrigações de um mês: dia 15 do mês seguinte; se não for dia útil, passa para o dia útil seguinte.
     * Dia útil (calendário oficial, Holidays::isLegalWorkday): sem sábados, domingos e feriados gravados para esse ano.
     * Sem $db, ou se o ano não tiver feriados gravados, só o 15 de agosto conta como feriado (regra das versões anteriores).
     */
    public static function dueDate(int $year, int $month, ?Db $db = null): string
    {
        $t = mktime(12, 0, 0, $month + 1, 15, $year);
        while (!self::legalWorkday($t, $db)) {
            $t += 86400;
        }
        return date('Y-m-d', $t);
    }

    /**
     * Prazo de pagamento dos salários de um mês: último dia útil desse mês (art. 200.º do Código Laboral), com os mesmos
     * dias úteis que em dueDate.
     */
    public static function salaryDueDate(int $year, int $month, ?Db $db = null): string
    {
        $t = mktime(12, 0, 0, $month + 1, 0, $year);
        while (!self::legalWorkday($t, $db)) {
            $t -= 86400;
        }
        return date('Y-m-d', $t);
    }

    private static function legalWorkday(int $t, ?Db $db): bool
    {
        if ($db !== null) {
            return Holidays::isLegalWorkday($db, date('Y-m-d', $t));
        }
        return (int) date('N', $t) < 6 && date('m-d', $t) !== '08-15';
    }

    /**
     * Obrigações de um processamento: salários líquidos (até ao último dia útil do mês, art. 200.º), INPS (trabalhador + entidade)
     * e IRPS retido (dia 15 do mês seguinte), com a data-limite e o estado.
     */
    private static function runObligations(Db $db, array $r): array
    {
        $today = date('Y-m-d');
        $out = [];
        $kinds = [
            // v20: os lançados usam os prazos guardados no lançamento; os restantes, o calendário de hoje
            'salarios' => ['Salários líquidos', $r['totals']['net'], ($r['salary_due_date'] ?? null) ?: self::salaryDueDate((int) $r['year'], (int) $r['month'], $db), 'payment_entry_id'],
            'inps' => ['INPS (trabalhador + entidade)', $r['totals']['inps_employee'] + $r['totals']['inps_employer'], ($r['inps_due_date'] ?? null) ?: self::dueDate((int) $r['year'], (int) $r['month'], $db), 'inps_payment_entry_id'],
            'irps' => ['IRPS retido', $r['totals']['irps'], ($r['irps_due_date'] ?? null) ?: self::dueDate((int) $r['year'], (int) $r['month'], $db), 'irps_payment_entry_id'],
        ];
        foreach ($kinds as $k => [$label, $amount, $due, $col]) {
            $entry = $r[$col] ? $db->one('SELECT id, journal, number, date FROM entries WHERE id = ?', [$r[$col]]) : null;
            $status = match (true) {
                $r['status'] !== 'lancado' => 'rascunho',
                (bool) (int) $r['historic'] => 'historico', // pago e registado fora do Pessoal
                $amount <= 0 => 'sem_valor',
                $entry !== null => 'pago',
                $today > $due => 'atraso',
                default => 'por_pagar',
            };
            $out[$k] = ['kind' => $k, 'label' => $label, 'amount' => $amount, 'due' => $due, 'status' => $status, 'entry' => $entry,
                'late' => $entry !== null && $entry['date'] > $due];
        }
        // v0.29: a DPR do mês (declaração, não pagamento): por exportar / exportada, com o mesmo prazo do IRPS
        $d = Dpr::monthStatus($db, (int) $r['year'], (int) $r['month'], $today, $out['irps']['due']);
        $out['dpr'] = ['kind' => 'dpr', 'label' => 'DPR (declaração de rendimentos e retenções)', 'amount' => null, 'due' => $d['due'],
            'status' => $r['status'] !== 'lancado' ? 'rascunho' : ((int) $r['historic'] ? 'historico' : $d['status']), 'entry' => null, 'late' => $d['late'], 'exported_at' => $d['exported_at']];
        return $out;
    }

    /** Pagamentos de todos os processamentos lançados de um ano: salários, INPS e IRPS (o que falta pagar primeiro). */
    public static function obligations(Db $db, ?int $year = null): array
    {
        $rows = [];
        foreach ($db->all("SELECT id FROM payroll_runs WHERE status = 'lancado'" . ($year ? ' AND year = ?' : '') . ' ORDER BY year, month', $year ? [$year] : []) as $x) {
            $r = self::get($db, (int) $x['id']);
            foreach ($r['obligations'] as $o) {
                if (in_array($o['status'], ['sem_valor', 'rascunho', 'historico'], true)) {
                    continue;
                }
                $rows[] = $o + ['run_id' => (int) $r['id'], 'year' => (int) $r['year'], 'month' => (int) $r['month']];
            }
        }
        $order = ['atraso' => 0, 'por_pagar' => 1, 'por_exportar' => 1, 'pago' => 2, 'exportada' => 2];
        $kindOrder = ['salarios' => 0, 'inps' => 1, 'irps' => 2, 'dpr' => 3];
        usort($rows, static fn($a, $b) => [$order[$a['status']] ?? 3, $a['due'], $kindOrder[$a['kind']] ?? 3] <=> [$order[$b['status']] ?? 3, $b['due'], $kindOrder[$b['kind']] ?? 3]);
        return $rows;
    }

    /** Regista a entrega ao Estado do INPS (débito 245) ou do IRPS retido (débito 242) de um processamento, contra caixa/banco. */
    public static function payObligation(Db $db, int $id, string $kind, array $d): array
    {
        if ($kind === 'salarios') {
            return self::pay($db, $id, $d);
        }
        if (!in_array($kind, ['inps', 'irps'], true)) {
            throw new UserError('Obrigação inválida.');
        }
        return $db->transaction(static function () use ($db, $id, $kind, $d) {
            $r = self::get($db, $id);
            if ($r['status'] !== 'lancado') {
                throw new UserError('Lance primeiro o processamento.');
            }
            if ((int) $r['historic']) {
                throw new UserError('Este mês é histórico: os salários e os pagamentos já estão na contabilidade.');
            }
            $o = $r['obligations'][$kind];
            if ($o['entry']) {
                throw new UserError("O pagamento do {$o['label']} deste mês já foi registado.");
            }
            if ($o['amount'] <= 0) {
                throw new UserError("Não há {$o['label']} a pagar neste mês.");
            }
            $method = (string) (($d['payment_method'] ?? '') ?: 'TB');
            $cash = Sales::cashAccount($db, $method, preg_replace('/\D/', '', (string) ($d['cash_account'] ?? '')) ?: null);
            $date = (string) (($d['date'] ?? '') ?: date('Y-m-d'));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
                throw new UserError('Data inválida.');
            }
            if ($date < $r['date']) {
                throw new UserError('A data do pagamento é anterior à do processamento.');
            }
            $account = FiscalParams::account($db, $kind === 'inps' ? 'acc_inps' : 'acc_withholding_made');
            $name = $kind === 'inps' ? 'INPS' : 'IRPS retido';
            $e = Ledger::saveEntry($db, ['date' => $date, 'journal' => $method === 'NU' ? 'CXA' : 'BCO', 'description' => sprintf('Pagamento %s de %02d/%d', $name, $r['month'], $r['year']),
                'document' => sprintf('%s %d-%02d', strtoupper($kind), $r['year'], $r['month']), 'source' => 'salarios', 'validate' => true, 'lines' => [
                    ['account' => $account, 'debit_cents' => $o['amount'], 'credit_cents' => 0],
                    ['account' => $cash, 'debit_cents' => 0, 'credit_cents' => $o['amount']],
                ]]);
            $db->run("UPDATE payroll_runs SET {$kind}_payment_entry_id = ? WHERE id = ?", [$e['id'], $id]);
            $db->audit('pessoal.obrigacao_paga', ['id' => $id, 'obrigacao' => $kind, 'lancamento' => $e['id']]);
            return self::get($db, $id);
        });
    }

    /** Anula o lançamento (estorno) e volta a rascunho; recusado depois de pago (salários, INPS ou IRPS). */
    public static function unpost(Db $db, int $id): array
    {
        return $db->transaction(static function () use ($db, $id) {
            $r = self::get($db, $id);
            if ($r['status'] !== 'lancado') {
                throw new UserError('O processamento não está lançado.');
            }
            if ((int) $r['historic']) {
                throw new UserError('Este mês é histórico e não tem lançamento próprio. Pode apagá-lo do Pessoal: a contabilidade não muda.');
            }
            if ($r['payment_entry_id']) {
                throw new UserError('Os salários deste mês já foram pagos: o processamento já não pode ser anulado.');
            }
            if ($r['inps_payment_entry_id'] || $r['irps_payment_entry_id']) {
                throw new UserError('O INPS ou o IRPS deste mês já foram pagos: o processamento já não pode ser anulado.');
            }
            Ledger::reverseEntry($db, (int) $r['entry_id']);
            $db->run("UPDATE payroll_runs SET status = 'rascunho', entry_id = NULL, salary_due_date = NULL, inps_due_date = NULL, irps_due_date = NULL WHERE id = ?", [$id]);
            return self::get($db, $id);
        });
    }

    public static function delete(Db $db, int $id): void
    {
        $r = $db->one('SELECT year, month, status, historic FROM payroll_runs WHERE id = ?', [$id]);
        if (!$r || ($r['status'] !== 'rascunho' && !(int) $r['historic'])) {
            throw new UserError('Só se apaga um processamento em rascunho.');
        }
        $db->run('DELETE FROM payroll_runs WHERE id = ?', [$id]);
        if ((int) $r['historic']) {
            $db->audit('pessoal.historico_apagado', ['mes' => sprintf('%02d/%d', $r['month'], $r['year'])]);
        }
    }

    /** Recibo de vencimento (página A4). Com $autoprint abre logo a janela de impressão (guardar como PDF). */
    public static function payslipHtml(Db $db, int $lineId, bool $autoprint = false): string
    {
        $l = $db->one('SELECT l.id, r.year, r.month FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id WHERE l.id = ?', [$lineId]);
        if (!$l) {
            throw new UserError('Linha não encontrada.');
        }
        return self::page('Recibo de vencimento ' . self::esc((string) $db->value('SELECT e.name FROM payroll_lines l JOIN employees e ON e.id = l.employee_id WHERE l.id = ?', [$lineId])) . sprintf(' %02d/%d', $l['month'], $l['year']),
            self::payslipBody($db, $lineId), $autoprint);
    }

    /** Recibos de todos os trabalhadores de um processamento, um por página (para imprimir ou guardar num só PDF). */
    public static function payslipsHtml(Db $db, int $runId, bool $autoprint = false): string
    {
        $r = $db->one('SELECT * FROM payroll_runs WHERE id = ?', [$runId]);
        if (!$r) {
            throw new UserError('Processamento não encontrado.');
        }
        $ids = array_column($db->all('SELECT l.id FROM payroll_lines l JOIN employees e ON e.id = l.employee_id WHERE l.run_id = ? ORDER BY e.name', [$runId]), 'id');
        $pages = array_map(static fn($id) => '<section class="slip">' . self::payslipBody($db, (int) $id) . '</section>', $ids);
        return self::page(sprintf('Recibos de vencimento %02d/%d', $r['month'], $r['year']), implode("\n", $pages), $autoprint);
    }

    private static function esc(mixed $v): string
    {
        return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
    }

    private static function page(string $title, string $body, bool $autoprint): string
    {
        return '<!doctype html><html lang="pt"><head><meta charset="utf-8"><title>' . $title . '</title>
<style>body{font:13px system-ui,sans-serif;color:#1c2430;max-width:720px;margin:24px auto}h1{font-size:18px}table{width:100%;border-collapse:collapse}td{padding:5px 4px;border-bottom:1px solid #e3e7ec}.num{text-align:right}.tot td{font-weight:700;border-top:2px solid #1c2430}.muted{color:#5f6b7a;font-size:12px}.slip+.slip{break-before:page;margin-top:48px}.legal-id{margin-top:24px;padding-top:6px;border-top:1px solid #e3e7ec;color:#5f6b7a;font-size:11px}@media print{.np{display:none}}</style></head><body>
' . PrintPage::button() . '
' . $body . PrintPage::script($autoprint) . '</body></html>';
    }

    /** Conteúdo de um recibo de vencimento. */
    private static function payslipBody(Db $db, int $lineId): string
    {
        $l = $db->one('SELECT l.*, e.name, e.nif, e.inps_number, e.role, e.irps_mode, e.irps_bp, e.iban, r.year, r.month, r.date FROM payroll_lines l JOIN employees e ON e.id = l.employee_id JOIN payroll_runs r ON r.id = l.run_id WHERE l.id = ?', [$lineId]);
        $e = static fn($v) => self::esc($v);
        $m = static fn($c) => Money::format((int) $c);
        $row = static fn($label, $v, $neg = false) => (int) $v ? "<tr><td>{$label}</td><td class=num>" . ($neg ? '−' : '') . $m($v) . '</td></tr>' : '';
        $items = self::lineItems($db, $lineId);
        $itemRows = '';
        foreach ($items as $it) {
            // v20: horas extra com as horas, o valor-hora e o acréscimo (art. 207.º a 209.º)
            $how = $it['minutes'] !== null && $it['hourly_cents'] !== null
                ? ' <span class=muted>(' . Attendance::hm((int) $it['minutes']) . ' × ' . $m($it['hourly_cents']) . ' + ' . rtrim(rtrim(number_format((int) $it['uplift_bp'] / 100, 2, ',', ''), '0'), ',') . '%)</span>'
                : '';
            $itemRows .= $row($e($it['name']) . $how, $it['amount_cents']);
        }
        if (!$items) {
            // processamentos lançados antes da v0.10
            $itemRows = $row('Subsídios', $l['allowance_cents']) . $row('Outros abonos', $l['other_cents']);
        }
        $dedRows = '';
        $dedSum = 0;
        foreach ($db->all('SELECT * FROM payroll_deductions WHERE line_id = ? ORDER BY id', [$lineId]) as $x) {
            $label = $x['kind'] === 'outro' && $x['description'] ? $x['description'] : (self::DEDUCTION_KINDS[$x['kind']] ?? $x['kind']) . ($x['description'] ? ' · ' . $x['description'] : '');
            $dedRows .= $row($e($label) . ($x['reference'] ? ' <span class=muted>(' . $e($x['reference']) . ')</span>' : ''), $x['amount_cents'], true);
            $dedSum += (int) $x['amount_cents'];
        }
        $dedRows .= $row('Outros descontos', (int) $l['other_deductions_cents'] - $dedSum, true);
        // v20: faltas registadas, uma linha por registo que desconta, e as indicadas em valor
        $absRows = '';
        $detail = $l['absence_detail'] ? json_decode((string) $l['absence_detail'], true) : null;
        $regSum = 0;
        foreach ($detail['absences'] ?? [] as $a) {
            if ((int) $a['amount_cents'] <= 0) {
                continue;
            }
            $when = date('d/m', strtotime($a['from'])) . ($a['to'] !== $a['from'] ? '–' . date('d/m', strtotime($a['to'])) : '');
            $size = (int) $a['workdays'] > 0 ? ((int) $a['deducted_minutes'] === (int) $a['minutes'] ? $a['workdays'] . ' d' : Attendance::hm((int) $a['deducted_minutes'])) : Attendance::hm((int) $a['deducted_minutes']);
            $absRows .= $row('Faltas: ' . $e(mb_strtolower($a['label'])) . ' <span class=muted>(' . $when . ', ' . $size . ($a['period'] ? ', ' . $e(mb_strtolower($a['period'])) : '') . ')</span>', $a['amount_cents'], true);
            $regSum += (int) $a['amount_cents'];
        }
        $absRows .= $row($absRows === '' ? 'Faltas' : 'Outras faltas', (int) $l['absence_cents'] - $regSum, true);
        $hourly = $l['hourly_cents'] !== null && ($regSum > 0 || array_filter($items, static fn($it) => $it['minutes'] !== null))
            ? '<p class="muted">Valor-hora: ' . $m($l['hourly_cents']) . ' (retribuição × 12 ÷ (52 × horas semanais), art. 210.º do Código Laboral).</p>' : '';
        $days = $l['days'] !== null ? ' <span class=muted>(' . (int) $l['days'] . ' de ' . (int) $l['month_days'] . ' dias de contrato no mês)</span>' : '';
        $irpsHow = (int) $l['irps_manual'] ? 'indicado' : ($l['irps_mode'] === 'tabela' ? 'tabela de retenção' : 'taxa de ' . str_replace('.', ',', (string) ((int) $l['irps_bp'] / 100)) . '%');
        $period = sprintf('%02d/%d', $l['month'], $l['year']);
        $bases = (int) $l['inps_base_cents'] || (int) $l['irps_base_cents']
            ? '<p class="muted">Base de incidência do INPS: ' . $m($l['inps_base_cents']) . ' · base do IRPS: ' . $m($l['irps_base_cents'])
                . ((int) $l['irps_separate_base_cents'] ? ' · com retenção autónoma: ' . $m($l['irps_separate_base_cents']) : '') . '.</p>'
            : '';
        return '<h1>Recibo de vencimento · ' . $period . '</h1>
<p><b>' . $e(Company::firma($db)) . '</b> · NIF ' . $e($db->meta('company_nif')) . '</p>
<p>Trabalhador: <b>' . $e($l['name']) . '</b>' . ($l['role'] ? ' · categoria ' . $e($l['role']) : '') . '<br>NIF ' . ($l['nif'] ? $e($l['nif']) : '—') . ' · N.º INPS ' . ($l['inps_number'] ? $e($l['inps_number']) : '—')
            . ($l['iban'] ? '<br>IBAN/NIB ' . $e(self::formatIban($l['iban'])) : '') . '</p>
<table><tr><td colspan=2><b>Abonos</b></td></tr>' . $row('Vencimento base' . $days, $l['base_cents']) . $itemRows
            . $absRows . '<tr class=tot><td>Total ilíquido</td><td class=num>' . $m($l['gross_cents']) . '</td></tr>
<tr><td colspan=2><b>Descontos</b></td></tr>' . $row('INPS', $l['inps_employee_cents'], true) . $row('IRPS (' . $irpsHow . ')', $l['irps_cents'], true) . $dedRows
            . '<tr class=tot><td>Líquido a receber</td><td class=num>' . $m($l['net_cents']) . ' ECV</td></tr></table>
' . $bases . $hourly . '<p class="muted">Encargo da entidade com o INPS: ' . $m($l['inps_employer_cents']) . '. Processado por IDEIA Contabilidade em ' . $e(date('d/m/Y', strtotime($l['date']))) . '.</p>
<p style="margin-top:48px">Recebi,&nbsp;&nbsp;________________________________</p>
' . Company::identityHtml($db);
    }

    // ------------------------------------------------------------------ transferências bancárias

    /**
     * Lista das transferências dos salários líquidos de um processamento: uma por trabalhador com líquido > 0.
     * Os que não têm IBAN/NIB ficam de fora (a pagar por outro meio) e são indicados à parte.
     */
    public static function transfers(Db $db, int $runId): array
    {
        $r = self::get($db, $runId);
        $ok = [];
        $missing = [];
        foreach ($r['lines'] as $l) {
            if ((int) $l['net_cents'] <= 0) {
                continue;
            }
            if (!$l['iban']) {
                $missing[] = ['name' => $l['name'], 'amount' => (int) $l['net_cents']];
                continue;
            }
            $ok[] = ['name' => $l['name'], 'nif' => $l['nif'], 'iban' => $l['iban'], 'amount' => (int) $l['net_cents']];
        }
        return ['year' => (int) $r['year'], 'month' => (int) $r['month'], 'reference' => sprintf('Salario %02d/%d', $r['month'], $r['year']),
            'company_iban' => (string) ($db->meta('company_bank') ?? ''), 'transfers' => $ok, 'missing' => $missing,
            'total' => array_sum(array_column($ok, 'amount')), 'count' => count($ok)];
    }

    /**
     * Ficheiro CSV das transferências (separador ";", decimais com vírgula, UTF-8 com BOM, abre no Excel).
     * Cada banco tem o seu formato de ficheiro de pagamentos em lote: este é um formato simples para importar ou copiar no homebanking.
     */
    public static function transfersCsv(Db $db, int $runId): string
    {
        $t = self::transfers($db, $runId);
        if (!$t['transfers']) {
            throw new UserError('Nenhum trabalhador deste processamento tem IBAN/NIB na ficha.');
        }
        $q = static fn(string $v) => '"' . str_replace('"', '""', DocExport::csvCell($v)) . '"';
        $lines = ['Nome;NIF;IBAN/NIB;Valor;Descritivo'];
        foreach ($t['transfers'] as $x) {
            $lines[] = implode(';', [$q($x['name']), $q((string) $x['nif']), $q($x['iban']), number_format($x['amount'] / 100, 2, ',', ''), $q($t['reference'])]);
        }
        $lines[] = implode(';', [$q('Total (' . $t['count'] . ')'), '', '', number_format($t['total'] / 100, 2, ',', ''), '']);
        return "\u{FEFF}" . implode("\r\n", $lines) . "\r\n";
    }
}
