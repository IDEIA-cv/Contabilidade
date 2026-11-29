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

    public static function all(Db $db): array
    {
        $out = [];
        foreach (self::DEFS as $k => [$label, $type, $def]) {
            $v = $db->meta('fp_' . $k);
            $out[$k] = ['label' => $label, 'type' => $type, 'value' => $v !== null && $v !== '' ? ($type === 'rate' ? (int) $v : $v) : ($type === 'rate' ? null : $def), 'default' => $def];
        }
        return $out;
    }

    /** Valor de um parâmetro (taxa em pontos base ou código de conta); null se a taxa não estiver definida. */
    public static function get(Db $db, string $key): int|string|null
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
            $raw = trim((string) $in[$k]);
            if ($raw === '') {
                $db->setMeta('fp_' . $k, null);
                continue;
            }
            if ($type === 'rate') {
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
