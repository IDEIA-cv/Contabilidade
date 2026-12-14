<?php
/**
 * v0.27.1: duas empresas de regimes diferentes na mesma instalação, usadas em alternância no mesmo processo (como o
 * servidor com vários utilizadores, ou o contabilista que troca de empresa): A no REMPE e B em contabilidade organizada.
 * Confere que nada de uma passa para a outra (numeração, lançamentos, IVA/TEU, INPS, prazos, parâmetros, pesquisa,
 * SAF-T, DPR, mudança de regime). Os mesmos cenários no browser: tests/e2e/empresas-juntas.mjs (docs/29-empresas-juntas.md).
 */
use Ideia\Auth;
use Ideia\Calendar;
use Ideia\Companies;
use Ideia\Db;
use Ideia\Dpr;
use Ideia\Integrity;
use Ideia\FiscalParams;
use Ideia\Ledger;
use Ideia\Onboarding;
use Ideia\Payroll;
use Ideia\Purchases;
use Ideia\Regime;
use Ideia\Saft\Exporter;
use Ideia\Sales;
use Ideia\Search;
use Ideia\Teu;
use Ideia\Vat;

/** As duas empresas da mesma instalação, com um cliente e um fornecedor cada (o fornecedor é o mesmo NIF nas duas). */
function juntasSetup(): array
{
    Auth::actAs(null);
    $mk = static function (string $name, string $nif, string $regime): array {
        $c = Companies::create(['name' => $name . ' ' . uniqid(), 'nif' => $nif, 'year' => 2026, 'regime' => $regime, 'rempe_category' => $regime === 'rempe' ? 'micro' : null]);
        $db = Companies::open($c['id']);
        foreach (FiscalParams::pendingRules($db) as $r) {
            FiscalParams::decideRule($db, (string) $r['id'], true);
        }
        $p = FiscalParams::published();
        FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16', 'irps_table' => json_encode($p['irps_table']), 'min_wage_cents' => '17 000']);
        $cli = Ledger::saveThirdParty($db, ['name' => "Cliente de {$name}", 'nif' => '123456789', 'kind' => 'C']);
        $sup = Ledger::saveThirdParty($db, ['name' => 'Fornecedor comum', 'nif' => '254000111', 'kind' => 'F']);
        return [$c['id'], $db, (int) $cli['id'], (int) $sup['id']];
    };
    return [$mk('Loja Morabeza', '200000011', 'rempe'), $mk('Atlântico Comércio', '200000022', 'contabilidade_organizada')];
}

