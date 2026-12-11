<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Parâmetros fiscais da empresa: taxas legais (com data de vigência, tabela fiscal_rules, v17) e contas usadas nos
 * lançamentos automáticos (meta). As taxas ficam em branco até o contabilista as preencher ou confirmar: a aplicação
 * não grava valores que não foram confirmados.
 *
 * Cada taxa vale num intervalo de datas: o código pede-a pela data do documento ou do período (ex.: salários de
 * dezembro com a regra de dezembro, mesmo processados em janeiro). Ver docs/18 e docs/22.
 */
final class FiscalParams
{
    /** Parâmetros com data de vigência (os restantes, contas, não mudam com a lei). */
    public const RULE_KEYS = ['irpc_rate_bp', 'inps_employee_bp', 'inps_employer_bp', 'irps_table', 'min_wage_cents',
        // v0.16: limites do Código das Sociedades Comerciais (DL 2/2019), usados nos avisos legais (Company)
        'audit_turnover_cents', 'audit_employees', 'legal_reserve_min_lda_cents', 'legal_reserve_min_sa_cents',
        // v0.19: reserva legal, dividendos e entradas de capital (Profits, Partners)
        'legal_reserve_capital_bp', 'legal_reserve_profit_bp', 'dividend_min_bp', 'dividend_due_days', 'quota_min_cents', 'share_min_cents',
        'deferral_max_lda_bp', 'deferral_max_sa_bp', 'deferral_years_lda',
        // v0.18: TEU das empresas no REMPE (Lei n.º 70/VIII/2014), usados em Teu
        'teu_rate_bp', 'teu_micro_exempt_cents', 'teu_start_reduction_bp', 'teu_start_reduction_y2_small_bp', 'teu_pos_base_reduction_bp', 'teu_pos_min_share_bp',
        // v0.20: Código Laboral (faltas e horas extra), copiados para cada processamento
        'work_week_hours', 'overtime_bp', 'overtime_rest_bp', 'night_bp',
        // v0.22: férias (arts. 52.º e 56.º)
        'leave_days', 'leave_max_days'];

    /** Parâmetros que só aparecem a empresas que estão ou estiveram no REMPE. */
    public const REMPE_KEYS = ['teu_rate_bp', 'teu_micro_exempt_cents', 'teu_start_reduction_bp', 'teu_start_reduction_y2_small_bp', 'teu_pos_base_reduction_bp',
        'teu_pos_min_share_bp', 'acc_teu', 'acc_teu_cost'];

    /** Início das regras "desde sempre" (as que vieram dos Parâmetros fiscais antes da v0.14). */
    public const ALWAYS = '0000-01-01';

    /** Pasta dos pacotes de regras publicados pela IDEIA (os testes podem apontar para outra). */
    public static ?string $packDir = null;

