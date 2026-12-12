<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Regime fiscal da empresa, com data (v0.17): contabilidade organizada ou REMPE (Regime Especial das Micro e Pequenas
 * Empresas, Lei n.º 70/VIII/2014, republicada no B.O. I Série n.º 53 de 28/04/2020).
 *
 * Tudo o que depende do regime pergunta-o pela data do documento ou do período (Regime::isRempe($db, $data)), como as
 * taxas com data da v0.14: mudar de regime nunca altera documentos, apuramentos ou processamentos já feitos.
 *
 * No REMPE (o TEU substitui IRPC, IVA e o INPS da entidade patronal, art. 24.º, n.º 3):
 * - as faturas não levam IVA e dizem "Tributo Especial Unificado" (motivo oficial 20 da e-Fatura, art. 28.º, n.º 3);
 * - o IVA das compras não é dedutível e vai para o gasto (art. 28.º, n.º 4);
 * - o processamento de salários não calcula INPS da entidade (a parte do trabalhador e o IRPS continuam, art. 24.º, n.º 6);
 * - não há apuramento de IVA nem estimativa de IRPC.
 *
 * O histórico fica em meta "regime_history" (JSON: [{from, regime, category, by, at}], por ordem de data); a meta
 * "tax_regime" guarda só o regime de hoje, para compatibilidade com cópias antigas. Empresas sem histórico (criadas antes
 * da v0.17) têm o regime de "tax_regime" desde sempre.
 */
final class Regime
{
    public const ORGANIZADA = 'contabilidade_organizada';
    public const REMPE = 'rempe';
    public const NAMES = [self::ORGANIZADA => 'Contabilidade organizada', self::REMPE => 'REMPE (micro e pequenas empresas)'];
    public const CATEGORIES = ['micro' => 'Micro empresa', 'pequena' => 'Pequena empresa'];

    /** Código de IVA das vendas no REMPE: sem IVA, motivo 20 da lista oficial ("Tributo Especial Unificado"). */
    public const TEU_CODE = 'TEU';
    public const TEU_EXEMPTION = '20';
    /**
     * Motivos de isenção aceites nas vendas de uma empresa REMPE: o 20 e as operações fora do território
     * (exportação, motivo 4; serviços localizados fora, motivo 13). A confirmar com a DNRE.
     */
    public const REMPE_EXEMPTIONS = ['20', '4', '13'];

    // ------------------------------------------------------------------ leitura

    /** Histórico de regimes, por ordem de data: [{from, regime, category, by, at}]. */
    public static function history(Db $db): array
    {
        $h = json_decode((string) $db->meta('regime_history'), true);
        if (is_array($h) && $h) {
            return $h;
        }
        $r = (string) $db->meta('tax_regime') === self::REMPE ? self::REMPE : self::ORGANIZADA;
        return [['from' => FiscalParams::ALWAYS, 'regime' => $r, 'category' => null, 'by' => null, 'at' => null]];
    }

    /** Entrada do histórico em vigor numa data (AAAA-MM-DD; hoje, se nenhuma). */
    public static function entryAt(Db $db, ?string $date = null): array
    {
        $day = FiscalParams::day($date ?? date('Y-m-d'));
        $cur = null;
        foreach (self::history($db) as $h) {
            if ($h['from'] <= $day) {
                $cur = $h;
            }
        }
        return $cur ?? ['from' => FiscalParams::ALWAYS, 'regime' => self::ORGANIZADA, 'category' => null, 'by' => null, 'at' => null];
    }

    public static function at(Db $db, ?string $date = null): string
    {
        return self::entryAt($db, $date)['regime'];
    }

    public static function isRempe(Db $db, ?string $date = null): bool
    {
        return self::at($db, $date) === self::REMPE;
    }

    /** A empresa esteve no REMPE em algum dia do intervalo (inclusive)? */
    public static function rempeBetween(Db $db, string $from, string $to): bool
    {
        foreach (self::periods($db) as [$a, $b, $r]) {
            if ($r === self::REMPE && $a <= $to && ($b === null || $b >= $from)) {
                return true;
            }
        }
        return false;
    }

    /** Períodos [de, até (null = sem fim), regime]. */
    public static function periods(Db $db): array
    {
        $h = self::history($db);
        $out = [];
        foreach ($h as $i => $e) {
            $next = $h[$i + 1]['from'] ?? null;
            $out[] = [$e['from'], $next ? FiscalParams::day($next, -1) : null, $e['regime']];
        }
        return $out;
    }

    /** Resumo para o ecrã: regime de hoje e histórico legível. */
    public static function info(Db $db): array
    {
        $now = self::entryAt($db);
        return ['regime' => $now['regime'], 'name' => self::NAMES[$now['regime']], 'category' => $now['category'],
            'since' => $now['from'] === FiscalParams::ALWAYS ? null : $now['from'],
            'history' => array_map(static fn($h) => $h + ['name' => self::NAMES[$h['regime']] ?? $h['regime'], 'since' => $h['from'] === FiscalParams::ALWAYS ? null : $h['from']], self::history($db)),
            'names' => self::NAMES, 'categories' => self::CATEGORIES];
    }

