<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Importar os recibos de meses cujos salários já estão na contabilidade (lançados à mão ou importados antes de usar o
 * Pessoal). Cada mês fica no Pessoal como histórico (payroll_runs.historic = 1): dá os recibos, o mapa anual e a
 * declaração de cada trabalhador, mas não cria, altera nem anula lançamentos e não gera obrigações por pagar.
 *
 * - .xlsx ou .csv, uma linha por trabalhador e mês. Os valores são os do recibo: nada é recalculado.
 * - Além das colunas fixas, cada tipo de abono do Pessoal tem uma coluna com o seu nome. Uma coluna com valores que o
 *   programa não reconhece é um erro, para nenhum valor se perder em silêncio.
 * - Um mês sem salários na contabilidade é recusado: esse processa-se da forma normal, para o gasto ficar lançado.
 * - Importar outra vez um mês de histórico substitui-o. Tudo ou nada, como na importação de trabalhadores.
 */
final class PayrollHistory
{
    /** Colunas fixas: [rótulo no modelo, outros nomes aceites (normalizados), obrigatória]. */
    public const FIELDS = [
        'month' => ['Mês', ['mes', 'periodo'], true],
        'nif' => ['NIF', ['nif', 'contribuinte'], false],
        'name' => ['Nome', ['nome', 'trabalhador', 'nome_completo'], false],
        'base' => ['Vencimento base', ['vencimento_base', 'vencimento', 'salario_base'], true],
        'absence' => ['Faltas', ['faltas'], false],
        'inps_employee' => ['INPS trabalhador', ['inps_trabalhador', 'inps_do_trabalhador'], true],
        'irps' => ['IRPS', ['irps', 'irps_retido'], true],
        'other' => ['Outros descontos', ['outros_descontos'], false],
        'net' => ['Líquido', ['liquido', 'liquido_a_receber'], true],
        'inps_employer' => ['INPS entidade', ['inps_entidade', 'inps_da_entidade', 'inps_empresa', 'inps_da_empresa'], true],
        'inps_base' => ['Base INPS', ['base_inps', 'base_do_inps'], false],
        'irps_base' => ['Base IRPS', ['base_irps', 'base_do_irps'], false],
    ];

    /** Diferença de arredondamento aceite entre o líquido do recibo e o calculado (1 escudo). */
    private const ROUNDING = 100;

    /** @return array{rows:list<array<string,mixed>>,months:list<array<string,mixed>>,errors:int,saved:bool,columns:list<string>} */
    public static function run(Db $db, string $content, string $filename, bool $commit): array
    {
        [$headers, $data] = PayrollImport::read($content, $filename);
        $types = array_values(array_filter(Payroll::items($db), static fn($t) => (int) $t['active'] === 1));
        [$map, $items] = self::columns($headers, $data, $types);
        $rows = [];
        $months = [];
        $errors = 0;
        $rollback = new \RuntimeException('importacao-desfeita');
        $saved = false;
        try {
            $db->transaction(static function () use ($db, $data, $map, $items, $commit, $rollback, &$rows, &$months, &$errors) {
                $seen = [];
                $runs = [];
                foreach ($data as [$line, $cells]) {
                    $get = static fn(string $f): mixed => $map[$f] === null ? '' : ($cells[$map[$f]] ?? '');
                    $row = ['line' => $line, 'name' => trim((string) $get('name')), 'month' => trim((string) $get('month')), 'gross' => null, 'net' => null, 'error' => null];
                    try {
                        [$year, $month] = self::month($get('month'));
                        $row['month'] = sprintf('%04d-%02d', $year, $month);
                        $e = self::employee($db, (string) $get('nif'), $row['name']);
                        $row['name'] = (string) $e['name'];
                        $key = $row['month'] . '/' . $e['id'];
                        if (isset($seen[$key])) {
                            throw new UserError("Repetido no ficheiro (linha {$seen[$key]}).");
                        }
                        $seen[$key] = $line;
                        $runs[$row['month']] ??= self::openMonth($db, $year, $month, $months);
                        [$l, $lineItems] = self::line($get, $cells, $items, $e, $runs[$row['month']]);
                        $lineId = $db->insert('payroll_lines', ['run_id' => $runs[$row['month']]['id'], 'employee_id' => (int) $e['id']] + $l);
                        foreach ($lineItems as $it) {
                            $db->insert('payroll_line_items', ['line_id' => $lineId] + $it);
                        }
                        if ($l['other_deductions_cents'] > 0) {
                            $db->insert('payroll_deductions', ['line_id' => $lineId, 'kind' => 'outro', 'description' => 'Outros descontos', 'amount_cents' => $l['other_deductions_cents']]);
                        }
                        $row['gross'] = $l['gross_cents'];
                        $row['net'] = $l['net_cents'];
                        $months[$row['month']]['employees']++;
                        $months[$row['month']]['gross'] += $l['gross_cents'];
                    } catch (UserError $ex) {
                        $row['error'] = $ex->getMessage();
                        $errors++;
                    }
                    $rows[] = $row;
                }
                if (!$commit || $errors || !$rows) {
                    throw $rollback;
                }
                $db->audit('pessoal.historico_importado', ['meses' => array_keys($months), 'linhas' => count($rows)]);
            });
            $saved = true;
        } catch (\RuntimeException $ex) {
            if ($ex !== $rollback) {
                throw $ex;
            }
        }
        ksort($months);
        return ['rows' => $rows, 'months' => array_values($months), 'errors' => $errors, 'saved' => $saved, 'columns' => self::labels($types)];
    }

