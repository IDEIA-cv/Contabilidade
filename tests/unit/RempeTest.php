<?php
/**
 * v0.17: REMPE (Lei n.º 70/VIII/2014), fase 1 "faturar certo": regime com data, faturas sem IVA com o motivo 20,
 * compras sem dedução de IVA, INPS da entidade incluído no TEU e sem avisos de IVA nem estimativa de IRPC.
 * Usa salesSetup()/efaturaSetup() (helpers) e payrollSetup() de PayrollTest.php (carregado antes, por ordem alfabética).
 */
use Ideia\Auth;
use Ideia\Calendar;
use Ideia\Closing;
use Ideia\Companies;
use Ideia\Efatura;
use Ideia\FiscalParams;
use Ideia\Ledger;
use Ideia\Payroll;
use Ideia\Purchases;
use Ideia\Regime;
use Ideia\Sales;
use Ideia\SalesPrint;
use Ideia\Stats;
use Ideia\Vat;

return [
    'empresa criada no REMPE: regime desde o início, código TEU e venda sem IVA com o motivo 20' => function () {
        Auth::actAs(null);
        $c = Companies::create(['name' => 'Mercearia REMPE ' . uniqid(), 'nif' => '200000002', 'year' => 2025, 'regime' => 'rempe', 'rempe_category' => 'micro']);
        $db = Companies::open($c['id']);
        same('rempe', Regime::at($db, '2025-03-01'));
        same('rempe', $db->meta('tax_regime'), 'compatibilidade: tax_regime com o regime de hoje');
        same('micro', Regime::entryAt($db)['category']);
        check((bool) $db->value("SELECT 1 FROM vat_codes WHERE code = 'TEU' AND rate_bp = 0 AND kind = 'isento'"), 'código TEU criado');
        $cli = Ledger::saveThirdParty($db, ['name' => 'Cliente Praia', 'nif' => '123456789', 'kind' => 'C']);
        $item = Sales::saveItem($db, ['name' => 'Arroz 5 kg', 'kind' => 'P', 'price' => '1 000,00']);
        // sem código indicado: TEU e motivo 20
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli['id'], 'issue' => true, 'lines' => [['item_id' => $item['id'], 'qty' => '2']]]);
        same('emitido', $ft['status']);
        same('TEU', $ft['lines'][0]['vat_code']);
        same('20', $ft['lines'][0]['exemption']);
        same(200000, (int) $ft['total_cents'], 'total sem IVA');
        same(0, (int) $db->value("SELECT COUNT(*) FROM entry_lines WHERE entry_id = ? AND account LIKE '243%'", [$ft['entry_id']]), 'sem IVA no lançamento');
        check(str_contains(SalesPrint::html($db, (int) $ft['id']), 'Tributo Especial Unificado'), 'a impressão diz "Tributo Especial Unificado" (art. 28.º, n.º 3)');
    },

    'REMPE: venda com IVA ou com outro motivo de isenção é recusada; com TEU o XML da e-Fatura é válido' => function () {
        Auth::actAs(null);
        [$db, $cli, $prod, $serv] = efaturaSetup();
        Regime::change($db, ['regime' => 'rempe', 'from' => '2025-04-01', 'category' => 'pequena', 'confirm' => true]);
        // antes da mudança continua a faturar com IVA
        $old = Sales::save($db, ['type' => 'FT', 'date' => '2025-03-20', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        same(1500, (int) $old['lines'][0]['vat_rate_bp']);
        // depois: o artigo tem NOR (15%) e é recusado
        $draft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-05', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        throws(fn() => Sales::issue($db, (int) $draft['id']), 'Empresa no REMPE');
        // isento com outro motivo (art. 9.º): também recusado
        $d2 = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-05', 'third_party' => $cli, 'lines' => [['item_id' => $serv['id'], 'qty' => '1']]]);
        throws(fn() => Sales::issue($db, (int) $d2['id']), 'motivo 20');
        // com TEU: emite e o XML cumpre o XSD (TaxTypeCode NA, motivo 20)
        $ok = Sales::save($db, ['id' => $draft['id'], 'type' => 'FT', 'date' => '2025-04-05', 'third_party' => $cli, 'issue' => true,
            'lines' => [['item_id' => $prod['id'], 'qty' => '1', 'vat_code' => 'TEU']]]);
        same('emitido', $ok['status']);
        $xml = assertValid($db, (int) $ok['id'], 'fatura REMPE');
        check(str_contains($xml, '<TaxExemptionReasonCode>20</TaxExemptionReasonCode>'), 'motivo 20 no XML');
        // documento com IVA emitido numa data REMPE (ex.: antes desta versão) não segue para a e-Fatura
        $saved = $db->meta('regime_history');
        $db->setMeta('regime_history', json_encode([['from' => '0000-01-01', 'regime' => 'rempe', 'category' => null, 'by' => null, 'at' => null]]));
        throws(fn() => Efatura::buildXml($db, (int) $old['id']), 'Empresa no REMPE');
        $db->setMeta('regime_history', $saved);
        // exportação (motivo 4) aceite
        $exp = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-06', 'third_party' => $cli, 'issue' => true,
            'lines' => [['description' => 'Venda para o estrangeiro', 'price' => '100', 'vat_code' => 'ISE', 'exemption' => '4']]]);
        same('emitido', $exp['status']);
        // orçamentos não são verificados
        $or = Sales::save($db, ['type' => 'OR', 'date' => '2025-04-06', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        same('emitido', $or['status']);
        // nota de crédito de uma fatura anterior ao REMPE (com IVA) continua possível
        $nc = Sales::save($db, ['type' => 'NC', 'date' => '2025-04-07', 'origin_id' => $old['id'], 'issue_reason' => '2', 'issue' => true,
            'lines' => [['item_id' => $prod['id'], 'qty' => '1', 'vat_code' => 'NOR']]]);
        same('emitido', $nc['status']);
    },

    'mudança de regime: datas, conflitos com documentos emitidos e desfazer' => function () {
        Auth::actAs(null);
        [$db, $cli, $prod] = salesSetup();
        Sales::save($db, ['type' => 'FT', 'date' => '2025-05-10', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        throws(fn() => Regime::change($db, ['regime' => 'rempe', 'from' => '2025-05-01']), 'com IVA emitidos');
        throws(fn() => Regime::change($db, ['regime' => 'contabilidade_organizada', 'from' => '2025-06-01']), 'já está');
        throws(fn() => Regime::change($db, ['regime' => 'rempe', 'from' => '']), 'Indique a data');
        throws(fn() => Regime::change($db, ['regime' => 'xpto', 'from' => '2025-06-01']), 'Escolha o regime');
        $info = Regime::change($db, ['regime' => 'rempe', 'from' => '2025-06-01', 'category' => 'micro']);
        same('rempe', $db->meta('tax_regime'), 'tax_regime acompanha o regime de hoje');
        same(2, count($info['history']));
        same('contabilidade_organizada', Regime::at($db, '2025-05-31'));
        same('rempe', Regime::at($db, '2025-06-01'));
        check(Regime::rempeBetween($db, '2025-01-01', '2025-12-31'));
        check(!Regime::rempeBetween($db, '2025-01-01', '2025-05-31'));
        throws(fn() => Regime::change($db, ['regime' => 'contabilidade_organizada', 'from' => '2025-05-15']), 'tem de ser depois');
        // fatura REMPE emitida em julho impede sair do REMPE em julho
        Sales::save($db, ['type' => 'FT', 'date' => '2025-07-01', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1', 'vat_code' => 'TEU']]]);
        throws(fn() => Regime::change($db, ['regime' => 'contabilidade_organizada', 'from' => '2025-07-01']), 'REMPE (Tributo Especial Unificado)');
        throws(fn() => Regime::undoLast($db), 'REMPE (Tributo Especial Unificado)');
        Regime::change($db, ['regime' => 'contabilidade_organizada', 'from' => '2025-08-01']);
        same('contabilidade_organizada', Regime::at($db, '2025-08-01'));
        Regime::undoLast($db);
        same('rempe', Regime::at($db, '2025-08-01'));
        same(2, (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'empresa.regime'"));
        same(1, (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'empresa.regime_desfeito'"));
    },

    'empresa antiga (antes da v0.17) com tax_regime = rempe: regime desde sempre' => function () {
        $db = demoCompany();
        $db->setMeta('regime_history', null);
        $db->setMeta('tax_regime', 'rempe');
        same('rempe', Regime::at($db, '2001-01-01'));
        $db->run("DELETE FROM vat_codes WHERE code = 'TEU'");
        same('NOR', Regime::defaultSaleCode($db, '2025-01-01'), 'sem código TEU não o propõe');
        Regime::ensureCodes($db);
        same('TEU', Regime::defaultSaleCode($db, '2025-01-01'));
        $db->setMeta('tax_regime', null);
        same('contabilidade_organizada', Regime::at($db), 'sem nada: contabilidade organizada');
    },

    'REMPE: IVA das compras vai para o gasto e não entra no apuramento' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        $sup = Ledger::saveThirdParty($db, ['name' => 'Fornecedor Mindelo', 'nif' => '254000111', 'kind' => 'F']);
        Regime::change($db, ['regime' => 'rempe', 'from' => '2025-05-01']);
        $fc = Purchases::save($db, ['type' => 'FC', 'date' => '2025-05-02', 'third_party' => $sup['id'], 'supplier_doc' => 'FT A/1', 'register' => true, 'lines' => [
            ['description' => 'Mercadoria', 'qty' => '10', 'price' => '1 000,00', 'account' => '311'],   // 10 000 + IVA 1 500
        ]]);
        same(1150000, (int) $fc['total_cents']);
        same(150000, (int) $db->value("SELECT debit_cents FROM entry_lines WHERE entry_id = ? AND account = '311' AND description = 'IVA não dedutível'", [$fc['entry_id']]), 'IVA de 1 500 no gasto');
        same(0, (int) $db->value("SELECT COUNT(*) FROM entry_lines WHERE entry_id = ? AND account LIKE '2432%'", [$fc['entry_id']]), 'nada em IVA dedutível');
        same(0, Vat::settlement($db, 2025, 5, 5)['dedutivel']);
        // antes do REMPE, a mesma compra deduz
        $fc0 = Purchases::save($db, ['type' => 'FC', 'date' => '2025-04-02', 'third_party' => $sup['id'], 'supplier_doc' => 'FT A/0', 'register' => true, 'lines' => [
            ['description' => 'Mercadoria', 'qty' => '10', 'price' => '1 000,00', 'account' => '311'],
        ]]);
        same(150000, (int) $db->value("SELECT debit_cents FROM entry_lines WHERE entry_id = ? AND account LIKE '2432%'", [$fc0['entry_id']]));
    },

    'REMPE: salários sem INPS da entidade; parte do trabalhador e IRPS iguais' => function () {
        Auth::actAs(null);
        $db = payrollSetup();
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'role' => 'Técnica', 'base' => '60 000']);
        $before = Payroll::create($db, 2025, 5);
        same(1600, (int) $before['inps_employer_bp']);
        Regime::change($db, ['regime' => 'rempe', 'from' => '2025-06-01']);
        $r = Payroll::create($db, 2025, 6);
        same(0, (int) $r['inps_employer_bp']);
        same(850, (int) $r['inps_employee_bp']);
        $l = $r['lines'][0];
        same(0, (int) $l['inps_employer_cents']);
        same(510000, (int) $l['inps_employee_cents'], '8,5% de 60 000');
        same((int) lineOf($before, 'Ana Lopes')['irps_cents'], (int) $l['irps_cents'], 'IRPS igual');
        $sim = Payroll::simulate($db, ['date' => '2025-07-01', 'base' => '60 000']);
        same(0, (int) $sim['inps_employer_cents']);
        // assistente: no REMPE não pede a taxa da entidade
        FiscalParams::setRule($db, 'inps_employer_bp', FiscalParams::ALWAYS, null);
        check(!in_array('inps_employer_bp', Payroll::setupStatus($db)['missing'], true), 'taxa da entidade não é pedida no REMPE');
        $p = Payroll::post($db, (int) $r['id']);
        check((bool) $p, 'lançamento sem INPS da entidade');
        same(0, (int) $db->value("SELECT COALESCE(SUM(debit_cents),0) FROM entry_lines l JOIN payroll_runs r ON r.entry_id = l.entry_id WHERE r.id = ? AND l.account LIKE '635%'", [$r['id']]));
    },

    'REMPE: sem aviso de apuramento de IVA, sem IRPC e sem indicador de IVA no Painel' => function () {
        Auth::actAs(null);
        $db = demoCompany(); // tem IVA em fevereiro de 2025
        same(1, count(array_filter(Calendar::upcoming($db, 45, '2025-06-10', false)['items'], fn($i) => $i['kind'] === 'iva')), 'em contabilidade organizada: aviso de IVA');
        Regime::change($db, ['regime' => 'rempe', 'from' => '2025-01-01']);
        same(0, count(array_filter(Calendar::upcoming($db, 45, '2025-06-10', false)['items'], fn($i) => $i['kind'] === 'iva')), 'no REMPE: sem aviso de IVA');
        $p = Closing::irpcPreview($db, 2025);
        check($p['rempe'], 'pré-visualização marca o REMPE');
        throws(fn() => Closing::irpcPost($db, 2025), 'REMPE');
        $keys = array_column(Stats::dashboard($db, 2025, 6)['kpis'], 'key');
        check(!in_array('iva', $keys, true), 'sem indicador de IVA');
    },

    'contabilidade organizada: nada muda (regressão)' => function () {
        Auth::actAs(null);
        [$db, $cli, $prod] = salesSetup();
        same('contabilidade_organizada', Regime::at($db));
        same('NOR', Regime::defaultSaleCode($db, '2025-04-02'));
        check(!$db->value("SELECT 1 FROM vat_codes WHERE code = 'TEU'"), 'sem código TEU');
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        same(1500, (int) $ft['lines'][0]['vat_rate_bp']);
        same([], Regime::saleProblems($db, $ft));
    },
];