return [
    'C-U1 vendas alternadas: cada empresa com o seu código de IVA, a sua numeração e os seus lançamentos' => function () {
        [[$a, $dbA, $cliA], [$b, $dbB, $cliB]] = juntasSetup();
        $line = [['description' => 'Serviço', 'qty' => '1', 'price' => '10 000,00']];
        $docs = [];
        foreach ([[$dbA, $cliA], [$dbB, $cliB], [$dbA, $cliA], [$dbB, $cliB]] as $i => [$db, $cli]) {
            $docs[] = Sales::save($db, ['type' => 'FT', 'date' => '2026-03-0' . ($i + 1), 'third_party' => $cli, 'issue' => true, 'lines' => $line]);
        }
        same('TEU', $docs[0]['lines'][0]['vat_code'], 'A propõe TEU');
        same('20', $docs[0]['lines'][0]['exemption']);
        same(1000000, (int) $docs[0]['total_cents'], 'A sem IVA');
        same('NOR', $docs[1]['lines'][0]['vat_code'], 'B propõe a taxa normal');
        same(1150000, (int) $docs[1]['total_cents'], 'B com IVA 15%');
        same(Regime::defaultSaleCode($dbA, '2026-03-01'), 'TEU');
        same(Regime::defaultSaleCode($dbB, '2026-03-01'), 'NOR');
        // numeração independente: a 2.ª fatura de cada empresa é a n.º 2 da sua série
        check(str_ends_with((string) $docs[2]['doc_no'], '/2') && str_ends_with((string) $docs[3]['doc_no'], '/2'), 'numeração própria: ' . $docs[2]['doc_no'] . ' / ' . $docs[3]['doc_no']);
        same(2, (int) $dbA->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'emitido'"));
        same(2, (int) $dbB->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'emitido'"));
        same(0, (int) $dbA->value("SELECT COUNT(*) FROM entry_lines WHERE account LIKE '243%'"), 'A sem IVA no razão');
        same(300000, (int) $dbB->value("SELECT COALESCE(SUM(credit_cents),0) FROM entry_lines WHERE account LIKE '2433%'"), 'B com 2 × 1 500 de IVA liquidado');
        // IVA com taxa na empresa A é recusado, mesmo logo a seguir a uma venda com IVA na B
        $draft = Sales::save($dbA, ['type' => 'FT', 'date' => '2026-03-05', 'third_party' => $cliA, 'lines' => [['description' => 'X', 'qty' => '1', 'price' => '100', 'vat_code' => 'NOR']]]);
        throws(fn() => Sales::issue($dbA, (int) $draft['id']), 'REMPE');
        // e o motivo 20 na empresa B também
        $d2 = Sales::save($dbB, ['type' => 'FT', 'date' => '2026-03-05', 'third_party' => $cliB, 'lines' => [['description' => 'X', 'qty' => '1', 'price' => '100', 'vat_code' => 'ISE', 'exemption' => '20']]]);
        throws(fn() => Sales::issue($dbB, (int) $d2['id']), '20');
    },

    'C-U2 a mesma compra (mesmo fornecedor) nas duas: A leva o IVA ao gasto, B deduz' => function () {
        [[$a, $dbA, , $supA], [$b, $dbB, , $supB]] = juntasSetup();
        $buy = static fn(Db $db, int $sup) => Purchases::save($db, ['type' => 'FC', 'date' => '2026-04-02', 'third_party' => $sup, 'supplier_doc' => 'FT X/9', 'register' => true,
            'lines' => [['description' => 'Mercadoria', 'qty' => '10', 'price' => '1 000,00', 'account' => '311']]]);
        $fa = $buy($dbA, $supA);
        $fb = $buy($dbB, $supB);
        same(1150000, (int) $fa['total_cents']);
        same(1150000, (int) $fb['total_cents']);
        same(0, (int) $dbA->value("SELECT COUNT(*) FROM entry_lines WHERE entry_id = ? AND account LIKE '2432%'", [$fa['entry_id']]), 'A: nada em IVA dedutível');
        same(150000, (int) $dbB->value("SELECT debit_cents FROM entry_lines WHERE entry_id = ? AND account LIKE '2432%'", [$fb['entry_id']]), 'B: 1 500 dedutível');
        same(0, Vat::settlement($dbA, 2026, 4, 4)['dedutivel']);
        same(150000, Vat::settlement($dbB, 2026, 4, 4)['dedutivel']);
    },

    'C-U3 Pessoal: INPS da entidade 0 em A e 16% em B; DPR com o NIF de cada uma' => function () {
        [[$a, $dbA], [$b, $dbB]] = juntasSetup();
        $sa = Payroll::simulate($dbA, ['base' => '50 000,00', 'date' => '2026-06-30']);
        $sb = Payroll::simulate($dbB, ['base' => '50 000,00', 'date' => '2026-06-30']);
        same(0, (int) $sa['inps_employer_bp']);
        same(1600, (int) $sb['inps_employer_bp']);
        same($sa['inps_employee_cents'], $sb['inps_employee_cents'], 'parte do trabalhador igual');
        same($sa['irps_cents'], $sb['irps_cents'], 'IRPS igual');
        same('200000011', Dpr::preview($dbA, 2026, 1)['company']['nif']);
        same('200000022', Dpr::preview($dbB, 2026, 1)['company']['nif']);
    },

    'C-U4 prazos e parâmetros: TEU só em A, IVA só em B' => function () {
        [[$a, $dbA, $cliA], [$b, $dbB, $cliB]] = juntasSetup();
        $line = [['description' => 'Serviço', 'qty' => '1', 'price' => '1 000,00']];
        Sales::save($dbA, ['type' => 'FT', 'date' => '2026-02-01', 'third_party' => $cliA, 'issue' => true, 'lines' => $line]);
        Sales::save($dbB, ['type' => 'FT', 'date' => '2026-02-01', 'third_party' => $cliB, 'issue' => true, 'lines' => $line]);
        $kinds = static fn(Db $db) => array_unique(array_column(Calendar::upcoming($db, 366, null, false)['items'], 'kind'));
        $ka = $kinds($dbA);
        $kb = $kinds($dbB);
        check(!in_array('iva', $ka, true), 'A (REMPE) sem prazos de IVA: ' . implode(',', $ka));
        check(!array_filter($kb, static fn($k) => str_starts_with($k, 'teu')), 'B sem prazos do TEU: ' . implode(',', $kb));
        $teuKeys = static fn(Db $db) => array_filter(array_column(FiscalParams::rules($db), 'key'), static fn($k) => str_starts_with((string) $k, 'teu_'));
        check((bool) $teuKeys($dbA), 'A vê as regras do TEU');
        check(!$teuKeys($dbB), 'B não vê as regras do TEU');
        check(FiscalParams::everRempe($dbA) && !FiscalParams::everRempe($dbB));
    },

    'C-U5 TEU na empresa em contabilidade organizada: lançar, declarar e gravar a ficha são recusados' => function () {
        [[$a, $dbA], [$b, $dbB]] = juntasSetup();
        throws(fn() => Teu::post($dbB, 2026, 1), 'não estava no REMPE');
        throws(fn() => Teu::declare($dbB, 2025, '2026-01-10'), 'não esteve no REMPE');
        throws(fn() => Teu::saveFicha($dbB, ['certificate' => '1/ST/2026']), 'não está nem esteve no REMPE');
        same(null, $dbB->meta('teu_declarations'));
        // na A continua tudo possível
        $f = Teu::saveFicha($dbA, ['certificate' => '1/ST/2026']);
        same('1/ST/2026', $f['ficha']['certificate'] ?? Teu::ficha($dbA)['certificate']);
        Teu::declare($dbA, 2026, '2027-01-10');
        Teu::declare($dbA, 2026, null); // desfazer
    },

    'C-U6 pesquisa, SAF-T e mudança de regime não passam de uma empresa para a outra' => function () {
        [[$a, $dbA, $cliA], [$b, $dbB, $cliB]] = juntasSetup();
        $line = [['description' => 'Serviço', 'qty' => '1', 'price' => '1 000,00']];
        Sales::save($dbA, ['type' => 'FT', 'date' => '2026-02-01', 'third_party' => $cliA, 'issue' => true, 'lines' => $line]);
        Sales::save($dbB, ['type' => 'FT', 'date' => '2026-02-01', 'third_party' => $cliB, 'issue' => true, 'lines' => $line]);
        $hits = static fn(array $r) => json_encode($r, JSON_UNESCAPED_UNICODE);
        check(!str_contains($hits(Search::run($dbB, 'Morabeza')), 'Cliente de Loja Morabeza'), 'pesquisa em B não encontra o cliente de A');
        check(str_contains($hits(Search::run($dbA, 'Morabeza')), 'Cliente de Loja Morabeza'), 'pesquisa em A encontra-o');
        $xa = Exporter::export($dbA, 2026, 'C');
        $xb = Exporter::export($dbB, 2026, 'C');
        check(str_contains($xa, '200000011') && !str_contains($xa, '200000022'), 'SAF-T de A só com o NIF de A');
        check(str_contains($xb, '200000022') && !str_contains($xb, '200000011'), 'SAF-T de B só com o NIF de B');
        check(str_contains($xa, '<TaxCode>TEU</TaxCode>'), 'SAF-T de A com o código TEU na tabela de impostos');
        check(!str_contains($xb, '<TaxCode>TEU</TaxCode>'), 'SAF-T de B sem o código TEU');
        // A sai do REMPE; B não muda
        $hb = Regime::history($dbB);
        Regime::change($dbA, ['regime' => 'contabilidade_organizada', 'from' => '2026-07-01']);
        same('contabilidade_organizada', Regime::at($dbA, '2026-07-01'));
        same($hb, Regime::history($dbB), 'histórico de B igual');
        same('NOR', Regime::defaultSaleCode($dbA, '2026-07-02'));
        same('TEU', Regime::defaultSaleCode($dbA, '2026-06-30'), 'antes da saída continua TEU');
        check(FiscalParams::everRempe($dbA), 'A continua a ver o TEU (esteve no REMPE)');
    },

    'C-U7 integridade: a empresa A bloqueada (dados mexidos fora do programa) não bloqueia a B' => function () {
        [[$a, $dbA, $cliA], [$b, $dbB, $cliB]] = juntasSetup();
        $line = [['description' => 'Serviço', 'qty' => '1', 'price' => '1 000,00']];
        $ft = Sales::save($dbA, ['type' => 'FT', 'date' => '2026-02-01', 'third_party' => $cliA, 'issue' => true, 'lines' => $line]);
        Sales::save($dbB, ['type' => 'FT', 'date' => '2026-02-01', 'third_party' => $cliB, 'issue' => true, 'lines' => $line]);
        outsideEdit($dbA, 'UPDATE sales_doc_lines SET description = ? WHERE doc_id = ?', ['Outra coisa', $ft['id']]);
        check(!Integrity::check($dbA)['ok'] && Integrity::locked($dbA), 'A bloqueada');
        check(Integrity::check($dbB)['ok'] && !Integrity::locked($dbB), 'B continua livre');
        throws(fn() => Integrity::guard('sales.save', $dbA, 'POST'), 'Empresa bloqueada');
        Integrity::guard('sales.save', $dbB, 'POST'); // não lança
        $ok = Sales::save($dbB, ['type' => 'FT', 'date' => '2026-02-02', 'third_party' => $cliB, 'issue' => true, 'lines' => $line]);
        same('emitido', $ok['status']);
    },

    'C-U8 DPR de uma empresa no REMPE: IRPS e INPS do trabalhador, XML válido e aviso sobre a micro' => function () {
        [[$a, $dbA], [$b, $dbB]] = juntasSetup();
        foreach ([$dbA, $dbB] as $db) {
            $db->setMeta('company_tax_office', '223');
            Payroll::saveEmployee($db, ['name' => 'Sónia Duarte', 'nif' => '123456789', 'inps_number' => '1001', 'base' => '60 000']);
            $r = Payroll::create($db, 2026, 3);
            Payroll::post($db, (int) $r['id']);
        }
        $pa = Dpr::preview($dbA, 2026, 3, '2026-04-10');
        $pb = Dpr::preview($dbB, 2026, 3, '2026-04-10');
        same([], $pa['errors']);
        same($pb['lines'][0]['ir_teu'], $pa['lines'][0]['ir_teu'], 'IRPS igual nas duas');
        same($pb['lines'][0]['inps'], $pa['lines'][0]['inps'], 'INPS do trabalhador igual (8,5%)');
        same(5100, $pa['lines'][0]['inps']);
        check((bool) array_filter($pa['warnings'], fn($w) => str_contains($w, 'REMPE (micro)')), 'aviso da micro no REMPE');
        check(!array_filter($pb['warnings'], fn($w) => str_contains($w, 'REMPE')), 'sem aviso em B');
        same(0, (int) $dbA->value("SELECT COALESCE(SUM(inps_employer_cents),0) FROM payroll_lines"), 'A sem INPS da entidade');
        check((int) $dbB->value("SELECT COALESCE(SUM(inps_employer_cents),0) FROM payroll_lines") > 0, 'B com INPS da entidade');
        $x = Dpr::export($dbA, 2026, 3, [], '2026-04-10');
        same(true, $x['validated'], 'DPR de A válida pelo XSD');
        // pequena empresa: aviso sem a parte da micro
        Regime::change($dbA, ['regime' => 'rempe', 'from' => '2026-04-01', 'category' => 'pequena', 'confirm' => true]);
        $r = Payroll::create($dbA, 2026, 4);
        Payroll::post($dbA, (int) $r['id']);
        $w = implode(' ', Dpr::preview($dbA, 2026, 4, '2026-05-10')['warnings']);
        check(str_contains($w, 'INPS da entidade está incluído no TEU') && !str_contains($w, 'micro'), $w);
    },

    'C-U9 mudança de regime a meio do trimestre (16/05): IVA, TEU, salários e DPR de cada parte' => function () {
        [, [$b, $dbB, $cliB, $supB]] = juntasSetup();
        $dbB->setMeta('company_tax_office', '223');
        $line = static fn(string $vat = '') => [array_filter(['description' => 'Serviço', 'qty' => '1', 'price' => '10 000,00', 'vat_code' => $vat])];
        Sales::save($dbB, ['type' => 'FT', 'date' => '2026-05-10', 'third_party' => $cliB, 'issue' => true, 'lines' => $line()]);
        Purchases::save($dbB, ['type' => 'FC', 'date' => '2026-05-12', 'third_party' => $supB, 'supplier_doc' => 'FT 1', 'register' => true,
            'lines' => [['description' => 'Mercadoria', 'qty' => '1', 'price' => '2 000,00', 'account' => '311']]]);
        Regime::change($dbB, ['regime' => 'rempe', 'from' => '2026-05-16', 'category' => 'pequena', 'confirm' => true]);
        // depois de 16/05: IVA recusado, TEU por omissão
        $d = Sales::save($dbB, ['type' => 'FT', 'date' => '2026-05-20', 'third_party' => $cliB, 'lines' => $line('NOR')]);
        throws(fn() => Sales::issue($dbB, (int) $d['id']), 'REMPE');
        $teuDoc = Sales::save($dbB, ['type' => 'FT', 'date' => '2026-05-20', 'third_party' => $cliB, 'issue' => true, 'lines' => $line()]);
        same('TEU', $teuDoc['lines'][0]['vat_code']);
        // compra depois de 16/05: IVA para o gasto
        $fc = Purchases::save($dbB, ['type' => 'FC', 'date' => '2026-05-25', 'third_party' => $supB, 'supplier_doc' => 'FT 2', 'register' => true,
            'lines' => [['description' => 'Mercadoria', 'qty' => '1', 'price' => '2 000,00', 'account' => '311']]]);
        same(0, (int) $dbB->value("SELECT COUNT(*) FROM entry_lines WHERE entry_id = ? AND account LIKE '2432%'", [$fc['entry_id']]));
        // IVA de maio: só a parte antes do REMPE (1 500 liquidado, 300 dedutível)
        $v = Vat::settlement($dbB, 2026, 5, 5);
        same(150000, $v['liquidado']);
        same(30000, $v['dedutivel']);
        // TEU do 2.º trimestre: só as vendas a partir de 16/05
        $q = Teu::quarter($dbB, 2026, 2);
        check($q['rempe'], 'trimestre com dias no REMPE');
        same(1000000, (int) $q['turnover'], 'só a fatura de 20/05');
        // prazos: IVA de maio (ainda tem dias fora do REMPE) e TEU do trimestre
        same('contabilidade_organizada', Regime::at($dbB, '2026-05-15'));
        // salários de maio: a taxa da entidade é a do último dia do mês (REMPE: 0); abril continua com 16%
        Payroll::saveEmployee($dbB, ['name' => 'Pedro Lima', 'nif' => '123456789', 'inps_number' => '1', 'base' => '50 000']);
        $apr = Payroll::create($dbB, 2026, 4);
        $may = Payroll::create($dbB, 2026, 5);
        same(1600, (int) $apr['inps_employer_bp']);
        same(0, (int) $may['inps_employer_bp']);
        Payroll::post($dbB, (int) $may['id']);
        $p = Dpr::preview($dbB, 2026, 5, '2026-06-10');
        same([], $p['errors']);
        same(4250, $p['lines'][0]['inps'], 'DPR de maio com o INPS do trabalhador');
    },

    'C-U10 assistente de arranque: parâmetros de cada regime (no REMPE o INPS da entidade não é obrigatório)' => function () {
        [[$a, $dbA], [$b, $dbB]] = juntasSetup();
        foreach ([$dbA, $dbB] as $db) {
            Onboarding::save($db, ['employees' => 'sim']);
        }
        $req = static fn(Db $db) => array_column(Onboarding::status($db)['fiscal'], 'required', 'key');
        $ra = $req($dbA);
        $rb = $req($dbB);
        check(isset($ra['teu_rate_bp']) && !isset($ra['irpc_rate_bp']), 'A: TEU e não IRPC');
        check(isset($rb['irpc_rate_bp']) && !isset($rb['teu_rate_bp']), 'B: IRPC e não TEU');
        same(false, $ra['inps_employer_bp'], 'A: INPS da entidade à mostra, não obrigatório');
        same(true, $rb['inps_employer_bp'], 'B: INPS da entidade obrigatório');
        same(true, $ra['inps_employee_bp']);
    },
];
