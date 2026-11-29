<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Pessoal — processamento salarial simplificado.
 *
 * - Fichas dos trabalhadores (vencimento base, subsídios fixos, taxa de IRPS indicada, NIF e n.º de INPS).
 * - Processamento mensal: uma linha por trabalhador ativo; ilíquido = base + subsídios + outros abonos − faltas;
 *   INPS do trabalhador e da entidade pelas taxas dos Parâmetros fiscais (obrigatórias, sem valores sugeridos);
 *   IRPS pela taxa da ficha ou indicado à mão no mês (a aplicação não tem as tabelas de retenção).
 * - Lançamento (diário SAL): débito 632 (ilíquido) e 635 (INPS entidade); crédito 245 (INPS), 242 (IRPS),
 *   238 (outros descontos) e 231 (líquido a pagar). Pagamento: débito 231, crédito caixa/banco.
 * - Recibo de vencimento e mapa mensal de INPS/IRPS.
 */
final class Payroll
{
    // ------------------------------------------------------------------ trabalhadores

    public static function employees(Db $db, bool $all = true): array
    {
        return $db->all('SELECT * FROM employees' . ($all ? '' : ' WHERE active = 1') . ' ORDER BY active DESC, name');
    }

    public static function saveEmployee(Db $db, array $d): array
    {
        $id = !empty($d['id']) ? (int) $d['id'] : null;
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
        $allowance = $cents('allowance');
        if ($base < 0 || $allowance < 0) {
            throw new UserError('Os valores não podem ser negativos.');
        }
        $irps = ($d['irps'] ?? '') !== '' ? (int) round(((float) str_replace(',', '.', (string) $d['irps'])) * 100) : (int) ($d['irps_bp'] ?? 0);
        if ($irps < 0 || $irps > 10000) {
            throw new UserError('A taxa de IRPS tem de estar entre 0 e 100%.');
        }
        foreach (['start_date', 'end_date'] as $k) {
            $v = (string) ($d[$k] ?? '');
            if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                throw new UserError('Data inválida.');
            }
        }
        $flag = static fn(string $k, int $def) => isset($d[$k]) ? (in_array($d[$k], [false, 0, '0', 'false'], true) ? 0 : 1) : $def;
        $row = [
            'name' => mb_substr($name, 0, 120), 'nif' => $nif, 'inps_number' => trim((string) ($d['inps_number'] ?? '')) ?: null,
            'role' => trim((string) ($d['role'] ?? '')) ?: null, 'base_cents' => $base, 'allowance_cents' => $allowance,
            'allowance_taxable' => $flag('allowance_taxable', 1), 'irps_bp' => $irps,
            'start_date' => ($d['start_date'] ?? '') ?: null, 'end_date' => ($d['end_date'] ?? '') ?: null,
            'iban' => trim((string) ($d['iban'] ?? '')) ?: null, 'active' => $flag('active', 1), 'notes' => trim((string) ($d['notes'] ?? '')) ?: null,
        ];
        if ($id) {
            $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
            $db->run("UPDATE employees SET $sets WHERE id = ?", [...array_values($row), $id]);
        } else {
            $id = $db->insert('employees', $row);
        }
        $db->audit('pessoal.trabalhador', ['id' => $id, 'nome' => $row['name']]);
        return $db->one('SELECT * FROM employees WHERE id = ?', [$id]);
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
        $r['lines'] = $db->all('SELECT l.*, e.name, e.nif, e.inps_number, e.role, e.iban FROM payroll_lines l JOIN employees e ON e.id = l.employee_id WHERE l.run_id = ? ORDER BY e.name', [$id]);
        $t = ['gross' => 0, 'inps_employee' => 0, 'irps' => 0, 'other_deductions' => 0, 'net' => 0, 'inps_employer' => 0];
        foreach ($r['lines'] as $l) {
            foreach ($t as $k => $_) {
                $t[$k] += (int) $l[$k . '_cents'];
            }
        }
        $r['totals'] = $t;
        $r['entry'] = $r['entry_id'] ? $db->one('SELECT id, journal, number FROM entries WHERE id = ?', [$r['entry_id']]) : null;
        $r['payment_entry'] = $r['payment_entry_id'] ? $db->one('SELECT id, journal, number FROM entries WHERE id = ?', [$r['payment_entry_id']]) : null;
        return $r;
    }

    /** Cria o processamento de um mês com uma linha por trabalhador ativo nesse mês (taxas de INPS dos Parâmetros fiscais). */
    public static function create(Db $db, int $year, int $month, ?string $date = null): array
    {
        if ($month < 1 || $month > 12) {
            throw new UserError('Mês inválido.');
        }
        if ($db->value('SELECT 1 FROM payroll_runs WHERE year = ? AND month = ?', [$year, $month])) {
            throw new UserError(sprintf('Já existe o processamento de %02d/%d.', $month, $year));
        }
        $first = sprintf('%04d-%02d-01', $year, $month);
        $last = date('Y-m-t', strtotime($first));
        $date = $date ?: $last;
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date)) {
            throw new UserError('Data inválida.');
        }
        $emp = FiscalParams::rate($db, 'inps_employee_bp');
        $er = FiscalParams::rate($db, 'inps_employer_bp');
        $staff = $db->all('SELECT * FROM employees WHERE active = 1 AND (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date >= ?) ORDER BY name', [$last, $first]);
        if (!$staff) {
            throw new UserError('Não há trabalhadores ativos neste mês. Registe-os primeiro em Pessoal → Trabalhadores.');
        }
        return $db->transaction(static function () use ($db, $year, $month, $date, $emp, $er, $staff) {
            $id = $db->insert('payroll_runs', ['year' => $year, 'month' => $month, 'date' => $date, 'inps_employee_bp' => $emp, 'inps_employer_bp' => $er]);
            foreach ($staff as $e) {
                $line = self::compute(['base_cents' => (int) $e['base_cents'], 'allowance_cents' => (int) $e['allowance_cents'], 'other_cents' => 0, 'absence_cents' => 0,
                    'other_deductions_cents' => 0, 'irps_cents' => null], $e, $emp, $er);
                $db->insert('payroll_lines', ['run_id' => $id, 'employee_id' => (int) $e['id']] + $line);
            }
            $db->audit('pessoal.processamento_criado', ['id' => $id, 'mes' => sprintf('%02d/%d', $month, $year)]);
            return self::get($db, $id);
        });
    }

    /** Cálculo de uma linha. irps_cents null = pela taxa da ficha; caso contrário o valor indicado. */
    private static function compute(array $l, array $e, int $empBp, int $erBp): array
    {
        $gross = $l['base_cents'] + $l['allowance_cents'] + $l['other_cents'] - $l['absence_cents'];
        if ($gross < 0) {
            throw new UserError("As faltas de {$e['name']} são maiores do que o vencimento.");
        }
        $taxable = $gross - ((int) $e['allowance_taxable'] ? 0 : $l['allowance_cents']);
        $inpsEmp = intdiv($taxable * $empBp + 5000, 10000);
        $inpsEr = intdiv($taxable * $erBp + 5000, 10000);
        $irps = $l['irps_cents'] ?? intdiv($taxable * (int) $e['irps_bp'] + 5000, 10000);
        $net = $gross - $inpsEmp - $irps - $l['other_deductions_cents'];
        if ($net < 0) {
            throw new UserError("Os descontos de {$e['name']} são maiores do que o ilíquido.");
        }
        return ['base_cents' => $l['base_cents'], 'allowance_cents' => $l['allowance_cents'], 'other_cents' => $l['other_cents'], 'absence_cents' => $l['absence_cents'],
            'gross_cents' => $gross, 'inps_employee_cents' => $inpsEmp, 'irps_cents' => $irps, 'other_deductions_cents' => $l['other_deductions_cents'],
            'net_cents' => $net, 'inps_employer_cents' => $inpsEr, 'irps_manual' => $l['irps_cents'] === null ? 0 : 1];
    }

    /** Altera a linha de um trabalhador num processamento em rascunho (abonos, faltas, IRPS, outros descontos, notas). */
    public static function updateLine(Db $db, int $lineId, array $d): array
    {
        $l = $db->one('SELECT l.*, r.status, r.inps_employee_bp, r.inps_employer_bp FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id WHERE l.id = ?', [$lineId]);
        if (!$l) {
            throw new UserError('Linha não encontrada.');
        }
        if ($l['status'] !== 'rascunho') {
            throw new UserError('O processamento já foi lançado: anule o lançamento para o alterar.');
        }
        $e = $db->one('SELECT * FROM employees WHERE id = ?', [(int) $l['employee_id']]);
        $c = static fn(string $k, ?int $def) => array_key_exists($k, $d) ? (trim((string) $d[$k]) === '' ? $def : Money::toCents((string) $d[$k])) : $def;
        $in = ['base_cents' => $c('base', (int) $l['base_cents']), 'allowance_cents' => $c('allowance', (int) $l['allowance_cents']),
            'other_cents' => $c('other', (int) $l['other_cents']), 'absence_cents' => $c('absence', (int) $l['absence_cents']),
            'other_deductions_cents' => $c('other_deductions', (int) $l['other_deductions_cents']),
            // IRPS: só passa a manual quando o campo é enviado; vazio volta à taxa da ficha; ausente mantém o estado anterior
            'irps_cents' => array_key_exists('irps', $d)
                ? (trim((string) $d['irps']) === '' ? null : Money::toCents((string) $d['irps']))
                : ((int) $l['irps_manual'] ? (int) $l['irps_cents'] : null)];
        foreach ($in as $k => $v) {
            if ($v !== null && $v < 0) {
                throw new UserError('Os valores não podem ser negativos.');
            }
        }
        $row = self::compute($in, $e, (int) $l['inps_employee_bp'], (int) $l['inps_employer_bp']) + ['notes' => trim((string) ($d['notes'] ?? $l['notes'] ?? '')) ?: null];
        $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
        $db->run("UPDATE payroll_lines SET $sets WHERE id = ?", [...array_values($row), $lineId]);
        return self::get($db, (int) $l['run_id']);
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
                ['account' => FiscalParams::account($db, 'acc_payroll_other'), 'debit_cents' => 0, 'credit_cents' => $t['other_deductions'], 'description' => 'Outros descontos'],
                ['account' => FiscalParams::account($db, 'acc_payroll_payable'), 'debit_cents' => 0, 'credit_cents' => $t['net'], 'description' => 'Remunerações líquidas a pagar'],
            ];
            $lines = array_values(array_filter($lines, static fn($l) => $l['debit_cents'] > 0 || $l['credit_cents'] > 0));
            $e = Ledger::saveEntry($db, ['date' => $r['date'], 'journal' => 'SAL', 'description' => sprintf('Processamento de salários %02d/%d', $r['month'], $r['year']),
                'document' => sprintf('SAL %d-%02d', $r['year'], $r['month']), 'source' => 'salarios', 'lines' => $lines, 'validate' => true]);
            $db->run("UPDATE payroll_runs SET status = 'lancado', entry_id = ? WHERE id = ?", [$e['id'], $id]);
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

    /** Anula o lançamento (estorno) e volta a rascunho; recusado depois de pago. */
    public static function unpost(Db $db, int $id): array
    {
        return $db->transaction(static function () use ($db, $id) {
            $r = self::get($db, $id);
            if ($r['status'] !== 'lancado') {
                throw new UserError('O processamento não está lançado.');
            }
            if ($r['payment_entry_id']) {
                throw new UserError('Os salários deste mês já foram pagos: o processamento já não pode ser anulado.');
            }
            Ledger::reverseEntry($db, (int) $r['entry_id']);
            $db->run("UPDATE payroll_runs SET status = 'rascunho', entry_id = NULL WHERE id = ?", [$id]);
            return self::get($db, $id);
        });
    }

    public static function delete(Db $db, int $id): void
    {
        if ($db->value('SELECT status FROM payroll_runs WHERE id = ?', [$id]) !== 'rascunho') {
            throw new UserError('Só se apaga um processamento em rascunho.');
        }
        $db->run('DELETE FROM payroll_runs WHERE id = ?', [$id]);
    }

    /** Recibo de vencimento (página A4). */
    public static function payslipHtml(Db $db, int $lineId): string
    {
        $l = $db->one('SELECT l.*, e.name, e.nif, e.inps_number, e.role, r.year, r.month, r.date FROM payroll_lines l JOIN employees e ON e.id = l.employee_id JOIN payroll_runs r ON r.id = l.run_id WHERE l.id = ?', [$lineId]);
        if (!$l) {
            throw new UserError('Linha não encontrada.');
        }
        $e = static fn($v) => htmlspecialchars((string) ($v ?? ''), ENT_QUOTES, 'UTF-8');
        $m = static fn($c) => Money::format((int) $c);
        $row = static fn($label, $v, $neg = false) => (int) $v ? "<tr><td>{$label}</td><td class=num>" . ($neg ? '−' : '') . $m($v) . '</td></tr>' : '';
        $company = $e($db->meta('company_name'));
        $period = sprintf('%02d/%d', $l['month'], $l['year']);
        return '<!doctype html><html lang="pt"><head><meta charset="utf-8"><title>Recibo de vencimento ' . $e($l['name']) . ' ' . $period . '</title>
<style>body{font:13px system-ui,sans-serif;color:#1c2430;max-width:720px;margin:24px auto}h1{font-size:18px}table{width:100%;border-collapse:collapse}td{padding:5px 4px;border-bottom:1px solid #e3e7ec}.num{text-align:right}.tot td{font-weight:700;border-top:2px solid #1c2430}.muted{color:#5f6b7a;font-size:12px}@media print{.np{display:none}}</style></head><body>
<p class="np"><button onclick="print()">Imprimir / guardar PDF</button></p>
<h1>Recibo de vencimento · ' . $period . '</h1>
<p><b>' . $company . '</b> · NIF ' . $e($db->meta('company_nif')) . '</p>
<p>Trabalhador: <b>' . $e($l['name']) . '</b>' . ($l['role'] ? ' · ' . $e($l['role']) : '') . '<br>NIF ' . ($l['nif'] ? $e($l['nif']) : '—') . ' · N.º INPS ' . ($l['inps_number'] ? $e($l['inps_number']) : '—') . '</p>
<table><tr><td colspan=2><b>Abonos</b></td></tr>' . $row('Vencimento base', $l['base_cents']) . $row('Subsídios', $l['allowance_cents']) . $row('Outros abonos', $l['other_cents'])
            . $row('Faltas', $l['absence_cents'], true) . '<tr class=tot><td>Total ilíquido</td><td class=num>' . $m($l['gross_cents']) . '</td></tr>
<tr><td colspan=2><b>Descontos</b></td></tr>' . $row('INPS', $l['inps_employee_cents'], true) . $row('IRPS', $l['irps_cents'], true) . $row('Outros descontos', $l['other_deductions_cents'], true)
            . '<tr class=tot><td>Líquido a receber</td><td class=num>' . $m($l['net_cents']) . ' ECV</td></tr></table>
<p class="muted">Encargo da entidade com o INPS: ' . $m($l['inps_employer_cents']) . '. Processado por IDEIA Contabilidade em ' . $e(date('d/m/Y', strtotime($l['date']))) . '.</p>
<p style="margin-top:48px">Recebi,&nbsp;&nbsp;________________________________</p></body></html>';
    }
}
