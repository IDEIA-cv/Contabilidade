<?php
/**
 * v0.29: DPR fase 2 — anexos de fornecedores (dpr_for) e de clientes (dpr_cli), G2 a G7, tipologias (FAQ da DPR v6) e a DPR
 * nas obrigações do dia 15 e no Calendário (por exportar / exportada).
 */
use Ideia\Calendar;
use Ideia\Db;
use Ideia\Dpr;
use Ideia\FiscalParams;
use Ideia\Ledger;
use Ideia\Payroll;
use Ideia\Purchases;
use Ideia\Sales;

/** Empresa com NIF e repartição (Praia), sem trabalhadores. */
function dprAnexosSetup(): array
{
    [$db, $cli] = salesSetup();
    $db->setMeta('company_tax_office', '223');
    $db->setMeta('dpr_calendar_since', null);
    return [$db, $cli];
}

function dprFornecedor(Db $db, string $name, string $nif, ?string $type = null): int
{
    return (int) Ledger::saveThirdParty($db, ['name' => $name, 'nif' => $nif, 'kind' => 'F', 'dpr_type' => $type ?? ''])['id'];
}

function dprZip(Db $db, int $id): array
{
    $d = Dpr::download($db, $id);
    $tmp = tempnam(sys_get_temp_dir(), 'dprz');
    file_put_contents($tmp, $d->content);
    $z = new ZipArchive();
    $z->open($tmp);
    $names = [];
    for ($i = 0; $i < $z->numFiles; $i++) {
        $names[] = $z->getNameIndex($i);
    }
    $z->close();
    @unlink($tmp);
    sort($names);
    return $names;
}

