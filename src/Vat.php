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
        $row = ['name' => mb_substr($name, 0, 120), 'kind' => $kind, 'rate_bp' => $rate, 'account' => $account, 'deductible_bp' => $deductible, 'reverse_charge' => $reverse, 'active' => $active];
        return $db->transaction(static function () use ($db, $code, $row, $d) {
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
