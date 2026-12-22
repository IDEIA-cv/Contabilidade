<?php
declare(strict_types=1);

namespace Ideia\Import;

use Ideia\Db;
use Ideia\Ledger;
use Ideia\Money;
use Ideia\Purchases;
use Ideia\Sales;
use Ideia\UserError;

/**
 * Importação de compras a partir de uma folha: uma linha por fatura ou despesa, de fornecedores nacionais ou estrangeiros.
 *
 * O total da folha manda: as linhas do documento são calculadas a partir do total e do IVA, e o que o IVA não explica fica
 * como parte isenta. Um documento já registado (mesmo IUD, ou mesmo fornecedor e número) é saltado, por isso a mesma folha
 * pode ser importada outra vez depois de acrescentar linhas.
 */
final class PurchaseSheet
{
    /** Câmbio fixo do escudo face ao euro (acordo de cooperação cambial de 1998): CVE por 1 EUR. */
    private const EUR_RATE = '110.265';

    private const TYPES = ['fc' => 'FC', 'fatura' => 'FC', 'factura' => 'FC', 'fp' => 'FP', 'despesa' => 'FP', 'despesa paga' => 'FP',
        'fatura-recibo' => 'FP', 'factura-recibo' => 'FP', 'talao' => 'FP', 'talão' => 'FP', 'recibo' => 'FP'];

    /**
     * Cria os documentos (dentro da transação de quem chama). opts: register (registar logo; senão ficam em rascunho).
     *
     * @param list<array<string, mixed>> $rows linhas de Csv::parse
     * @param list<array{line: int, message: string}> $errors
     * @return array{imported: int, skipped: int, suppliers: int, paid: int, total_cents: int}
     */
    public static function run(Db $db, array $rows, bool $register, array &$errors): array
    {
        $out = ['imported' => 0, 'skipped' => 0, 'suppliers' => 0, 'paid' => 0, 'total_cents' => 0];
        // por data, para a numeração interna seguir a ordem dos documentos
        usort($rows, static fn(array $a, array $b) => [Csv::date($a['data']) ?? '', $a['_line']] <=> [Csv::date($b['data']) ?? '', $b['_line']]);
        $seen = [];
        foreach ($rows as $r) {
            try {
                $doc = self::document($db, $r);
                [$party, $new] = self::supplier($db, $r, $doc['currency']);
                $key = $party . '|' . $doc['type'] . '|' . $doc['number'];
                if (isset($seen[$key])) {
                    throw new UserError("O documento {$doc['number']} deste fornecedor está repetido na folha (linha {$seen[$key]}).");
                }
                $seen[$key] = $r['_line'];
                if (self::exists($db, $party, $doc['number'], $doc['iud'])) {
                    $out['skipped']++;
                    continue;
                }
                $saved = Purchases::save($db, [
                    'type' => $doc['type'], 'date' => $doc['date'], 'due_date' => $doc['due'], 'third_party' => $party, 'supplier_doc' => $doc['number'],
                    'payment_method' => $doc['type'] === 'FP' ? $doc['method'] : '', 'cash_account' => $doc['cash_account'],
                    'notes' => 'Importado de folha.' . ($doc['iud'] !== '' ? ' IUD ' . $doc['iud'] : ''),
                    'fx_currency' => $doc['currency'], 'fx_rate' => $doc['rate'], 'fx_total' => $doc['foreign'],
                    'lines' => self::lines($db, $r, $doc), 'register' => $register,
                ]);
                if ($doc['iud'] !== '') {
                    $db->run('UPDATE purchase_docs SET iud = ? WHERE id = ?', [$doc['iud'], $saved['id']]);
                }
                if ($register && $doc['type'] === 'FC' && $doc['paid'] !== '') {
                    Purchases::pay($db, ['id' => $saved['id'], 'date' => $doc['paid'], 'payment_method' => $doc['method'], 'cash_account' => $doc['cash_account']]);
                    $out['paid']++;
                }
                $out['imported']++;
                $out['suppliers'] += $new ? 1 : 0;
                $out['total_cents'] += (int) $saved['total_cents'];
            } catch (UserError $e) {
                $errors[] = ['line' => (int) $r['_line'], 'message' => $e->getMessage()];
            }
        }
        return $out;
    }