    /** chave => [descrição, tipo (rate|money|count|table|account), valor por omissão] */
    public const DEFS = [
        'irpc_rate_bp' => ['Taxa de IRPC (estimativa do imposto)', 'rate', null],
        'inps_employee_bp' => ['INPS a cargo do trabalhador', 'rate', null],
        'inps_employer_bp' => ['INPS a cargo da entidade empregadora', 'rate', null],
        'irps_table' => ['Tabela de retenção de IRPS (trabalho dependente)', 'table', null],
        'min_wage_cents' => ['Salário mínimo nacional (mensal)', 'money', null],
        'audit_turnover_cents' => ['Revisão legal de contas (Lda sem fiscal): volume de negócios acima de', 'money', null],
        'audit_employees' => ['Revisão legal de contas (Lda sem fiscal): trabalhadores acima de', 'count', null],
        'legal_reserve_min_lda_cents' => ['Reserva legal mínima das sociedades por quotas', 'money', null],
        'legal_reserve_min_sa_cents' => ['Reserva legal mínima das sociedades anónimas', 'money', null],
        'legal_reserve_capital_bp' => ['Reserva legal: parte do capital social a atingir', 'rate', null],
        'legal_reserve_profit_bp' => ['Reserva legal: parte do lucro a afetar por ano até a atingir', 'rate', null],
        'dividend_min_bp' => ['Dividendo mínimo (parte do lucro distribuível, salvo cláusula ou maioria de 3/4)', 'rate', null],
        'dividend_due_days' => ['Dias para pagar os dividendos depois da deliberação', 'count', null],
        'quota_min_cents' => ['Valor nominal mínimo de uma quota', 'money', null],
        'share_min_cents' => ['Valor nominal mínimo de uma ação', 'money', null],
        'deferral_max_lda_bp' => ['Sociedade por quotas: parte máxima das entradas em dinheiro que pode ser diferida', 'rate', null],
        'deferral_max_sa_bp' => ['Sociedade anónima: parte máxima do valor das ações que pode ser diferida', 'rate', null],
        'deferral_years_lda' => ['Sociedade por quotas: prazo máximo das entradas diferidas (anos)', 'count', null],
        'work_week_hours' => ['Período normal de trabalho (horas por semana, art. 149.º)', 'count', null],
        'overtime_bp' => ['Acréscimo das horas extra em dia útil (mínimo 35%, art. 207.º)', 'rate', null],
        'overtime_rest_bp' => ['Acréscimo do trabalho em dia de descanso ou feriado (mínimo 100%, art. 208.º)', 'rate', null],
        'night_bp' => ['Acréscimo do trabalho nocturno, 22 h às 6 h (mínimo 25%, arts. 169.º e 174.º)', 'rate', null],
        'leave_days' => ['Férias: dias úteis por ano de serviço (art. 52.º)', 'count', null],
        'leave_max_days' => ['Férias: máximo de dias úteis acumulados (art. 56.º)', 'count', null],
        'teu_rate_bp' => ['REMPE: taxa do Tributo Especial Unificado (TEU)', 'rate', null],
        'teu_micro_exempt_cents' => ['REMPE: micro empresa isenta de TEU com volume de negócios anual até', 'money', null],
        'teu_start_reduction_bp' => ['REMPE: redução do TEU no início de atividade (1.º ano; 2.º ano da micro)', 'rate', null],
        'teu_start_reduction_y2_small_bp' => ['REMPE: redução do TEU no 2.º ano da pequena empresa', 'rate', null],
        'teu_pos_base_reduction_bp' => ['REMPE: redução do volume de negócios com o incentivo POS', 'rate', null],
        'teu_pos_min_share_bp' => ['REMPE: parte mínima recebida por cartão para o incentivo POS (mais de)', 'rate', null],
        'acc_withholding_suffered' => ['Retenções sofridas pela empresa (clientes retêm)', 'account', '241'],
        'acc_withholding_made' => ['Retenções feitas pela empresa (fornecedores e pessoal)', 'account', '242'],
        'acc_fx_loss' => ['Diferenças de câmbio desfavoráveis', 'account', '698'],
        'acc_fx_gain' => ['Diferenças de câmbio favoráveis', 'account', '788'],
        'acc_irpc' => ['IRPC a pagar / a recuperar (estimativa)', 'account', '241'],
        'acc_payroll_payable' => ['Remunerações a pagar', 'account', '231'],
        'acc_payroll_cost' => ['Gasto com remunerações do pessoal', 'account', '632'],
        'acc_payroll_charges' => ['Gasto com encargos sobre remunerações (INPS entidade)', 'account', '635'],
        'acc_inps' => ['INPS a pagar', 'account', '245'],
        'acc_payroll_other' => ['Outros descontos ao pessoal', 'account', '238'],
        'acc_teu_cost' => ['REMPE: gasto com o TEU', 'account', '681'],
        'acc_teu' => ['REMPE: TEU a pagar', 'account', '2441'],
    ];

    // ------------------------------------------------------------------ leitura

    /**
     * Todos os parâmetros com o valor em vigor na data indicada (hoje, se nenhuma). As taxas trazem também
     * valid_from/valid_to/origin/source da regra que se aplicou.
     */
    public static function all(Db $db, ?string $date = null): array
    {
        $rules = self::hasRules($db);
        $day = self::day($date ?? date('Y-m-d'));
        $out = [];
        foreach (self::DEFS as $k => [$label, $type, $def]) {
            if ($rules && in_array($k, self::RULE_KEYS, true)) {
                $r = self::ruleAt($db, $k, $day);
                $out[$k] = ['label' => $label, 'type' => $type, 'value' => $r ? json_decode((string) $r['value'], true) : null, 'default' => $def,
                    'valid_from' => $r ? ($r['valid_from'] === self::ALWAYS ? null : $r['valid_from']) : null, 'valid_to' => $r['valid_to'] ?? null,
                    'origin' => $r['origin'] ?? null, 'source' => $r['source'] ?? null];
                continue;
            }
            $v = $db->meta('fp_' . $k);
            $set = $v !== null && $v !== '';
            $value = match ($type) {
                'rate', 'money', 'count' => $set ? (int) $v : null,
                'table' => $set ? json_decode((string) $v, true) : null,
                default => $set ? $v : $def,
            };
            $out[$k] = ['label' => $label, 'type' => $type, 'value' => $value, 'default' => $def];
        }
        return $out;
    }