    // ------------------------------------------------------------------ escrita

    /**
     * Muda de regime a partir de uma data (inclusive). Só se acrescenta depois da última mudança (para refazer, use
     * undoLast). Recusa se já houver documentos de venda emitidos a partir dessa data que não estejam de acordo com o
     * regime novo: faturas com IVA (entrada no REMPE) ou faturas com o motivo 20 (saída do REMPE).
     */
    public static function change(Db $db, array $d): array
    {
        $regime = (string) ($d['regime'] ?? '');
        if (!isset(self::NAMES[$regime])) {
            throw new UserError('Escolha o regime: contabilidade organizada ou REMPE.');
        }
        $from = trim((string) ($d['from'] ?? ''));
        if ($from === '') {
            throw new UserError('Indique a data a partir da qual a empresa muda de regime.');
        }
        $from = FiscalParams::day($from);
        $category = $regime === self::REMPE ? ((string) ($d['category'] ?? '') ?: null) : null;
        if ($category !== null && !isset(self::CATEGORIES[$category])) {
            throw new UserError('Categoria inválida: micro ou pequena empresa.');
        }
        return $db->transaction(static function () use ($db, $regime, $from, $category) {
            $h = self::history($db);
            $last = $h[count($h) - 1];
            if ($from <= $last['from'] && $last['from'] !== FiscalParams::ALWAYS) {
                throw new UserError('Já há uma mudança de regime a ' . self::dmy($last['from']) . '. A nova mudança tem de ser depois dessa data (ou desfaça a última).');
            }
            $cur = self::at($db, $from);
            if ($cur === $regime && ($regime !== self::REMPE || $category === self::entryAt($db, $from)['category'])) {
                throw new UserError('A empresa já está em ' . self::NAMES[$regime] . ' nessa data.');
            }
            self::assertNoConflicts($db, $regime, $from);
            $h[] = ['from' => $from, 'regime' => $regime, 'category' => $category, 'by' => Auth::author(), 'at' => date('Y-m-d H:i:s')];
            self::save($db, $h);
            if ($regime === self::REMPE) {
                self::ensureCodes($db);
            }
            $db->audit('empresa.regime', ['regime' => $regime, 'desde' => $from, 'categoria' => $category]);
            return self::info($db);
        });
    }

    /** Desfaz a última mudança de regime (se ainda não houver documentos que dependam dela). */
    public static function undoLast(Db $db): array
    {
        return $db->transaction(static function () use ($db) {
            $h = self::history($db);
            if (count($h) < 2) {
                throw new UserError('Não há nenhuma mudança de regime para desfazer.');
            }
            $last = array_pop($h);
            $prev = $h[count($h) - 1]['regime'];
            if ($prev !== $last['regime']) {
                self::assertNoConflicts($db, $prev, $last['from']);
            }
            self::save($db, $h);
            $db->audit('empresa.regime_desfeito', ['regime' => $last['regime'], 'desde' => $last['from']]);
            return self::info($db);
        });
    }

    /** Regime na criação da empresa (sem data: desde sempre). */
    public static function initial(Db $db, string $regime, ?string $category = null): void
    {
        $regime = $regime === self::REMPE ? self::REMPE : self::ORGANIZADA;
        $category = $regime === self::REMPE && isset(self::CATEGORIES[(string) $category]) ? $category : null;
        self::save($db, [['from' => FiscalParams::ALWAYS, 'regime' => $regime, 'category' => $category, 'by' => Auth::author(), 'at' => date('Y-m-d H:i:s')]]);
        if ($regime === self::REMPE) {
            self::ensureCodes($db);
        }
    }

    /** Cria o código de IVA das vendas do REMPE se ainda não existir (empresas antigas ou que mudam para o REMPE). */
    public static function ensureCodes(Db $db): void
    {
        if (!$db->value('SELECT 1 FROM vat_codes WHERE code = ?', [self::TEU_CODE])) {
            $db->insert('vat_codes', ['code' => self::TEU_CODE, 'name' => 'Sem IVA: Tributo Especial Unificado (REMPE)', 'rate_bp' => 0, 'kind' => 'isento', 'account' => null]);
        }
    }

    // ------------------------------------------------------------------ regras dos documentos

    /** Código de IVA proposto nas vendas sem código indicado. */
    public static function defaultSaleCode(Db $db, string $date): string
    {
        return self::isRempe($db, $date) && $db->value('SELECT 1 FROM vat_codes WHERE code = ?', [self::TEU_CODE]) ? self::TEU_CODE : 'NOR';
    }