    /**
     * Lê e confere os campos do documento. O total fica em centavos de CVE.
     *
     * @param array<string, mixed> $r
     * @return array{type: string, date: string, due: string, paid: string, number: string, iud: string, method: string, cash_account: string, currency: string, rate: string, foreign: string, total: int}
     */
    private static function document(Db $db, array $r): array
    {
        $kind = mb_strtolower(self::cell($r, 'tipo')) ?: 'fatura';
        $type = self::TYPES[$kind] ?? null;
        if ($type === null) {
            throw new UserError("Tipo desconhecido: {$kind}. Use \"fatura\" (fica por pagar) ou \"fatura-recibo\" (já paga).");
        }
        $date = self::day($r, 'data', 'Data');
        if ($date === '') {
            throw new UserError('Falta a data do documento.');
        }
        if (!$db->value('SELECT 1 FROM fiscal_years WHERE ? BETWEEN start_date AND end_date', [$date])) {
            throw new UserError('Não existe exercício para a data ' . $date . '. Crie-o em Exercícios e fecho.');
        }
        $number = self::cell($r, 'documento');
        if ($number === '') {
            throw new UserError('Falta o número do documento do fornecedor.');
        }
        $method = strtoupper(self::cell($r, 'meio_pagamento')) ?: 'TB';
        if (!isset(Sales::PAYMENT_METHODS[$method])) {
            throw new UserError("Meio de pagamento desconhecido: {$method}. Use " . implode(', ', array_keys(Sales::PAYMENT_METHODS)) . '.');
        }
        $amount = Money::toCents(self::cell($r, 'total'));
        if ($amount <= 0) {
            throw new UserError('O total tem de ser maior do que zero. As notas de crédito registam-se em Compras, a partir da fatura.');
        }
        $currency = strtoupper(self::cell($r, 'moeda')) ?: 'CVE';
        $rate = '';
        $total = $amount;
        if ($currency !== 'CVE') {
            $rate = str_replace([' ', ','], ['', '.'], self::cell($r, 'cambio')) ?: ($currency === 'EUR' ? self::EUR_RATE : '');
            if (!is_numeric($rate) || (float) $rate <= 0) {
                throw new UserError("Falta o câmbio: quantos CVE vale 1 {$currency} na data do documento.");
            }
            $total = (int) round($amount * (float) $rate);
        }
        return ['type' => $type, 'date' => $date, 'due' => self::day($r, 'vencimento', 'Data de vencimento'), 'paid' => self::day($r, 'pago_em', 'Data de pagamento'),
            'number' => $number, 'iud' => self::cell($r, 'iud'), 'method' => $method, 'cash_account' => self::cell($r, 'conta_pagamento'),
            'currency' => $currency, 'rate' => $rate, 'foreign' => $currency === 'CVE' ? '' : self::cell($r, 'total'), 'total' => $total];
    }

