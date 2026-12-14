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
 * - G1 = total retido da categoria A; G2 a G7 ficam a 0 (os anexos de fornecedores e clientes ainda não são gerados).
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
        if (!$run) {
            $errors[] = sprintf('Não há processamento de salários de %02d/%d.', $month, $year);
        } elseif ($run['status'] !== 'lancado') {
            $errors[] = sprintf('O processamento de %02d/%d ainda está em rascunho: lance-o antes de exportar a DPR.', $month, $year);
        } else {
            [$lines, $lineErrors, $lineWarnings, $missingNif] = self::salaryLines($db, $run);
            $errors = array_merge($errors, $lineErrors);
            $warnings = array_merge($warnings, $lineWarnings);
        }
        // retenções feitas a fornecedores e sofridas de clientes no mês: pertencem a anexos que ainda não são gerados
        $ym = sprintf('%04d-%02d', $year, $month);
        $supplier = (int) $db->value("SELECT COUNT(*) FROM purchase_docs WHERE status = 'registado' AND withholding_cents > 0 AND type IN ('PG','FP') AND substr(date, 1, 7) = ?", [$ym]);
        if ($supplier) {
            $warnings[] = "Há {$supplier} pagamento(s) a fornecedores com retenção na fonte neste mês. A DPR também precisa do anexo de fornecedores, que o programa ainda não gera: preencha-o no portal e some o valor à folha de rosto.";
        }
        $customer = (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'emitido' AND withholding_cents > 0 AND type IN ('RC','FR') AND substr(date, 1, 7) = ?", [$ym]);
        if ($customer) {
            $warnings[] = "Há {$customer} recebimento(s) de clientes com retenção na fonte neste mês: declare-os no anexo de clientes no portal (o programa ainda não o gera).";
        }
        // REMPE: a DPR continua (IRPS e INPS do trabalhador; o INPS da entidade está no TEU). A Portaria 6/2015, art. 2.º,
        // obriga à entrega eletrónica as pequenas empresas do REMPE; as micro não são referidas.
        $periodEnd0 = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $month)));
        $regime = Regime::entryAt($db, $periodEnd0);
        if ($regime['regime'] === Regime::REMPE) {
            $warnings[] = $regime['category'] === 'micro'
                ? 'Empresa no REMPE (micro): a DPR declara o IRPS e o INPS do trabalhador (o da entidade está incluído no TEU). A Portaria n.º 6/2015 só obriga à entrega eletrónica as pequenas empresas do REMPE; confirme com a repartição se a micro pode entregar em papel.'
                : 'Empresa no REMPE: a DPR declara o IRPS e o INPS do trabalhador; o INPS da entidade está incluído no TEU e não entra aqui.';
        }
        $totals = self::totals($lines);
        if ($run && $lines) {
            $posted = self::escudos((int) $db->value('SELECT COALESCE(SUM(irps_cents), 0) FROM payroll_lines WHERE run_id = ?', [(int) $run['id']]));
            if ($posted !== $totals['ir_teu']) {
                $warnings[] = 'O IRPS do processamento (' . $posted . ' ECV) e o G1 da DPR (' . $totals['ir_teu'] . ' ECV) diferem em ' . abs($posted - $totals['ir_teu'])
                    . ' ECV: cada retenção é arredondada ao escudo na DPR. O DUC sai do valor da DPR.';
            }
        }
        $due = ($run['irps_due_date'] ?? null) ?: Payroll::dueDate($year, $month, $db);
        $history = $db->all('SELECT id, dec, issued_on, g1, total, lines, notes, created_at, created_by FROM dpr_declarations WHERE year = ? AND month = ? ORDER BY id DESC', [$year, $month]);
        $periodEnd = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $year, $month)));
        return [
            'year' => $year, 'month' => $month, 'period' => sprintf('%02d', $month),
            'company' => ['nif' => $nif, 'name' => (string) $db->meta('company_name'), 'tax_office' => $office ?: null, 'tax_office_name' => self::TAX_OFFICES[$office] ?? null],
            'run_id' => $run ? (int) $run['id'] : null,
            'lines' => $lines, 'totals' => $totals, 'g1' => $totals['ir_teu'], 'total' => $totals['ir_teu'],
            'errors' => $errors, 'warnings' => $warnings,
            'missing_nif' => $missingNif, // [{id, name}] para abrir a ficha de cada um
            'due_date' => $due, 'period_end' => $periodEnd,
            'suggested_dec' => $history ? 4 : ($today > $due ? 2 : 1),
            'issued_on' => $today > $periodEnd ? $today : date('Y-m-d', strtotime($periodEnd . ' +1 day')),
            'history' => $history,
        ];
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
        $xmlSal = self::xmlSal($p, $dec, $issued);
        $xmlMod = self::xmlMod($p, $dec, $issued, $notes);
        $problems = array_merge(self::validate($xmlMod), self::validate($xmlSal));
        if ($problems) {
            throw new UserError('Os ficheiros da DPR não passam na validação e não foram gerados: ' . implode(' ', array_slice($problems, 0, 5))
                . (count($problems) > 5 ? ' (e mais ' . (count($problems) - 5) . ')' : ''));
        }
        $id = $db->transaction(static function () use ($db, $p, $dec, $issued, $notes, $xmlSal, $xmlMod): int {
            $id = $db->insert('dpr_declarations', ['year' => $p['year'], 'month' => $p['month'], 'dec' => $dec, 'issued_on' => $issued,
                'tax_office' => $p['company']['tax_office'], 'g1' => $p['g1'], 'total' => $p['total'], 'lines' => count($p['lines']),
                'notes' => $notes ?: null, 'xml_mod' => $xmlMod, 'xml_sal' => $xmlSal,
                'created_at' => date('Y-m-d H:i:s'), 'created_by' => Auth::author()]); // hora de Cabo Verde (bootstrap), não a UTC do SQLite
            $db->audit('pessoal.dpr_exportada', ['id' => $id, 'periodo' => sprintf('%02d/%d', $p['month'], $p['year']), 'dec' => $dec, 'g1' => $p['g1']]);
            return $id;
        });
        return ['id' => $id, 'g1' => $p['g1'], 'total' => $p['total'], 'lines' => count($p['lines']), 'validated' => true];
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
            // Correções a favor do contribuinte (C) e anulações (A) subtraem nos totais (FAQ v6).
            $sign = in_array($l->getAttribute('tp_oper'), ['C', 'A'], true) ? -1 : 1;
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

    /** Ficheiros de uma exportação guardada: zip com os dois XML, ou só um deles ($which = mod | sal). */
    public static function download(Db $db, int $id, string $which = 'zip'): Download
    {
        $d = $db->one('SELECT * FROM dpr_declarations WHERE id = ?', [$id]);
        if (!$d) {
            throw new UserError('Exportação da DPR não encontrada.');
        }
        $stem = sprintf('dpr_%s_%04d-%02d', preg_replace('/\D/', '', (string) $db->meta('company_nif')), (int) $d['year'], (int) $d['month']);
        if ($which === 'mod' || $which === 'sal') {
            return new Download((string) $d['xml_' . $which], "{$stem}_{$which}.xml", 'application/xml; charset=utf-8');
        }
        if (!class_exists(\ZipArchive::class)) {
            throw new UserError('A extensão zip do PHP não está ativa: descarregue os dois ficheiros XML em separado.');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'dpr');
        $z = new \ZipArchive();
        $z->open($tmp, \ZipArchive::OVERWRITE);
        $z->addFromString('dpr_mod.xml', (string) $d['xml_mod']);
        $z->addFromString('dpr_sal.xml', (string) $d['xml_sal']);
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

    /** Modelo DPR / folha de rosto (dpr_mod.xml): só com o anexo de salários (G2 a G7 a 0). */
    public static function xmlMod(array $p, int $dec, string $issued, string $notes = ''): string
    {
        $a = static fn(string $k, mixed $v): string => $k . '="' . self::attr($v) . '"';
        $c = $p['company'];
        $x = '<?xml version="1.0" encoding="UTF-8" standalone="no"?>' . "\n<dpr_mod>\n";
        $x .= '  <header ' . implode(' ', [$a('dec', $dec), $a('sal', 1), $a('cli', 0), $a('for', 0), $a('ano', $p['year']), $a('periodo', $p['period']),
            $a('cd_af', $c['tax_office']), $a('nif', $c['nif']), $a('nome', $c['name'])]) . " />\n";
        $g = [1 => $p['g1'], 2 => 0, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0];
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
