<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Apuramento do IVA por período, a partir das contas 2432 (dedutível), 2433 (liquidado) e 2434 (regularizações),
 * com o detalhe das bases tributáveis por código de IVA e por terceiro.
 */
final class Vat
{
    /** Códigos de IVA com indicação de uso (um código usado não muda de taxa, tipo nem conta). */
    public static function codes(Db $db): array
    {
        return $db->all("SELECT v.*,
            (EXISTS (SELECT 1 FROM entry_lines WHERE vat_code = v.code) OR EXISTS (SELECT 1 FROM sales_doc_lines WHERE vat_code = v.code)
             OR EXISTS (SELECT 1 FROM purchase_doc_lines WHERE vat_code = v.code)) AS used
            FROM vat_codes v ORDER BY v.kind, v.rate_bp DESC, v.code");
    }

    /**
     * Cria ou altera um código de IVA. d: code, name, kind (liquidado|dedutivel|isento), rate (%) ou rate_bp, account,
     * deductible (% dedutível, só compras), reverse_charge (autoliquidação, só compras), active.
     * Um código já usado só pode mudar de nome e ser ativado/desativado (os documentos e o mapa do IVA dependem da taxa).
     */
    public static function saveCode(Db $db, array $d): array
    {
        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        if (!preg_match('/^[A-Z0-9.]{1,10}$/', $code)) {
            throw new UserError('O código de IVA tem de ter 1 a 10 letras, algarismos ou pontos (ex.: RED8, NOR, ISE). É o código que vai no SAF-T.');
        }
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new UserError('Indique a descrição do código de IVA.');
        }
        $kind = (string) ($d['kind'] ?? '');
        if (!in_array($kind, ['liquidado', 'dedutivel', 'isento'], true)) {
            throw new UserError('Escolha o tipo: IVA liquidado (vendas), IVA dedutível (compras) ou isento.');
        }
        $pct = static fn(string $k, int $def) => isset($d[$k . '_bp']) && $d[$k . '_bp'] !== '' ? (int) $d[$k . '_bp']
            : ((($d[$k] ?? '') !== '') ? (int) round(((float) str_replace(',', '.', (string) $d[$k])) * 100) : $def);
        $rate = $kind === 'isento' ? 0 : $pct('rate', -1);
        if ($rate < 0 || $rate > 10000 || ($kind !== 'isento' && $rate === 0)) {
            throw new UserError($kind === 'isento' ? 'Taxa inválida.' : 'Indique a taxa do IVA (maior do que zero; para operações sem IVA use o tipo isento).');
        }
        $deductible = $kind === 'dedutivel' ? $pct('deductible', 10000) : 10000;
        if ($deductible < 0 || $deductible > 10000) {
            throw new UserError('A percentagem dedutível tem de estar entre 0 e 100.');
        }
        $reverse = $kind === 'dedutivel' && !empty($d['reverse_charge']) && $d['reverse_charge'] !== 'false' ? 1 : 0;
        $account = null;
        if ($kind !== 'isento') {
            $account = preg_replace('/\D/', '', (string) ($d['account'] ?? '')) ?: ($kind === 'liquidado' ? '2433' : '2432');
            $prefix = $kind === 'liquidado' ? '2433' : '2432';
            if (!str_starts_with($account, $prefix) || !Ledger::isMovementAccount($db, $account)) {
                throw new UserError("A conta do " . ($kind === 'liquidado' ? 'IVA liquidado' : 'IVA dedutível') . " tem de ser a {$prefix} ou uma subconta de movimento (o apuramento do IVA lê essas contas).");
            }
        }
        $active = isset($d['active']) && in_array($d['active'], [false, 0, '0', 'false'], true) ? 0 : 1;
        $vf = self::optDate($d['valid_from'] ?? null, 'Em vigor a partir de');
        $vt = self::optDate($d['valid_to'] ?? null, 'Em vigor até');
        if ($vf !== null && $vt !== null && $vt < $vf) {
            throw new UserError('A data "em vigor até" não pode ser anterior à data de início.');
        }
        $row = ['name' => mb_substr($name, 0, 120), 'kind' => $kind, 'rate_bp' => $rate, 'account' => $account, 'deductible_bp' => $deductible, 'reverse_charge' => $reverse, 'active' => $active];
        if (array_key_exists('valid_from', $d) || array_key_exists('valid_to', $d)) {
            $row += ['valid_from' => $vf, 'valid_to' => $vt];
        }
        return $db->transaction(static function () use ($db, $code, $row, $d) {
            [$first, $last] = self::usedRange($db, $code);
            if ($first !== null && array_key_exists('valid_from', $row) && (($row['valid_from'] !== null && $row['valid_from'] > $first) || ($row['valid_to'] !== null && $row['valid_to'] < $last))) {
                throw new UserError("O código {$code} já foi usado entre " . self::dmy($first) . ' e ' . self::dmy($last) . ': a vigência tem de incluir essas datas.');
            }
            $cur = $db->one('SELECT * FROM vat_codes WHERE code = ?', [$code]);
            if ($cur && !empty($d['new'])) {
                throw new UserError("O código {$code} já existe.");
            }
            if ($cur) {
                $used = (bool) array_values(array_filter(self::codes($db), static fn($v) => $v['code'] === $code))[0]['used'];
                foreach (['kind', 'rate_bp', 'account', 'deductible_bp', 'reverse_charge'] as $k) {
                    if ($used && (string) $cur[$k] !== (string) $row[$k]) {
                        throw new UserError("O código {$code} já foi usado: só pode mudar a descrição ou desativá-lo. Para outra taxa ou conta, crie um código novo.");
                    }
                }
                $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
                $db->run("UPDATE vat_codes SET $sets WHERE code = ?", [...array_values($row), $code]);
                $db->audit('iva.codigo_alterado', ['code' => $code]);
            } else {
                $db->insert('vat_codes', ['code' => $code] + $row);
                $db->audit('iva.codigo_criado', ['code' => $code, 'taxa' => $row['rate_bp'], 'tipo' => $row['kind']]);
            }
            return $db->one('SELECT * FROM vat_codes WHERE code = ?', [$code]);
        });
    }