    /** Histórico de todas as regras com data, por chave e data de início. */
    public static function rules(Db $db): array
    {
        if (!self::hasRules($db)) {
            return [];
        }
        return array_map(static fn($r) => [
            'id' => (int) $r['id'], 'key' => $r['key'], 'label' => self::DEFS[$r['key']][0] ?? $r['key'], 'type' => self::DEFS[$r['key']][1] ?? 'rate',
            'valid_from' => $r['valid_from'] === self::ALWAYS ? null : $r['valid_from'], 'valid_to' => $r['valid_to'],
            'value' => json_decode((string) $r['value'], true), 'source' => $r['source'], 'origin' => $r['origin'],
            'created_by' => $r['created_by'], 'created_at' => $r['created_at'],
        ], $db->all('SELECT * FROM fiscal_rules ORDER BY key, valid_from'));
    }

    /** Regra de uma chave em vigor num dia (AAAA-MM-DD), ou null. */
    public static function ruleAt(Db $db, string $key, string $day): ?array
    {
        return $db->one('SELECT * FROM fiscal_rules WHERE key = ? AND valid_from <= ? AND (valid_to IS NULL OR valid_to >= ?)
            ORDER BY valid_from DESC LIMIT 1', [$key, $day, $day]) ?: null;
    }

    public static function hasRules(Db $db): bool
    {
        return (bool) $db->value("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'fiscal_rules'");
    }

    /** Data AAAA-MM-DD (aceita data-hora ou dd/mm/aaaa), com um desvio opcional em dias. */
    public static function day(string $date, int $delta = 0): string
    {
        $date = trim($date);
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $date, $m)) {
            $date = "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        $date = substr($date, 0, 10);
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new UserError('Data inválida: ' . $date);
        }
        if ($delta === 0 || $date === self::ALWAYS) {
            return $date;
        }
        return (new \DateTimeImmutable($date))->modify(($delta > 0 ? '+' : '') . $delta . ' day')->format('Y-m-d');
    }

    // ------------------------------------------------------------------ escrita

    /**
     * Grava o valor de uma regra a partir de $from (inclusive). A regra que estava em vigor nesse dia passa a acabar na
     * véspera; a nova acaba na véspera da regra seguinte (se houver). Mesma data de início = corrige o valor.
     * $value null apaga a regra que começa em $from e a anterior passa a cobrir o período dela.
     */
    public static function setRule(Db $db, string $key, string $from, mixed $value, string $origin = 'manual', ?string $source = null): void
    {
        if (!in_array($key, self::RULE_KEYS, true)) {
            throw new UserError('Parâmetro sem data de vigência: ' . $key);
        }
        $from = $from === self::ALWAYS ? $from : self::day($from);
        $same = $db->one('SELECT * FROM fiscal_rules WHERE key = ? AND valid_from = ?', [$key, $from]);
        if ($value === null) {
            if (!$same) {
                return;
            }
            $db->run('DELETE FROM fiscal_rules WHERE id = ?', [$same['id']]);
            if ($from !== self::ALWAYS) {
                $db->run('UPDATE fiscal_rules SET valid_to = ? WHERE key = ? AND valid_to = ?', [$same['valid_to'], $key, self::day($from, -1)]);
            }
            return;
        }
        $json = json_encode($value, JSON_UNESCAPED_UNICODE);
        if ($same) {
            $db->run('UPDATE fiscal_rules SET value = ?, origin = ?, source = COALESCE(?, source), created_by = ?, created_at = datetime(\'now\',\'localtime\') WHERE id = ?',
                [$json, $origin, $source, Auth::author(), $same['id']]);
            return;
        }
        $next = $db->value('SELECT MIN(valid_from) FROM fiscal_rules WHERE key = ? AND valid_from > ?', [$key, $from]);
        if ($from !== self::ALWAYS) {
            $db->run('UPDATE fiscal_rules SET valid_to = ? WHERE key = ? AND valid_from < ? AND (valid_to IS NULL OR valid_to >= ?)',
                [self::day($from, -1), $key, $from, $from]);
        }
        $db->insert('fiscal_rules', ['key' => $key, 'valid_from' => $from, 'valid_to' => $next ? self::day((string) $next, -1) : null,
            'value' => $json, 'source' => $source, 'origin' => $origin, 'created_by' => Auth::author()]);
    }

    /** Apaga uma regra (a anterior passa a cobrir o período dela). */
    public static function deleteRule(Db $db, int $id): array
    {
        $r = $db->one('SELECT * FROM fiscal_rules WHERE id = ?', [$id]);
        if (!$r) {
            throw new UserError('Regra não encontrada.');
        }
        $db->transaction(static function () use ($db, $r) {
            self::setRule($db, $r['key'], $r['valid_from'], null);
            $db->audit('parametros.regra_apagada', ['chave' => $r['key'], 'desde' => $r['valid_from'], 'valor' => json_decode((string) $r['value'], true)]);
        });
        return ['rules' => self::rules($db), 'pending' => self::pendingRules($db)];
    }

    /** v17: as taxas dos Parâmetros fiscais (meta fp_*) passam a regras "desde sempre". */
    public static function migrateV17(Db $db): void
    {
        foreach (self::RULE_KEYS as $k) {
            $v = $db->meta('fp_' . $k);
            if ($v === null || $v === '') {
                continue;
            }
            $value = self::DEFS[$k][1] === 'table' ? json_decode((string) $v, true) : (int) $v;
            if ($value !== null && !$db->value('SELECT 1 FROM fiscal_rules WHERE key = ?', [$k])) {
                $db->insert('fiscal_rules', ['key' => $k, 'valid_from' => self::ALWAYS, 'valid_to' => null, 'value' => json_encode($value, JSON_UNESCAPED_UNICODE),
                    'source' => 'Parâmetros fiscais (antes da versão 0.14)', 'origin' => 'manual', 'created_by' => 'migração v17']);
            }
            $db->setMeta('fp_' . $k, null);
        }
    }


    // ------------------------------------------------------------------ pacotes de regras publicados pela IDEIA

    /** Pacotes de regras (resources/regras/*.json), por ordem do nome. */
    public static function packs(): array
    {
        $dir = self::$packDir ?? IDEIA_ROOT . '/resources/regras';
        $out = [];
        foreach (glob($dir . '/*.json') ?: [] as $f) {
            $p = json_decode((string) file_get_contents($f), true);
            if (!is_array($p) || !preg_match('/^[a-z0-9-]+$/', (string) ($p['id'] ?? '')) || !is_array($p['regras'] ?? null)) {
                continue;
            }
            $rules = [];
            foreach ($p['regras'] as $r) {
                $k = (string) ($r['chave'] ?? '');
                $from = $r['vigente_de'] ?? null;
                if (!in_array($k, self::RULE_KEYS, true) || ($from !== null && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $from)) || !array_key_exists('valor', $r)) {
                    continue;
                }
                $rules[] = ['id' => $p['id'] . ':' . $k . ':' . ($from ?? 'sempre'), 'pack' => $p['id'], 'key' => $k, 'label' => self::DEFS[$k][0], 'type' => self::DEFS[$k][1],
                    'valid_from' => $from, 'value' => $r['valor'], 'source' => (string) ($r['fonte'] ?? $p['fonte'] ?? '')];
            }
            $out[] = ['id' => $p['id'], 'title' => (string) ($p['titulo'] ?? $p['id']), 'source' => (string) ($p['fonte'] ?? ''), 'rules' => $rules];
        }
        return $out;
    }

    /**
     * Valores publicados em vigor hoje (pacotes sem data e regras com data já passada): servem para o botão
     * "Preencher com os valores publicados". A aplicação nunca os grava sozinha.
     */
    public static function published(): array
    {
        $today = date('Y-m-d');
        $out = [];
        $sources = [];
        foreach (self::packs() as $p) {
            foreach ($p['rules'] as $r) {
                $from = $r['valid_from'] ?? self::ALWAYS;
                if ($from <= $today && (!isset($out[$r['key']]) || $from >= $out[$r['key']][0])) {
                    $out[$r['key']] = [$from, $r['value']];
                    $sources[$p['id']] = $p['source'];
                }
            }
        }
        return array_map(static fn($x) => $x[1], $out) + ['source' => implode(' ', array_unique($sources))];
    }

    /**
     * Regras com data publicadas pela IDEIA e ainda por decidir nesta empresa (a confirmar ou ignorar pelo contabilista).
     * As que já estão iguais na empresa contam como confirmadas.
     */
    public static function pendingRules(Db $db): array
    {
        if (!self::hasRules($db)) {
            return [];
        }
        $decided = json_decode((string) $db->meta('regras_decididas'), true) ?: [];
        $rempe = self::everRempe($db);
        $out = [];
        foreach (self::packs() as $p) {
            foreach ($p['rules'] as $r) {
                if ($r['valid_from'] === null || isset($decided[$r['id']]) || (!$rempe && in_array($r['key'], self::REMPE_KEYS, true))) {
                    continue;
                }
                $have = $db->one('SELECT value FROM fiscal_rules WHERE key = ? AND valid_from = ?', [$r['key'], $r['valid_from']]);
                if ($have && json_decode((string) $have['value'], true) == $r['value']) {
                    continue;
                }
                $cur = self::ruleAt($db, $r['key'], $r['valid_from']);
                $out[] = $r + ['pack_title' => $p['title'], 'current' => $cur ? json_decode((string) $cur['value'], true) : null];
            }
        }
        usort($out, static fn($a, $b) => strcmp($a['valid_from'] . $a['key'], $b['valid_from'] . $b['key']));
        return $out;
    }

    /** A empresa está ou já esteve no REMPE? (as regras do TEU só lhe interessam a ela) */
    public static function everRempe(Db $db): bool
    {
        return in_array(Regime::REMPE, array_column(Regime::history($db), 'regime'), true);
    }

    /** Confirma (grava a partir da data indicada no pacote) ou ignora uma regra publicada. */
    public static function decideRule(Db $db, string $id, bool $accept): array
    {
        $rule = null;
        foreach (self::packs() as $p) {
            foreach ($p['rules'] as $r) {
                if ($r['id'] === $id && $r['valid_from'] !== null) {
                    $rule = $r;
                }
            }
        }
        if ($rule === null) {
            throw new UserError('Esta regra publicada já não existe nesta versão do programa.');
        }
        $db->transaction(static function () use ($db, $rule, $accept) {
            if ($accept) {
                self::setRule($db, $rule['key'], $rule['valid_from'], $rule['value'], 'pacote:' . $rule['pack'], $rule['source']);
            }
            $decided = json_decode((string) $db->meta('regras_decididas'), true) ?: [];
            $decided[$rule['id']] = ['decisao' => $accept ? 'confirmada' : 'ignorada', 'por' => Auth::author(), 'em' => date('Y-m-d H:i:s')];
            $db->setMeta('regras_decididas', json_encode($decided, JSON_UNESCAPED_UNICODE));
            $db->audit($accept ? 'parametros.regra_confirmada' : 'parametros.regra_ignorada', ['chave' => $rule['key'], 'desde' => $rule['valid_from'], 'pacote' => $rule['pack']]);
        });
        return ['pending' => self::pendingRules($db), 'rules' => self::rules($db)];
    }

    /** Tabela de retenção de IRPS obrigatória para o cálculo pela fórmula. */
    public static function irpsTable(Db $db, ?string $date = null): array
    {
        $t = self::get($db, 'irps_table', $date);
        if (!is_array($t) || empty($t['brackets'])) {
            throw new UserError('Defina primeiro a "Tabela de retenção de IRPS"' . self::inForce($date) . ' em Empresa e cópias → Parâmetros fiscais (ou indique uma taxa fixa na ficha do trabalhador).');
        }
        return $t;
    }

    /**
     * Valida e normaliza a tabela de retenção: escalões por ordem crescente, o último sem limite, taxas entre 0 e 100%.
     * Aceita valores em centavos/pontos base (upto_cents, rate_bp, deduct_cents) ou em texto (upto, rate, deduct: "80 000", "14", "5 125").
     */
    public static function normalizeIrpsTable(array $t): array
    {
        $rows = [];
        foreach (array_values($t['brackets'] ?? []) as $i => $b) {
            $upto = array_key_exists('upto_cents', $b) ? ($b['upto_cents'] === null ? null : (int) $b['upto_cents'])
                : (trim((string) ($b['upto'] ?? '')) === '' ? null : Money::toCents((string) $b['upto']));
            $rateRaw = array_key_exists('rate_bp', $b) ? null : str_replace([',', '%', ' '], ['.', '', ''], trim((string) ($b['rate'] ?? '')));
            if ($rateRaw === '' && $upto === null && trim((string) ($b['deduct'] ?? '')) === '') {
                continue; // linha vazia
            }
            if ($rateRaw !== null && !is_numeric($rateRaw)) {
                throw new UserError('Tabela de IRPS: indique a taxa de cada escalão.');
            }
            $rate = $rateRaw === null ? (int) $b['rate_bp'] : (int) round((float) $rateRaw * 100);
            $deduct = array_key_exists('deduct_cents', $b) ? (int) $b['deduct_cents'] : (trim((string) ($b['deduct'] ?? '')) === '' ? 0 : Money::toCents((string) $b['deduct']));
            if ($rate < 0 || $rate > 10000) {
                throw new UserError('Tabela de IRPS: as taxas têm de estar entre 0 e 100%.');
            }
            if ($deduct < 0 || ($upto !== null && $upto <= 0)) {
                throw new UserError('Tabela de IRPS: os limites e as parcelas a abater não podem ser negativos.');
            }
            $rows[] = ['upto_cents' => $upto, 'rate_bp' => $rate, 'deduct_cents' => $deduct];
        }
        if (!$rows) {
            return [];
        }
        foreach ($rows as $i => $r) {
            $last = $i === count($rows) - 1;
            if ($last !== ($r['upto_cents'] === null)) {
                throw new UserError('Tabela de IRPS: só o último escalão fica sem limite ("até" em branco).');
            }
            if ($i > 0 && !$last && $r['upto_cents'] <= $rows[$i - 1]['upto_cents']) {
                throw new UserError('Tabela de IRPS: os limites dos escalões têm de ser crescentes.');
            }
        }
        $min = array_key_exists('min_cents', $t) ? (int) $t['min_cents'] : (trim((string) ($t['min'] ?? '')) === '' ? 0 : Money::toCents((string) $t['min']));
        if ($min < 0) {
            throw new UserError('Tabela de IRPS: o mínimo de retenção não pode ser negativo.');
        }
        return ['brackets' => $rows, 'min_cents' => $min];
    }

    /** Retenção mensal pela tabela: taxa × R − parcela a abater, ao centavo; ≤ 0 → 0; abaixo do mínimo → mínimo. */
    public static function irpsWithholding(array $table, int $baseCents): int
    {
        if ($baseCents <= 0) {
            return 0;
        }
        foreach ($table['brackets'] as $b) {
            if ($b['upto_cents'] === null || $baseCents <= $b['upto_cents']) {
                $w = intdiv($baseCents * (int) $b['rate_bp'] + 5000, 10000) - (int) $b['deduct_cents'];
                if ($w <= 0) {
                    return 0;
                }
                return max($w, (int) ($table['min_cents'] ?? 0));
            }
        }
        return 0;
    }

    /** Valor de um parâmetro (taxa em pontos base ou código de conta); null se a taxa não estiver definida. */
    public static function get(Db $db, string $key, ?string $date = null): int|string|array|null
    {
        return self::all($db, $date)[$key]['value'] ?? null;
    }

    /** Taxa obrigatória para uma operação (na data indicada): erro claro se não houver nenhuma em vigor. */
    public static function rate(Db $db, string $key, ?string $date = null): int
    {
        $v = self::get($db, $key, $date);
        if ($v === null) {
            throw new UserError('Defina primeiro a taxa "' . self::DEFS[$key][0] . '"' . self::inForce($date) . ' em Empresa e cópias → Parâmetros fiscais.');
        }
        return (int) $v;
    }

    private static function inForce(?string $date): string
    {
        return $date === null || $date === '' ? '' : ' em vigor a ' . date('d/m/Y', strtotime($date));
    }

    /** Conta de movimento para um parâmetro de conta (erro claro se não existir ou tiver subcontas). */
    public static function account(Db $db, string $key): string
    {
        $acc = (string) self::get($db, $key);
        if (!Ledger::isMovementAccount($db, $acc)) {
            throw new UserError("A conta {$acc} (" . mb_strtolower(self::DEFS[$key][0]) . ') não existe ou não é de movimento. Altere-a em Empresa e cópias → Parâmetros fiscais.');
        }
        return $acc;
    }

    /**
     * Grava os parâmetros indicados (taxas em % com vírgula, ex. "21,5"; vazio apaga).
     * As taxas valem a partir de $in['valid_from'] (dd/mm/aaaa ou aaaa-mm-dd). Sem data, corrigem a regra em vigor hoje
     * (ou, se não houver nenhuma, ficam desde sempre). Só se grava o que mudou.
     */
    public static function save(Db $db, array $in): array
    {
        $from = trim((string) ($in['valid_from'] ?? ''));
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $from, $m)) {
            $from = "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        if ($from !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $from) || !checkdate((int) substr($from, 5, 2), (int) substr($from, 8, 2), (int) substr($from, 0, 4)))) {
            throw new UserError('Data de início inválida ("Em vigor a partir de").');
        }
        $current = self::all($db, $from !== '' ? $from : null);
        return $db->transaction(static function () use ($db, $in, $from, $current) {
        foreach (self::DEFS as $k => [$label, $type]) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $raw = is_array($in[$k]) ? 'array' : trim((string) $in[$k]);
            $isRule = in_array($k, self::RULE_KEYS, true);
            if ($raw === '') {
                if ($isRule) {
                    $rule = $from !== '' ? $db->one('SELECT * FROM fiscal_rules WHERE key = ? AND valid_from = ?', [$k, $from]) : self::ruleAt($db, $k, date('Y-m-d'));
                    if ($rule) {
                        self::setRule($db, $k, $rule['valid_from'], null);
                    }
                    continue;
                }
                $db->setMeta('fp_' . $k, null);
                continue;
            }
            if ($type === 'table') {
                $t = is_array($in[$k]) ? $in[$k] : json_decode($raw, true);
                if (!is_array($t)) {
                    throw new UserError("Valor inválido em \"{$label}\".");
                }
                $t = self::normalizeIrpsTable($t);
                self::putRule($db, $k, $t ?: null, $current[$k], $from);
            } elseif ($type === 'money') {
                $c = Money::toCents($raw);
                if ($c <= 0) {
                    throw new UserError("Valor inválido em \"{$label}\".");
                }
                self::putRule($db, $k, $c, $current[$k], $from);
            } elseif ($type === 'count') {
                if (!preg_match('/^\d{1,6}$/', $raw)) {
                    throw new UserError("Valor inválido em \"{$label}\": indique um número inteiro.");
                }
                self::putRule($db, $k, (int) $raw, $current[$k], $from);
            } elseif ($type === 'rate') {
                $n = str_replace([',', '%', ' '], ['.', '', ''], $raw);
                if (!is_numeric($n) || (float) $n < 0 || (float) $n > 100) {
                    throw new UserError("Taxa inválida em \"{$label}\": indique uma percentagem entre 0 e 100.");
                }
                self::putRule($db, $k, (int) round((float) $n * 100), $current[$k], $from);
            } else {
                $acc = preg_replace('/\D/', '', $raw) ?? '';
                if (!Ledger::isMovementAccount($db, $acc)) {
                    throw new UserError("A conta {$acc} (\"{$label}\") não existe ou não é de movimento.");
                }
                $db->setMeta('fp_' . $k, $acc);
            }
        }
        $db->audit('parametros.fiscais', array_intersect_key($in, self::DEFS) + ($from !== '' ? ['desde' => $from] : []));
        return self::all($db);
        });
    }

    /** Grava uma taxa só se mudou: com data, a partir dela; sem data, na regra em vigor hoje (ou desde sempre). */
    private static function putRule(Db $db, string $key, mixed $value, array $current, string $from): void
    {
        if ($value === null) {
            return;
        }
        if ($current['value'] == $value && ($from === '' || ($current['valid_from'] ?? null) === $from)) {
            return; // nada mudou
        }
        if ($from === '') {
            $rule = self::ruleAt($db, $key, date('Y-m-d'));
            $from = $rule['valid_from'] ?? self::ALWAYS;
        }
        self::setRule($db, $key, $from, $value);
    }
}