    /** Colunas do modelo: as fixas, com os abonos a seguir às faltas. */
    public static function template(Db $db): array
    {
        return ['columns' => self::labels(array_values(array_filter(Payroll::items($db), static fn($t) => (int) $t['active'] === 1)))];
    }

    private static function labels(array $types): array
    {
        $out = [];
        foreach (self::FIELDS as $k => $f) {
            $out[] = $f[0];
            if ($k === 'absence') {
                array_push($out, ...array_column($types, 'name'));
            }
        }
        return $out;
    }

    /** @return array{0:array<string,?int>,1:array<int,array<string,mixed>>} colunas fixas e coluna → tipo de abono */
    private static function columns(array $headers, array $data, array $types): array
    {
        $map = array_fill_keys(array_keys(self::FIELDS), null);
        $byName = [];
        foreach ($types as $t) {
            $byName[PayrollImport::normalize((string) $t['name'])] = $t;
        }
        $items = [];
        $unknown = [];
        foreach ($headers as $i => $h) {
            $n = PayrollImport::normalize((string) $h);
            foreach (self::FIELDS as $k => [, $names]) {
                if ($map[$k] === null && in_array($n, $names, true)) {
                    $map[$k] = $i;
                    continue 2;
                }
            }
            if (isset($byName[$n])) {
                $items[$i] = $byName[$n];
                unset($byName[$n]);
            } elseif (array_filter($data, static fn($r) => trim((string) ($r[1][$i] ?? '')) !== '')) {
                $unknown[] = $h !== '' ? "\"{$h}\"" : 'coluna ' . ($i + 1);
            }
        }
        if ($unknown) {
            throw new UserError('Colunas não reconhecidas: ' . implode(', ', $unknown) . '. Use os nomes do modelo; um abono tem de ter o nome do seu tipo em Pessoal.');
        }
        $missing = array_filter(self::FIELDS, static fn($f, $k) => $f[2] && $map[$k] === null, ARRAY_FILTER_USE_BOTH);
        if ($missing || ($map['name'] === null && $map['nif'] === null)) {
            throw new UserError('Faltam colunas: ' . implode(', ', array_column($missing, 0) ?: ['Nome ou NIF']) . '.');
        }
        return [$map, $items];
    }

    /** @return array{0:int,1:int} */
    private static function month(mixed $v): array
    {
        $s = trim((string) $v);
        if (is_int($v) || is_float($v)) {
            $s = gmdate('Y-m', (int) round(((float) $v - 25569) * 86400)); // data do Excel
        }
        if (preg_match('/^(\d{4})[-\/](\d{1,2})(?:[-\/]\d{1,2})?$/', $s, $m)) {
            [$y, $mo] = [(int) $m[1], (int) $m[2]];
        } elseif (preg_match('/^(?:\d{1,2}[-\/])?(\d{1,2})[-\/](\d{4})$/', $s, $m)) {
            [$y, $mo] = [(int) $m[2], (int) $m[1]];
        } else {
            throw new UserError("Mês ilegível ({$s}). Use AAAA-MM, por exemplo 2026-01.");
        }
        if ($mo < 1 || $mo > 12 || $y < 2000 || $y > 2100) {
            throw new UserError("Mês inválido ({$s}).");
        }
        return [$y, $mo];
    }

    private static function employee(Db $db, string $nif, string $name): array
    {
        $nif = (string) preg_replace('/\D/', '', $nif);
        $e = $nif !== '' ? $db->one('SELECT * FROM employees WHERE nif = ?', [$nif]) : null;
        $e ??= $name !== '' ? $db->one('SELECT * FROM employees WHERE name = ?', [$name]) : null;
        if (!$e) {
            foreach ($name !== '' ? $db->all('SELECT * FROM employees') : [] as $x) { // sem distinguir maiúsculas nem acentos
                if (PayrollImport::normalize((string) $x['name']) === PayrollImport::normalize($name)) {
                    $e = $x;
                }
            }
        }
        if (!$e) {
            throw new UserError('Não há ficha deste trabalhador. Crie-a primeiro em Pessoal (se já saiu, com a data de saída).');
        }
        if ($nif !== '' && !empty($e['nif']) && $e['nif'] !== $nif) {
            throw new UserError('O NIF não é o da ficha com este nome.');
        }
        return $e;
    }

