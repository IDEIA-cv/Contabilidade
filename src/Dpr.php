<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Declaração Periódica de Rendimentos (DPR) em XML para o Porton di Nos Ilha (v0.27).
 *
 * Gera o Modelo DPR (folha de rosto, dpr_mod.xml) e o Anexo de Salários (dpr_sal.xml) de um mês a partir do processamento
 * lançado, segundo a "DPR/DCI – Especificação Técnica Gerador XML V07" (NOSi) e a FAQ da DPR v6 (DNRE):
 * - uma linha por trabalhador com o salário do mês (base, acessórios, isentos, tributável, IRPS, INPS e outras retenções);
 * - linhas próprias aaaa-13 (Natal), aaaa-14 (prémio de produtividade) e aaaa-15 (férias), com a retenção autónoma de cada um;
 * - valores em escudos inteiros (arredondamento comum: 0,5 para cima), sem negativos; totais a partir das linhas já arredondadas;
 * - G1 = total retido da categoria A.
 * Desde a v0.29 (fase 2) gera também o anexo de fornecedores (dpr_for.xml: retenções feitas nos pagamentos de Compras, que
 * dão G2 a G7) e o anexo de clientes (dpr_cli.xml: retenções feitas pelos clientes nos recebimentos de Vendas, que não
 * entram no total a pagar), cada um só quando há linhas. A DPR de um mês sem salários também se gera.
 * Cada exportação fica guardada (dpr_declarations) tal como foi gerada.
 *
 * Por confirmar: XSD oficiais (nosiapps.gov.cv/grexsd/2015/dpr/), pagamentos fracionados dos subsídios (a coluna "base"
 * leva aqui o valor pago no mês) e correções fora do prazo (tipo de operação O, C, E, A: só "N" é gerado).
 */
final class Dpr
{
    /** Repartições de finanças e respetivo código (cd_af), tal como na folha de rosto editável da DNRE (versão 1.0.0). */
    public const TAX_OFFICES = [
        '112' => 'Paul', '113' => 'Porto Novo', '114' => 'Ribeira Grande', '121' => 'Boa Vista', '135' => 'Sal',
        '146' => 'São Nicolau', '157' => 'São Vicente', '210' => 'Brava', '211' => 'Maio', '223' => 'Praia',
        '224' => 'Santa Catarina', '225' => 'Santa Cruz', '226' => 'Tarrafal', '232' => 'São Filipe', '233' => 'Mosteiros',
        '240' => 'Grandes Contribuintes',
    ];

    /**
     * Tipologias dos anexos de fornecedores e de clientes (categorias B a E), com a taxa de referência da matriz da FAQ da
     * DPR v6 (DNRE, valores de 2015: confirmar as taxas em vigor) e o grupo da folha de rosto (G2 a G7). Nas categorias C
     * segue-se a matriz da FAQ (C.4 pessoa coletiva, C.5 não residente, C.6 retenção especial); a especificação V07 só
     * lista C.1 a C.5. O grupo D de pessoas coletivas (G5) é escolhido pelo NIF do beneficiário (ver groupOf()).
     */
    public const THIRD_TYPES = [
        'B.1' => ['label' => 'B.1 · Rend. empresariais/profissionais: pessoa singular sem contabilidade organizada', 'rate' => '20'],
        'B.2' => ['label' => 'B.2 · Rend. empresariais/profissionais: pessoa singular com contabilidade organizada', 'rate' => '20'],
        'B.3' => ['label' => 'B.3 · Rend. empresariais/profissionais: contribuinte no TEU (REMPE)', 'rate' => '2,8; 3,2; 4'],
        'B.4' => ['label' => 'B.4 · Rend. empresariais/profissionais: pessoa coletiva', 'rate' => '0'],
        'B.5' => ['label' => 'B.5 · Rend. empresariais/profissionais: não residente', 'rate' => '20'],
        'B.6' => ['label' => 'B.6 · Rend. empresariais/profissionais: retenção especial', 'rate' => '0 a 100'],
        'C.1' => ['label' => 'C.1 · Rendas: pessoa singular sem contabilidade organizada', 'rate' => '20'],
        'C.2' => ['label' => 'C.2 · Rendas: pessoa singular com contabilidade organizada', 'rate' => '20'],
        'C.3' => ['label' => 'C.3 · Rendas: contribuinte no TEU (REMPE)', 'rate' => '2,8; 3,2; 4'],
        'C.4' => ['label' => 'C.4 · Rendas: pessoa coletiva', 'rate' => '0'],
        'C.5' => ['label' => 'C.5 · Rendas: não residente', 'rate' => '20'],
        'C.6' => ['label' => 'C.6 · Rendas: retenção especial', 'rate' => '0 a 100'],
        'D.1' => ['label' => 'D.1 · Rendimentos de capitais (art. 14.º, n.º 2, do CIRPS)', 'rate' => '20'],
        'D.2' => ['label' => 'D.2 · Rendimentos de capitais (art. 14.º, n.º 2, f) e j), do CIRPS)', 'rate' => '10'],
        'D.3' => ['label' => 'D.3 · Rendimentos de capitais: retenção especial', 'rate' => '0 a 100'],
        'E.1' => ['label' => 'E.1 · Ganhos patrimoniais (taxa de 20 %)', 'rate' => '20'],
        'E.2' => ['label' => 'E.2 · Ganhos patrimoniais (taxa de 1 %)', 'rate' => '1'],
        'E.3' => ['label' => 'E.3 · Ganhos patrimoniais: retenção especial', 'rate' => '0 a 100'],
    ];

    /** Grupos da folha de rosto (G1 a G7). */
    public const GROUPS = [1 => 'Categoria A (salários)', 2 => 'Categoria B', 3 => 'Categoria C', 4 => 'Categoria D', 5 => 'Categoria D (pessoas coletivas)', 6 => 'Categoria E', 7 => 'TEU'];

    /** Tipos de entrega (atributo dec). */
    public const DEC = [1 => 'No prazo', 2 => 'Fora do prazo', 4 => 'Substituição'];

    /** Migração v24 → v25: os abonos de retenção autónoma criados pela aplicação ganham a linha da DPR. */
    public static function migrateV25(Db $db): void
    {
        foreach (Payroll::ITEM_DPR as $code => $period) {
            $db->run('UPDATE payroll_items SET dpr_period = ? WHERE code = ? AND irps_separate = 1 AND dpr_period IS NULL', [$period, $code]);
        }
    }

    /** NIF como o formulário da DNRE o aceita: 9 algarismos, o primeiro de 1 a 5. */
    public static function validNif(?string $nif): bool
    {
        return (bool) preg_match('/^[1-5]\d{8}$/', (string) $nif);
    }

    /** Centavos → escudos inteiros, arredondamento comum (FAQ da DPR: até 0,5 exclusive para baixo, a partir de 0,5 para cima). */
    public static function escudos(int $cents): int
    {
        return $cents >= 0 ? intdiv($cents + 50, 100) : -intdiv(-$cents + 50, 100);
    }

