<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Fecho do mês (v0.23, Pessoal fase C, ponto 6 do plano): lista de verificação de cada mês, com marcação automática
 * quando os dados o mostram e marcação manual (com nota, na auditoria). Não bloqueia lançamentos: só o ano inteiro se
 * bloqueia (um bloqueio mensal fica como proposta separada).
 *
 * Itens automáticos:
 * - vendas: nenhum documento de venda do mês em rascunho;
 * - avencas: nenhuma avença com período por faturar até ao fim do mês;
 * - bancos: em cada conta com extratos importados, extrato até ao fim do mês e nada por conciliar até essa data;
 * - salarios: processamento do mês lançado e pago (só para quem tem acesso ao Pessoal);
 * - inps_irps: INPS e IRPS do mês anterior entregues (idem);
 * - iva: o mês está num período de IVA apurado (empresas no REMPE não apuram IVA: não se aplica).
 * Manuais: compras do e-Fatura importadas e os itens livres da empresa (meta month_close_custom).
 * Estados: feito (pelos dados), manual (marcado à mão), pendente (com o que falta) e na (não se aplica).
 */
final class MonthClose
{
    public const ITEMS = [
        'vendas' => ['Vendas do mês emitidas (sem rascunhos)', 'vendas'],
        'avencas' => ['Avenças do mês faturadas', 'avencas'],
        'efatura' => ['Compras do e-Fatura importadas', 'efatura'],
        'bancos' => ['Reconciliação bancária até ao fim do mês', 'reconciliacao'],
        'salarios' => ['Salários do mês processados, lançados e pagos', 'pessoal'],
        'inps_irps' => ['INPS e IRPS do mês anterior entregues', 'pessoal'],
        'iva' => ['IVA do período apurado', 'iva'],
    ];

    private const PAYROLL_ITEMS = ['salarios', 'inps_irps'];

    private static function period(int $year, int $month): array
    {
        if ($year < 2000 || $year > 2100 || $month < 1 || $month > 12) {
            throw new UserError('Mês inválido.');
        }
        $first = sprintf('%04d-%02d-01', $year, $month);
        return [$first, date('Y-m-t', strtotime($first))];
    }

    /** Itens livres da empresa: [{key, label}]. */
    public static function customItems(Db $db): array
    {
        return json_decode((string) $db->meta('month_close_custom'), true) ?: [];
    }

    public static function saveCustomItems(Db $db, mixed $labels): array
    {
        $labels = is_array($labels) ? $labels : (json_decode((string) $labels, true) ?? preg_split('/\r?\n/', (string) $labels));
        $old = array_column(self::customItems($db), 'key', 'label');
        $out = [];
        $n = 0;
        foreach ($labels as $l) {
            $l = trim(mb_substr((string) $l, 0, 120));
            if ($l === '' || isset($out[$l])) {
                continue;
            }
            $key = $old[$l] ?? null;
            if ($key === null) {
                do {
                    $key = 'livre_' . substr(bin2hex(random_bytes(4)), 0, 8);
                } while (in_array($key, $old, true));
            }
            $out[$l] = ['key' => $key, 'label' => $l];
            if (++$n >= 20) {
                break;
            }
        }
        $db->setMeta('month_close_custom', json_encode(array_values($out), JSON_UNESCAPED_UNICODE));
        $db->audit('fecho_mes.itens', ['itens' => array_keys($out)]);
        return array_values($out);
    }

    /** Lista de verificação de um mês. $payroll = mostrar os itens do Pessoal (por omissão, conforme o acesso). */
    public static function get(Db $db, int $year, int $month, ?bool $payroll = null): array
    {
        [$first, $last] = self::period($year, $month);
        $payroll ??= Auth::canPayroll();
        $marks = [];
        foreach ($db->all('SELECT * FROM month_close WHERE year = ? AND month = ?', [$year, $month]) as $r) {
            $marks[$r['item']] = $r;
        }
        $items = [];
        foreach (self::ITEMS as $key => [$label, $link]) {
            if (!$payroll && in_array($key, self::PAYROLL_ITEMS, true)) {
                continue;
            }
            $auto = self::auto($db, $key, $year, $month, $first, $last);
            $items[] = ['key' => $key, 'label' => $label, 'link' => $link, 'custom' => false] + $auto;
        }
        foreach (self::customItems($db) as $c) {
            $items[] = ['key' => $c['key'], 'label' => $c['label'], 'link' => null, 'custom' => true, 'status' => 'pendente', 'detail' => null, 'auto' => false];
        }
        foreach ($items as &$it) {
            $m = $marks[$it['key']] ?? null;
            $it['mark'] = $m ? ['by' => $m['done_by'], 'at' => $m['done_at'], 'note' => $m['note']] : null;
            if ($m && $it['status'] !== 'feito') {
                $it['status'] = 'manual';
            }
        }
        unset($it);
        $open = array_values(array_filter($items, static fn($i) => $i['status'] === 'pendente'));
        return ['year' => $year, 'month' => $month, 'from' => $first, 'to' => $last, 'items' => $items, 'pending' => count($open),
            'done' => count(array_filter($items, static fn($i) => in_array($i['status'], ['feito', 'manual'], true))),
            'applicable' => count(array_filter($items, static fn($i) => $i['status'] !== 'na')), 'closed' => !$open];
    }

