<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Parâmetros fiscais da empresa (meta): taxas legais e contas usadas nos lançamentos automáticos.
 * As taxas ficam em branco até o contabilista as preencher: a aplicação não sugere valores que não foram confirmados.
 */
final class FiscalParams
{
    /** chave => [descrição, tipo (rate|account), valor por omissão] */
    public const DEFS = [
        'irpc_rate_bp' => ['Taxa de IRPC (estimativa do imposto)', 'rate', null],
        'inps_employee_bp' => ['INPS a cargo do trabalhador', 'rate', null],
        'inps_employer_bp' => ['INPS a cargo da entidade empregadora', 'rate', null],
        'irps_table' => ['Tabela de retenção de IRPS (trabalho dependente)', 'table', null],
        'min_wage_cents' => ['Salário mínimo nacional (mensal)', 'money', null],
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
    ];

    /**
     * Valores publicados (não confirmados no texto legal): só servem para o botão "Preencher com os valores publicados".
     * A aplicação nunca os grava sozinha. Fontes: CIRPS republicado pela Lei n.º 116/IX/2021, segundo PwC Tax Summaries (05/2026),
     * Teamed (10/2026) e INOVE (06/2026); INPS pela Portaria Conjunta n.º 28/2024; salário mínimo pela Resolução n.º 4/2026.
     */
    public const PUBLISHED = [
        'inps_employee_bp' => 850,
        'inps_employer_bp' => 1600,
        'irps_table' => ['brackets' => [
            ['upto_cents' => 8000000, 'rate_bp' => 1400, 'deduct_cents' => 512500],
            ['upto_cents' => 15000000, 'rate_bp' => 2100, 'deduct_cents' => 1072500],
            ['upto_cents' => null, 'rate_bp' => 2500, 'deduct_cents' => 1672500],
        ], 'min_cents' => 10000],
        'min_wage_cents' => 1700000,
        'source' => 'CIRPS (Lei n.º 116/IX/2021), Portaria Conjunta n.º 28/2024 e Resolução n.º 4/2026, segundo guias publicados em 2026. Confirme com o contabilista certificado.',
    ];

    public static function all(Db $db): array
    {
        $out = [];
        foreach (self::DEFS as $k => [$label, $type, $def]) {
            $v = $db->meta('fp_' . $k);
            $set = $v !== null && $v !== '';
            $value = match ($type) {
                'rate', 'money' => $set ? (int) $v : null,
                'table' => $set ? json_decode((string) $v, true) : null,
                default => $set ? $v : $def,
            };
            $out[$k] = ['label' => $label, 'type' => $type, 'value' => $value, 'default' => $def];
        }
        return $out;
    }

    /** Valores publicados para o botão de preenchimento (ecrã dos Parâmetros fiscais). */
    public static function published(): array
    {
        return self::PUBLISHED;
    }

    /** Tabela de retenção de IRPS obrigatória para o cálculo pela fórmula. */
    public static function irpsTable(Db $db): array
    {
        $t = self::get($db, 'irps_table');
        if (!is_array($t) || empty($t['brackets'])) {
            throw new UserError('Defina primeiro a "Tabela de retenção de IRPS" em Empresa e cópias → Parâmetros fiscais (ou indique uma taxa fixa na ficha do trabalhador).');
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
    public static function get(Db $db, string $key): int|string|array|null
    {
        return self::all($db)[$key]['value'] ?? null;
    }

    /** Taxa obrigatória para uma operação: erro claro se ainda não foi preenchida. */
    public static function rate(Db $db, string $key): int
    {
        $v = self::get($db, $key);
        if ($v === null) {
            throw new UserError('Defina primeiro a taxa "' . self::DEFS[$key][0] . '" em Empresa e cópias → Parâmetros fiscais.');
        }
        return (int) $v;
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

    /** Grava os parâmetros indicados (taxas em % com vírgula, ex. "21,5"; vazio apaga). */
    public static function save(Db $db, array $in): array
    {
        foreach (self::DEFS as $k => [$label, $type]) {
            if (!array_key_exists($k, $in)) {
                continue;
            }
            $raw = is_array($in[$k]) ? 'array' : trim((string) $in[$k]);
            if ($raw === '') {
                $db->setMeta('fp_' . $k, null);
                continue;
            }
            if ($type === 'table') {
                $t = is_array($in[$k]) ? $in[$k] : json_decode($raw, true);
                if (!is_array($t)) {
                    throw new UserError("Valor inválido em \"{$label}\".");
                }
                $t = self::normalizeIrpsTable($t);
                $db->setMeta('fp_' . $k, $t ? json_encode($t) : null);
            } elseif ($type === 'money') {
                $c = Money::toCents($raw);
                if ($c <= 0) {
                    throw new UserError("Valor inválido em \"{$label}\".");
                }
                $db->setMeta('fp_' . $k, (string) $c);
            } elseif ($type === 'rate') {
                $n = str_replace([',', '%', ' '], ['.', '', ''], $raw);
                if (!is_numeric($n) || (float) $n < 0 || (float) $n > 100) {
                    throw new UserError("Taxa inválida em \"{$label}\": indique uma percentagem entre 0 e 100.");
                }
                $db->setMeta('fp_' . $k, (string) (int) round((float) $n * 100));
            } else {
                $acc = preg_replace('/\D/', '', $raw) ?? '';
                if (!Ledger::isMovementAccount($db, $acc)) {
                    throw new UserError("A conta {$acc} (\"{$label}\") não existe ou não é de movimento.");
                }
                $db->setMeta('fp_' . $k, $acc);
            }
        }
        $db->audit('parametros.fiscais', array_intersect_key($in, self::DEFS));
        return self::all($db);
    }
}
