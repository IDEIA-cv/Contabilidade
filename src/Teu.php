<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Tributo Especial Unificado (TEU) das empresas no REMPE (v0.18; Lei n.º 70/VIII/2014, republicada no B.O. I Série n.º 53
 * de 28/04/2020).
 *
 * - Base: volume de negócios do trimestre, sem deduzir descontos (art. 3.º, n.º 1, b): faturas, faturas-recibo, talões
 *   e notas de débito emitidos com data em que a empresa estava no REMPE, menos as notas de crédito (a confirmar com a
 *   DNRE; o valor das notas aparece à parte no ecrã). As deduções de adiantamentos (linhas D) já reduzem o documento.
 * - Incentivo aos pagamentos eletrónicos (art. 41.º, n.os 9 e 11): se a empresa aderiu, durante 2 anos a contar da
 *   adesão, a base é reduzida em 25% nos trimestres em que mais de 80% do volume foi recebido por cartão (meio CC).
 * - Taxa: regra com data "teu_rate_bp" (4%, art. 25.º).
 * - Redução do início de atividade (art. 41.º, n.os 1 e 2), uma só vez e só para empresas criadas depois da lei:
 *   micro −30% nos 2 primeiros anos; pequena −30% no 1.º e −20% no 2.º ano, contados da data de constituição.
 * - Micro com volume de negócios anual até 1.000.000$ isenta (art. 41.º, n.º 5), mas entrega em janeiro a declaração
 *   anual (art. 26.º, n.º 5). O ano de referência é o anterior (art. 4.º); sem vendas no ano anterior, usa o ano em curso
 *   até ao fim do trimestre (provisório).
 * - Pagamento até ao último dia útil do mês seguinte ao trimestre: abril, julho, outubro e janeiro (art. 26.º).
 *
 * Lançamento (diário DIV, origem "teu"): débito 681 (Impostos), crédito 2441 "TEU a pagar" (contas nos Parâmetros
 * fiscais). Pagamento: débito 2441, crédito caixa/banco. O estado de cada trimestre fica em meta "teu_quarters"
 * (JSON {"2026-1": {amount, entry_id, payment_entry_id, ...}}) e as declarações anuais em "teu_declarations".
 */
final class Teu
{
    /** Dados do REMPE na ficha (chave da API => meta). */
    public const FICHA = [
        'certificate' => 'rempe_certificate',
        'certificate_date' => 'rempe_certificate_date',
        'constitution' => 'rempe_constitution',
        'start_reduction' => 'rempe_start_reduction',
        'pos_from' => 'rempe_pos_from',
    ];

    /** Entrada em vigor da Lei n.º 70/VIII/2014 (dia seguinte à publicação no B.O. n.º 51 de 26/08/2014). */
    public const LAW_START = '2014-08-27';

    // ------------------------------------------------------------------ ficha

    public static function ficha(Db $db): array
    {
        $out = [];
        foreach (self::FICHA as $k => $meta) {
            $out[$k] = (string) ($db->meta($meta) ?? '');
        }
        $out['start_reduction'] = $out['start_reduction'] === '1';
        return $out;
    }

