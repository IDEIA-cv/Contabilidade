<?php
/**
 * v0.14: regras fiscais com data de vigência (fiscal_rules), mudança de taxa de IVA a partir de uma data, pacotes de
 * regras publicados pela IDEIA (confirmar/ignorar) e migração v16 → v17.
 */
use Ideia\Closing;
use Ideia\Db;
use Ideia\FiscalParams;
use Ideia\Ledger;
use Ideia\Payroll;
use Ideia\Purchases;
use Ideia\Sales;
use Ideia\Vat;

return [
    'regras com data: a regra anterior acaba na véspera, correção na mesma data, apagar devolve o período à anterior' => function () {
        [$db] = salesSetup();
        FiscalParams::save($db, ['inps_employee_bp' => '8,5']);
        same(FiscalParams::ALWAYS, FiscalParams::ruleAt($db, 'inps_employee_bp', '1990-01-01')['valid_from'], 'sem data: desde sempre');
        FiscalParams::save($db, ['inps_employee_bp' => '9', 'valid_from' => '01/01/2026']);
        same(850, FiscalParams::rate($db, 'inps_employee_bp', '2025-12-31'), '31/12 ainda com a regra antiga');
        same(900, FiscalParams::rate($db, 'inps_employee_bp', '2026-01-01'), '01/01 já com a nova');
        same('2025-12-31', FiscalParams::ruleAt($db, 'inps_employee_bp', '2025-06-01')['valid_to']);
        // regra intercalada: a nova acaba na véspera da seguinte
        FiscalParams::save($db, ['inps_employee_bp' => '8,75', 'valid_from' => '2025-07-01']);
        same(850, FiscalParams::rate($db, 'inps_employee_bp', '2025-06-30'));
        same(875, FiscalParams::rate($db, 'inps_employee_bp', '2025-12-31'));
        same('2025-12-31', FiscalParams::ruleAt($db, 'inps_employee_bp', '2025-07-01')['valid_to']);
        same(900, FiscalParams::rate($db, 'inps_employee_bp', '2027-03-01'));
        // mesma data: corrige
        FiscalParams::save($db, ['inps_employee_bp' => '8,8', 'valid_from' => '2025-07-01']);
        same(880, FiscalParams::rate($db, 'inps_employee_bp', '2025-08-01'));
        same(3, count(array_filter(FiscalParams::rules($db), fn($r) => $r['key'] === 'inps_employee_bp')));
        // apagar a do meio: a anterior volta a cobrir até 31/12/2025
        $mid = FiscalParams::ruleAt($db, 'inps_employee_bp', '2025-08-01');
        FiscalParams::deleteRule($db, (int) $mid['id']);
        same(850, FiscalParams::rate($db, 'inps_employee_bp', '2025-08-01'));
        same('2025-12-31', FiscalParams::ruleAt($db, 'inps_employee_bp', '2025-08-01')['valid_to']);
        same(1, (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'parametros.regra_apagada'"));
        // sem regra antes da primeira data
        [$db2] = salesSetup();
        FiscalParams::save($db2, ['min_wage_cents' => '17 000', 'valid_from' => '2026-01-01']);
        same(null, FiscalParams::get($db2, 'min_wage_cents', '2025-12-31'));
        throws(fn() => FiscalParams::rate($db2, 'irpc_rate_bp', '2025-12-31'), 'em vigor a 31/12/2025');
        throws(fn() => FiscalParams::save($db2, ['inps_employee_bp' => '8', 'valid_from' => '31/02/2026']), 'Data de início inválida');
    },
    'salários e IRPC pela data do período: dezembro com a regra de dezembro, janeiro com a nova' => function () {
        [$db] = salesSetup();
        FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16', 'irps_table' => json_encode(FiscalParams::published()['irps_table']), 'irpc_rate_bp' => '22']);
        FiscalParams::save($db, ['inps_employee_bp' => '10', 'irpc_rate_bp' => '20', 'valid_from' => '2025-07-01']);
        Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'base' => '100 000']);
        $jun = Payroll::create($db, 2025, 6);
        $jul = Payroll::create($db, 2025, 7);
        same(850000, (int) $jun['lines'][0]['inps_employee_cents'], 'junho: 8,5% (processado depois da mudança)');
        same(1000000, (int) $jul['lines'][0]['inps_employee_cents'], 'julho: 10%');
        same(2000, (int) Closing::irpcPreview($db, 2025)['rate_bp'], 'IRPC: taxa em vigor a 31/12');
    },
    'IVA: mudança de taxa a partir de uma data; documentos de cada lado da data com o código certo' => function () {
        [$db, $cli, $prod] = salesSetup();
        throws(fn() => Vat::changeRate($db, ['code' => 'NOR', 'new_code' => 'NOR17', 'rate' => '17', 'from' => '2025-02-01']), 'documentos com o código NOR');
        $r = Vat::changeRate($db, ['code' => 'NOR', 'new_code' => 'NOR17', 'rate' => '17', 'from' => '01/07/2025']);
        same('2025-06-30', $r['old']['valid_to']);
        same('2025-07-01', $r['new']['valid_from']);
        same(1700, (int) $r['new']['rate_bp']);
        same('2433', $r['new']['account']);
        same(1, $r['items_moved'], 'o artigo passa para a taxa nova');
        same('NOR17', $db->value('SELECT vat_code FROM items WHERE id = ?', [$prod['id']]));
        $line = fn(string $code) => [['description' => 'Serviço', 'price' => '100', 'vat_code' => $code]];
        throws(fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-07-01', 'third_party' => $cli, 'lines' => $line('NOR')]), 'Use o código NOR17');
        throws(fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-06-30', 'third_party' => $cli, 'lines' => $line('NOR17')]), 'Use o código NOR');
        $jun = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-30', 'third_party' => $cli, 'issue' => true, 'lines' => $line('NOR')]);
        same(11500, (int) $jun['total_cents'], '30/06: 15%');
        $jul = Sales::save($db, ['type' => 'FT', 'date' => '2025-07-01', 'third_party' => $cli, 'issue' => true, 'lines' => $line('NOR17')]);
        same(11700, (int) $jul['total_cents'], '01/07: 17%');
        // a vigência de um código usado tem de incluir as datas em que foi usado
        throws(fn() => Vat::saveCode($db, ['code' => 'NOR17', 'name' => 'Normal 17%', 'kind' => 'liquidado', 'rate' => '17', 'valid_from' => '2025-08-01']), 'já foi usado');
        // rascunho com o código antigo que passou a data: recusado na emissão
        $d = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-15', 'third_party' => $cli, 'lines' => $line('NOR')]);
        $db->run("UPDATE sales_docs SET date = '2025-07-02' WHERE id = ?", [$d['id']]);
        throws(fn() => Sales::issue($db, (int) $d['id']), 'deixou de estar em vigor');
        // compras
        $sup = Ledger::saveThirdParty($db, ['name' => 'Fornecedor Mindelo', 'nif' => '254000111', 'kind' => 'F']);
        Vat::changeRate($db, ['code' => 'DED', 'new_code' => 'DED17', 'rate' => '17', 'from' => '2025-07-01']);
        throws(fn() => Purchases::save($db, ['type' => 'FC', 'date' => '2025-07-05', 'third_party' => $sup['id'], 'supplier_doc' => 'A1',
            'lines' => [['description' => 'Material', 'price' => '100', 'account' => '311', 'vat_code' => 'DED']]]), 'Use o código DED17');
        $fc = Purchases::save($db, ['type' => 'FC', 'date' => '2025-07-05', 'third_party' => $sup['id'], 'supplier_doc' => 'A1',
            'lines' => [['description' => 'Material', 'price' => '100', 'account' => '311', 'vat_code' => 'DED17']]]);
        same(11700, (int) $fc['total_cents']);
        same(1, (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'iva.taxa_alterada' AND details LIKE '%NOR17%'"));
    },
    'pacotes de regras: valores com data por confirmar, confirmar grava com a origem, ignorar não volta a pedir' => function () {
        $dir = sys_get_temp_dir() . '/ideia-regras-' . uniqid();
        mkdir($dir);
        file_put_contents($dir . '/cv-2026.json', json_encode(['id' => 'cv-2026', 'titulo' => 'Orçamento 2026', 'fonte' => 'Lei do OE 2026', 'regras' => [
            ['chave' => 'min_wage_cents', 'vigente_de' => null, 'valor' => 1700000],
            ['chave' => 'min_wage_cents', 'vigente_de' => '2026-01-01', 'valor' => 1800000],
            ['chave' => 'irpc_rate_bp', 'vigente_de' => '2026-01-01', 'valor' => 2000],
            ['chave' => 'acc_irpc', 'vigente_de' => '2026-01-01', 'valor' => '241'],
        ]]));
        FiscalParams::$packDir = $dir;
        try {
            [$db] = salesSetup();
            $p = FiscalParams::pendingRules($db);
            same(['irpc_rate_bp', 'min_wage_cents'], array_column($p, 'key'), 'só regras com data e chaves com vigência');
            \Ideia\Notifications::refreshCompany($db, true);
            check((bool) $db->value("SELECT 1 FROM notifications WHERE key = 'estado:regras-novas' AND resolved_at IS NULL"), 'aviso de regras novas');
            $min = array_values(array_filter($p, fn($r) => $r['key'] === 'min_wage_cents'))[0];
            FiscalParams::decideRule($db, $min['id'], true);
            same(1800000, FiscalParams::get($db, 'min_wage_cents', '2026-01-01'));
            same(null, FiscalParams::get($db, 'min_wage_cents', '2025-12-31'), 'nada antes da data publicada');
            same('pacote:cv-2026', FiscalParams::ruleAt($db, 'min_wage_cents', '2026-02-01')['origin']);
            same('Lei do OE 2026', FiscalParams::ruleAt($db, 'min_wage_cents', '2026-02-01')['source']);
            $irpc = FiscalParams::pendingRules($db)[0];
            FiscalParams::decideRule($db, $irpc['id'], false);
            same([], FiscalParams::pendingRules($db));
            same(null, FiscalParams::get($db, 'irpc_rate_bp', '2026-06-01'), 'ignorada não grava');
            \Ideia\Notifications::refreshCompany($db, true);
            check(!$db->value("SELECT 1 FROM notifications WHERE key = 'estado:regras-novas' AND resolved_at IS NULL"), 'aviso fecha sozinho');
            // outra empresa com o mesmo valor já gravado: não pede
            [$db2] = salesSetup();
            FiscalParams::save($db2, ['irpc_rate_bp' => '20', 'valid_from' => '2026-01-01']);
            same(['min_wage_cents'], array_column(FiscalParams::pendingRules($db2), 'key'));
            same(date('Y-m-d') >= '2026-01-01' ? 1800000 : 1700000, FiscalParams::published()['min_wage_cents'], 'preencher: valor em vigor hoje');
        } finally {
            FiscalParams::$packDir = null;
        }
    },
    'migração v17: as taxas dos parâmetros fiscais passam a regras desde sempre, iguais no passado e hoje' => function () {
        [$db] = salesSetup();
        $db->run('DELETE FROM fiscal_rules');
        $t = FiscalParams::published()['irps_table'];
        $db->setMeta('fp_inps_employee_bp', '850');
        $db->setMeta('fp_irps_table', json_encode($t));
        $db->setMeta('fp_acc_inps', '245');
        FiscalParams::migrateV17($db);
        same(850, FiscalParams::rate($db, 'inps_employee_bp', '2001-01-01'));
        same(850, FiscalParams::rate($db, 'inps_employee_bp'));
        same($t, FiscalParams::irpsTable($db, '2025-05-31'));
        same('', (string) $db->meta('fp_inps_employee_bp'), 'meta antiga limpa');
        same('245', $db->meta('fp_acc_inps'), 'contas continuam nos parâmetros');
        FiscalParams::migrateV17($db);
        same(2, (int) $db->value('SELECT COUNT(*) FROM fiscal_rules'), 'repetir não duplica');
        same(Db::SCHEMA_VERSION, (int) $db->meta('schema_version'));
    },
];