return [
    'anexo de fornecedores: pagamento parcial com retenção, base sem IVA, série e número, G2 e total a pagar' => function () {
        [$db] = dprAnexosSetup();
        $adv = dprFornecedor($db, 'Dr. Jorge Advogado', '123456782', 'B.1');
        $fc = Purchases::save($db, ['type' => 'FC', 'date' => '2025-03-20', 'third_party' => $adv, 'supplier_doc' => 'FT A/123', 'register' => true,
            'lines' => [['description' => 'Honorários', 'price' => '10 000', 'vat_code' => 'DED', 'withholding' => '20', 'account' => '622'],
                ['description' => 'Deslocação', 'price' => '2 000', 'vat_code' => 'DED', 'account' => '622']]]);
        same(200000, (int) $fc['withholding_cents']);
        // metade do total (13 800) paga em abril: retenção proporcional 1 000
        $pg = Purchases::pay($db, ['id' => $fc['id'], 'amount' => '6 900', 'date' => '2025-04-10', 'payment_method' => 'TB']);
        same(100000, (int) $pg['withholding_cents']);
        same([], Dpr::preview($db, 2025, 3, '2025-04-05')['suppliers']['lines'], 'em março só houve a fatura: conta a data do pagamento');
        $p = Dpr::preview($db, 2025, 4, '2025-05-05');
        same([], $p['errors']);
        same(1, count($p['suppliers']['lines']), 'só a linha com retenção; a deslocação não entra');
        $l = $p['suppliers']['lines'][0];
        same(['CV', '123456782', 'Dr. Jorge Advogado', 'FT', 'A', '123', '2025-04-10'], [$l['origem'], $l['nif'], $l['designacao'], $l['tp_doc'], $l['serie'], $l['num_doc'], $l['dt_recibo']]);
        same(5000, $l['vl_recibo'], 'metade do valor sem IVA das linhas com retenção (10 000 / 2)');
        same(['20', 1000, 'B.1', 'fornecedor', 2], [$l['tx_ret'], $l['ir_teu'], $l['tipologia'], $l['tipologia_de'], $l['grupo']]);
        same([1 => 0, 2 => 1000, 3 => 0, 4 => 0, 5 => 0, 6 => 0, 7 => 0], $p['groups']);
        same(1000, $p['total']);
        same([], $p['lines'], 'sem salários');
        $e = Dpr::export($db, 2025, 4, [], '2025-05-05');
        same([0, 1, 1000], [$e['lines'], $e['for_lines'], $e['total']]);
        $d = $db->one('SELECT * FROM dpr_declarations WHERE id = ?', [$e['id']]);
        same('', $d['xml_sal'], 'sem anexo de salários');
        same(null, $d['xml_cli']);
        same(1000, (int) $d['g2']);
        check(str_contains($d['xml_mod'], 'sal="0" cli="0" for="1"') && str_contains($d['xml_mod'], '<g2>1000</g2>') && str_contains($d['xml_mod'], '<tp>1000</tp>'), 'folha de rosto com G2');
        check(str_contains($d['xml_for'], 'tp_doc="FT" serie="A" num_doc="123" dt_recibo="2025-04-10" vl_recibo="5000" tipologia="B.1" tx_ret="20" ir_teu="1000" tp_oper="N"'), 'linha do anexo');
        same([], Dpr::validate($d['xml_for']));
        same(['dpr_for.xml', 'dpr_mod.xml'], dprZip($db, (int) $e['id']));
        throws(fn() => Dpr::download($db, (int) $e['id'], 'sal'), 'não tem esse anexo');
    },
    'tipologia em falta impede a exportação; escolhida no documento, no fornecedor ou recusada se inválida' => function () {
        [$db] = dprAnexosSetup();
        $f = dprFornecedor($db, 'Senhorio Lopes', '134567890');
        $fp = Purchases::save($db, ['type' => 'FP', 'date' => '2025-05-02', 'third_party' => $f, 'supplier_doc' => '2025/45', 'payment_method' => 'TB', 'register' => true,
            'lines' => [['description' => 'Renda de maio', 'price' => '40 000', 'vat_code' => 'ISE', 'withholding' => '20', 'account' => '6261']]]);
        $p = Dpr::preview($db, 2025, 5, '2025-06-05');
        check((bool) array_filter($p['errors'], fn($e) => str_contains($e, 'Falta a tipologia')), 'sem tipologia');
        $l = $p['suppliers']['lines'][0];
        same([null, 'B.1', 'FR', '2025', '45', 8000], [$l['tipologia'], $l['suggested'], $l['tp_doc'], $l['serie'], $l['num_doc'], $l['ir_teu']]);
        throws(fn() => Dpr::export($db, 2025, 5, [], '2025-06-05'), 'Falta a tipologia');
        throws(fn() => Dpr::classify($db, ['kind' => 'compra', 'id' => $fp['id'], 'dpr_type' => 'A.1']), 'inválida');
        Dpr::classify($db, ['kind' => 'compra', 'id' => $fp['id'], 'dpr_type' => 'C.1']);
        $l = Dpr::preview($db, 2025, 5, '2025-06-05')['suppliers']['lines'][0];
        same(['C.1', 'documento', 3], [$l['tipologia'], $l['tipologia_de'], $l['grupo']], 'renda: categoria C, G3');
        // o do documento manda sobre o do fornecedor
        Ledger::saveThirdParty($db, ['id' => $f, 'name' => 'Senhorio Lopes', 'nif' => '134567890', 'kind' => 'F', 'dpr_type' => 'B.1']);
        same('C.1', Dpr::preview($db, 2025, 5, '2025-06-05')['suppliers']['lines'][0]['tipologia']);
        Dpr::classify($db, ['kind' => 'compra', 'id' => $fp['id'], 'dpr_type' => '']);
        same(['B.1', 'fornecedor'], array_values(array_intersect_key(Dpr::preview($db, 2025, 5, '2025-06-05')['suppliers']['lines'][0], ['tipologia' => 1, 'tipologia_de' => 1])));
        throws(fn() => Ledger::saveThirdParty($db, ['id' => $f, 'name' => 'Senhorio Lopes', 'nif' => '134567890', 'kind' => 'F', 'dpr_type' => 'Z.9']), 'Tipologia da DPR');
        // o documento continua íntegro: a tipologia não entra na cadeia nem nos valores
        same(800000, (int) $db->value('SELECT withholding_cents FROM purchase_docs WHERE id = ?', [$fp['id']]));
    },
    'grupos: TEU (B.3/C.3) em G7, capitais de pessoa coletiva em G5, ganhos em G6; sem NIF agrupa em 000000000' => function () {
        same(7, Dpr::groupOf('B.3', '123456789'));
        same(7, Dpr::groupOf('C.3', '223456789'));
        same(2, Dpr::groupOf('B.5', 'PT123'));
        same(4, Dpr::groupOf('D.1', '123456789'));
        same(5, Dpr::groupOf('D.1', '223456789'));
        same(6, Dpr::groupOf('E.2', '123456789'));
        [$db] = dprAnexosSetup();
        $f = (int) Ledger::saveThirdParty($db, ['name' => 'Táxis vários', 'kind' => 'F', 'dpr_type' => 'B.3'])['id'];
        Purchases::save($db, ['type' => 'FP', 'date' => '2025-05-03', 'third_party' => $f, 'supplier_doc' => 'Recibos', 'payment_method' => 'NU', 'register' => true,
            'lines' => [['description' => 'Táxis', 'price' => '5 000', 'vat_code' => 'ISE', 'withholding' => '4', 'account' => '6261']]]);
        $p = Dpr::preview($db, 2025, 5, '2025-06-05');
        $l = $p['suppliers']['lines'][0];
        same(['000000000', '4', 200, 7], [$l['nif'], $l['tx_ret'], $l['ir_teu'], $l['grupo']]);
        same(['', 'Recibos'], [$l['serie'], $l['num_doc']], 'sem algarismos: o texto todo é o número');
        same(200, $p['groups'][7]);
        same([], Dpr::validate(Dpr::xmlThird('dpr_for', $p, $p['suppliers'], 1, '2025-06-05')));
    },
    'anexo de clientes: recibo com retenção do cliente, tipologia da empresa (ou B.3 no REMPE), não entra no total a pagar' => function () {
        [$db, $cli] = dprAnexosSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'issue' => true,
            'lines' => [['description' => 'Consultoria', 'qty' => '1', 'price' => '10 000', 'vat_code' => 'NOR', 'withholding' => '20']]]);
        Sales::pay($db, (int) $ft['id'], ['date' => '2025-06-12', 'payment_method' => 'TB']);
        $p = Dpr::preview($db, 2025, 6, '2025-07-05');
        same(1, count($p['customers']['lines']));
        $l = $p['customers']['lines'][0];
        same(['FT', (string) $ft['series'], (string) $ft['number'], '2025-06-12', 10000, '20', 2000], [$l['tp_doc'], $l['serie'], $l['num_doc'], $l['dt_recibo'], $l['vl_recibo'], $l['tx_ret'], $l['ir_teu']]);
        same(null, $l['tipologia'], 'empresa sem tipologia por omissão');
        check((bool) array_filter($p['errors'], fn($e) => str_contains($e, 'Falta a tipologia')), 'pede a tipologia');
        Dpr::classify($db, ['kind' => 'clientes', 'dpr_type' => 'B.2']);
        $p = Dpr::preview($db, 2025, 6, '2025-07-05');
        same(['B.2', 'empresa'], [$p['customers']['lines'][0]['tipologia'], $p['customers']['lines'][0]['tipologia_de']]);
        same(0, $p['total'], 'as retenções sofridas não se pagam');
        same(2000, $p['customers']['totals']['ir_teu']);
        $e = Dpr::export($db, 2025, 6, [], '2025-07-05');
        $d = $db->one('SELECT * FROM dpr_declarations WHERE id = ?', [$e['id']]);
        check(str_contains($d['xml_mod'], 'sal="0" cli="1" for="0"') && str_contains($d['xml_mod'], '<tp>0</tp>'), 'folha de rosto só com clientes');
        same([], Dpr::validate($d['xml_cli']));
        same(2000, (int) $d['cli_total']);
        same(['dpr_cli.xml', 'dpr_mod.xml'], dprZip($db, (int) $e['id']));
        // o documento pode ter a sua: fica só nele
        Dpr::classify($db, ['kind' => 'venda', 'id' => $ft['id'], 'dpr_type' => 'B.6']);
        same('B.6', Dpr::preview($db, 2025, 6, '2025-07-05')['customers']['lines'][0]['tipologia']);
    },
    'salários e fornecedores no mesmo mês: três ficheiros, tp = G1 + G2; substituição reenvia tudo' => function () {
        [$db] = dprAnexosSetup();
        FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16', 'irps_table' => json_encode(FiscalParams::published()['irps_table']), 'min_wage_cents' => '17 000']);
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'base' => '100 000']);
        Payroll::post($db, (int) Payroll::create($db, 2025, 7)['id']);
        $f = dprFornecedor($db, 'Contabilista Independente', '145678901', 'B.1');
        Purchases::save($db, ['type' => 'FP', 'date' => '2025-07-15', 'third_party' => $f, 'supplier_doc' => 'FR 7', 'payment_method' => 'TB', 'register' => true,
            'lines' => [['description' => 'Avença de julho', 'price' => '15 000', 'vat_code' => 'ISE', 'withholding' => '20', 'account' => '622']]]);
        $p = Dpr::preview($db, 2025, 7, '2025-08-05');
        same([], $p['errors']);
        check($p['g1'] > 0, 'G1 dos salários');
        same(3000, $p['groups'][2]);
        same($p['g1'] + 3000, $p['total']);
        $e = Dpr::export($db, 2025, 7, [], '2025-08-05');
        same(['dpr_for.xml', 'dpr_mod.xml', 'dpr_sal.xml'], dprZip($db, (int) $e['id']));
        $p = Dpr::preview($db, 2025, 7, '2025-08-06');
        same(4, $p['suggested_dec']);
        $e2 = Dpr::export($db, 2025, 7, ['dec' => 4], '2025-08-06');
        same(['dpr_for.xml', 'dpr_mod.xml', 'dpr_sal.xml'], dprZip($db, (int) $e2['id']), 'a substituição leva a folha de rosto e todos os anexos');
    },
    'mês sem salários nem retenções: nada a entregar; com trabalhadores ativos pede o processamento' => function () {
        [$db] = dprAnexosSetup();
        $p = Dpr::preview($db, 2025, 8, '2025-09-05');
        check((bool) array_filter($p['errors'], fn($e) => str_contains($e, 'não há DPR a entregar')), 'nada a declarar');
        Payroll::saveEmployee($db, ['name' => 'Rui', 'nif' => '123456780', 'base' => '40 000', 'start_date' => '2025-01-01']);
        $p = Dpr::preview($db, 2025, 8, '2025-09-05');
        check((bool) array_filter($p['errors'], fn($e) => str_contains($e, 'crie-o e lance-o')), 'falta o processamento');
    },
    'obrigações do dia 15 e calendário: DPR por exportar, em atraso e exportada; meses antes da atualização não são cobrados' => function () {
        [$db] = dprAnexosSetup();
        FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16', 'irps_table' => json_encode(FiscalParams::published()['irps_table']), 'min_wage_cents' => '17 000']);
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'base' => '100 000', 'start_date' => '2025-01-01']);
        $r = Payroll::post($db, (int) Payroll::create($db, 2025, 9)['id']);
        same('dpr', $r['obligations']['dpr']['kind']);
        same('2025-10-15', $r['obligations']['dpr']['due']);
        same(null, $r['obligations']['dpr']['amount']);
        same(['por_exportar', null], array_values(array_intersect_key(Dpr::monthStatus($db, 2025, 9, '2025-10-10'), ['status' => 1, 'exported_at' => 1])));
        same('atraso', Dpr::monthStatus($db, 2025, 9, '2025-10-16')['status']);
        // retenção a fornecedor em agosto (sem salários): também é DPR a entregar
        $f = dprFornecedor($db, 'Dr. Jorge', '123456782', 'B.1');
        Purchases::save($db, ['type' => 'FP', 'date' => '2025-08-20', 'third_party' => $f, 'supplier_doc' => 'FR 1', 'payment_method' => 'TB', 'register' => true,
            'lines' => [['description' => 'Parecer', 'price' => '5 000', 'vat_code' => 'ISE', 'withholding' => '20', 'account' => '622']]]);
        same(true, Dpr::hasContent($db, 2025, 8));
        same(false, Dpr::hasContent($db, 2025, 7));
        $items = fn(string $today) => array_column(array_filter(Calendar::upcoming($db, 45, $today, true)['items'], fn($o) => $o['kind'] === 'dpr'), null, 'period');
        $cal = $items('2025-10-10');
        same(['08/2025', '09/2025'], array_keys($cal) === ['08/2025', '09/2025'] ? array_keys($cal) : array_reverse(array_keys($cal)));
        same(['atraso', '2025-09-15'], [$cal['08/2025']['status'], $cal['08/2025']['due']]);
        same(['proximo', 'pessoal/dpr?ano=2025&mes=9'], [$cal['09/2025']['status'], $cal['09/2025']['link']]);
        same([], array_filter(Calendar::upcoming($db, 45, '2025-10-10', false)['items'], fn($o) => $o['kind'] === 'dpr'), 'sem acesso ao Pessoal não aparece');
        Dpr::export($db, 2025, 9, [], '2025-10-10');
        $cal = $items('2025-10-10');
        same(['08/2025'], array_keys($cal), 'exportada: sai do calendário');
        $o = Payroll::get($db, (int) $r['id'])['obligations']['dpr'];
        same(['exportada', true], [$o['status'], $o['late']], 'exportada hoje: depois do prazo de 15/10/2025');
        check(str_starts_with((string) $o['exported_at'], date('Y-m-d')), 'data da exportação');
        // meses anteriores à atualização (migração v26) não são cobrados
        $db->setMeta('dpr_calendar_since', '2025-09');
        same([], $items('2025-10-10'));
        // o mês corrente só entra com o processamento lançado
        $db->setMeta('dpr_calendar_since', null);
        Payroll::post($db, (int) Payroll::create($db, 2025, 10)['id']);
        check(isset($items('2025-10-28')['10/2025']), 'outubro lançado: DPR de outubro até 15/11');
    },
    'utilitários: série e número do documento do fornecedor; repartição da retenção sem perder escudos' => function () {
        same(['FT', 'A', '123'], Dpr::splitDocNumber('FT A/123'));
        same(['FR', '2025', '9'], Dpr::splitDocNumber('FRE 2025/9'));
        same([null, '2025', '45'], Dpr::splitDocNumber('2025/45'));
        same([null, 'R', '1'], Dpr::splitDocNumber('R1'));
        same(['ND', '', '77'], Dpr::splitDocNumber('ND 77'));
        same([null, 'FTX', '1'], Dpr::splitDocNumber('FTX1'), '"FTX" não é o tipo FT');
        same([null, '', ''], Dpr::splitDocNumber(''));
        same([34, 33, 33], Dpr::distribute(100, [1, 1, 1]));
        same([100, 0], Dpr::distribute(100, [0, 0]), 'sem pesos: tudo na primeira');
        same(1001, array_sum(Dpr::distribute(1001, [3, 7, 11])));
        same([], Dpr::distribute(5, []));
    },
    'XSD dos anexos: NC subtrai nos totais; C.6 da matriz da FAQ aceite' => function () {
        $x = '<dpr_for><header ano="2025" periodo="01" cd_af="223" nif="123456789" dec="1" dt_emissao="2025-02-15"/><linhas>'
            . '<linha origem="CV" nif="123456789" designacao="A" tp_doc="FT" serie="A" num_doc="1" dt_recibo="2025-01-20" vl_recibo="10000" tipologia="C.6" tx_ret="20" ir_teu="2000" tp_oper="N"/>'
            . '<linha origem="CV" nif="123456789" designacao="A" tp_doc="NC" serie="A" num_doc="2" dt_recibo="2025-01-25" vl_recibo="1000" tipologia="C.6" tx_ret="20" ir_teu="200" tp_oper="N"/>'
            . '</linhas><totais vl_recibo="9000" ir_teu="1800"/></dpr_for>';
        same([], Dpr::validate($x));
        check((bool) Dpr::validate(str_replace('ir_teu="1800"', 'ir_teu="2200"', $x)), 'NC somada em vez de subtraída');
        check((bool) Dpr::validate(str_replace('tipologia="C.6"', 'tipologia="C.7"', $x)), 'C.7 não existe');
    },
];