    /** Primeira e última data de documentos ou lançamentos que usam o código (null se nunca usado). */
    private static function usedRange(Db $db, string $code): array
    {
        $r = $db->one("SELECT MIN(d) AS first, MAX(d) AS last FROM (
            SELECT e.date AS d FROM entry_lines l JOIN entries e ON e.id = l.entry_id WHERE l.vat_code = :c
            UNION ALL SELECT s.date FROM sales_doc_lines l JOIN sales_docs s ON s.id = l.doc_id WHERE l.vat_code = :c
            UNION ALL SELECT p.date FROM purchase_doc_lines l JOIN purchase_docs p ON p.id = l.doc_id WHERE l.vat_code = :c)", ['c' => $code]);
        return [$r['first'] ?? null, $r['last'] ?? null];
    }

    private static function optDate(mixed $v, string $label): ?string
    {
        $v = trim((string) ($v ?? ''));
        if ($v === '') {
            return null;
        }
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            $v = "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw new UserError("Data inválida em \"{$label}\".");
        }
        return $v;
    }

    private static function dmy(string $d): string
    {
        return substr($d, 8, 2) . '/' . substr($d, 5, 2) . '/' . substr($d, 0, 4);
    }

    /**
     * Garante que os códigos de IVA usados num documento estão em vigor na data dele (ex.: depois de uma mudança de
     * taxa a 1 de janeiro, uma fatura de janeiro não pode levar o código da taxa antiga, e uma de dezembro não leva o novo).
     */
    public static function assertValid(Db $db, array $codes, string $date): void
    {
        $date = substr(trim($date), 0, 10);
        if ($date === '') {
            return;
        }
        foreach (array_unique(array_filter(array_map('strval', $codes))) as $c) {
            $v = $db->one('SELECT code, name, valid_from, valid_to FROM vat_codes WHERE code = ?', [$c]);
            if (!$v) {
                continue;
            }
            if (($v['valid_from'] ?? null) !== null && $date < $v['valid_from']) {
                $alt = self::successorOf($db, $c, $date, false);
                throw new UserError("O código de IVA {$c} ({$v['name']}) só está em vigor a partir de " . self::dmy($v['valid_from']) . ' e o documento é de ' . self::dmy($date) . '.' . ($alt ? " Use o código {$alt}." : ''));
            }
            if (($v['valid_to'] ?? null) !== null && $date > $v['valid_to']) {
                $alt = self::successorOf($db, $c, $date, true);
                throw new UserError("O código de IVA {$c} ({$v['name']}) deixou de estar em vigor a " . self::dmy($v['valid_to']) . ' e o documento é de ' . self::dmy($date) . '.' . ($alt ? " Use o código {$alt}." : ''));
            }
        }
    }

    /** Código do mesmo tipo e conta em vigor na data (o que substituiu, ou o que foi substituído). */
    private static function successorOf(Db $db, string $code, string $date, bool $after): ?string
    {
        $v = $db->value("SELECT n.code FROM vat_codes o JOIN vat_codes n ON n.kind = o.kind AND n.code <> o.code AND n.active = 1
            AND (n.valid_from IS NULL OR n.valid_from <= :d) AND (n.valid_to IS NULL OR n.valid_to >= :d)
            WHERE o.code = :c ORDER BY " . ($after ? 'n.valid_from = date(o.valid_to, \'+1 day\') DESC' : 'n.valid_to = date(o.valid_from, \'-1 day\') DESC') . ", n.code LIMIT 1",
            ['c' => $code, 'd' => $date]);
        return $v !== null && $v !== false ? (string) $v : null;
    }

    /**
     * Mudança de taxa a partir de uma data: o código atual deixa de estar em vigor na véspera e é criado um código novo
     * (mesmo tipo, conta e dedutibilidade) com a nova taxa a partir dessa data. Os artigos com o código antigo passam
     * para o novo (move_items, por omissão sim). Os documentos já emitidos não mudam.
     * d: code, new_code, rate (%) ou rate_bp, from (dd/mm/aaaa ou aaaa-mm-dd), name (opcional), move_items.
     */
    public static function changeRate(Db $db, array $d): array
    {
        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        $old = $db->one('SELECT * FROM vat_codes WHERE code = ?', [$code]);
        if (!$old) {
            throw new UserError('Código de IVA não encontrado.');
        }
        if ($old['kind'] === 'isento') {
            throw new UserError('Um código isento não tem taxa para mudar.');
        }
        $from = self::optDate($d['from'] ?? null, 'Nova taxa a partir de');
        if ($from === null) {
            throw new UserError('Indique a data a partir da qual vale a nova taxa.');
        }
        if (($old['valid_from'] ?? null) !== null && $from <= $old['valid_from']) {
            throw new UserError("A nova taxa tem de começar depois de " . self::dmy($old['valid_from']) . ' (início do código ' . $code . ').');
        }
        if (($old['valid_to'] ?? null) !== null) {
            throw new UserError("O código {$code} já tem fim de vigência (" . self::dmy($old['valid_to']) . ').');
        }
        $until = FiscalParams::day($from, -1);
        [, $last] = self::usedRange($db, $code);
        if ($last !== null && $last > $until) {
            throw new UserError("Já há documentos com o código {$code} depois de " . self::dmy($until) . ' (o último é de ' . self::dmy($last) . '). Escolha uma data posterior.');
        }
        $newCode = strtoupper(trim((string) ($d['new_code'] ?? '')));
        $rate = isset($d['rate_bp']) && $d['rate_bp'] !== '' ? (int) $d['rate_bp'] : (int) round(((float) str_replace(',', '.', (string) ($d['rate'] ?? ''))) * 100);
        if ($rate <= 0 || $rate > 10000) {
            throw new UserError('Indique a nova taxa do IVA (maior do que zero).');
        }
        if ($rate === (int) $old['rate_bp']) {
            throw new UserError('A nova taxa é igual à atual.');
        }
        $name = trim((string) ($d['name'] ?? '')) ?: preg_replace('/\s*\d+([.,]\d+)?\s*%/', '', (string) $old['name']) . ' ' . rtrim(rtrim(number_format($rate / 100, 2, ',', ''), '0'), ',') . '%';
        $move = !isset($d['move_items']) || !in_array($d['move_items'], [false, 0, '0', 'false'], true);
        return $db->transaction(static function () use ($db, $old, $code, $newCode, $rate, $name, $from, $until, $move) {
            self::saveCode($db, ['new' => true, 'code' => $newCode, 'name' => $name, 'kind' => $old['kind'], 'rate_bp' => $rate, 'account' => $old['account'],
                'deductible_bp' => $old['deductible_bp'], 'reverse_charge' => (int) $old['reverse_charge'], 'valid_from' => $from, 'valid_to' => null]);
            $db->run('UPDATE vat_codes SET valid_to = ? WHERE code = ?', [$until, $code]);
            $moved = $move ? $db->run('UPDATE items SET vat_code = ? WHERE vat_code = ?', [$newCode, $code]) : 0;
            $db->audit('iva.taxa_alterada', ['de' => $code, 'para' => $newCode, 'taxa' => $rate, 'desde' => $from, 'artigos' => $moved]);
            return ['old' => $db->one('SELECT * FROM vat_codes WHERE code = ?', [$code]), 'new' => $db->one('SELECT * FROM vat_codes WHERE code = ?', [$newCode]), 'items_moved' => $moved];
        });
    }

    /** $detail = false: só os totais (o painel não precisa dos mapas por código e por terceiro, que são as consultas mais pesadas). */
    public static function settlement(Db $db, int $year, int $from, int $to, bool $detail = true): array
    {
        $t = $db->one(
            "SELECT COALESCE(SUM(CASE WHEN account LIKE '2433%' THEN debit_cents - credit_cents ELSE 0 END), 0) AS liq,
                    COALESCE(SUM(CASE WHEN account LIKE '2432%' THEN debit_cents - credit_cents ELSE 0 END), 0) AS ded,
                    COALESCE(SUM(CASE WHEN account LIKE '2434%' THEN debit_cents - credit_cents ELSE 0 END), 0) AS reg
             FROM v_movements
             WHERE fiscal_year = ? AND account LIKE '243%' AND month BETWEEN ? AND ? AND journal_kind = 'normal' AND COALESCE(entry_description,'') NOT LIKE 'Apuramento de IVA%'",
            [$year, $from, $to]
        );
        $liquidado = -(int) $t['liq'];
        $dedutivel = (int) $t['ded'];
        $regularizacoes = (int) $t['reg']; // devedor = a favor da empresa
        $resultado = $liquidado - $dedutivel - $regularizacoes;

        if (!$detail) {
            return ['year' => $year, 'from' => $from, 'to' => $to, 'liquidado' => $liquidado, 'dedutivel' => $dedutivel,
                'regularizacoes' => $regularizacoes, 'resultado' => $resultado];
        }
        $byCode = $db->all(
            "SELECT m.vat_code, v.name, v.rate_bp, v.kind, COUNT(*) AS lines,
                    SUM(COALESCE(m.vat_base_cents, 0)) AS base,
                    SUM(CASE WHEN m.account LIKE '243%' THEN m.credit_cents - m.debit_cents ELSE 0 END) AS net_credit,
                    SUM(CASE WHEN m.account LIKE '2433%' THEN m.credit_cents - m.debit_cents ELSE 0 END) AS vat_liq,
                    SUM(CASE WHEN m.account LIKE '2432%' THEN m.debit_cents - m.credit_cents ELSE 0 END) AS vat_ded,
                    v.deductible_bp, v.reverse_charge
             FROM v_movements m JOIN vat_codes v ON v.code = m.vat_code
             WHERE m.fiscal_year = ? AND m.month BETWEEN ? AND ? AND m.vat_code IS NOT NULL
             GROUP BY m.vat_code ORDER BY m.vat_code",
            [$year, $from, $to]
        );
        // O IVA de cada código soma só as linhas das contas de IVA (243x): nas operações isentas a linha com o código é a de
        // rendimento ou gasto, por isso o IVA é zero (antes aparecia a base na coluna do IVA).
        foreach ($byCode as &$r) {
            $r['vat'] = $r['kind'] === 'dedutivel' ? (int) $r['vat_ded'] : (int) $r['net_credit'];
            $r['vat_liq'] = (int) $r['vat_liq'];
            $r['vat_ded'] = (int) $r['vat_ded'];
            unset($r['net_credit']);
        }
        unset($r);

        // Mapa por terceiro (NIF): base e IVA por lançamento com código de IVA, atribuídos ao terceiro do lançamento.
        $byParty = $db->all(
            "SELECT t.nif, t.name, v.kind,
                    SUM(COALESCE(m.vat_base_cents, 0)) AS base,
                    SUM(CASE WHEN v.kind = 'dedutivel' AND m.account LIKE '2432%' THEN m.debit_cents - m.credit_cents
                             WHEN v.kind <> 'dedutivel' AND m.account LIKE '2433%' THEN m.credit_cents - m.debit_cents ELSE 0 END) AS vat
             FROM v_movements m
             JOIN vat_codes v ON v.code = m.vat_code
             JOIN (SELECT entry_id, MIN(third_party) AS tp FROM entry_lines WHERE third_party IS NOT NULL GROUP BY entry_id) x ON x.entry_id = m.entry_id
             JOIN third_parties t ON t.id = x.tp
             WHERE m.fiscal_year = ? AND m.month BETWEEN ? AND ? AND v.kind <> 'isento'
             GROUP BY t.id, v.kind ORDER BY v.kind, base DESC",
            [$year, $from, $to]
        );

        // Crédito de IVA de períodos anteriores ainda por recuperar (saldo devedor da 2437 antes do período): abate ao imposto
        // a pagar e corresponde ao campo do excesso a reportar da declaração periódica.
        $credito = max(0, (int) $db->value(
            "SELECT COALESCE(SUM(debit_cents - credit_cents), 0) FROM v_movements WHERE fiscal_year = ? AND account LIKE '2437%' AND (month < ? OR journal_kind = 'abertura')",
            [$year, $from]
        ));
        $saldo = $resultado - $credito;

        return [
            'year' => $year, 'from' => $from, 'to' => $to,
            'credito_anterior' => $credito,
            'a_entregar' => max($saldo, 0),
            'a_reportar' => max(-$saldo, 0),
            'liquidado' => $liquidado,
            'dedutivel' => $dedutivel,
            'regularizacoes' => $regularizacoes,
            'resultado' => $resultado,
            'situacao' => $resultado > 0 ? 'a_pagar' : ($resultado < 0 ? 'a_recuperar' : 'nulo'),
            'by_code' => $byCode,
            'by_party' => $byParty,
            'posted' => array_values(array_filter(self::postedPeriods($db, $year), static fn($p) => $from <= $p[1] && $to >= $p[0])),
            'manifests' => self::pendingManifests($db, sprintf('%04d-%02d-01', $year, $from), date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $to)))),
        ];
    }

    /**
     * Notas de crédito do período ainda sem manifestação (DL 79/2020, art. 8.º, n.º 2; CIVA, art. 65.º, n.º 5): as emitidas
     * com IVA a clientes com NIF (a regularização a favor da empresa depende do cliente) e as recebidas da e-Fatura em que
     * é a empresa que tem de se manifestar na Plataforma Eletrónica.
     */
    public static function pendingManifests(Db $db, string $from, string $to): array
    {
        return [
            'sales' => $db->all("SELECT id, doc_no, date, customer_name, vat_cents FROM sales_docs WHERE type = 'NC' AND status = 'emitido' AND credit_manifest = 'pendente'
                AND date BETWEEN ? AND ? ORDER BY date, id", [$from, $to]),
            'purchases' => $db->all("SELECT d.id, d.doc_no, d.supplier_doc, d.date, d.vat_cents, t.name AS supplier FROM purchase_docs d LEFT JOIN third_parties t ON t.id = d.third_party
                WHERE d.type = 'NF' AND d.status = 'registado' AND d.iud IS NOT NULL AND d.vat_cents > 0 AND d.manifest_at IS NULL AND d.date BETWEEN ? AND ? ORDER BY d.date, d.id", [$from, $to]),
        ];
    }

    /**
     * Gera o lançamento de apuramento: salda 2432/2433/2434 por contrapartida de 2436 (a pagar) ou 2437 (a recuperar).
     */
    /** Períodos já apurados no exercício (lançamentos de apuramento validados e não estornados): [[from, to, entry_id], ...]. */
    public static function postedPeriods(Db $db, int $year): array
    {
        $out = [];
        $rows = $db->all("SELECT id, journal, number, description FROM entries WHERE fiscal_year = ? AND source = 'apuramento_iva' AND status = 'validado' AND reversed_by IS NULL AND reverses IS NULL", [$year]);
        foreach ($rows as $r) {
            if (preg_match('/(\d{2}) a (\d{2})\/\d{4}/', (string) $r['description'], $m)) {
                $out[] = [(int) $m[1], (int) $m[2], (int) $r['id'], $r['journal'] . '/' . $r['number']];
            }
        }
        return $out;
    }

    public static function postSettlement(Db $db, int $year, int $from, int $to): array
    {
        if ($from < 1 || $to > 12 || $from > $to) {
            throw new UserError('Período inválido: o mês inicial tem de ser anterior ou igual ao final.');
        }
        foreach (self::postedPeriods($db, $year) as [$f, $t, , $ref]) {
            if ($from <= $t && $to >= $f) {
                throw new UserError(sprintf('O IVA de %02d a %02d/%d já foi apurado (lançamento %s). Para refazer, estorne primeiro esse lançamento.', $f, $t, $year, $ref));
            }
        }
        $s = self::settlement($db, $year, $from, $to);
        if ($s['liquidado'] === 0 && $s['dedutivel'] === 0 && $s['regularizacoes'] === 0) {
            throw new UserError('Não há IVA a apurar neste período.');
        }
        foreach (['2432', '2433', '2434', '2436', '2437'] as $acc) {
            if (!Ledger::isMovementAccount($db, $acc)) {
                throw new UserError("A conta {$acc} tem de existir e ser de movimento para gerar o apuramento.");
            }
        }
        $lines = [];
        if ($s['liquidado'] !== 0) {
            $lines[] = ['account' => '2433', 'debit_cents' => max($s['liquidado'], 0), 'credit_cents' => max(-$s['liquidado'], 0)];
        }
        if ($s['dedutivel'] !== 0) {
            $lines[] = ['account' => '2432', 'debit_cents' => max(-$s['dedutivel'], 0), 'credit_cents' => max($s['dedutivel'], 0)];
        }
        if ($s['regularizacoes'] !== 0) {
            $lines[] = ['account' => '2434', 'debit_cents' => max(-$s['regularizacoes'], 0), 'credit_cents' => max($s['regularizacoes'], 0)];
        }
        if ($s['resultado'] > 0) {
            // o crédito do período anterior (2437) abate primeiro ao imposto do período; só o resto fica a pagar (2436)
            $used = min($s['credito_anterior'], $s['resultado']);
            if ($used > 0) {
                $lines[] = ['account' => '2437', 'debit_cents' => 0, 'credit_cents' => $used, 'description' => 'Crédito de IVA do período anterior'];
            }
            if ($s['resultado'] > $used) {
                $lines[] = ['account' => '2436', 'debit_cents' => 0, 'credit_cents' => $s['resultado'] - $used];
            }
        } elseif ($s['resultado'] < 0) {
            $lines[] = ['account' => '2437', 'debit_cents' => -$s['resultado'], 'credit_cents' => 0];
        }
        $last = (int) date('t', strtotime(sprintf('%04d-%02d-01', $year, $to)));
        return Ledger::saveEntry($db, [
            'date' => sprintf('%04d-%02d-%02d', $year, $to, $last),
            'journal' => 'DIV',
            'description' => sprintf('Apuramento de IVA %02d a %02d/%d', $from, $to, $year),
            'source' => 'apuramento_iva',
            'lines' => $lines,
            'validate' => true,
        ]);
    }
}