    /**
     * Pré-visualização da DPR de um mês: linhas do anexo de salários, totais, erros que impedem a exportação, avisos,
     * tipo de entrega sugerido e exportações anteriores do mesmo mês.
     */
    public static function preview(Db $db, int $year, int $month, ?string $today = null): array
    {
        if ($month < 1 || $month > 12 || $year < 2015 || $year > 2099) {
            throw new UserError('Período inválido (a DPR eletrónica existe desde janeiro de 2015).');
        }
        $today ??= date('Y-m-d');
        $errors = [];
        $warnings = [];
        $nif = (string) $db->meta('company_nif');
        $office = (string) ($db->meta('company_tax_office') ?? '');
        if (!self::validNif($nif)) {
            $errors[] = 'O NIF da empresa tem de ter 9 algarismos (o primeiro de 1 a 5). Corrija-o em Empresa e cópias → Dados da empresa.';
        }
        if (!isset(self::TAX_OFFICES[$office])) {
            $errors[] = 'Indique a repartição de finanças da empresa em Empresa e cópias → Dados da empresa.';
        }
        $run = $db->one('SELECT * FROM payroll_runs WHERE year = ? AND month = ?', [$year, $month]);
        $lines = [];
        $missingNif = [];
        $first = sprintf('%04d-%02d-01', $year, $month);
        $last = date('Y-m-t', strtotime($first));
        $staff = (bool) $db->value('SELECT 1 FROM employees WHERE (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date >= ?) AND active = 1', [$last, $first]);
        if (!$run) {
            if ($staff) {
                $errors[] = sprintf('Não há processamento de salários de %02d/%d: crie-o e lance-o em Pessoal antes de exportar a DPR.', $month, $year);
            }
        } elseif ($run['status'] !== 'lancado') {
            $errors[] = sprintf('O processamento de %02d/%d ainda está em rascunho: lance-o antes de exportar a DPR.', $month, $year);
        } else {
            [$lines, $lineErrors, $lineWarnings, $missingNif] = self::salaryLines($db, $run);
            $errors = array_merge($errors, $lineErrors);
            $warnings = array_merge($warnings, $lineWarnings);
        }
        // v0.29: anexos de fornecedores (retenções que a empresa fez nos pagamentos) e de clientes (retenções que os clientes
        // lhe fizeram nos recebimentos), pela data do pagamento ou recebimento (FAQ da DPR)
        $ym = sprintf('%04d-%02d', $year, $month);
        [$forLines, $forWarnings] = self::purchaseLines($db, $ym);
        [$cliLines, $cliWarnings] = self::salesLines($db, $ym);
        $warnings = array_merge($warnings, $forWarnings, $cliWarnings);
        $unclassified = count(array_filter($forLines, static fn($l) => $l['tipologia'] === null)) + count(array_filter($cliLines, static fn($l) => $l['tipologia'] === null));
        if ($unclassified) {
            $errors[] = "Falta a tipologia (categoria de rendimento) de {$unclassified} linha(s) dos anexos de fornecedores ou de clientes: escolha-a nas tabelas abaixo.";
        }
        if (!$run && !$staff && !$forLines && !$cliLines) {
            $errors[] = sprintf('Não há processamento de salários lançado nem pagamentos ou recebimentos com retenção na fonte em %02d/%d: não há DPR a entregar.', $month, $year);
        }
        // REMPE: a DPR continua (IRPS e INPS do trabalhador; o INPS da entidade está no TEU). A Portaria 6/2015, art. 2.º,
        // obriga à entrega eletrónica as pequenas empresas do REMPE; as micro não são referidas.
        $periodEnd0 = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $month)));
        $regime = Regime::entryAt($db, $periodEnd0);
        if ($lines && $regime['regime'] === Regime::REMPE) {
            $warnings[] = $regime['category'] === 'micro'
                ? 'Empresa no REMPE (micro): a DPR declara o IRPS e o INPS do trabalhador (o da entidade está incluído no TEU). A Portaria n.º 6/2015 só obriga à entrega eletrónica as pequenas empresas do REMPE; confirme com a repartição se a micro pode entregar em papel.'
                : 'Empresa no REMPE: a DPR declara o IRPS e o INPS do trabalhador; o INPS da entidade está incluído no TEU e não entra aqui.';
        }
        $totals = self::totals($lines);
        $groups = [1 => $totals['ir_teu'], 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0];
        foreach ($forLines as $l) {
            if ($l['grupo'] !== null) {
                $groups[$l['grupo']] += self::sign($l) * $l['ir_teu'];
            }
        }
        if ($run && $lines) {
            $posted = self::escudos((int) $db->value('SELECT COALESCE(SUM(irps_cents), 0) FROM payroll_lines WHERE run_id = ?', [(int) $run['id']]));
            if ($posted !== $totals['ir_teu']) {
                $warnings[] = 'O IRPS do processamento (' . $posted . ' ECV) e o G1 da DPR (' . $totals['ir_teu'] . ' ECV) diferem em ' . abs($posted - $totals['ir_teu'])
                    . ' ECV: cada retenção é arredondada ao escudo na DPR. O DUC sai do valor da DPR.';
            }
        }
        $due = ($run['irps_due_date'] ?? null) ?: Payroll::dueDate($year, $month, $db);
        $history = $db->all('SELECT id, dec, issued_on, g1, g2, g3, g4, g5, g6, g7, total, lines, for_lines, cli_lines, cli_total, notes, created_at, created_by,
            xml_sal <> \'\' AS has_sal, xml_for IS NOT NULL AS has_for, xml_cli IS NOT NULL AS has_cli FROM dpr_declarations WHERE year = ? AND month = ? ORDER BY id DESC', [$year, $month]);
        $periodEnd = $last;
        return [
            'year' => $year, 'month' => $month, 'period' => sprintf('%02d', $month),
            'company' => ['nif' => $nif, 'name' => (string) $db->meta('company_name'), 'tax_office' => $office ?: null, 'tax_office_name' => self::TAX_OFFICES[$office] ?? null],
            'run_id' => $run ? (int) $run['id'] : null,
            'lines' => $lines, 'totals' => $totals, 'g1' => $groups[1], 'groups' => $groups, 'total' => array_sum($groups),
            'suppliers' => ['lines' => $forLines, 'totals' => self::thirdTotals($forLines)],
            'customers' => ['lines' => $cliLines, 'totals' => self::thirdTotals($cliLines)],
            'cli_default' => $db->meta('company_dpr_cli_type'),
            'types' => self::THIRD_TYPES,
            'errors' => $errors, 'warnings' => $warnings,
            'missing_nif' => $missingNif, // [{id, name}] para abrir a ficha de cada um
            'due_date' => $due, 'period_end' => $periodEnd,
            'suggested_dec' => $history ? 4 : ($today > $due ? 2 : 1),
            'issued_on' => $today > $periodEnd ? $today : date('Y-m-d', strtotime($periodEnd . ' +1 day')),
            'history' => $history,
        ];
    }

    /**
     * Estado da DPR de um mês para as obrigações do dia 15: exportada (com a data da primeira exportação e se foi depois
     * do prazo), em atraso ou por exportar. O prazo é o do IRPS do mês (dia 15 do mês seguinte, ou o dia útil seguinte).
     * @return array{status:string, due:string, exported_at:?string, late:bool, id:?int}
     */
    public static function monthStatus(Db $db, int $year, int $month, ?string $today = null, ?string $due = null): array
    {
        $today ??= date('Y-m-d');
        $due ??= Payroll::dueDate($year, $month, $db);
        $first = $db->one('SELECT id, created_at FROM dpr_declarations WHERE year = ? AND month = ? ORDER BY id LIMIT 1', [$year, $month]);
        if ($first) {
            return ['status' => 'exportada', 'due' => $due, 'exported_at' => (string) $first['created_at'], 'late' => substr((string) $first['created_at'], 0, 10) > $due, 'id' => (int) $first['id']];
        }
        return ['status' => $today > $due ? 'atraso' : 'por_exportar', 'due' => $due, 'exported_at' => null, 'late' => false, 'id' => null];
    }

    /**
     * Há alguma coisa a declarar na DPR do mês? Processamento de salários lançado, ou pagamentos a fornecedores e recebimentos
     * de clientes com retenção (ou com tipologia indicada à taxa 0). Conta rápida para o calendário; a pré-visualização é que
     * decide as linhas.
     */
    public static function hasContent(Db $db, int $year, int $month): bool
    {
        $ym = sprintf('%04d-%02d', $year, $month);
        return (bool) $db->value("SELECT 1 FROM payroll_runs WHERE year = ? AND month = ? AND status = 'lancado' AND historic = 0", [$year, $month])
            || (bool) $db->value("SELECT 1 FROM purchase_docs d WHERE d.status = 'registado' AND substr(d.date, 1, 7) = ? AND (
                    (d.type = 'FP' AND (d.withholding_cents > 0 OR d.dpr_type IS NOT NULL))
                    OR (d.type = 'PG' AND EXISTS (SELECT 1 FROM purchase_settlements s JOIN purchase_docs f ON f.id = s.invoice_id
                        WHERE s.payment_id = d.id AND (f.withholding_cents > 0 OR f.dpr_type IS NOT NULL))))", [$ym])
            || (bool) $db->value("SELECT 1 FROM sales_docs d WHERE d.status = 'emitido' AND substr(d.date, 1, 7) = ? AND (
                    (d.type IN ('FR','TV') AND (d.withholding_cents > 0 OR d.dpr_type IS NOT NULL))
                    OR (d.type = 'RC' AND EXISTS (SELECT 1 FROM sales_settlements s JOIN sales_docs f ON f.id = s.invoice_id
                        WHERE s.receipt_id = d.id AND (f.withholding_cents > 0 OR f.dpr_type IS NOT NULL))))", [$ym]);
    }

    /**
     * DPR por exportar para o Calendário: meses com alguma coisa a declarar e sem exportação, desde que a aplicação passou a
     * acompanhar a DPR (meta dpr_calendar_since, posta na migração v26: os meses anteriores podem ter sido entregues no
     * portal à mão) e nunca mais de 12 meses para trás. O mês corrente só entra quando o processamento já está lançado.
     */
    public static function calendarItems(Db $db, string $today, string $until, callable $status): array
    {
        $out = [];
        $t = strtotime(substr($today, 0, 7) . '-01');
        $from = max((string) ($db->meta('dpr_calendar_since') ?? ''), date('Y-m', strtotime('-12 months', $t)), '2015-01');
        for ($m = strtotime($from . '-01'); $m <= $t; $m = strtotime('+1 month', $m)) {
            [$y, $mo] = [(int) date('Y', $m), (int) date('n', $m)];
            $current = $m === $t;
            if ($current ? !$db->value("SELECT 1 FROM payroll_runs WHERE year = ? AND month = ? AND status = 'lancado' AND historic = 0", [$y, $mo]) : !self::hasContent($db, $y, $mo)) {
                continue;
            }
            $s = self::monthStatus($db, $y, $mo, $today);
            if ($s['status'] === 'exportada' || $s['due'] > $until) {
                continue;
            }
            $period = sprintf('%02d/%d', $mo, $y);
            $out[] = ['kind' => 'dpr', 'group' => 'pessoal', 'label' => "DPR de {$period}: exportar o XML e entregar no Porton di Nos Ilha", 'period' => $period,
                'amount' => null, 'due' => $s['due'], 'status' => $status($s['due']), 'link' => sprintf('pessoal/dpr?ano=%d&mes=%d', $y, $mo), 'run_id' => null];
        }
        return $out;
    }

    /**
     * Linhas do anexo de salários de um processamento lançado (valores em escudos).
     * @return array{0: list<array<string,mixed>>, 1: list<string>, 2: list<string>, 3: list<array{id:int,name:string}>}
     */
    private static function salaryLines(Db $db, array $run): array
    {
        $errors = [];
        $warnings = [];
        $out = [];
        $periods = [];
        foreach ($db->all('SELECT id, dpr_period, name FROM payroll_items') as $it) {
            $periods[(int) $it['id']] = ['period' => $it['dpr_period'], 'name' => $it['name']];
        }
        $rows = $db->all('SELECT l.*, e.name, e.nif, e.dpr_type, e.irps_mode, e.irps_bp FROM payroll_lines l JOIN employees e ON e.id = l.employee_id WHERE l.run_id = ? ORDER BY e.name', [(int) $run['id']]);
        $noNif = [];
        $noPeriod = [];
        $ym = sprintf('%04d-%02d', (int) $run['year'], (int) $run['month']);
        foreach ($rows as $l) {
            $items = $db->all('SELECT item_id, name, amount_cents, inps, irps, irps_separate FROM payroll_line_items WHERE line_id = ? ORDER BY id', [(int) $l['id']]);
            $groups = self::separateGroups($l, $items, $run);
            if (!self::validNif($l['nif'])) {
                $noNif[] = ['id' => (int) $l['employee_id'], 'name' => (string) $l['name']];
            }
            $other = (int) $db->value('SELECT COALESCE(SUM(amount_cents), 0) FROM payroll_deductions WHERE line_id = ? AND kind IN (' . implode(',', array_fill(0, count(Payroll::DPR_OTHER_DEDUCTIONS), '?')) . ')',
                [(int) $l['id'], ...Payroll::DPR_OTHER_DEDUCTIONS]);
            $aces = 0;
            $exempt = 0;
            foreach ($items as $it) {
                if (!(int) $it['irps']) {
                    $exempt += (int) $it['amount_cents'];
                } elseif (!(int) $it['irps_separate']) {
                    $aces += (int) $it['amount_cents'];
                }
            }
            $sepIrps = array_sum(array_column($groups, 'irps_cents'));
            $sepInps = array_sum(array_column($groups, 'inps_cents'));
            $base = max(0, (int) $l['base_cents'] - (int) $l['absence_cents']);
            $main = ['base' => self::escudos($base), 'aces' => self::escudos($aces), 'isento' => self::escudos($exempt),
                'ir_teu' => self::escudos(max(0, (int) $l['irps_cents'] - $sepIrps)), 'inps' => self::escudos(max(0, (int) $l['inps_employee_cents'] - $sepInps)),
                'outros' => self::escudos($other)];
            $main['trib'] = $main['base'] + $main['aces'];
            $common = ['employee_id' => (int) $l['employee_id'], 'nif' => (string) $l['nif'], 'designacao' => (string) $l['name'], 'tipologia' => (string) ($l['dpr_type'] ?: 'A.1'), 'tp_oper' => 'N'];
            if (array_filter($main)) {
                $out[] = $common + ['periodo' => $ym, 'kind' => 'Salário do mês'] + $main;
            }
            // retenção autónoma: uma linha por período especial (13, 14, 15); dois tipos com o mesmo período somam-se
            $special = [];
            foreach ($groups as $g) {
                $p = $periods[(int) ($g['item_id'] ?? 0)]['period'] ?? null;
                if ($p === null) {
                    $noPeriod[$periods[(int) ($g['item_id'] ?? 0)]['name'] ?? 'Abono sem tipo'] = true;
                    continue;
                }
                $special[$p] ??= ['amount' => 0, 'irps' => 0, 'inps' => 0];
                $special[$p]['amount'] += (int) $g['amount_cents'];
                $special[$p]['irps'] += (int) $g['irps_cents'];
                $special[$p]['inps'] += (int) $g['inps_cents'];
            }
            ksort($special);
            foreach ($special as $p => $s) {
                $amount = self::escudos($s['amount']);
                $out[] = $common + ['periodo' => $run['year'] . '-' . $p, 'kind' => Payroll::DPR_PERIODS[$p],
                    'base' => $amount, 'aces' => 0, 'isento' => 0, 'trib' => $amount, 'ir_teu' => self::escudos($s['irps']), 'inps' => self::escudos($s['inps']), 'outros' => 0];
                $paidBefore = (int) $db->value('SELECT COUNT(*) FROM payroll_line_items li JOIN payroll_lines pl ON pl.id = li.line_id JOIN payroll_runs r ON r.id = pl.run_id
                    JOIN payroll_items i ON i.id = li.item_id WHERE pl.employee_id = ? AND r.year = ? AND r.month < ? AND i.dpr_period = ? AND li.amount_cents > 0',
                    [(int) $l['employee_id'], (int) $run['year'], (int) $run['month'], $p]);
                if ($paidBefore) {
                    $warnings[] = "{$l['name']}: o " . mb_strtolower(Payroll::DPR_PERIODS[$p]) . ' já foi pago noutro mês deste ano. Se for pago em prestações, a coluna "Rendimento base" deve ter o valor total do ano (FAQ da DPR): confirme-a com o contabilista.';
                }
            }
        }
        if ($noNif) {
            $errors[] = 'Trabalhadores sem NIF válido (9 algarismos, o primeiro de 1 a 5): ' . implode(', ', array_column($noNif, 'name')) . '. Corrija-o na ficha em Pessoal → Trabalhadores.';
        }
        if ($noPeriod) {
            $errors[] = 'Abonos com retenção autónoma sem linha da DPR (Natal 13, prémio 14 ou férias 15): ' . implode(', ', array_keys($noPeriod)) . '. Indique-a em Pessoal → Tipos de abono.';
        }
        return [$out, $errors, $warnings, $noNif];
    }

    /**
     * Retenção autónoma por tipo de abono de uma linha: a guardada no processamento (v25) ou, para processamentos anteriores,
     * a repartição do IRPS e do INPS que ficaram lançados pelo cálculo atual (o total lançado não muda).
     * @return list<array{item_id:?int,amount_cents:int,irps_cents:int,inps_cents:int}>
     */
    private static function separateGroups(array $l, array $items, array $run): array
    {
        if (!empty($l['separate_detail'])) {
            $d = json_decode((string) $l['separate_detail'], true);
            if (is_array($d)) {
                return $d;
            }
        }
        if (!array_filter($items, static fn($it) => (int) $it['irps'] && (int) $it['irps_separate'] && (int) $it['amount_cents'] > 0)) {
            return [];
        }
        $calc = Payroll::compute(['base_cents' => (int) $l['base_cents'], 'absence_cents' => (int) $l['absence_cents'],
            'other_deductions_cents' => 0, 'irps_cents' => (int) $l['irps_cents']], $items,
            ['name' => $l['name'], 'irps_mode' => $l['irps_mode'], 'irps_bp' => $l['irps_bp']],
            ['inps_employee_bp' => $run['inps_employee_bp'], 'inps_employer_bp' => $run['inps_employer_bp'], 'irps_table' => $run['irps_table'] ? json_decode((string) $run['irps_table'], true) : null]);
        return json_decode((string) $calc['separate_detail'], true) ?: [];
    }

    /**
     * Anexo de fornecedores de um mês: retenções feitas pela empresa nos pagamentos (PG) de faturas de fornecedor (FC) e nas
     * faturas-recibo / despesas pagas no ato (FP). Pela FAQ da DPR, a data e o valor são os do pagamento e a base é sem IVA:
     * cada pagamento entra com a parte paga do valor sem IVA das linhas com retenção, uma linha por taxa. Entra também, à
     * taxa 0, a fatura sem retenção a que se indicou expressamente uma tipologia (FAQ: "mesmo que a taxa seja 0").
     * @return array{0: list<array<string,mixed>>, 1: list<string>}
     */
    private static function purchaseLines(Db $db, string $ym): array
    {
        $out = [];
        $warnings = [];
        $docs = [];
        $doc = static function (int $id) use ($db, &$docs): ?array {
            if (!array_key_exists($id, $docs)) {
                $d = $db->one('SELECT d.*, t.name AS party_name, t.nif AS party_nif, t.country AS party_country, t.dpr_type AS party_type
                    FROM purchase_docs d LEFT JOIN third_parties t ON t.id = d.third_party WHERE d.id = ?', [$id]);
                $docs[$id] = $d ? self::declarable($d, $db->all('SELECT withholding_bp AS bp, SUM(net_cents) AS net FROM purchase_doc_lines WHERE doc_id = ? GROUP BY withholding_bp', [$id])) : null;
            }
            return $docs[$id];
        };
        $line = static function (array $d, array $rate, string $date, int $base, int $ir, string $label): array {
            [$tp, $serie, $num] = self::splitDocNumber((string) ($d['supplier_doc'] ?? ''));
            if ($num === '') {
                [, $serie, $num] = self::splitDocNumber((string) $d['doc_no']);
            }
            $type = $d['dpr_type'] ?: $d['party_type'];
            $nif = self::thirdNif((string) ($d['party_nif'] ?? ''));
            return ['source' => 'compra', 'doc_id' => (int) $d['id'], 'party_id' => $d['third_party'] !== null ? (int) $d['third_party'] : null, 'doc_label' => $label,
                'origem' => self::country((string) ($d['party_country'] ?? '')), 'nif' => $nif, 'designacao' => self::name((string) ($d['party_name'] ?? '')),
                'tp_doc' => $tp ?? ($d['type'] === 'FP' ? 'FR' : 'FT'), 'serie' => $serie, 'num_doc' => $num, 'dt_recibo' => $date,
                'vl_recibo' => self::escudos($base), 'tipologia' => $type ?: null, 'tipologia_de' => $d['dpr_type'] ? 'documento' : ($d['party_type'] ? 'fornecedor' : null),
                'tx_ret' => self::rateText((int) $rate['bp']), 'ir_teu' => self::escudos($ir), 'tp_oper' => 'N',
                'grupo' => $type ? self::groupOf($type, $nif) : null, 'suggested' => self::suggest((int) $rate['bp'], $nif)];
        };
        // faturas-recibo e despesas pagas no ato: a retenção é a do documento, repartida pelas taxas
        foreach ($db->all("SELECT id FROM purchase_docs WHERE type = 'FP' AND status = 'registado' AND substr(date, 1, 7) = ? ORDER BY date, id", [$ym]) as $r) {
            $d = $doc((int) $r['id']);
            if (!$d) {
                continue;
            }
            $irs = self::distribute((int) $d['withholding_cents'], array_map(static fn($x) => $x['net'] * $x['bp'], $d['rates']));
            foreach ($d['rates'] as $i => $rate) {
                $out[] = $line($d, $rate, (string) $d['date'], (int) $rate['net'], $irs[$i], (string) $d['doc_no']);
            }
        }
        // pagamentos: cada fatura liquidada entra com a parte paga; a retenção do pagamento reparte-se pelas faturas e taxas
        foreach ($db->all("SELECT id, doc_no, date, withholding_cents FROM purchase_docs WHERE type = 'PG' AND status = 'registado' AND substr(date, 1, 7) = ? ORDER BY date, id", [$ym]) as $pg) {
            $parts = [];
            foreach ($db->all('SELECT invoice_id, amount_cents FROM purchase_settlements WHERE payment_id = ? ORDER BY invoice_id', [(int) $pg['id']]) as $st) {
                $d = $doc((int) $st['invoice_id']);
                if (!$d || !(int) $d['total_cents']) {
                    continue;
                }
                foreach ($d['rates'] as $rate) {
                    $paid = intdiv((int) $rate['net'] * (int) $st['amount_cents'] + intdiv((int) $d['total_cents'], 2), (int) $d['total_cents']);
                    $parts[] = [$d, $rate, $paid, $paid * (int) $rate['bp']];
                }
            }
            if (!$parts) {
                if ((int) $pg['withholding_cents'] > 0) {
                    $warnings[] = "O pagamento {$pg['doc_no']} tem retenção na fonte, mas as faturas que liquida não têm taxa de retenção nas linhas: não entra no anexo de fornecedores. Corrija a fatura ou declare-o no portal.";
                }
                continue;
            }
            $irs = self::distribute((int) $pg['withholding_cents'], array_column($parts, 3));
            foreach ($parts as $i => [$d, $rate, $paid]) {
                $out[] = $line($d, $rate, (string) $pg['date'], $paid, $irs[$i], $pg['doc_no'] . ' → ' . $d['doc_no']);
            }
        }
        $nf = (int) $db->value("SELECT COUNT(*) FROM purchase_docs n JOIN purchase_docs f ON f.id = n.origin_id WHERE n.type = 'NF' AND n.status = 'registado' AND substr(n.date, 1, 7) = ? AND f.withholding_cents > 0", [$ym]);
        if ($nf) {
            $warnings[] = "Há {$nf} nota(s) de crédito de fornecedor neste mês sobre faturas com retenção. Se deram lugar a devolução de dinheiro, declare-as no anexo de fornecedores no portal (tipo NC): o programa ainda não as gera.";
        }
        return [self::byDate($out), $warnings];
    }

    /**
     * Anexo de clientes de um mês: retenções feitas pelos clientes nos recebimentos (RC) de faturas e notas de débito, e nas
     * faturas-recibo e talões com retenção. A tipologia é a do documento ou, por omissão, a da empresa (indicada no ecrã da
     * DPR); no REMPE, B.3.
     * @return array{0: list<array<string,mixed>>, 1: list<string>}
     */
    private static function salesLines(Db $db, string $ym): array
    {
        $out = [];
        $warnings = [];
        $docs = [];
        $default = $db->meta('company_dpr_cli_type') ?: null;
        $doc = static function (int $id) use ($db, &$docs): ?array {
            if (!array_key_exists($id, $docs)) {
                $d = $db->one('SELECT d.*, t.name AS party_name, t.nif AS party_nif, t.country AS party_country
                    FROM sales_docs d LEFT JOIN third_parties t ON t.id = d.third_party WHERE d.id = ?', [$id]);
                $docs[$id] = $d ? self::declarable($d, $db->all("SELECT withholding_bp AS bp, SUM(net_cents) AS net FROM sales_doc_lines WHERE doc_id = ? AND line_type = 'N' GROUP BY withholding_bp", [$id])) : null;
            }
            return $docs[$id];
        };
        $line = static function (array $d, array $rate, string $date, int $base, int $ir, string $label) use ($db, $default): array {
            $type = $d['dpr_type'] ?: $default;
            $from = $d['dpr_type'] ? 'documento' : ($default ? 'empresa' : null);
            if (!$type && Regime::isRempe($db, $date)) {
                [$type, $from] = ['B.3', 'regime'];
            }
            $nif = self::thirdNif((string) (($d['customer_nif'] ?? '') ?: ($d['party_nif'] ?? '')));
            return ['source' => 'venda', 'doc_id' => (int) $d['id'], 'party_id' => $d['third_party'] !== null ? (int) $d['third_party'] : null, 'doc_label' => $label,
                'origem' => self::country((string) ($d['party_country'] ?? '')), 'nif' => $nif,
                'designacao' => self::name((string) (($d['customer_name'] ?? '') ?: ($d['party_name'] ?? '')), 'Consumidor final'),
                'tp_doc' => $d['type'] === 'TV' ? 'FR' : (string) $d['type'], 'serie' => mb_substr((string) ($d['series'] ?? ''), 0, 50), 'num_doc' => (string) $d['number'],
                'dt_recibo' => $date, 'vl_recibo' => self::escudos($base), 'tipologia' => $type ?: null, 'tipologia_de' => $from,
                'tx_ret' => self::rateText((int) $rate['bp']), 'ir_teu' => self::escudos($ir), 'tp_oper' => 'N', 'grupo' => null, 'suggested' => null];
        };
        foreach ($db->all("SELECT id FROM sales_docs WHERE type IN ('FR','TV') AND status = 'emitido' AND substr(date, 1, 7) = ? ORDER BY date, id", [$ym]) as $r) {
            $d = $doc((int) $r['id']);
            if (!$d) {
                continue;
            }
            $irs = self::distribute((int) $d['withholding_cents'], array_map(static fn($x) => $x['net'] * $x['bp'], $d['rates']));
            foreach ($d['rates'] as $i => $rate) {
                $out[] = $line($d, $rate, (string) $d['date'], (int) $rate['net'], $irs[$i], (string) $d['doc_no']);
            }
        }
        foreach ($db->all("SELECT id, doc_no, date, withholding_cents FROM sales_docs WHERE type = 'RC' AND status = 'emitido' AND substr(date, 1, 7) = ? ORDER BY date, id", [$ym]) as $rc) {
            $parts = [];
            foreach ($db->all('SELECT invoice_id, amount_cents FROM sales_settlements WHERE receipt_id = ? ORDER BY invoice_id', [(int) $rc['id']]) as $st) {
                $d = $doc((int) $st['invoice_id']);
                if (!$d || !(int) $d['total_cents']) {
                    continue;
                }
                foreach ($d['rates'] as $rate) {
                    $paid = intdiv((int) $rate['net'] * (int) $st['amount_cents'] + intdiv((int) $d['total_cents'], 2), (int) $d['total_cents']);
                    $parts[] = [$d, $rate, $paid, $paid * (int) $rate['bp']];
                }
            }
            if (!$parts) {
                if ((int) $rc['withholding_cents'] > 0) {
                    $warnings[] = "O recibo {$rc['doc_no']} tem retenção feita pelo cliente, mas as faturas que liquida não têm taxa de retenção nas linhas: não entra no anexo de clientes. Declare-o no portal.";
                }
                continue;
            }
            $irs = self::distribute((int) $rc['withholding_cents'], array_column($parts, 3));
            foreach ($parts as $i => [$d, $rate, $paid]) {
                $out[] = $line($d, $rate, (string) $rc['date'], $paid, $irs[$i], $rc['doc_no'] . ' → ' . $d['doc_no']);
            }
        }
        return [self::byDate($out), $warnings];
    }

    /** Linhas pela data do pagamento/recebimento (estável: na mesma data, pela ordem em que foram geradas). */
    private static function byDate(array $lines): array
    {
        $keys = array_keys($lines);
        usort($keys, static fn($a, $b) => [$lines[$a]['dt_recibo'], $a] <=> [$lines[$b]['dt_recibo'], $b]);
        return array_map(static fn($k) => $lines[$k], $keys);
    }

    /**
     * Um documento entra nos anexos se tiver linhas com taxa de retenção (só essas contam para a base) ou, à taxa 0, se lhe
     * foi indicada expressamente uma tipologia. Devolve o documento com as taxas (rates: [{bp, net}]) ou null.
     */
    private static function declarable(array $d, array $rates): ?array
    {
        $with = array_values(array_filter($rates, static fn($r) => (int) $r['bp'] > 0 && (int) $r['net'] > 0));
        if (!$with && empty($d['dpr_type'])) {
            return null;
        }
        $d['rates'] = $with ?: [['bp' => 0, 'net' => (int) $d['net_cents']]];
        return $d;
    }

    /** Reparte um valor inteiro pelos pesos (o resto vai para os maiores restos); pesos nulos = tudo a 0 menos o primeiro. */
    public static function distribute(int $total, array $weights): array
    {
        $weights = array_values(array_map(static fn($w) => max(0, (int) $w), $weights));
        $n = count($weights);
        $sum = array_sum($weights);
        if (!$n) {
            return [];
        }
        if ($sum === 0) {
            return array_replace(array_fill(0, $n, 0), [0 => $total]);
        }
        $out = [];
        $rest = [];
        foreach ($weights as $i => $w) {
            $exact = $total * $w;
            $out[$i] = intdiv($exact, $sum);
            $rest[$i] = $exact % $sum;
        }
        arsort($rest);
        $left = $total - array_sum($out);
        foreach (array_keys($rest) as $i) {
            if ($left <= 0) {
                break;
            }
            $out[$i]++;
            $left--;
        }
        return $out;
    }

    /**
     * Separa o número de um documento do fornecedor em tipo (FT, FR, ND, NC, se vier no início), série e número:
     * "FT A/123" → [FT, A, 123]; "2025/45" → [null, 2025, 45]; "R1" → [null, R, 1].
     * @return array{0: ?string, 1: string, 2: string}
     */
    public static function splitDocNumber(string $s): array
    {
        $s = trim(preg_replace('/\s+/', ' ', $s) ?? '');
        $tp = null;
        if (preg_match('/^(FT|FR|ND|NC|DV)E?(?=[\s.\-\/]|\d|$)[\s.\-\/]*/i', $s, $m)) {
            $tp = strtoupper($m[1]);
            $s = substr($s, strlen($m[0]));
        }
        if (preg_match('/^(.*?)[\s\/\-.]*(\d+)$/u', $s, $m)) {
            return [$tp, mb_substr(trim($m[1], " /-."), 0, 50), mb_substr($m[2], 0, 50)];
        }
        return [$tp, '', mb_substr($s, 0, 50)];
    }

    /** Grupo da folha de rosto de uma tipologia: TEU (B.3, C.3) G7; B G2; C G3; D G4 (pessoa singular, NIF 1…) ou G5; E G6. */
    public static function groupOf(string $type, string $nif): int
    {
        if ($type === 'B.3' || $type === 'C.3') {
            return 7;
        }
        return match ($type[0]) {
            'B' => 2,
            'C' => 3,
            'D' => str_starts_with($nif, '1') ? 4 : 5,
            default => 6,
        };
    }

    /** Tipologia provável pela taxa (só uma sugestão no ecrã: a escolha é sempre do utilizador). */
    private static function suggest(int $bp, string $nif): ?string
    {
        return match (true) {
            in_array($bp, [280, 320, 400], true) => 'B.3',
            $bp === 2000 => str_starts_with($nif, '1') ? 'B.1' : 'B.5',
            $bp === 1000 => 'D.2',
            $bp === 100 => 'E.2',
            $bp === 0 => 'B.4',
            default => null,
        };
    }

    private static function rateText(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, '.', ''), '0'), '.');
    }

    /** NIF de terceiro como a DPR o aceita; sem NIF, o agrupamento 000000000 da FAQ. */
    private static function thirdNif(string $nif): string
    {
        $nif = preg_replace('/[^0-9A-Za-z\-]/', '', $nif) ?? '';
        return $nif !== '' ? substr($nif, 0, 20) : '000000000';
    }

    private static function country(string $c): string
    {
        $c = strtoupper(trim($c));
        return preg_match('/^[A-Z]{2}$/', $c) ? $c : 'CV';
    }

    private static function name(string $n, string $fallback = 'Sem nome'): string
    {
        $n = trim($n);
        return mb_substr($n !== '' ? $n : $fallback, 0, 255);
    }

    /** Sinal de uma linha nos totais (FAQ v6): NC e DV subtraem; as correções C e as anulações A invertem. */
    private static function sign(array $l): int
    {
        return (in_array($l['tp_doc'] ?? '', ['NC', 'DV'], true) ? -1 : 1) * (in_array($l['tp_oper'] ?? 'N', ['C', 'A'], true) ? -1 : 1);
    }

    /** @return array{vl_recibo:int, ir_teu:int} */
    private static function thirdTotals(array $lines): array
    {
        $t = ['vl_recibo' => 0, 'ir_teu' => 0];
        foreach ($lines as $l) {
            $t['vl_recibo'] += self::sign($l) * $l['vl_recibo'];
            $t['ir_teu'] += self::sign($l) * $l['ir_teu'];
        }
        return $t;
    }

    /**
     * Indica a tipologia da DPR: de um documento de compra (kind compra) ou de venda (venda), de um fornecedor (fornecedor:
     * passa a ser a das suas faturas sem tipologia própria) ou a da empresa para as retenções dos clientes (clientes).
     * Tipologia vazia = tirar. Não muda valores nem a cadeia de integridade dos documentos.
     */
    public static function classify(Db $db, array $in): array
    {
        $kind = (string) ($in['kind'] ?? '');
        $type = trim((string) ($in['dpr_type'] ?? ''));
        if ($type !== '' && !isset(self::THIRD_TYPES[$type])) {
            throw new UserError('Tipologia da DPR inválida (B.1 a E.3).');
        }
        $id = (int) ($in['id'] ?? 0);
        $table = match ($kind) {
            'compra' => 'purchase_docs',
            'venda' => 'sales_docs',
            'fornecedor' => 'third_parties',
            'clientes' => null,
            default => throw new UserError('Indique o que classificar.'),
        };
        if ($table === null) {
            $db->setMeta('company_dpr_cli_type', $type !== '' ? $type : null);
        } else {
            if (!$db->value("SELECT 1 FROM {$table} WHERE id = ?", [$id])) {
                throw new UserError('Documento ou terceiro não encontrado.');
            }
            $db->run("UPDATE {$table} SET dpr_type = ? WHERE id = ?", [$type !== '' ? $type : null, $id]);
        }
        $db->audit('dpr.tipologia', ['kind' => $kind, 'id' => $id ?: null, 'tipologia' => $type ?: null]);
        return ['ok' => true];
    }

    /** Totais de controlo do anexo (somas das linhas já arredondadas). */
    private static function totals(array $lines): array
    {
        $t = [];
        foreach (['base', 'aces', 'isento', 'trib', 'ir_teu', 'inps', 'outros'] as $k) {
            $t[$k] = array_sum(array_column($lines, $k));
        }
        return $t;
    }

    /**
     * Exporta a DPR do mês: valida, gera os dois XML e guarda a exportação. $in: dec (1, 2 ou 4), issued_on (AAAA-MM-DD,
     * depois do fim do mês), notes (observações, opcional).
     */
    public static function export(Db $db, int $year, int $month, array $in, ?string $today = null): array
    {
        $p = self::preview($db, $year, $month, $today);
        if ($p['errors']) {
            throw new UserError(implode(' ', $p['errors']));
        }
        $dec = (int) ($in['dec'] ?? $p['suggested_dec']);
        if (!isset(self::DEC[$dec])) {
            throw new UserError('Tipo de declaração inválido: no prazo, fora do prazo ou substituição.');
        }
        if ($dec === 4 && !$p['history']) {
            throw new UserError('Só pode substituir uma DPR deste mês já exportada.');
        }
        $issued = trim((string) ($in['issued_on'] ?? '')) ?: $p['issued_on'];
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $issued) || !checkdate((int) substr($issued, 5, 2), (int) substr($issued, 8, 2), (int) substr($issued, 0, 4))) {
            throw new UserError('Data de emissão inválida.');
        }
        if ($issued <= $p['period_end']) {
            throw new UserError('A data de emissão tem de ser depois do fim do mês declarado (' . date('d/m/Y', strtotime($p['period_end'])) . ').');
        }
        $notes = trim((string) ($in['notes'] ?? ''));
        if (mb_strlen($notes) > 500) {
            throw new UserError('As observações não podem passar de 500 caracteres.');
        }
        $xmlSal = $p['lines'] ? self::xmlSal($p, $dec, $issued) : '';
        $xmlFor = $p['suppliers']['lines'] ? self::xmlThird('dpr_for', $p, $p['suppliers'], $dec, $issued) : null;
        $xmlCli = $p['customers']['lines'] ? self::xmlThird('dpr_cli', $p, $p['customers'], $dec, $issued) : null;
        $xmlMod = self::xmlMod($p, $dec, $issued, $notes);
        $problems = self::validate($xmlMod);
        foreach ([$xmlSal, $xmlFor, $xmlCli] as $x) {
            if ($x !== null && $x !== '') {
                $problems = array_merge($problems, self::validate($x));
            }
        }
        if ($problems) {
            throw new UserError('Os ficheiros da DPR não passam na validação e não foram gerados: ' . implode(' ', array_slice($problems, 0, 5))
                . (count($problems) > 5 ? ' (e mais ' . (count($problems) - 5) . ')' : ''));
        }
        $id = $db->transaction(static function () use ($db, $p, $dec, $issued, $notes, $xmlSal, $xmlMod, $xmlFor, $xmlCli): int {
            $g = $p['groups'];
            $id = $db->insert('dpr_declarations', ['year' => $p['year'], 'month' => $p['month'], 'dec' => $dec, 'issued_on' => $issued,
                'tax_office' => $p['company']['tax_office'], 'g1' => $g[1], 'g2' => $g[2], 'g3' => $g[3], 'g4' => $g[4], 'g5' => $g[5], 'g6' => $g[6], 'g7' => $g[7],
                'total' => $p['total'], 'lines' => count($p['lines']), 'for_lines' => count($p['suppliers']['lines']), 'cli_lines' => count($p['customers']['lines']),
                'cli_total' => $p['customers']['totals']['ir_teu'], 'notes' => $notes ?: null, 'xml_mod' => $xmlMod, 'xml_sal' => $xmlSal, 'xml_for' => $xmlFor, 'xml_cli' => $xmlCli,
                'created_at' => date('Y-m-d H:i:s'), 'created_by' => Auth::author()]); // hora de Cabo Verde (bootstrap), não a UTC do SQLite
            $db->audit('pessoal.dpr_exportada', ['id' => $id, 'periodo' => sprintf('%02d/%d', $p['month'], $p['year']), 'dec' => $dec, 'g1' => $g[1], 'total' => $p['total'],
                'anexos' => implode(',', array_keys(array_filter(['sal' => $xmlSal !== '', 'for' => $xmlFor !== null, 'cli' => $xmlCli !== null])))]);
            return $id;
        });
        return ['id' => $id, 'g1' => $p['g1'], 'total' => $p['total'], 'lines' => count($p['lines']), 'for_lines' => count($p['suppliers']['lines']),
            'cli_lines' => count($p['customers']['lines']), 'validated' => true];
    }

    /**
     * Valida um XML da DPR (dpr_mod, dpr_sal, dpr_cli ou dpr_for) com os XSD em resources/dpr/xsd e confere as somas que
     * um XSD não consegue (tributável = base + acessórios, totais = soma das linhas, tp = G1 + ... + G7).
     * Os XSD foram escritos a partir da especificação técnica V07 da NOSi, porque os oficiais (nosiapps.gov.cv/grexsd)
     * já não estão disponíveis: quando os oficiais forem obtidos, substituem os ficheiros com o mesmo nome.
     *
     * @return list<string> problemas encontrados (vazio = válido)
     */
    public static function validate(string $xml): array
    {
        $prev = libxml_use_internal_errors(true);
        libxml_clear_errors();
        $dom = new \DOMDocument();
        $errors = [];
        if (!$dom->loadXML($xml) || !$dom->documentElement) {
            $errors[] = 'XML mal formado.';
        } else {
            $root = $dom->documentElement->nodeName;
            $xsd = IDEIA_ROOT . '/resources/dpr/xsd/' . $root . '.xsd';
            if (!in_array($root, ['dpr_mod', 'dpr_sal', 'dpr_cli', 'dpr_for'], true) || !is_file($xsd)) {
                $errors[] = "Elemento principal desconhecido: {$root}.";
            } else {
                if (!$dom->schemaValidate($xsd)) {
                    foreach (libxml_get_errors() as $e) {
                        $errors[] = "{$root}.xml, linha {$e->line}: " . trim($e->message) . '.';
                    }
                }
                if (!$errors) {
                    $errors = self::checkSums($dom, $root);
                }
            }
        }
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        return $errors;
    }

    /** @return list<string> */
    private static function checkSums(\DOMDocument $dom, string $root): array
    {
        $errors = [];
        $num = static fn(?\DOMElement $el, string $attr): int => $el ? (int) $el->getAttribute($attr) : 0;
        if ($root === 'dpr_mod') {
            $sum = 0;
            for ($g = 1; $g <= 7; $g++) {
                $sum += (int) $dom->getElementsByTagName('g' . $g)->item(0)?->textContent;
            }
            $tp = (int) $dom->getElementsByTagName('tp')->item(0)?->textContent;
            if ($tp !== $sum) {
                $errors[] = "dpr_mod.xml: o total a pagar ({$tp}) não é a soma de G1 a G7 ({$sum}).";
            }
            return $errors;
        }
        $fields = $root === 'dpr_sal' ? ['base', 'aces', 'isento', 'trib', 'ir_teu', 'inps', 'outros'] : ['vl_recibo', 'ir_teu'];
        $sums = array_fill_keys($fields, 0);
        foreach ($dom->getElementsByTagName('linha') as $i => $l) {
            if ($root === 'dpr_sal' && $num($l, 'trib') !== $num($l, 'base') + $num($l, 'aces')) {
                $errors[] = "{$root}.xml, linha " . ($i + 1) . ' do anexo: o tributável não é a base mais os acessórios.';
            }
            // Correções a favor do contribuinte (C) e anulações (A) subtraem nos totais; NC e DV dos anexos de terceiros também (FAQ v6).
            $sign = self::sign(['tp_doc' => $l->getAttribute('tp_doc'), 'tp_oper' => $l->getAttribute('tp_oper')]);
            foreach ($fields as $f) {
                $sums[$f] += $sign * $num($l, $f);
            }
        }
        $tot = $dom->getElementsByTagName('totais')->item(0);
        foreach ($fields as $f) {
            if ($num($tot, $f) !== $sums[$f]) {
                $errors[] = "{$root}.xml: o total {$f} (" . $num($tot, $f) . ") não é a soma das linhas ({$sums[$f]}).";
            }
        }
        return $errors;
    }

    /** Ficheiros de uma exportação guardada: zip com os XML gerados, ou só um deles ($which = mod | sal | for | cli). */
    public static function download(Db $db, int $id, string $which = 'zip'): Download
    {
        $d = $db->one('SELECT * FROM dpr_declarations WHERE id = ?', [$id]);
        if (!$d) {
            throw new UserError('Exportação da DPR não encontrada.');
        }
        $files = array_filter(['mod' => $d['xml_mod'], 'sal' => $d['xml_sal'], 'for' => $d['xml_for'] ?? null, 'cli' => $d['xml_cli'] ?? null],
            static fn($x) => $x !== null && $x !== '');
        $stem = sprintf('dpr_%s_%04d-%02d', preg_replace('/\D/', '', (string) $db->meta('company_nif')), (int) $d['year'], (int) $d['month']);
        if ($which !== 'zip') {
            if (!isset($files[$which])) {
                throw new UserError('Esta exportação não tem esse anexo.');
            }
            return new Download((string) $files[$which], "{$stem}_{$which}.xml", 'application/xml; charset=utf-8');
        }
        if (!class_exists(\ZipArchive::class)) {
            throw new UserError('A extensão zip do PHP não está ativa: descarregue os ficheiros XML em separado.');
        }
        $tmp = TempFile::create('dpr');
        $z = new \ZipArchive();
        $z->open($tmp, \ZipArchive::OVERWRITE);
        foreach ($files as $k => $x) {
            $z->addFromString("dpr_{$k}.xml", (string) $x);
        }
        $z->close();
        $data = (string) file_get_contents($tmp);
        @unlink($tmp);
        return new Download($data, "{$stem}.zip", 'application/zip');
    }

    private static function attr(mixed $v): string
    {
        return htmlspecialchars((string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
    }

    /** Anexo de salários (dpr_sal.xml), na ordem de atributos do exemplo da especificação. */
    public static function xmlSal(array $p, int $dec, string $issued): string
    {
        $a = static fn(string $k, mixed $v): string => $k . '="' . self::attr($v) . '"';
        $c = $p['company'];
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n<dpr_sal>\n";
        $x .= '  <header ' . implode(' ', [$a('ano', $p['year']), $a('periodo', $p['period']), $a('cd_af', $c['tax_office']), $a('nif', $c['nif']),
            $a('nome', $c['name']), $a('dec', $dec), $a('dt_emissao', $issued)]) . " />\n  <linhas>\n";
        foreach ($p['lines'] as $l) {
            $x .= '    <linha ' . implode(' ', [$a('nif', $l['nif']), $a('designacao', $l['designacao']), $a('periodo', $l['periodo']), $a('base', $l['base']),
                $a('aces', $l['aces']), $a('isento', $l['isento']), $a('trib', $l['trib']), $a('tipologia', $l['tipologia']), $a('ir_teu', $l['ir_teu']),
                $a('inps', $l['inps']), $a('outros', $l['outros']), $a('tp_oper', $l['tp_oper'])]) . " />\n";
        }
        $t = $p['totals'];
        $x .= "  </linhas>\n  <totais " . implode(' ', [$a('base', $t['base']), $a('aces', $t['aces']), $a('isento', $t['isento']), $a('trib', $t['trib']),
            $a('ir_teu', $t['ir_teu']), $a('inps', $t['inps']), $a('outros', $t['outros'])]) . " />\n</dpr_sal>\n";
        return $x;
    }

    /** Anexo de fornecedores (dpr_for.xml) ou de clientes (dpr_cli.xml), na ordem de atributos do exemplo da especificação. */
    public static function xmlThird(string $root, array $p, array $annex, int $dec, string $issued): string
    {
        $a = static fn(string $k, mixed $v): string => $k . '="' . self::attr($v) . '"';
        $c = $p['company'];
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>' . "\n<{$root}>\n";
        $x .= '  <header ' . implode(' ', [$a('ano', $p['year']), $a('periodo', $p['period']), $a('cd_af', $c['tax_office']), $a('nif', $c['nif']),
            $a('nome', $c['name']), $a('dec', $dec), $a('dt_emissao', $issued)]) . " />\n  <linhas>\n";
        foreach ($annex['lines'] as $l) {
            $x .= '    <linha ' . implode(' ', [$a('origem', $l['origem']), $a('nif', $l['nif']), $a('designacao', $l['designacao']), $a('tp_doc', $l['tp_doc']),
                $a('serie', $l['serie']), $a('num_doc', $l['num_doc']), $a('dt_recibo', $l['dt_recibo']), $a('vl_recibo', $l['vl_recibo']),
                $a('tipologia', $l['tipologia']), $a('tx_ret', $l['tx_ret']), $a('ir_teu', $l['ir_teu']), $a('tp_oper', $l['tp_oper'])]) . " />\n";
        }
        $t = $annex['totals'];
        $x .= "  </linhas>\n  <totais " . implode(' ', [$a('vl_recibo', $t['vl_recibo']), $a('ir_teu', $t['ir_teu'])]) . " />\n</{$root}>\n";
        return $x;
    }

    /** Modelo DPR / folha de rosto (dpr_mod.xml): anexos entregues, G1 (salários) e G2 a G7 (fornecedores); tp = G1 + … + G7. */
    public static function xmlMod(array $p, int $dec, string $issued, string $notes = ''): string
    {
        $a = static fn(string $k, mixed $v): string => $k . '="' . self::attr($v) . '"';
        $c = $p['company'];
        $flags = ['sal' => $p['lines'] ? 1 : 0, 'cli' => ($p['customers']['lines'] ?? []) ? 1 : 0, 'for' => ($p['suppliers']['lines'] ?? []) ? 1 : 0];
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="no"?>' . "\n<dpr_mod>\n";
        $x .= '  <header ' . implode(' ', [$a('dec', $dec), $a('sal', $flags['sal']), $a('cli', $flags['cli']), $a('for', $flags['for']), $a('ano', $p['year']), $a('periodo', $p['period']),
            $a('cd_af', $c['tax_office']), $a('nif', $c['nif']), $a('nome', $c['name'])]) . " />\n";
        $g = $p['groups'] ?? [1 => $p['g1'], 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0];
        foreach ($g as $k => $v) {
            $x .= "  <g{$k}>{$v}</g{$k}>\n";
        }
        $x .= '  <tp>' . array_sum($g) . "</tp>\n";
        if ($notes !== '') {
            $x .= '  <obs>' . self::attr($notes) . "</obs>\n";
        }
        $x .= "  <dt_emissao>{$issued}</dt_emissao>\n</dpr_mod>\n";
        return $x;
    }
}