    /** Abre o mês de histórico (substitui um histórico anterior) e regista-o em $months. */
    private static function openMonth(Db $db, int $year, int $month, array &$months): array
    {
        $old = $db->one('SELECT id, historic FROM payroll_runs WHERE year = ? AND month = ?', [$year, $month]);
        if ($old && !(int) $old['historic']) {
            throw new UserError(sprintf('%02d/%d já tem um processamento no Pessoal.', $month, $year));
        }
        $costs = Payroll::otherCosts($db, $year, $month);
        if (!$costs) {
            throw new UserError(sprintf('%02d/%d não tem salários na contabilidade. Faça o processamento normal desse mês, que também os lança.', $month, $year));
        }
        if ($old) {
            $db->run('DELETE FROM payroll_runs WHERE id = ?', [$old['id']]);
        }
        $last = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $month)));
        $run = ['year' => $year, 'month' => $month, 'date' => $last, 'status' => 'lancado', 'historic' => 1,
            'inps_employee_bp' => (int) (FiscalParams::get($db, 'inps_employee_bp', $last) ?? 0), 'inps_employer_bp' => (int) (FiscalParams::get($db, 'inps_employer_bp', $last) ?? 0)];
        $months[sprintf('%04d-%02d', $year, $month)] = ['month' => sprintf('%04d-%02d', $year, $month), 'employees' => 0, 'gross' => 0, 'ledger' => $costs['total'], 'replaces' => (bool) $old];
        return ['id' => $db->insert('payroll_runs', $run)] + $run;
    }

    /** @return array{0:array<string,mixed>,1:list<array<string,mixed>>} linha (valores do recibo) e abonos */
    private static function line(callable $get, array $cells, array $items, array $e, array $run): array
    {
        $v = static function (string $f) use ($get): ?int {
            $x = $get($f);
            if (trim((string) $x) === '') {
                return null;
            }
            $c = PayrollImport::money($x, self::FIELDS[$f][0]);
            if ($c < 0) {
                throw new UserError(self::FIELDS[$f][0] . ': o valor não pode ser negativo.');
            }
            return $c;
        };
        foreach (self::FIELDS as $f => [$label, , $required]) {
            if ($required && $f !== 'month' && $v($f) === null) {
                throw new UserError("Falta o valor de {$label} (ponha 0 se não houver).");
            }
        }
        $lineItems = [];
        foreach ($items as $i => $t) {
            $x = $cells[$i] ?? '';
            $amount = trim((string) $x) === '' ? 0 : PayrollImport::money($x, (string) $t['name']);
            if ($amount < 0) {
                throw new UserError("{$t['name']}: o valor não pode ser negativo.");
            }
            if ($amount > 0) {
                $lineItems[] = ['item_id' => (int) $t['id'], 'name' => (string) $t['name'], 'amount_cents' => $amount,
                    'inps' => (int) $t['inps'], 'irps' => (int) $t['irps'], 'irps_separate' => (int) $t['irps_separate']];
            }
        }
        $l = Payroll::compute(['base_cents' => $v('base'), 'absence_cents' => $v('absence') ?? 0, 'other_deductions_cents' => $v('other') ?? 0, 'irps_cents' => $v('irps')], $lineItems, $e, $run);
        $expected = $l['gross_cents'] - $v('inps_employee') - $v('irps') - ($v('other') ?? 0);
        if (abs($expected - $v('net')) > self::ROUNDING) {
            throw new UserError('O líquido não bate: ilíquido menos descontos dá ' . Money::format($expected) . ' e o ficheiro tem ' . Money::format($v('net')) . '.');
        }
        $l = ['inps_employee_cents' => $v('inps_employee'), 'inps_employer_cents' => $v('inps_employer'), 'net_cents' => $v('net'), 'irps_manual' => 1,
            'absence_manual_cents' => $v('absence') ?? 0] + $l;
        if ($v('inps_base') !== null) {
            $l['inps_base_cents'] = $v('inps_base');
        }
        if ($v('irps_base') !== null) { // base única do recibo: sem retenção autónoma à parte
            $l['irps_base_cents'] = $v('irps_base');
            $l['irps_separate_base_cents'] = 0;
            $l['separate_detail'] = null;
        }
        return [$l, $lineItems];
    }
}