    /** Os 12 meses do ano: feitos, aplicáveis e se está fechado (meses futuros ficam de fora). */
    public static function year(Db $db, int $year, ?string $today = null, ?bool $payroll = null): array
    {
        $today ??= date('Y-m-d');
        $out = [];
        for ($m = 1; $m <= 12; $m++) {
            $first = sprintf('%04d-%02d-01', $year, $m);
            if ($first > $today) {
                $out[] = ['month' => $m, 'future' => true];
                continue;
            }
            $g = self::get($db, $year, $m, $payroll);
            $out[] = ['month' => $m, 'future' => false, 'done' => $g['done'], 'applicable' => $g['applicable'], 'pending' => $g['pending'], 'closed' => $g['closed']];
        }
        return ['year' => $year, 'months' => $out];
    }

    /** Marca (ou desmarca) um item à mão. */
    public static function mark(Db $db, int $year, int $month, string $item, bool $done, string $note = ''): array
    {
        self::period($year, $month);
        $valid = array_merge(array_keys(self::ITEMS), array_column(self::customItems($db), 'key'));
        if (!in_array($item, $valid, true)) {
            throw new UserError('Item desconhecido.');
        }
        if (!Auth::canPayroll() && in_array($item, self::PAYROLL_ITEMS, true)) {
            throw new UserError('Não tem acesso ao Pessoal.', 403);
        }
        $note = trim(mb_substr($note, 0, 300));
        if ($done) {
            $db->run('INSERT INTO month_close (year, month, item, done_by, done_at, note) VALUES (?, ?, ?, ?, ?, ?)
                ON CONFLICT(year, month, item) DO UPDATE SET done_by = excluded.done_by, done_at = excluded.done_at, note = excluded.note',
                [$year, $month, $item, Auth::author(), date('Y-m-d H:i:s'), $note !== '' ? $note : null]);
        } else {
            $db->run('DELETE FROM month_close WHERE year = ? AND month = ? AND item = ?', [$year, $month, $item]);
        }
        $db->audit($done ? 'fecho_mes.marcado' : 'fecho_mes.desmarcado', ['mes' => sprintf('%02d/%d', $month, $year), 'item' => $item] + ($note !== '' ? ['nota' => $note] : []));
        return self::get($db, $year, $month);
    }