    /**
     * Problemas de um documento de venda face ao regime na data dele (lista vazia = está bem). Linhas com IVA ou com
     * um motivo de isenção que não é o do REMPE.
     */
    public static function saleProblems(Db $db, array $doc): array
    {
        $t = Sales::TYPES[$doc['type'] ?? ''] ?? null;
        // só faturas, faturas-recibo, talões e notas de débito; as notas de crédito seguem a fatura que corrigem
        if (!$t || !$t['accounting'] || $t['sign'] !== 1) {
            return [];
        }
        $out = [];
        if (!self::isRempe($db, (string) $doc['date'])) {
            // v0.23.1: fora do REMPE (ex.: depois de sair do regime) o motivo 20 deixava faturar sem IVA
            foreach ($doc['lines'] ?? [] as $i => $l) {
                if (($l['line_type'] ?? 'N') !== 'D' && (Efatura::exemptionCode($l['exemption'] ?? null) ?? '') === '20') {
                    $out[] = 'a linha ' . (int) ($l['line_no'] ?? $i + 1) . ' tem o motivo 20 (Tributo Especial Unificado), mas nesta data a empresa não está no REMPE';
                }
            }
            return $out;
        }
        foreach ($doc['lines'] ?? [] as $i => $l) {
            if (($l['line_type'] ?? 'N') === 'D') {
                continue; // dedução de um adiantamento: segue o IVA do adiantamento
            }
            $n = (int) ($l['line_no'] ?? $i + 1);
            if ((int) $l['vat_rate_bp'] > 0) {
                $out[] = "a linha {$n} tem IVA";
            } elseif (!in_array(Efatura::exemptionCode($l['exemption'] ?? null) ?? '', self::REMPE_EXEMPTIONS, true)) {
                $out[] = "a linha {$n} não tem o motivo 20 (Tributo Especial Unificado)";
            }
        }
        return $out;
    }

    public static function assertSale(Db $db, array $doc): void
    {
        $p = self::saleProblems($db, $doc);
        if ($p && !self::isRempe($db, (string) $doc['date'])) {
            throw new UserError('Nesta data a empresa já não está no REMPE: a fatura leva IVA (use a taxa normal ou o motivo de isenção certo). '
                . 'Corrija: ' . implode('; ', $p) . '.');
        }
        if ($p) {
            throw new UserError('Empresa no REMPE: as faturas não levam IVA e indicam "Tributo Especial Unificado" (art. 28.º da Lei n.º 70/VIII/2014). '
                . 'Use a taxa "' . self::TEU_CODE . '" em todas as linhas (' . implode('; ', $p) . ').');
        }
    }

    // ------------------------------------------------------------------ interno

    private static function save(Db $db, array $h): void
    {
        usort($h, static fn($a, $b) => strcmp($a['from'], $b['from']));
        $db->setMeta('regime_history', json_encode(array_values($h), JSON_UNESCAPED_UNICODE));
        $db->setMeta('tax_regime', self::at($db));
    }

    /** Documentos de venda emitidos a partir de $from que contrariam $regime. */
    private static function assertNoConflicts(Db $db, string $regime, string $from): void
    {
        $fiscal = array_keys(array_filter(Sales::TYPES, static fn($t) => $t['accounting'] && $t['sign'] !== 0));
        $fiscal = array_values(array_diff($fiscal, ['NC']));
        $in = implode(',', array_fill(0, count($fiscal), '?'));
        if ($regime === self::REMPE) {
            $n = (int) $db->value("SELECT COUNT(DISTINCT d.id) FROM sales_docs d JOIN sales_doc_lines l ON l.doc_id = d.id
                WHERE d.status = 'emitido' AND d.date >= ? AND d.type IN ($in) AND l.vat_rate_bp > 0 AND l.line_type <> 'D'", [$from, ...$fiscal]);
            if ($n) {
                throw new UserError("Já há {$n} documento(s) de venda com IVA emitidos desde " . self::dmy($from) . '. No REMPE as faturas não levam IVA: escolha uma data posterior ou corrija-os com notas de crédito.');
            }
        } else {
            $n = (int) $db->value("SELECT COUNT(DISTINCT d.id) FROM sales_docs d JOIN sales_doc_lines l ON l.doc_id = d.id
                WHERE d.status = 'emitido' AND d.date >= ? AND d.type IN ($in) AND l.exemption = ?", [$from, ...$fiscal, self::TEU_EXEMPTION]);
            if ($n) {
                throw new UserError("Já há {$n} documento(s) de venda do REMPE (Tributo Especial Unificado) emitidos desde " . self::dmy($from) . '. Escolha uma data posterior.');
            }
        }
    }

    private static function dmy(string $d): string
    {
        return substr($d, 8, 2) . '/' . substr($d, 5, 2) . '/' . substr($d, 0, 4);
    }
}
