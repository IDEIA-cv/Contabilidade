<?php
/**
 * v0.27: DPR (Declaração Periódica de Rendimentos) em XML — anexo de salários e folha de rosto (especificação DCI V07,
 * FAQ da DPR v6); retenção autónoma por subsídio (art. 70.º, n.os 9 e 10, do CIRPS).
 */
use Ideia\Company;
use Ideia\Db;
use Ideia\Dpr;
use Ideia\FiscalParams;
use Ideia\Payroll;

/** Empresa com parâmetros de Pessoal publicados, repartição da Praia e uma trabalhadora. */
function dprSetup(): Db
{
    [$db] = salesSetup();
    FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16', 'irps_table' => json_encode(FiscalParams::published()['irps_table']), 'min_wage_cents' => '17 000']);
    $db->setMeta('company_tax_office', '223');
    return $db;
}

function dprItem(Db $db, string $code): int
{
    return (int) $db->value('SELECT id FROM payroll_items WHERE code = ?', [$code]);
}

function dprLine(array $run, string $name): array
{
    return array_values(array_filter($run['lines'], fn($l) => $l['name'] === $name))[0];
}

return [
    'IRPS: Natal e prémio no mesmo mês têm cada um a sua fórmula (FAQ da DPR), e a parte de cada um fica guardada' => function () {
        $db = dprSetup();
        $t = FiscalParams::published()['irps_table'];
        $w = fn(int $cents) => FiscalParams::irpsWithholding($t, $cents);
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'base' => '100 000']);
        $r = Payroll::create($db, 2025, 12);
        $l = dprLine($r, 'Ana Lopes');
        $r = Payroll::updateLine($db, (int) $l['id'], ['items' => json_encode([['item_id' => dprItem($db, 'NAT'), 'amount' => '100 000'], ['item_id' => dprItem($db, 'PREM'), 'amount' => '50 000']])]);
        $l = dprLine($r, 'Ana Lopes');
        same($w(10000000) + $w(10000000) + $w(5000000), (int) $l['irps_cents'], 'mês + Natal + prémio, cada um pela fórmula');
        check((int) $l['irps_cents'] < $w(10000000) + $w(15000000), 'menos do que somar Natal e prémio numa só base');
        $detail = json_decode((string) $db->value('SELECT separate_detail FROM payroll_lines WHERE id = ?', [(int) $l['id']]), true);
        same(2, count($detail));
        same([$w(10000000), $w(5000000)], array_column($detail, 'irps_cents'));
        same([850000, 425000], array_column($detail, 'inps_cents'), 'INPS de cada subsídio');
        // IRPS indicado à mão: o total manda e a parte de cada subsídio fica na proporção
        $r = Payroll::updateLine($db, (int) $l['id'], ['irps' => '30 000']);
        $detail = json_decode((string) $db->value('SELECT separate_detail FROM payroll_lines WHERE id = ?', [(int) $l['id']]), true);
        same(3000000, (int) dprLine($r, 'Ana Lopes')['irps_cents']);
        check(array_sum(array_column($detail, 'irps_cents')) <= 3000000, 'as partes não passam o total');
        // taxa fixa: aplicada a cada parte
        Payroll::saveEmployee($db, ['name' => 'Rui Tavares', 'nif' => '223456789', 'base' => '50 000', 'irps_mode' => 'taxa', 'irps' => '10']);
        $r = Payroll::create($db, 2025, 11);
        $l = dprLine($r, 'Rui Tavares');
        $r = Payroll::updateLine($db, (int) $l['id'], ['items' => json_encode([['item_id' => dprItem($db, 'FER'), 'amount' => '50 000']])]);
        same(1000000, (int) dprLine($r, 'Rui Tavares')['irps_cents'], '10% do mês + 10% das férias');
    },
    'tipos de abono: Natal 13, prémio 14 e férias 15; linha da DPR só com retenção autónoma' => function () {
        $db = dprSetup();
        same('13', $db->value("SELECT dpr_period FROM payroll_items WHERE code = 'NAT'"));
        same('14', $db->value("SELECT dpr_period FROM payroll_items WHERE code = 'PREM'"));
        same('15', $db->value("SELECT dpr_period FROM payroll_items WHERE code = 'FER'"));
        same(null, $db->value("SELECT dpr_period FROM payroll_items WHERE code = 'ALIM'"));
        $g = Payroll::saveItem($db, ['name' => 'Gratificação de balanço', 'irps_separate' => '1', 'dpr_period' => '14']);
        same('14', $g['dpr_period']);
        $g = Payroll::saveItem($db, ['id' => $g['id'], 'name' => 'Gratificação de balanço', 'irps_separate' => '0', 'dpr_period' => '14']);
        same(null, $g['dpr_period'], 'sem retenção autónoma não há linha própria');
        throws(fn() => Payroll::saveItem($db, ['name' => 'X', 'irps_separate' => '1', 'dpr_period' => '16']), 'Linha da DPR inválida');
        // ficha do trabalhador: tipologia
        $e = Payroll::saveEmployee($db, ['name' => 'Pensionista', 'nif' => '123456780', 'base' => '30 000']);
        same('A.1', $e['dpr_type'], 'por omissão, trabalhador dependente');
        $e = Payroll::saveEmployee($db, ['id' => $e['id'], 'name' => 'Pensionista', 'nif' => '123456780', 'base' => '30 000', 'dpr_type' => 'A.2']);
        same('A.2', $e['dpr_type']);
        $e = Payroll::saveEmployee($db, ['id' => $e['id'], 'name' => 'Pensionista', 'nif' => '123456780', 'base' => '30 000']);
        same('A.2', $e['dpr_type'], 'ausente = fica como estava');
        throws(fn() => Payroll::saveEmployee($db, ['name' => 'X', 'dpr_type' => 'B.1']), 'Tipologia da DPR');
    },
    'empresa: repartição de finanças (cd_af) validada' => function () {
        $db = dprSetup();
        $info = Company::info($db);
        same('223', $info['tax_office']);
        same('Praia', $info['tax_offices']['223']);
        same(16, count(Dpr::TAX_OFFICES));
        Company::update($db, ['name' => 'Teste Lda', 'nif' => '200000001', 'tax_office' => '157']);
        same('157', $db->meta('company_tax_office'));
        throws(fn() => Company::update($db, ['name' => 'Teste Lda', 'nif' => '200000001', 'tax_office' => '999']), 'Repartição de finanças');
        Company::update($db, ['name' => 'Teste Lda', 'nif' => '200000001']);
        same('157', $db->meta('company_tax_office'), 'ausente = fica como estava');
    },
    'pré-visualização: erros que impedem a exportação' => function () {
        $db = dprSetup();
        $db->setMeta('company_tax_office', null);
        $p = Dpr::preview($db, 2025, 5, '2025-06-10');
        check((bool) array_filter($p['errors'], fn($e) => str_contains($e, 'repartição de finanças')), 'sem repartição');
        check((bool) array_filter($p['errors'], fn($e) => str_contains($e, 'Não há processamento')), 'sem processamento');
        $db->setMeta('company_tax_office', '223');
        Payroll::saveEmployee($db, ['name' => 'Sem NIF', 'base' => '40 000']);
        $r = Payroll::create($db, 2025, 5);
        $p = Dpr::preview($db, 2025, 5, '2025-06-10');
        check((bool) array_filter($p['errors'], fn($e) => str_contains($e, 'rascunho')), 'processamento por lançar');
        Payroll::post($db, (int) $r['id']);
        $p = Dpr::preview($db, 2025, 5, '2025-06-10');
        same(1, count($p['errors']));
        check(str_contains($p['errors'][0], 'Sem NIF'), 'lista quem não tem NIF');
        same('Sem NIF', $p['missing_nif'][0]['name'], 'com o id para abrir a ficha');
        same((int) $db->value("SELECT id FROM employees WHERE name = 'Sem NIF'"), $p['missing_nif'][0]['id']);
        throws(fn() => Dpr::export($db, 2025, 5, [], '2025-06-10'), 'NIF válido');
        throws(fn() => Dpr::preview($db, 2014, 12), 'desde janeiro de 2015');
        same(false, Dpr::validNif('623456789'), 'primeiro algarismo de 1 a 5');
        same(true, Dpr::validNif('523456789'));
        same(3, Dpr::escudos(250), '2,50 → 3');
        same(2, Dpr::escudos(249), '2,49 → 2');
    },
    'exportação: linhas do mês e dos subsídios, totais, XML e registo' => function () {
        $db = dprSetup();
        $t = FiscalParams::published()['irps_table'];
        $food = Payroll::saveItem($db, ['name' => 'Subsídio de refeição (isento)', 'inps' => '0', 'irps' => '0']);
        Payroll::saveEmployee($db, ['name' => 'Ana & Filhos', 'nif' => '123456789', 'inps_number' => '1001', 'base' => '100 000',
            'items' => json_encode([['item_id' => $food['id'], 'amount' => '5 000'], ['item_id' => dprItem($db, 'TRAN'), 'amount' => '3 000,50']])]);
        Payroll::saveEmployee($db, ['name' => 'Rui Tavares', 'nif' => '223456789', 'inps_number' => '1002', 'base' => '30 000', 'dpr_type' => 'A.3']);
        $r = Payroll::create($db, 2025, 12);
        $ana = dprLine($r, 'Ana & Filhos');
        $items = array_map(fn($it) => ['item_id' => $it['item_id'], 'amount_cents' => $it['amount_cents']], $ana['items']);
        $items[] = ['item_id' => dprItem($db, 'NAT'), 'amount' => '100 000'];
        Payroll::updateLine($db, (int) $ana['id'], ['items' => json_encode($items),
            'deductions' => json_encode([['kind' => 'sindicato', 'amount' => '1 000'], ['kind' => 'adiantamento', 'amount' => '5 000', 'reference' => 'Vale 1']])]);
        $r = Payroll::post($db, (int) $r['id']);
        $p = Dpr::preview($db, 2025, 12, '2026-01-10');
        same([], $p['errors']);
        same(1, $p['suggested_dec'], 'antes do dia 15');
        same('2026-01-10', $p['issued_on']);
        same(3, count($p['lines']), 'Ana (mês e Natal) e Rui');
        [$main, $nat, $rui] = $p['lines'];
        same('2025-12', $main['periodo']);
        same(100000, $main['base']);
        same(3001, $main['aces'], 'transporte, arredondado ao escudo');
        same(5000, $main['isento'], 'refeição fora do IRPS');
        same(103001, $main['trib'], 'base + acessórios');
        same(Dpr::escudos(FiscalParams::irpsWithholding($t, 10300050)), $main['ir_teu'], 'retenção do mês');
        same(1000, $main['outros'], 'só a quota sindical (o adiantamento não é retenção)');
        same('2025-13', $nat['periodo']);
        same([100000, 0, 0, 100000], [$nat['base'], $nat['aces'], $nat['isento'], $nat['trib']]);
        same(Dpr::escudos(FiscalParams::irpsWithholding($t, 10000000)), $nat['ir_teu']);
        same(8500, $nat['inps']);
        same('A.3', $rui['tipologia']);
        same(0, $rui['ir_teu'], 'abaixo do limiar: linha com retenção 0');
        same($main['ir_teu'] + $nat['ir_teu'] + $rui['ir_teu'], $p['g1']);
        same(Dpr::escudos((int) $r['totals']['irps']), $p['g1'], 'G1 bate com o IRPS lançado');
        throws(fn() => Dpr::export($db, 2025, 12, ['issued_on' => '2025-12-31'], '2026-01-10'), 'depois do fim do mês');
        throws(fn() => Dpr::export($db, 2025, 12, ['dec' => '4'], '2026-01-10'), 'Só pode substituir');
        throws(fn() => Dpr::export($db, 2025, 12, ['dec' => '3'], '2026-01-10'), 'Tipo de declaração');
        $x = Dpr::export($db, 2025, 12, ['notes' => 'Primeira entrega'], '2026-01-10');
        same(3, $x['lines']);
        $d = $db->one('SELECT * FROM dpr_declarations WHERE id = ?', [$x['id']]);
        $sal = simplexml_load_string($d['xml_sal']);
        same('dpr_sal', $sal->getName());
        same('223', (string) $sal->header['cd_af']);
        same('12', (string) $sal->header['periodo']);
        same('2026-01-10', (string) $sal->header['dt_emissao']);
        same(3, count($sal->linhas->linha));
        same('Ana & Filhos', (string) $sal->linhas->linha[0]['designacao'], 'caracteres especiais escapados');
        same('2025-13', (string) $sal->linhas->linha[1]['periodo']);
        same((string) $p['totals']['trib'], (string) $sal->totais['trib']);
        $mod = simplexml_load_string($d['xml_mod']);
        same('1', (string) $mod->header['sal']);
        same('0', (string) $mod->header['for']);
        same((string) $p['g1'], (string) $mod->g1);
        same('0', (string) $mod->g7);
        same((string) $p['g1'], (string) $mod->tp);
        same('Primeira entrega', (string) $mod->obs);
        same('2026-01-10', (string) $mod->dt_emissao);
        same(true, $x['validated']);
        same([], Dpr::validate($d['xml_sal']), 'anexo de salários válido pelo XSD');
        same([], Dpr::validate($d['xml_mod']), 'folha de rosto válida pelo XSD');
        // segunda exportação do mesmo mês: substituição sugerida; ficheiros
        $p = Dpr::preview($db, 2025, 12, '2026-01-12');
        same(4, $p['suggested_dec']);
        same(1, count($p['history']));
        $f = Dpr::download($db, (int) $x['id'], 'sal');
        same($d['xml_sal'], $f->content);
        check(str_ends_with($f->filename, '_2025-12_sal.xml'), $f->filename);
        if (class_exists(\ZipArchive::class)) {
            same('application/zip', Dpr::download($db, (int) $x['id'])->type);
        }
        // fora do prazo
        $db->run('DELETE FROM dpr_declarations');
        same(2, Dpr::preview($db, 2025, 12, '2026-01-20')['suggested_dec'], 'depois do dia 15');
    },
    'processamento antigo sem a parte de cada subsídio: o IRPS lançado é repartido sem mudar o total' => function () {
        $db = dprSetup();
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'base' => '100 000']);
        $r = Payroll::create($db, 2025, 12);
        $l = dprLine($r, 'Ana Lopes');
        Payroll::updateLine($db, (int) $l['id'], ['items' => json_encode([['item_id' => dprItem($db, 'NAT'), 'amount' => '100 000'], ['item_id' => dprItem($db, 'FER'), 'amount' => '100 000']])]);
        $r = Payroll::post($db, (int) $r['id']);
        // como ficava antes da v25: uma só retenção autónoma sobre a soma, sem detalhe
        $t = FiscalParams::published()['irps_table'];
        $old = FiscalParams::irpsWithholding($t, 10000000) + FiscalParams::irpsWithholding($t, 20000000);
        $db->run('UPDATE payroll_lines SET irps_cents = ?, separate_detail = NULL WHERE id = ?', [$old, (int) $l['id']]);
        $p = Dpr::preview($db, 2025, 12, '2026-01-10');
        same([], $p['errors']);
        same(['2025-12', '2025-13', '2025-15'], array_column($p['lines'], 'periodo'));
        check(abs(Dpr::escudos($old) - $p['g1']) <= 2, 'o total lançado não muda (só o arredondamento de cada linha ao escudo)');
    },
    'avisos: retenções a fornecedores no mês e subsídio pago noutro mês' => function () {
        $db = dprSetup();
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'base' => '100 000']);
        foreach ([6, 7] as $m) {
            $r = Payroll::create($db, 2025, $m);
            $l = dprLine($r, 'Ana Lopes');
            Payroll::updateLine($db, (int) $l['id'], ['items' => json_encode([['item_id' => dprItem($db, 'FER'), 'amount' => '50 000']])]);
            Payroll::post($db, (int) $r['id']);
        }
        $db->run("INSERT INTO purchase_docs (type, status, date, withholding_cents, total_cents) VALUES ('PG', 'registado', '2025-07-20', 15000, 100000)");
        $p = Dpr::preview($db, 2025, 7, '2025-08-05');
        check((bool) array_filter($p['warnings'], fn($w) => str_contains($w, 'anexo de fornecedores')), 'fornecedores');
        check((bool) array_filter($p['warnings'], fn($w) => str_contains($w, 'prestações')), 'férias pagas em dois meses');
        same([], Dpr::preview($db, 2025, 6, '2025-07-05')['warnings'], 'em junho nada a avisar');
    },
    'ficha: NIF inválido para a DPR e NIF repetido avisados (não bloqueiam)' => function () {
        $db = dprSetup();
        $e = Payroll::saveEmployee($db, ['name' => 'Nif Seis', 'nif' => '623456789', 'inps_number' => '1', 'role' => 'X', 'base' => '30 000']);
        check((bool) array_filter($e['warnings'], fn($w) => str_contains($w, 'NIF inválido')), 'primeiro algarismo 6 avisado');
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '2', 'role' => 'X', 'base' => '30 000']);
        $b = Payroll::saveEmployee($db, ['name' => 'Beto Lopes', 'nif' => '123456789', 'inps_number' => '3', 'role' => 'X', 'base' => '30 000']);
        check((bool) array_filter($b['warnings'], fn($w) => str_contains($w, 'igual ao de Ana Lopes')), 'NIF repetido ao guardar');
        $list = array_column(Payroll::employees($db), 'warnings', 'name');
        check((bool) array_filter($list['Ana Lopes'], fn($w) => str_contains($w, 'igual ao de Beto Lopes')), 'e na lista, nos dois');
        Payroll::saveEmployee($db, ['id' => $b['id'], 'name' => 'Beto Lopes', 'nif' => '123456789', 'base' => '30 000', 'active' => '0']);
        $list = array_column(Payroll::employees($db), 'warnings', 'name');
        check(!array_filter($list['Ana Lopes'], fn($w) => str_contains($w, 'igual ao de')), 'inativos não contam');
        same([], array_values(array_filter($list['Ana Lopes'], fn($w) => str_contains($w, 'NIF'))), 'NIF válido sem avisos');
    },
    'XSD da DPR (derivados da especificação V07): recusa NIF, valores, códigos e somas errados' => function () {
        $sal = '<?xml version="1.0" encoding="UTF-8" standalone="yes"?><dpr_sal><header ano="2025" periodo="12" cd_af="223" nif="250000001" nome="X" dec="1" dt_emissao="2026-01-10"/>'
            . '<linhas><linha nif="123456789" designacao="Ana" periodo="2025-13" base="1000" aces="200" isento="0" trib="1200" tipologia="A.1" ir_teu="50" inps="85" outros="0" tp_oper="N"/></linhas>'
            . '<totais base="1000" aces="200" isento="0" trib="1200" ir_teu="50" inps="85" outros="0"/></dpr_sal>';
        same([], Dpr::validate($sal), 'exemplo válido');
        $has = fn(string $xml, string $text) => check((bool) array_filter(Dpr::validate($xml), fn($e) => str_contains($e, $text)), "erro com '{$text}'");
        $has(str_replace('nif="123456789"', 'nif="623456789"', $sal), 'nif');
        $has(str_replace('ir_teu="50" inps', 'ir_teu="-50" inps', $sal), 'ir_teu');
        $has(str_replace('base="1000" aces="200" isento="0" trib="1200" tipologia', 'base="1000,5" aces="200" isento="0" trib="1200" tipologia', $sal), 'base');
        $has(str_replace('cd_af="223"', 'cd_af="999"', $sal), 'cd_af');
        $has(str_replace('periodo="2025-13"', 'periodo="2025-16"', $sal), 'periodo');
        $has(str_replace('tipologia="A.1"', 'tipologia="B.1"', $sal), 'tipologia');
        $has(str_replace('dec="1"', 'dec="3"', $sal), 'dec');
        $has(str_replace('trib="1200" tipologia', 'trib="1000" tipologia', $sal), 'base mais os acessórios');
        $has(str_replace('<totais base="1000"', '<totais base="999"', $sal), 'total base');
        $has('<dpr_sal><header', 'mal formado');
        $mod = '<?xml version="1.0" encoding="UTF-8" standalone="no"?><dpr_mod><header dec="1" sal="1" cli="0" for="0" ano="2025" periodo="12" cd_af="223" nif="250000001" nome="X"/>'
            . '<g1>50</g1><g2>0</g2><g3>0</g3><g4>0</g4><g5>0</g5><g6>0</g6><g7>0</g7><tp>50</tp><dt_emissao>2026-01-10</dt_emissao></dpr_mod>';
        same([], Dpr::validate($mod));
        $has(str_replace('<tp>50</tp>', '<tp>60</tp>', $mod), 'soma de G1 a G7');
        $has(str_replace('<g7>0</g7>', '', $mod), 'g7');
        $has(str_replace('ano="2025"', 'ano="2014"', $mod), 'ano');
        // anexos de clientes e de fornecedores (fase 2): os XSD já aceitam o exemplo da especificação
        foreach (['dpr_cli', 'dpr_for'] as $k) {
            $x = "<{$k}><header ano=\"2025\" periodo=\"01\" cd_af=\"223\" nif=\"123456789\" dec=\"1\" dt_emissao=\"2025-02-15\"/><linhas>"
                . '<linha origem="CV" nif="000000000" designacao="Vários" tp_doc="FT" serie="A" num_doc="12" dt_recibo="2025-01-20" vl_recibo="10000" tipologia="B.4" tx_ret="15" ir_teu="1500" tp_oper="N"/>'
                . "</linhas><totais vl_recibo=\"10000\" ir_teu=\"1500\"/></{$k}>";
            same([], Dpr::validate($x), $k);
            $has(str_replace('tp_doc="FT"', 'tp_doc="XX"', $x), 'tp_doc');
        }
    },
];