    /** Estado automático de um item: ['status' => feito|pendente|na, 'detail' => texto, 'auto' => bool]. */
    private static function auto(Db $db, string $key, int $year, int $month, string $first, string $last): array
    {
        $r = static fn(string $status, ?string $detail = null, bool $auto = true) => ['status' => $status, 'detail' => $detail, 'auto' => $auto];
        switch ($key) {
            case 'vendas':
                $n = (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'rascunho' AND date BETWEEN ? AND ?", [$first, $last]);
                $issued = (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'emitido' AND date BETWEEN ? AND ?", [$first, $last]);
                return $n ? $r('pendente', "{$n} documento(s) do mês em rascunho.") : $r('feito', $issued ? "{$issued} documento(s) emitido(s)." : 'Sem documentos no mês.');
            case 'avencas':
                if (!(int) $db->value('SELECT COUNT(*) FROM sales_recurring WHERE active = 1')) {
                    return $r('na', 'Sem avenças ativas.');
                }
                $s = Recurring::summary($db, $last);
                return $s['due'] ? $r('pendente', "{$s['periods']} período(s) por faturar em {$s['due']} avença(s).") : $r('feito');
            case 'efatura':
                return $r('pendente', 'Marque depois de importar as compras do mês no e-Fatura.', false);
            case 'bancos':
                $parts = [];
                $any = false;
                $ok = true;
                foreach (Bank::accounts($db) as $a) {
                    $p = Bank::pendingUntil($db, (string) $a['code'], $last);
                    if ($p === null) {
                        continue;
                    }
                    $any = true;
                    // extrato até ao fim do mês: aceita até 4 dias antes (fins de semana e feriados sem movimentos)
                    if ($p['last'] < date('Y-m-d', strtotime($last . ' -4 days'))) {
                        $ok = false;
                        $parts[] = "{$a['code']}: extrato só até " . date('d/m/Y', strtotime($p['last']));
                    } elseif ($p['bank'] || $p['ledger']) {
                        $ok = false;
                        $parts[] = "{$a['code']}: " . ($p['bank'] + $p['ledger']) . ' movimento(s) por conciliar';
                    }
                }
                if (!$any) {
                    return $r('pendente', 'Sem extratos importados: marque à mão depois de conferir os bancos.', false);
                }
                return $ok ? $r('feito') : $r('pendente', implode('; ', $parts) . '.');
            case 'salarios':
                if (!self::hasEmployees($db, $first, $last)) {
                    return $r('na', 'Sem trabalhadores no mês.');
                }
                $run = $db->one('SELECT id, status, payment_entry_id, historic FROM payroll_runs WHERE year = ? AND month = ?', [$year, $month]);
                if (!$run) {
                    return $r('pendente', 'Processamento por criar.');
                }
                if ($run['status'] !== 'lancado') {
                    return $r('pendente', 'Processamento em rascunho.');
                }
                if ((int) $run['historic']) {
                    return $r('pendente', 'Lançados na contabilidade fora do Pessoal: confirme que estão pagos e marque à mão.', false);
                }
                return $run['payment_entry_id'] ? $r('feito') : $r('pendente', 'Salários por pagar.');
            case 'inps_irps':
                $py = $month === 1 ? $year - 1 : $year;
                $pm = $month === 1 ? 12 : $month - 1;
                [$pf, $pl] = self::period($py, $pm);
                $label = sprintf('%02d/%d', $pm, $py);
                if (!$db->value('SELECT 1 FROM fiscal_years WHERE year = ?', [$py]) || !self::hasEmployees($db, $pf, $pl)) {
                    return $r('na', "Sem trabalhadores em {$label}.");
                }
                $run = $db->one("SELECT id FROM payroll_runs WHERE year = ? AND month = ? AND status = 'lancado'", [$py, $pm]);
                if (!$run) {
                    return $r('pendente', "Processamento de {$label} por lançar.");
                }
                $open = array_filter(Payroll::get($db, (int) $run['id'])['obligations'], static fn($o) => in_array($o['kind'], ['inps', 'irps'], true) && !in_array($o['status'], ['pago', 'sem_valor'], true));
                if ($open && in_array('historico', array_column($open, 'status'), true)) {
                    return $r('pendente', "{$label} foi lançado fora do Pessoal: confirme que o INPS e o IRPS estão entregues e marque à mão.", false);
                }
                return $open ? $r('pendente', implode(' e ', array_map(static fn($o) => strtoupper($o['kind']), $open)) . " de {$label} por entregar.") : $r('feito');
            case 'iva':
                if (Regime::isRempe($db, $last)) {
                    return $r('na', 'Empresa no REMPE: paga o TEU, não apura IVA.');
                }
                foreach (Vat::postedPeriods($db, $year) as [$f, $t, , $ref]) {
                    if ($month >= $f && $month <= $t) {
                        return $r('feito', "Apuramento {$ref}.");
                    }
                }
                return $r('pendente', 'Período por apurar (IVA → Apuramento).');
        }
        return $r('pendente');
    }

    /** Havia trabalhadores no mês: algum ativo (ou que saiu) com contrato no mês, ou já há processamento desse mês. */
    private static function hasEmployees(Db $db, string $first, string $last): bool
    {
        return (bool) $db->value('SELECT 1 FROM employees WHERE (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date >= ?) AND (active = 1 OR end_date IS NOT NULL)
            UNION SELECT 1 FROM payroll_runs WHERE year = ? AND month = ?', [$last, $first, (int) substr($first, 0, 4), (int) substr($first, 5, 2)]);
    }
}