    /** Grava os dados do REMPE. Devolve {ficha, warnings}. */
    public static function saveFicha(Db $db, array $in): array
    {
        if (!FiscalParams::everRempe($db)) {
            throw new UserError('Esta empresa não está nem esteve no REMPE: os dados do REMPE só se gravam depois de mudar o regime em Empresa e cópias.');
        }
        $date = static function (string $k, string $label) use ($in): ?string {
            $v = trim((string) ($in[$k] ?? ''));
            if ($v === '') {
                return null;
            }
            $d = FiscalParams::day($v);
            if (!checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))) {
                throw new UserError("Data inválida em \"{$label}\".");
            }
            return $d;
        };
        $cert = trim((string) ($in['certificate'] ?? ''));
        $vals = [
            'certificate' => $cert !== '' ? mb_substr($cert, 0, 40) : null,
            'certificate_date' => $date('certificate_date', 'Data da certidão'),
            'constitution' => $date('constitution', 'Data de constituição'),
            'start_reduction' => Input::flag($in['start_reduction'] ?? null) ? '1' : null,
            'pos_from' => $date('pos_from', 'Adesão ao incentivo POS'),
        ];
        $warnings = [];
        if ($cert !== '' && !preg_match('#^\d+/[A-Za-z0-9]+/\d{4}$#', $cert)) {
            $warnings[] = 'O n.º da certidão da Pró-Empresa costuma ter o formato "número/código da ilha/ano" (Decreto Regulamentar n.º 6/2015). Confirme.';
        }
        if ($vals['start_reduction'] && !$vals['constitution']) {
            throw new UserError('Para aplicar a redução do início de atividade indique a data de constituição.');
        }
        if ($vals['start_reduction'] && $vals['constitution'] < self::LAW_START) {
            throw new UserError('A redução do início de atividade só vale para empresas constituídas depois da entrada em vigor da lei (27/08/2014; art. 41.º).');
        }
        $before = (string) ($db->meta('rempe_certificate') ?? '');
        $db->transaction(static function () use ($db, $vals) {
            foreach (self::FICHA as $k => $meta) {
                $db->setMeta($meta, $vals[$k]);
            }
            $db->audit('empresa.rempe', array_filter($vals, static fn($v) => $v !== null));
        });
        if ($before !== '' && $vals['certificate'] !== null && $vals['certificate'] !== $before) {
            $warnings[] = 'Se a certidão mudou, comunique a alteração à Pró-Empresa no prazo de 30 dias úteis (Decreto Regulamentar n.º 6/2015, art. 13.º).';
        }
        return ['ficha' => self::ficha($db), 'warnings' => $warnings];
    }

    // ------------------------------------------------------------------ datas

    /** [primeiro dia, último dia] do trimestre. */
    public static function period(int $year, int $q): array
    {
        if ($q < 1 || $q > 4) {
            throw new UserError('Trimestre inválido.');
        }
        $from = sprintf('%04d-%02d-01', $year, $q * 3 - 2);
        return [$from, date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $q * 3)))];
    }

    /** Prazo de pagamento: último dia útil do mês seguinte ao trimestre (abril, julho, outubro, janeiro). */
    public static function dueDate(int $year, int $q): string
    {
        $m = $q * 3 + 1;
        return $m > 12 ? Payroll::salaryDueDate($year + 1, 1) : Payroll::salaryDueDate($year, $m);
    }

    /** Prazo da declaração anual da micro isenta: último dia útil de janeiro do ano seguinte. */
    public static function declarationDue(int $year): string
    {
        return Payroll::salaryDueDate($year + 1, 1);
    }

    // ------------------------------------------------------------------ cálculo

    /**
     * Volume de negócios entre duas datas (inclusive), só nos dias em que a empresa estava no REMPE (ou em todos, com
     * $allDays): {sales, credits, turnover, card, docs}. Valores antes de descontos, sem IVA.
     */
    public static function turnover(Db $db, string $from, string $to, bool $allDays = false): array
    {
        $sales = $credits = $card = $docs = 0;
        $rows = $db->all("SELECT type, date, net_cents, discount_cents, total_cents, payment_method FROM sales_docs
            WHERE status = 'emitido' AND type IN ('FT','FR','TV','ND','NC','RC') AND date BETWEEN ? AND ?", [$from, $to]);
        $periods = Regime::periods($db);
        $inRempe = static function (string $d) use ($periods, $allDays): bool {
            if ($allDays) {
                return true;
            }
            foreach ($periods as [$a, $b, $r]) {
                if ($a <= $d && ($b === null || $b >= $d)) {
                    return $r === Regime::REMPE;
                }
            }
            return false;
        };
        foreach ($rows as $r) {
            if (!$inRempe((string) $r['date'])) {
                continue;
            }
            $gross = (int) $r['net_cents'] + (int) $r['discount_cents'];
            if ($r['type'] === 'NC') {
                $credits += $gross;
                $docs++;
            } elseif ($r['type'] === 'RC') {
                if ($r['payment_method'] === 'CC') {
                    $card += (int) $r['total_cents'];
                }
            } else {
                $sales += $gross;
                $docs++;
                if ($r['payment_method'] === 'CC' && in_array($r['type'], Sales::PAID_ON_ISSUE, true)) {
                    $card += (int) $r['total_cents'];
                }
            }
        }
        return ['sales' => $sales, 'credits' => $credits, 'turnover' => $sales - $credits, 'card' => $card, 'docs' => $docs];
    }

    /** Cálculo do TEU de um trimestre (sem gravar nada) e o estado do lançamento e do pagamento. */
    public static function quarter(Db $db, int $year, int $q): array
    {
        [$from, $to] = self::period($year, $q);
        $rempe = Regime::rempeBetween($db, $from, $to);
        $entry = Regime::entryAt($db, $to);
        $category = $entry['regime'] === Regime::REMPE ? $entry['category'] : null;
        $out = ['year' => $year, 'quarter' => $q, 'from' => $from, 'to' => $to, 'due' => self::dueDate($year, $q), 'rempe' => $rempe,
            'category' => $category, 'notes' => []];
        if (!$rempe) {
            return $out + ['status' => 'fora', 'amount' => 0];
        }
        $t = self::turnover($db, $from, $to);
        $out += $t;
        // incentivo POS
        $ficha = self::ficha($db);
        $posBp = 0;
        $out['card_share_bp'] = $t['turnover'] > 0 ? intdiv($t['card'] * 10000, $t['turnover']) : 0;
        if ($ficha['pos_from'] !== '' && $from >= $ficha['pos_from'] && $from < FiscalParams::day(date('Y-m-d', strtotime($ficha['pos_from'] . ' +2 years')))) {
            $min = (int) (FiscalParams::get($db, 'teu_pos_min_share_bp', $to) ?? 8000);
            if ($out['card_share_bp'] > $min) {
                $posBp = (int) (FiscalParams::get($db, 'teu_pos_base_reduction_bp', $to) ?? 2500);
            } else {
                $out['notes'][] = sprintf('Incentivo POS: só %s%% recebido por cartão (é preciso mais de %s%%).', self::pct($out['card_share_bp']), self::pct($min));
            }
        }
        $out['pos_reduction'] = $t['turnover'] > 0 ? intdiv($t['turnover'] * $posBp + 5000, 10000) : 0;
        $out['base'] = max($t['turnover'] - $out['pos_reduction'], 0);
        $rate = FiscalParams::get($db, 'teu_rate_bp', $to);
        $out['rate_bp'] = $rate === null ? null : (int) $rate;
        // micro isenta
        $out['exempt'] = false;
        if ($category === 'micro') {
            $limit = FiscalParams::get($db, 'teu_micro_exempt_cents', $to);
            if ($limit !== null) {
                $prev = self::turnover($db, ($year - 1) . '-01-01', ($year - 1) . '-12-31', true);
                $provisional = $prev['docs'] === 0;
                $ref = $provisional ? self::turnover($db, "{$year}-01-01", $to, true)['turnover'] : $prev['turnover'];
                $out['reference'] = ['year' => $provisional ? $year : $year - 1, 'turnover' => $ref, 'limit' => (int) $limit, 'provisional' => $provisional];
                $out['exempt'] = $ref <= (int) $limit;
            }
        }
        if ($out['rate_bp'] === null && !$out['exempt']) {
            $out['notes'][] = 'Falta a taxa do TEU em Empresa e cópias → Parâmetros fiscais (confirme a regra publicada).';
        }
        $teu = $out['rate_bp'] === null ? 0 : intdiv($out['base'] * $out['rate_bp'] + 5000, 10000);
        // redução do início de atividade
        $redBp = 0;
        if ($ficha['start_reduction'] && $ficha['constitution'] !== '') {
            $y1 = date('Y-m-d', strtotime($ficha['constitution'] . ' +1 year'));
            $y2 = date('Y-m-d', strtotime($ficha['constitution'] . ' +2 years'));
            if ($to < $y1) {
                $redBp = (int) (FiscalParams::get($db, 'teu_start_reduction_bp', $to) ?? 0);
                $out['start_year'] = 1;
            } elseif ($to < $y2) {
                $redBp = (int) (FiscalParams::get($db, $category === 'pequena' ? 'teu_start_reduction_y2_small_bp' : 'teu_start_reduction_bp', $to) ?? 0);
                $out['start_year'] = 2;
            }
        }
        $out['start_reduction_bp'] = $redBp;
        $out['teu'] = $teu;
        $out['start_reduction'] = intdiv($teu * $redBp + 5000, 10000);
        $out['amount'] = $out['exempt'] ? 0 : $teu - $out['start_reduction'];
        // estado
        $st = self::stored($db)[self::key($year, $q)] ?? null;
        $out['entry'] = $st && $st['entry_id'] ? $db->one('SELECT id, journal, number, date FROM entries WHERE id = ?', [$st['entry_id']]) : null;
        $out['payment'] = $st && !empty($st['payment_entry_id']) ? $db->one('SELECT id, journal, number, date FROM entries WHERE id = ?', [$st['payment_entry_id']]) : null;
        $out['posted_amount'] = $st ? (int) $st['amount'] : null;
        $today = date('Y-m-d');
        $out['status'] = match (true) {
            $out['exempt'] => 'isento',
            $out['payment'] !== null => ($out['posted_amount'] !== $out['amount'] ? 'pago_alterado' : 'pago'),
            $out['entry'] !== null && $out['posted_amount'] !== $out['amount'] => 'alterado',
            $out['entry'] !== null => ($today > $out['due'] ? 'atraso' : 'por_pagar'),
            $to >= $today => 'em_curso',
            $out['amount'] <= 0 => 'sem_valor',
            default => ($today > $out['due'] ? 'atraso' : 'por_lancar'),
        };
        return $out;
    }

    /** Os 4 trimestres de um ano e a declaração anual (micro isenta). */
    public static function year(Db $db, int $year): array
    {
        $qs = [];
        for ($q = 1; $q <= 4; $q++) {
            $qs[] = self::quarter($db, $year, $q);
        }
        // declaração anual: quando o último trimestre do ano no REMPE ficou isento (com a referência provisória, a isenção
        // pode cair a meio do ano, quando as vendas acumuladas passam o limite)
        $last = array_values(array_filter($qs, static fn($x) => $x['rempe']));
        $exempt = $last && $last[count($last) - 1]['status'] === 'isento';
        $decl = self::declarations($db)[(string) $year] ?? null;
        return ['year' => $year, 'quarters' => $qs, 'ficha' => self::ficha($db),
            'declaration' => $exempt ? ['due' => self::declarationDue($year), 'delivered' => $decl, 'turnover' => self::turnover($db, "{$year}-01-01", "{$year}-12-31")['turnover']] : null,
            'accounts' => ['cost' => FiscalParams::get($db, 'acc_teu_cost'), 'payable' => FiscalParams::get($db, 'acc_teu')]];
    }

    // ------------------------------------------------------------------ lançamentos

    /** Lança o TEU do trimestre (ou corrige: estorna o lançamento anterior ainda por pagar e lança o valor novo). */
    public static function post(Db $db, int $year, int $q): array
    {
        return $db->transaction(static function () use ($db, $year, $q) {
            $x = self::quarter($db, $year, $q);
            if (!$x['rempe']) {
                throw new UserError('A empresa não estava no REMPE neste trimestre.');
            }
            if ($x['status'] === 'em_curso') {
                throw new UserError('O trimestre ainda não terminou.');
            }
            if ($x['exempt']) {
                throw new UserError('A empresa está isenta de TEU (micro empresa com volume de negócios até ao limite).');
            }
            if ($x['rate_bp'] === null) {
                throw new UserError('Defina primeiro a taxa do TEU em Empresa e cópias → Parâmetros fiscais.');
            }
            if ($x['payment'] !== null) {
                throw new UserError('O TEU deste trimestre já foi pago. Uma diferença tem de ser tratada à parte (declaração de substituição).');
            }
            if ($x['entry'] !== null && $x['posted_amount'] === $x['amount']) {
                throw new UserError('O TEU deste trimestre já está lançado com este valor.');
            }
            if ($x['entry'] !== null) {
                Ledger::reverseEntry($db, (int) $x['entry']['id'], $x['to']);
            }
            $label = self::label($year, $q);
            $entryId = null;
            if ($x['amount'] > 0) {
                self::ensureAccount($db);
                $e = Ledger::saveEntry($db, ['date' => $x['to'], 'journal' => 'DIV', 'description' => "TEU do {$label}",
                    'document' => sprintf('TEU %d-T%d', $year, $q), 'source' => 'teu', 'validate' => true, 'lines' => [
                        ['account' => FiscalParams::account($db, 'acc_teu_cost'), 'debit_cents' => $x['amount'], 'credit_cents' => 0],
                        ['account' => FiscalParams::account($db, 'acc_teu'), 'debit_cents' => 0, 'credit_cents' => $x['amount']],
                    ]]);
                $entryId = (int) $e['id'];
            }
            self::store($db, self::key($year, $q), ['amount' => $x['amount'], 'entry_id' => $entryId, 'payment_entry_id' => null, 'by' => Auth::author(), 'at' => date('Y-m-d H:i:s')]);
            $db->audit($x['entry'] ? 'teu.corrigido' : 'teu.lancado', ['trimestre' => self::key($year, $q), 'valor' => $x['amount']]);
            return self::quarter($db, $year, $q);
        });
    }

    /** Regista o pagamento do TEU lançado. d: date?, payment_method?, cash_account? */
    public static function pay(Db $db, int $year, int $q, array $d): array
    {
        return $db->transaction(static function () use ($db, $year, $q, $d) {
            $x = self::quarter($db, $year, $q);
            if ($x['entry'] === null) {
                throw new UserError('Lance primeiro o TEU do trimestre.');
            }
            if ($x['payment'] !== null) {
                throw new UserError('O pagamento do TEU deste trimestre já foi registado.');
            }
            if ($x['posted_amount'] !== $x['amount']) {
                throw new UserError('O valor do TEU mudou depois do lançamento (houve documentos novos ou anulados). Corrija o lançamento antes de pagar.');
            }
            $method = (string) (($d['payment_method'] ?? '') ?: 'TB');
            $cash = Sales::cashAccount($db, $method, preg_replace('/\D/', '', (string) ($d['cash_account'] ?? '')) ?: null);
            $date = FiscalParams::day((string) (($d['date'] ?? '') ?: date('Y-m-d')));
            if ($date < $x['to']) {
                throw new UserError('A data do pagamento é anterior ao fim do trimestre.');
            }
            $e = Ledger::saveEntry($db, ['date' => $date, 'journal' => $method === 'NU' ? 'CXA' : 'BCO', 'description' => 'Pagamento do TEU do ' . self::label($year, $q),
                'document' => sprintf('TEU %d-T%d', $year, $q), 'source' => 'teu', 'validate' => true, 'lines' => [
                    ['account' => FiscalParams::account($db, 'acc_teu'), 'debit_cents' => $x['amount'], 'credit_cents' => 0],
                    ['account' => $cash, 'debit_cents' => 0, 'credit_cents' => $x['amount']],
                ]]);
            $all = self::stored($db);
            $all[self::key($year, $q)]['payment_entry_id'] = (int) $e['id'];
            $db->setMeta('teu_quarters', json_encode($all, JSON_UNESCAPED_UNICODE));
            $db->audit('teu.pago', ['trimestre' => self::key($year, $q), 'valor' => $x['amount']]);
            return self::quarter($db, $year, $q);
        });
    }

    /** Regista (ou retira) a entrega da declaração anual da micro isenta. */
    public static function declare(Db $db, int $year, ?string $date): array
    {
        $all = self::declarations($db);
        if ($date === null || trim($date) === '') {
            unset($all[(string) $year]);
        } else {
            // empresa em contabilidade organizada nesse ano (ex.: a outra empresa da mesma instalação): não há declaração
            if (!Regime::rempeBetween($db, "{$year}-01-01", "{$year}-12-31")) {
                throw new UserError("A empresa não esteve no REMPE em {$year}: não há declaração anual do TEU a registar.");
            }
            $all[(string) $year] = FiscalParams::day($date);
        }
        $db->setMeta('teu_declarations', $all ? json_encode($all) : null);
        $db->audit('teu.declaracao', ['ano' => $year, 'entregue' => $all[(string) $year] ?? null]);
        return self::year($db, $year);
    }

    // ------------------------------------------------------------------ prazos para o Calendário

    /**
     * Trimestres terminados dos exercícios abertos (ano corrente e anterior) com TEU por lançar ou por pagar, e a
     * declaração anual da micro isenta por entregar. Itens no formato de Calendar::upcoming.
     */
    public static function calendarItems(Db $db, string $today, string $until, callable $status): array
    {
        $cur = (int) substr($today, 0, 4);
        if (!Regime::rempeBetween($db, ($cur - 1) . '-01-01', $today)) {
            return [];
        }
        $out = [];
        foreach ([$cur - 1, $cur] as $y) {
            $exempt = false;
            for ($q = 1; $q <= 4; $q++) {
                [, $to] = self::period($y, $q);
                if ($to >= $today) {
                    break;
                }
                $x = self::quarter($db, $y, $q);
                $exempt = $x['rempe'] ? $x['status'] === 'isento' : $exempt; // o último trimestre no REMPE decide
                if (!in_array($x['status'], ['por_lancar', 'por_pagar', 'atraso', 'alterado'], true) || $x['due'] > $until) {
                    continue;
                }
                $label = self::label($y, $q);
                $what = $x['entry'] === null ? 'lançar e pagar' : ($x['status'] === 'alterado' ? 'corrigir o lançamento e pagar' : 'pagar');
                $out[] = ['kind' => 'teu', 'group' => 'teu', 'label' => "TEU do {$label}: {$what} (Modelo 107)", 'period' => "T{$q}/{$y}",
                    'amount' => $x['amount'], 'due' => $x['due'], 'status' => $status($x['due']), 'link' => 'teu?ano=' . $y, 'run_id' => null];
            }
            $due = self::declarationDue($y);
            if ($exempt && $y < $cur && empty(self::declarations($db)[(string) $y]) && $due <= $until) {
                $out[] = ['kind' => 'teu_declaracao', 'group' => 'teu', 'label' => "Declaração anual do volume de negócios de {$y} (micro empresa isenta de TEU)", 'period' => (string) $y,
                    'amount' => null, 'due' => $due, 'status' => $status($due), 'link' => 'teu?ano=' . $y, 'run_id' => null];
            }
        }
        return $out;
    }

    // ------------------------------------------------------------------ auxiliares

    /** Cria a subconta 2441 "TEU a pagar" se for a conta configurada e ainda não existir (e se 244 não tiver movimentos). */
    public static function ensureAccount(Db $db): void
    {
        $acc = (string) FiscalParams::get($db, 'acc_teu');
        if ($acc !== '2441' || $db->value('SELECT 1 FROM accounts WHERE code = ?', ['2441'])) {
            return;
        }
        if (!$db->value("SELECT 1 FROM accounts WHERE code = '244'") || $db->value("SELECT 1 FROM entry_lines WHERE account = '244'")) {
            return; // FiscalParams::account explica o que falta
        }
        Ledger::saveAccount($db, ['code' => '2441', 'name' => 'TEU a pagar']);
    }

    public static function label(int $year, int $q): string
    {
        return "{$q}.º trimestre de {$year}";
    }

    private static function key(int $year, int $q): string
    {
        return "{$year}-{$q}";
    }

    private static function stored(Db $db): array
    {
        return json_decode((string) $db->meta('teu_quarters'), true) ?: [];
    }

    private static function store(Db $db, string $key, array $v): void
    {
        $all = self::stored($db);
        $all[$key] = $v;
        $db->setMeta('teu_quarters', json_encode($all, JSON_UNESCAPED_UNICODE));
    }

    private static function declarations(Db $db): array
    {
        return json_decode((string) $db->meta('teu_declarations'), true) ?: [];
    }

    private static function pct(int $bp): string
    {
        return str_replace('.', ',', rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.'));
    }
}