    /**
     * Linhas do documento, com o total exatamente igual ao da folha: parte tributada (calculada pelo IVA) e parte isenta (o resto).
     *
     * @param array<string, mixed> $r
     * @param array{number: string, currency: string, total: int} $doc
     * @return list<array<string, mixed>>
     */
    private static function lines(Db $db, array $r, array $doc): array
    {
        $line = ['description' => self::cell($r, 'descricao') ?: 'Documento ' . $doc['number'], 'account' => self::cell($r, 'conta'), 'withholding' => self::cell($r, 'retencao')];
        $code = strtoupper(self::cell($r, 'codigo_iva'));
        $vat = Money::toCents(self::cell($r, 'iva'));
        if ($vat < 0) {
            throw new UserError('O IVA não pode ser negativo.');
        }
        // o IVA cobrado por um fornecedor estrangeiro não é IVA de Cabo Verde: não se deduz e faz parte do gasto
        if ($code === '') {
            $code = $vat > 0 && $doc['currency'] === 'CVE' ? 'DED' : 'ISE';
        }
        $v = $db->one('SELECT rate_bp, reverse_charge FROM vat_codes WHERE code = ?', [$code]);
        if (!$v) {
            throw new UserError("O código de IVA {$code} não existe. Veja os códigos em Dados e configuração → Códigos de IVA.");
        }
        $bp = (int) $v['rate_bp'];
        $total = $doc['total'];
        if ($bp === 0 || (int) $v['reverse_charge']) {
            return [$line + ['price_cents' => $total, 'vat_code' => $code]];
        }
        if ($doc['currency'] !== 'CVE') {
            throw new UserError("O código {$code} é de IVA cobrado em Cabo Verde e o documento está em {$doc['currency']}. Deixe-o vazio ou use um código de autoliquidação.");
        }
        $gross = static fn(int $net): int => $net + intdiv($net * $bp + 5000, 10000);
        $full = (int) round($total * 10000 / (10000 + $bp));
        // arredondamentos do emitente: até 1 CVE, ou 0,2% do total com o máximo de 5 CVE, todo o documento é tributado
        $slack = max(100, min(500, intdiv($total, 500)));
        $net = $vat === 0 || abs($total - $full - $vat) <= $slack ? $full : (int) round($vat * 10000 / $bp);
        while ($gross($net) > $total && $gross($net) - $total <= 2) {
            $net--;
        }
        $rest = $total - $gross($net);
        if ($rest < 0) {
            throw new UserError('O IVA (' . Money::format($vat) . ') é demasiado alto para o total (' . Money::format($total) . ") à taxa do código {$code}.");
        }
        $lines = [$line + ['price_cents' => $net, 'vat_code' => $code]];
        if ($rest > 0) {
            $lines[] = ['description' => $rest <= 2 ? 'Arredondamento' : $line['description'] . ' (parte sem IVA)'] + $line + ['price_cents' => $rest, 'vat_code' => 'ISE'];
        }
        return $lines;
    }

    /**
     * Fornecedor pelo NIF ou, sem NIF, pelo nome; cria-o se não existir.
     *
     * @param array<string, mixed> $r
     * @return array{0: int, 1: bool} id e se é novo
     */
    private static function supplier(Db $db, array $r, string $currency): array
    {
        $nif = self::cell($r, 'nif');
        $digits = preg_replace('/\D/', '', $nif) ?? '';
        $name = self::cell($r, 'fornecedor');
        if ($digits === '' && $name === '') {
            throw new UserError('Falta o fornecedor: indique o NIF ou o nome.');
        }
        $found = $digits !== ''
            ? $db->one("SELECT id, kind FROM third_parties WHERE nif = ? ORDER BY (kind IN ('F','A')) DESC, id LIMIT 1", [$digits])
            : $db->one("SELECT id, kind FROM third_parties WHERE name = ? COLLATE NOCASE ORDER BY (kind IN ('F','A')) DESC, id LIMIT 1", [$name]);
        if ($found) {
            if ($found['kind'] === 'C') {
                $db->run("UPDATE third_parties SET kind = 'A' WHERE id = ?", [$found['id']]);
            }
            return [(int) $found['id'], false];
        }
        $country = strtoupper(self::cell($r, 'pais')) ?: ($currency === 'CVE' ? 'CV' : '');
        if (!preg_match('/^[A-Z]{2}$/', $country)) {
            throw new UserError('Falta o país do fornecedor estrangeiro (2 letras, ex.: PT, US, IE).');
        }
        $t = Ledger::saveThirdParty($db, ['name' => $name !== '' ? $name : 'Fornecedor ' . $nif, 'nif' => $nif, 'kind' => 'F', 'country' => $country]);
        return [(int) $t['id'], true];
    }

    private static function exists(Db $db, int $party, string $number, string $iud): bool
    {
        return ($iud !== '' && $db->value('SELECT 1 FROM purchase_docs WHERE iud = ?', [$iud]))
            || (bool) $db->value("SELECT 1 FROM purchase_docs WHERE third_party = ? AND supplier_doc = ? AND type IN ('FC','FP') AND status <> 'anulado'", [$party, $number]);
    }

    /** @param array<string, mixed> $r */
    private static function cell(array $r, string $k): string
    {
        return trim((string) ($r[$k] ?? ''));
    }

    /** @param array<string, mixed> $r */
    private static function day(array $r, string $k, string $label): string
    {
        $s = self::cell($r, $k);
        $d = $s === '' ? '' : Csv::date($s);
        if ($d === null) {
            throw new UserError("{$label} inválida: {$s}");
        }
        return $d;
    }
}
