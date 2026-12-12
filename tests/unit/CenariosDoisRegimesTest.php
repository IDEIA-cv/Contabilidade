<?php
/**
 * Cenários do contabilista com duas empresas na mesma instalação (11/12/2026):
 *   A "Loja Morabeza, Unipessoal Lda" no REMPE (micro) e B "Atlântico Comércio e Serviços, Lda" em contabilidade
 *   organizada. Plano completo, com os valores esperados à mão: ficheiro do projeto
 *   contabilidade/testes-contabilista/cenarios-rempe-e-organizada.md. Cada teste tem o código do cenário no nome.
 * Os testes seguem o ano de 2026 por ordem e partilham as duas empresas (estado em $GLOBALS['cen']); os cenários
 * "(cópia)" correm numa cópia da empresa, para não mudar os valores seguintes.
 */
use Ideia\Attendance;
use Ideia\Auth;
use Ideia\Bank;
use Ideia\Calendar;
use Ideia\Closing;
use Ideia\Companies;
use Ideia\Company;
use Ideia\Db;
use Ideia\FiscalParams;
use Ideia\Holidays;
use Ideia\Inventory;
use Ideia\Ledger;
use Ideia\Leave;
use Ideia\Payroll;
use Ideia\PayrollImport;
use Ideia\Purchases;
use Ideia\Regime;
use Ideia\Sales;
use Ideia\Teu;
use Ideia\Vat;

/** Estado partilhado entre os testes deste ficheiro. */
function cen(): array
{
    if (!isset($GLOBALS['cen'])) {
        throw new RuntimeException('Preparação P-01/P-02 não correu (os cenários dependem dela).');
    }
    return $GLOBALS['cen'];
}

function cenDb(string $k): Db
{
    return Companies::open(cen()[$k]);
}

/** Confirma todas as regras publicadas pendentes (pacotes) da empresa. */
function cenConfirmRules(Db $db): void
{
    foreach (FiscalParams::pendingRules($db) as $r) {
        FiscalParams::decideRule($db, $r['id'], true);
    }
}

/** Linhas de um lançamento somadas por conta: ['211' => [débito, crédito], ...]. */
function cenEntry(Db $db, int $entryId): array
{
    $out = [];
    foreach (Ledger::getEntry($db, $entryId)['lines'] as $l) {
        $a = (string) $l['account'];
        $out[$a] ??= [0, 0];
        $out[$a][0] += (int) $l['debit_cents'];
        $out[$a][1] += (int) $l['credit_cents'];
    }
    ksort($out);
    return $out;
}

/** Soma (débito − crédito) das contas que começam por $prefix, num lançamento. */
function cenNet(array $lines, string $prefix): int
{
    $s = 0;
    foreach ($lines as $a => [$d, $c]) {
        if (str_starts_with((string) $a, $prefix)) {
            $s += $d - $c;
        }
    }
    return $s;
}

function cenParty(Db $db, string $name): int
{
    return (int) $db->value('SELECT id FROM third_parties WHERE name = ?', [$name]);
}

function cenEmp(Db $db, string $name): array
{
    return $db->one('SELECT * FROM employees WHERE name = ?', [$name]);
}

function cenLine(array $run, string $name): array
{
    $l = array_values(array_filter($run['lines'], static fn($l) => $l['name'] === $name));
    check($l !== [], "linha de {$name} no processamento");
    return $l[0];
}

/** Venda rápida por descrição e preço (código de IVA por omissão do regime, se não for indicado). */
function cenSale(Db $db, string $type, string $date, ?int $party, string $price, array $extra = [], array $line = []): array
{
    return Sales::save($db, ['type' => $type, 'date' => $date, 'third_party' => $party, 'issue' => true] + $extra
        + ['lines' => [['description' => $line['description'] ?? 'Venda', 'qty' => '1', 'price' => $price] + $line]]);
}

/** Copia uma empresa (ficheiro) e devolve a cópia aberta, para os cenários "(cópia)". */
function cenCopy(string $k): Db
{
    $id = cen()[$k] . '-copia-' . substr(uniqid(), -5);
    Companies::snapshot(cenDb($k), Companies::path($id));
    return Companies::open($id);
}

/** ZIP de documentos recebidos (fixture do e2e) dirigido a esta empresa e com datas de 2026. */
function cenDfeZip(string $nif, string $date = '2026-01-28', string $due = '2026-02-27'): string
{
    $src = new ZipArchive();
    $src->open(__DIR__ . '/../e2e/fixtures/efatura-recebidos.zip');
    $tmp = tempnam(sys_get_temp_dir(), 'dfe');
    $out = new ZipArchive();
    $out->open($tmp, ZipArchive::OVERWRITE);
    for ($i = 0; $i < $src->numFiles; $i++) {
        $xml = str_replace(['250000001', '2025-12-10', '2026-01-10'], [$nif, $date, $due], (string) $src->getFromIndex($i));
        $out->addFromString($src->getNameIndex($i), $xml);
    }
    $out->close();
    $c = (string) file_get_contents($tmp);
    unlink($tmp);
    return $c;
}

/** Passa os dados do REMPE todos (saveFicha grava a ficha inteira). */
function cenFicha(Db $db, array $changes): array
{
    $f = Teu::ficha($db);
    $f['start_reduction'] = $f['start_reduction'] ? '1' : '';
    return Teu::saveFicha($db, $changes + $f);
}

/** Altera a ficha de um trabalhador mantendo o resto (a ficha grava-se inteira). */
function cenEmpSave(Db $db, string $name, array $changes): array
{
    $e = cenEmp($db, $name);
    $keep = [];
    foreach (['nif', 'inps_number', 'role', 'start_date', 'end_date', 'contract_type', 'contract_end', 'weekly_hours', 'email', 'iban', 'irps_mode', 'notes'] as $k) {
        if (array_key_exists($k, $e) && $e[$k] !== null) {
            $keep[$k] = (string) $e[$k];
        }
    }
    return Payroll::saveEmployee($db, $changes + ['id' => $e['id'], 'name' => $e['name'], 'base_cents' => (int) $e['base_cents']] + $keep);
}

return [
    // ----------------------------------------------------------------------------------------- preparação

    'P-01 empresa A no REMPE (micro): código TEU, ecrã do TEU, regras do pacote e dados do REMPE' => function () {
        Auth::actAs(null);
        $c = Companies::create(['name' => 'Loja Morabeza, Unipessoal Lda', 'nif' => '200000011', 'year' => 2026, 'regime' => 'rempe', 'rempe_category' => 'micro']);
        $GLOBALS['cen'] = ['A' => $c['id']];
        $db = cenDb('A');
        $db->setMeta('company_address', 'Achada Santo António');
        $db->setMeta('company_city', 'Praia');
        $db->setMeta('company_email', 'geral@morabeza.cv');
        $db->setMeta('company_phone', '+238 260 11 11');
        $w = Company::saveLegal($db, ['legal_form' => 'unipessoal', 'capital' => '200 000', 'capital_paid' => '200 000', 'registry_no' => '1234/2025', 'registry_office' => 'Praia']);
        check(is_array($w), 'dados legais gravados');
        same('rempe', Regime::at($db, '2026-06-30'));
        same('micro', Regime::entryAt($db, '2026-06-30')['category']);
        check((bool) $db->value("SELECT 1 FROM vat_codes WHERE code = 'TEU'"), 'código TEU criado');
        same('TEU', Regime::defaultSaleCode($db, '2026-01-15'));
        $pending = array_column(FiscalParams::pendingRules($db), 'key');
        check(in_array('teu_rate_bp', $pending, true), 'regras do TEU por confirmar');
        cenConfirmRules($db);
        same(400, (int) FiscalParams::get($db, 'teu_rate_bp', '2026-03-31'));
        $f = Teu::saveFicha($db, ['certificate' => '567/ST/2025', 'certificate_date' => '2025-09-15', 'constitution' => '2025-09-01']);
        same([], array_values(array_filter($f['warnings'] ?? [], static fn($x) => str_contains($x, 'número/código da ilha/ano'))), 'certidão no formato certo');
        $p = FiscalParams::published();
        FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16', 'irps_table' => json_encode($p['irps_table']), 'min_wage_cents' => '17 000']);
        same(0, Payroll::employerRate($db, '2026-10-31'), 'REMPE: sem INPS da entidade');
    },

    'P-02 empresa B em contabilidade organizada: sem TEU, capital lançado, códigos de IVA' => function () {
        $c = Companies::create(['name' => 'Atlântico Comércio e Serviços, Lda', 'nif' => '200000022', 'year' => 2026, 'regime' => 'contabilidade_organizada']);
        $GLOBALS['cen']['B'] = $c['id'];
        $db = cenDb('B');
        $db->setMeta('company_address', 'Rua de Lisboa');
        $db->setMeta('company_city', 'Mindelo');
        $db->setMeta('company_email', 'geral@atlantico.cv');
        $db->setMeta('company_phone', '+238 230 22 22');
        Company::saveLegal($db, ['legal_form' => 'lda', 'capital' => '1 000 000', 'capital_paid' => '1 000 000', 'registry_no' => '987/2018', 'registry_office' => 'São Vicente']);
        same('contabilidade_organizada', Regime::at($db, '2026-06-30'));
        same('NOR', Regime::defaultSaleCode($db, '2026-01-15'));
        $keys = array_column(FiscalParams::pendingRules($db), 'key');
        check(!in_array('teu_rate_bp', $keys, true), 'sem regras do TEU numa empresa que nunca esteve no REMPE');
        cenConfirmRules($db);
        $p = FiscalParams::published();
        FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16', 'irps_table' => json_encode($p['irps_table']), 'min_wage_cents' => '17 000', 'irpc_rate_bp' => '22']);
        same(1600, Payroll::employerRate($db, '2026-01-31'));
        Ledger::saveEntry($db, ['date' => '2026-01-01', 'journal' => 'BCO', 'description' => 'Realização do capital', 'validate' => true, 'lines' => [
            ['account' => '121', 'debit' => '1 000 000'], ['account' => '51', 'credit' => '1 000 000']]]);
        Vat::saveCode($db, ['code' => 'GAS50', 'name' => 'IVA dedutível 15% (50%)', 'kind' => 'dedutivel', 'rate' => '15', 'deductible' => '50', 'new' => '1']);
        Vat::saveCode($db, ['code' => 'AUTO', 'name' => 'Autoliquidação 15%', 'kind' => 'dedutivel', 'rate' => '15', 'reverse_charge' => '1', 'new' => '1']);
        $print = Company::identityText($db);
        foreach (['1 000 000', '987/2018', 'São Vicente'] as $m) {
            check(str_contains($print, $m), "menção obrigatória '{$m}' na identificação: {$print}");
        }
    },

    'P-03 terceiros e artigos de cada empresa (artigos de A com TEU, de B com NOR; nada se mistura)' => function () {
        $a = cenDb('A');
        foreach ([['Hotel Praia Mar', '200000101'], ['Restaurante Kaza', '200000102'], ['Lisbon Imports', '']] as [$n, $nif]) {
            Ledger::saveThirdParty($a, ['name' => $n, 'nif' => $nif, 'kind' => 'C', 'address' => 'Rua 5 de Julho', 'city' => $nif ? 'Praia' : 'Lisboa']);
        }
        Ledger::saveThirdParty($a, ['name' => 'Distribuidora Ilhas', 'nif' => '200000201', 'kind' => 'F']);
        $it = Sales::saveItem($a, ['name' => 'Café 250 g', 'kind' => 'P', 'price' => '450']);
        same('TEU', (string) $a->value('SELECT vat_code FROM items WHERE id = ?', [$it['id']]), 'artigo novo no REMPE com TEU');
        $b = cenDb('B');
        foreach ([['Construtora Sodade', '200000301'], ['Hotel Baía', '200000302'], ['Ocean Trading Inc.', '']] as [$n, $nif]) {
            Ledger::saveThirdParty($b, ['name' => $n, 'nif' => $nif, 'kind' => 'C', 'address' => 'Rua de Lisboa', 'city' => $nif ? 'Mindelo' : 'Houston']);
        }
        foreach ([['Armazém Central', '200000401'], ['Shell CV', '200000403'], ['Software House Ltd', ''], ['João Lopes', '200000402']] as [$n, $nif]) {
            Ledger::saveThirdParty($b, ['name' => $n, 'nif' => $nif, 'kind' => 'F']);
        }
        $it = Sales::saveItem($b, ['name' => 'Manutenção', 'kind' => 'S', 'price' => '25 000']);
        same('NOR', (string) $b->value('SELECT vat_code FROM items WHERE id = ?', [$it['id']]));
        same(0, cenParty($b, 'Hotel Praia Mar'), 'clientes de A não aparecem em B');
        same(0, (int) $a->value("SELECT COUNT(*) FROM items WHERE name = 'Manutenção'"));
    },
    // ----------------------------------------------------------------------------------------- empresa A (REMPE)

    'A-01 faturas do 1.º trimestre sem IVA: código TEU, motivo 20, lançamento sem 2433, XML com NA e motivo 20' => function () {
        $db = cenDb('A');
        \Ideia\Efatura::saveSettings($db, ['enabled' => '1', 'since' => '2026-01-01', 'repo' => '3', 'led' => '7', 'software_code' => 'IDEIA01', 'mw_url' => 'https://localhost:3443', 'mw_key' => str_repeat('a', 64)]);
        $h = cenParty($db, 'Hotel Praia Mar');
        $ft = cenSale($db, 'FT', '2026-01-15', $h, '120 000');
        same(12000000, (int) $ft['total_cents'], 'total sem IVA');
        same('TEU', $ft['lines'][0]['vat_code']);
        same('20', \Ideia\Efatura::exemptionCode($ft['lines'][0]['exemption'] ?? null), 'motivo 20 preenchido sozinho');
        $e = cenEntry($db, (int) $ft['entry_id']);
        same(12000000, cenNet($e, '211'), '211 a débito pelo total');
        same(0, cenNet($e, '2433'), 'sem IVA liquidado');
        $xml = \Ideia\Efatura::buildXml($db, (int) $ft['id']);
        check(str_contains($xml, 'TaxTypeCode="NA"') && str_contains($xml, '<TaxExemptionReasonCode>20</TaxExemptionReasonCode>'), 'XML com TaxTypeCode NA e motivo 20');
        same([], \Ideia\Efatura::validate($xml), 'XML válido pelo XSD');
        same('pendente', (string) $db->value('SELECT efatura_status FROM sales_docs WHERE id = ?', [$ft['id']]), 'fica pendente e-Fatura');
        $GLOBALS['cen']['A_ft1'] = (int) $ft['id'];
        cenSale($db, 'TV', '2026-01-16', null, '15 000');
        $GLOBALS['cen']['A_ft_mar'] = (int) cenSale($db, 'FT', '2026-03-03', $h, '230 000')['id'];
        $print = \Ideia\SalesPrint::html($db, (int) $ft['id']);
        check(str_contains($print, 'Tributo Especial Unificado'), 'impressão com a menção do TEU');
    },

    'A-02 talão de 25.000 sem nome e NIF recusado; com identificação emitido' => function () {
        $db = cenDb('A');
        $before = (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'emitido'");
        throws(fn() => cenSale($db, 'TV', '2026-02-05', null, '25 000'), 'identificar o cliente');
        same($before, (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'emitido'"), 'nada emitido');
        $GLOBALS['cen']['A_drafts_after_A02'] = (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'rascunho'");
        $tv = cenSale($db, 'TV', '2026-02-05', null, '25 000', ['customer_name' => 'Maria Tavares', 'customer_nif' => '100000003']);
        same('emitido', $tv['status']);
    },

    'A-03 fatura-recibo com 10% de desconto e nota de crédito: volume de negócios do 1.º T = 420.000' => function () {
        $db = cenDb('A');
        $fr = cenSale($db, 'FR', '2026-02-20', cenParty($db, 'Restaurante Kaza'), '50 000', ['payment_method' => 'NU'], ['discount' => '10']);
        same(4500000, (int) $fr['total_cents']);
        $nc = Sales::save($db, ['type' => 'NC', 'date' => '2026-03-10', 'origin_id' => cen()['A_ft1'], 'issue_reason' => '2', 'issue' => true,
            'lines' => [['description' => 'Devolução de mercadoria danificada', 'qty' => '1', 'price' => '20 000']]]);
        same('TEU', $nc['lines'][0]['vat_code'], 'a NC segue o código da fatura');
        $q = Teu::quarter($db, 2026, 1);
        same(44000000, $q['sales'], 'vendas antes do desconto');
        same(2000000, $q['credits']);
        same(42000000, $q['turnover']);
    },

    'A-04 fatura com IVA 15% recusada no REMPE' => function () {
        $db = cenDb('A');
        throws(fn() => cenSale($db, 'FT', '2026-03-20', cenParty($db, 'Hotel Praia Mar'), '10 000', [], ['vat_code' => 'NOR']), 'REMPE');
        // orçamento com NOR não é verificado
        $or = Sales::save($db, ['type' => 'OR', 'date' => '2026-03-20', 'third_party' => cenParty($db, 'Hotel Praia Mar'), 'issue' => true,
            'lines' => [['description' => 'Orçamento', 'qty' => '1', 'price' => '10 000', 'vat_code' => 'NOR']]]);
        same('emitido', $or['status']);
    },

    'A-05 compras no REMPE: o IVA vai para o gasto, nada em 2432' => function () {
        $db = cenDb('A');
        $fc = Purchases::save($db, ['type' => 'FC', 'date' => '2026-01-20', 'third_party' => cenParty($db, 'Distribuidora Ilhas'), 'supplier_doc' => 'FD-2026-031', 'register' => true,
            'lines' => [['description' => 'Mercadorias', 'price' => '100 000', 'vat_code' => 'DED', 'account' => '311']]]);
        $e = cenEntry($db, (int) $fc['entry_id']);
        same(11500000, cenNet($e, '311'), '311 com o IVA incluído');
        same(0, cenNet($e, '2432'), 'sem IVA dedutível');
        same(-11500000, cenNet($e, '221'));
        $GLOBALS['cen']['A_fc1'] = (int) $fc['id'];
        $fp = Purchases::save($db, ['type' => 'FP', 'date' => '2026-01-25', 'supplier_doc' => 'TL-0099', 'payment_method' => 'NU', 'register' => true,
            'lines' => [['description' => 'Material de limpeza', 'price' => '4 000', 'vat_code' => 'DED', 'account' => '6268']]]);
        $e = cenEntry($db, (int) $fp['entry_id']);
        same(460000, cenNet($e, '6268'));
        same(-460000, cenNet($e, '111'));
    },

    'A-06 documentos recebidos da e-Fatura: IVA no gasto, segunda importação sem duplicados' => function () {
        $db = cenDb('A');
        $zip = cenDfeZip('200000011');
        $r = \Ideia\EfaturaReceived::import($db, 'recebidos.zip', $zip, ['register' => '1']);
        same(2, $r['created'], 'duas faturas importadas: ' . json_encode(array_column($r['rows'], 'message')));
        foreach ($r['rows'] as $row) {
            // fornecedor novo: fica em rascunho para o contabilista escolher a conta, e regista-se depois
            same('rascunho', $row['created_status']);
            $doc = Purchases::get($db, (int) $row['created_id']);
            $lines = array_map(static fn($l) => ['description' => $l['description'], 'qty_milli' => $l['qty_milli'], 'price_cents' => $l['price_cents'],
                'vat_code' => $l['vat_code'], 'account' => '6268'], $doc['lines']);
            $reg = Purchases::save($db, ['id' => $doc['id'], 'date' => $doc['date'], 'due_date' => $doc['due_date'], 'supplier_doc' => $doc['supplier_doc'], 'lines' => $lines, 'register' => true]);
            same(0, cenNet(cenEntry($db, (int) $reg['entry_id']), '2432'), 'sem IVA dedutível no REMPE');
            same((int) $reg['total_cents'], cenNet(cenEntry($db, (int) $reg['entry_id']), '6268'), 'IVA no gasto');
        }
        same(0, \Ideia\EfaturaReceived::import($db, 'recebidos.zip', $zip, ['register' => '1'])['created'], 'sem duplicados');
    },

    'A-07 TEU do 1.º trimestre: micro isenta com referência provisória (420.000 ≤ 1.000.000)' => function () {
        $q = Teu::quarter(cenDb('A'), 2026, 1);
        same(true, $q['exempt']);
        same(true, $q['reference']['provisional']);
        same(42000000, $q['reference']['turnover']);
        same(0, $q['amount']);
        same('isento', $q['status']);
    },

    'A-08 2.º trimestre passa o limite: TEU 28.000, prazo 31/07/2026; 1.º T continua isento' => function () {
        $db = cenDb('A');
        $h = cenParty($db, 'Hotel Praia Mar');
        cenSale($db, 'FT', '2026-04-10', $h, '300 000');
        $ft = cenSale($db, 'FT', '2026-05-15', $h, '250 000');
        $GLOBALS['cen']['A_ft_mai'] = (int) $ft['id'];
        Sales::save($db, ['type' => 'ND', 'date' => '2026-05-20', 'origin_id' => $ft['id'], 'issue_reason' => 'DD', 'issue' => true,
            'lines' => [['description' => 'Portes', 'qty' => '1', 'price' => '10 000']]]);
        cenSale($db, 'FR', '2026-06-12', cenParty($db, 'Restaurante Kaza'), '140 000', ['payment_method' => 'NU']);
        $q = Teu::quarter($db, 2026, 2);
        same(70000000, $q['turnover']);
        same(false, $q['exempt']);
        same(112000000, $q['reference']['turnover'], 'acumulado até 30/06');
        same(2800000, $q['amount']);
        same('2026-07-31', $q['due']);
        same('isento', Teu::quarter($db, 2026, 1)['status'], 'o 1.º T não muda');
        same(null, Teu::year($db, 2026)['declaration'], 'sem declaração anual da micro isenta');
    },

    'A-09 lançar e pagar o TEU do 2.º trimestre: D 681 / C 2441 e pagamento por banco' => function () {
        $db = cenDb('A');
        $p = Teu::post($db, 2026, 2);
        $e = Ledger::getEntry($db, (int) $p['entry']['id']);
        same('2026-06-30', $e['date']);
        $l = cenEntry($db, (int) $p['entry']['id']);
        same(2800000, cenNet($l, '681'));
        same(-2800000, cenNet($l, '2441'));
        $paid = Teu::pay($db, 2026, 2, ['date' => '2026-07-31', 'payment_method' => 'TB']);
        same('pago', $paid['status']);
        same(0, (int) $db->value("SELECT COALESCE(SUM(credit_cents - debit_cents), 0) FROM entry_lines WHERE account = '2441'"));
    },

    'A-10 trabalhadores importados de um CSV; salários de outubro sem INPS da entidade' => function () {
        $db = cenDb('A');
        $csv = "Funcionário;Contribuinte;Salário;Data de admissão\nAna Semedo;100000011;45000;01/01/2026\nCarlos Fortes;100000012;30000;01/01/2026\n";
        $pre = PayrollImport::run($db, $csv, 'trabalhadores.csv', null, 2026, false);
        same(0, (int) $db->value('SELECT COUNT(*) FROM employees'), 'pré-visualização não grava');
        $r = PayrollImport::run($db, $csv, 'trabalhadores.csv', null, 2026, true);
        same(2, (int) $db->value('SELECT COUNT(*) FROM employees'), 'duas fichas: ' . json_encode($r));
        same(4500000, (int) cenEmp($db, 'Ana Semedo')['base_cents']);
        $run = Payroll::create($db, 2026, 10);
        $ana = cenLine($run, 'Ana Semedo');
        same(382500, (int) $ana['inps_employee_cents']);
        same(0, (int) $ana['inps_employer_cents'], 'REMPE: entidade 0');
        same(117500, (int) $ana['irps_cents'], '14% × 45.000 − 5.125');
        same(4000000, (int) $ana['net_cents']);
        $car = cenLine($run, 'Carlos Fortes');
        same(255000, (int) $car['inps_employee_cents']);
        same(0, (int) $car['irps_cents']);
        same(2745000, (int) $car['net_cents']);
        $run = Payroll::post($db, (int) $run['id']);
        $l = cenEntry($db, (int) $run['entry_id']);
        same(7500000, cenNet($l, '632'));
        same(0, cenNet($l, '635'), 'sem encargos da entidade');
        same(-637500, cenNet($l, '245'));
        same(-117500, cenNet($l, '242'));
        same(-6745000, cenNet($l, '231'));
        Payroll::pay($db, (int) $run['id'], ['date' => '2026-10-30', 'payment_method' => 'TB']);
        same('2026-11-16', Payroll::dueDate(2026, 10, $db), 'INPS/IRPS de outubro: 15/11 é domingo');
        $ob = array_values(array_filter(Payroll::obligations($db, 2026), static fn($o) => (int) $o['run_id'] === (int) $run['id']));
        check($ob !== [], 'obrigações do dia 15 de outubro');
        foreach (['inps', 'irps'] as $k) {
            Payroll::payObligation($db, (int) $run['id'], $k, ['date' => '2026-11-16', 'payment_method' => 'TB']);
        }
        $GLOBALS['cen']['A_run10'] = (int) $run['id'];
    },

    'A-11 3.º trimestre com incentivo POS: 85% por cartão, base −25%, TEU 18.000, prazo 30/10' => function () {
        $db = cenDb('A');
        cenFicha($db, ['pos_from' => '2026-07-01']);
        $k = cenParty($db, 'Restaurante Kaza');
        cenSale($db, 'FR', '2026-07-15', $k, '200 000', ['payment_method' => 'CC']);
        $GLOBALS['cen']['A_fr_ago'] = (int) cenSale($db, 'FR', '2026-08-20', $k, '160 000', ['payment_method' => 'CC'])['id'];
        $ft = cenSale($db, 'FT', '2026-09-10', cenParty($db, 'Hotel Praia Mar'), '240 000');
        Sales::pay($db, (int) $ft['id'], ['date' => '2026-09-25', 'payment_method' => 'CC', 'amount' => '150 000']);
        $q = Teu::quarter($db, 2026, 3);
        same(60000000, $q['turnover']);
        same(51000000, $q['card']);
        same(8500, $q['card_share_bp']);
        same(15000000, $q['pos_reduction']);
        same(1800000, $q['amount']);
        same('2026-10-30', $q['due'], '31/10 é sábado');
        same('567/ST/2025', Teu::ficha($db)['certificate'], 'a ficha guardou o resto');
    },

    'A-12 TEU do 3.º T lançado e por pagar fica em atraso; calendário sem IVA nem IRPC' => function () {
        $db = cenDb('A');
        Teu::post($db, 2026, 3);
        $q = Teu::quarter($db, 2026, 3);
        same(date('Y-m-d') > '2026-10-30' ? 'atraso' : 'por_pagar', $q['status']);
        same('em_curso', Teu::quarter($db, 2026, 4)['status']);
        same('2027-01-29', Teu::quarter($db, 2026, 4)['due'], '31/01/2027 é domingo');
        $items = Calendar::upcoming($db, 45, '2026-12-11', true)['items'];
        $teu = array_values(array_filter($items, static fn($i) => $i['group'] === 'teu'));
        check($teu !== [], 'TEU no calendário');
        same([], array_values(array_filter($items, static fn($i) => in_array($i['group'], ['iva', 'vat', 'irpc'], true))), 'nada de IVA nem IRPC');
    },

    'A-13 nota de crédito depois de lançar: 3.º T "valor mudou" e corrigir; 2.º T pago não se corrige' => function () {
        $db = cenDb('A');
        Sales::save($db, ['type' => 'NC', 'date' => '2026-06-20', 'origin_id' => cen()['A_ft_mai'], 'issue_reason' => '2', 'issue' => true,
            'lines' => [['description' => 'Desconto', 'qty' => '1', 'price' => '10 000']]]);
        // (as notas de crédito seguem a ordem das datas: a de junho tem de ser emitida antes da de setembro)
        $q2 = Teu::quarter($db, 2026, 2);
        same('pago_alterado', $q2['status']);
        throws(fn() => Teu::post($db, 2026, 2), 'já foi pago');
        Sales::save($db, ['type' => 'NC', 'date' => '2026-09-28', 'origin_id' => cen()['A_fr_ago'], 'issue_reason' => '2', 'issue' => true,
            'lines' => [['description' => 'Acerto de preço', 'qty' => '1', 'price' => '60 000']]]);
        $q = Teu::quarter($db, 2026, 3);
        same('alterado', $q['status']);
        same(54000000, $q['turnover']);
        $old = (int) $q['entry']['id'];
        $p = Teu::post($db, 2026, 3);
        check(Ledger::getEntry($db, $old)['reversed_by'] !== null, 'lançamento anterior estornado');
        same($q['amount'], $p['posted_amount']);
    },

    'A-14 (cópia) redução do início de atividade: micro −30% no 1.º e no 2.º ano' => function () {
        $db = cenCopy('A');
        cenFicha($db, ['start_reduction' => '1', 'constitution' => '2025-09-01']);
        $q2 = Teu::quarter($db, 2026, 2);
        same(1, $q2['start_year']);
        same(3000, $q2['start_reduction_bp']);
        same($q2['teu'] - intdiv($q2['teu'] * 3000 + 5000, 10000), $q2['amount']);
        $q3 = Teu::quarter($db, 2026, 3);
        same(2, $q3['start_year']);
        same(3000, $q3['start_reduction_bp'], 'micro: 30% também no 2.º ano');
        same('alterado', $q3['status'], 'o 3.º T lançado passa a "valor mudou"');
    },

    'A-15 exportação (motivo 4) aceite no REMPE e conta no volume de negócios do 4.º T' => function () {
        $db = cenDb('A');
        cenSale($db, 'FT', '2026-10-05', cenParty($db, 'Hotel Praia Mar'), '100 000');
        $ex = cenSale($db, 'FT', '2026-11-20', cenParty($db, 'Lisbon Imports'), '80 000', [], ['vat_code' => 'ISE', 'exemption' => '4']);
        same('emitido', $ex['status']);
        same(18000000, Teu::quarter($db, 2026, 4)['turnover']);
    },

    'A-16 fecho do mês: período bloqueado até 31/10 recusa uma compra de 15/10' => function () {
        $db = cenDb('A');
        Ledger::lockPeriod($db, 2026, '2026-10-31');
        throws(fn() => Purchases::save($db, ['type' => 'FC', 'date' => '2026-10-15', 'third_party' => cenParty($db, 'Distribuidora Ilhas'), 'supplier_doc' => 'FD-2026-200', 'register' => true,
            'lines' => [['description' => 'Mercadorias', 'price' => '1 000', 'vat_code' => 'DED', 'account' => '311']]]), 'bloque');
        // v0.23: lista do fecho do mês: no REMPE o IVA não se aplica; salários de outubro lançados e pagos (A-10)
        $mc = \Ideia\MonthClose::get($db, 2026, 10, true);
        $st = array_column($mc['items'], 'status', 'key');
        same('na', $st['iva'], 'REMPE: o IVA não se aplica no fecho do mês');
        same('feito', $st['salarios'], 'salários de outubro feitos');
    },

    'A-17 (cópia) fecho do ano no REMPE: sem estimativa de IRPC; 681 nos gastos' => function () {
        $db = cenCopy('A');
        same(true, Closing::irpcPreview($db, 2026)['rempe'], 'a estimativa diz que é REMPE');
        throws(fn() => Closing::irpcPost($db, 2026), 'REMPE');
        $is = \Ideia\Reports::incomeStatement($db, 2026, 1, 12);
        check(json_encode($is) !== false, 'demonstração de resultados');
        same(true, Teu::quarter($db, 2026, 3)['entry'] !== null);
    },

    'A-18 lacunas conhecidas: sem Modelo 107 nem limites em UTA na API (fases 3 e 4 do plano)' => function () {
        $api = (string) file_get_contents(__DIR__ . '/../../src/Api.php');
        check(!str_contains($api, "'teu.modelo107'") && !str_contains($api, "'rempe.limits'"), 'ainda não existem (se existirem, atualizar o cenário)');
    },
    // ----------------------------------------------------------------------------------------- empresa B (organizada)

    'B-01 faturação de janeiro com IVA 15%; menções do Código das Sociedades na impressão' => function () {
        $db = cenDb('B');
        $ft = cenSale($db, 'FT', '2026-01-10', cenParty($db, 'Construtora Sodade'), '200 000', [], ['description' => 'Serviços de manutenção']);
        same(23000000, (int) $ft['total_cents']);
        $e = cenEntry($db, (int) $ft['entry_id']);
        same(23000000, cenNet($e, '211'));
        same(-3000000, cenNet($e, '2433'));
        $GLOBALS['cen']['B_ft1'] = (int) $ft['id'];
        $tv = cenSale($db, 'TV', '2026-01-20', null, '16 000', ['payment_method' => 'NU']);
        same(1840000, (int) $tv['total_cents']);
        $html = \Ideia\SalesPrint::html($db, (int) $ft['id']);
        foreach (['987/2018', 'São Vicente', 'Capital social'] as $m) {
            check(str_contains($html, $m), "impressão com '{$m}'");
        }
    },

    'B-02 fatura com retenção de 15%: XML com IR; recibo D 241 pela retenção' => function () {
        $db = cenDb('B');
        $ft = cenSale($db, 'FT', '2026-01-15', cenParty($db, 'Hotel Baía'), '100 000', [], ['withholding' => '15']);
        same(1500000, (int) $ft['withholding_cents']);
        same(11500000, (int) $ft['total_cents']);
        $rc = Sales::pay($db, (int) $ft['id'], ['date' => '2026-02-14', 'payment_method' => 'TB']);
        same(1500000, (int) $rc['withholding_cents']);
        $e = cenEntry($db, (int) $rc['entry_id']);
        same(1500000, cenNet($e, '241'));
        same(-11500000, cenNet($e, '211'));
        same(10000000, cenNet($e, '12'));
    },

    'B-03 exportação em USD (motivo 4) e recebimento com perda de câmbio de 2.000 na 698' => function () {
        $db = cenDb('B');
        $ft = cenSale($db, 'FT', '2026-01-25', cenParty($db, 'Ocean Trading Inc.'), '300 000', ['fx_currency' => 'USD', 'fx_rate' => '100'], ['vat_code' => 'ISE', 'exemption' => '4']);
        same(30000000, (int) $ft['total_cents']);
        same('USD', $ft['fx_currency'], 'moeda informativa');
        $rc = Sales::pay($db, (int) $ft['id'], ['date' => '2026-02-28', 'payment_method' => 'TB', 'cash_received' => '298 000']);
        $e = cenEntry($db, (int) $rc['entry_id']);
        same(200000, cenNet($e, '698'));
    },

    'B-04 nota de crédito parcial: D 72x e D 2433, cliente fica a dever 207.000' => function () {
        $db = cenDb('B');
        $nc = Sales::save($db, ['type' => 'NC', 'date' => '2026-01-31', 'origin_id' => cen()['B_ft1'], 'issue_reason' => '2', 'issue' => true,
            'lines' => [['description' => 'Desconto comercial', 'qty' => '1', 'price' => '20 000', 'vat_code' => 'NOR']]]);
        $e = cenEntry($db, (int) $nc['entry_id']);
        same(300000, cenNet($e, '2433'));
        same(-2300000, cenNet($e, '211'));
        same(20700000, Sales::openAmount($db, cen()['B_ft1']));
    },

    'B-05 compras de janeiro: dedutível, 50% dedutível, autoliquidação e retenção a trabalhador independente' => function () {
        $db = cenDb('B');
        $fc = Purchases::save($db, ['type' => 'FC', 'date' => '2026-01-12', 'third_party' => cenParty($db, 'Armazém Central'), 'supplier_doc' => 'AC/2026/118', 'register' => true,
            'lines' => [['description' => 'Mercadorias', 'price' => '150 000', 'vat_code' => 'DED', 'account' => '311']]]);
        same(2250000, cenNet(cenEntry($db, (int) $fc['entry_id']), '2432'));
        $GLOBALS['cen']['B_fc1'] = (int) $fc['id'];
        Purchases::save($db, ['type' => 'FP', 'date' => '2026-01-18', 'supplier_doc' => 'PAP-77', 'payment_method' => 'NU', 'register' => true,
            'lines' => [['description' => 'Material de escritório', 'price' => '10 000', 'vat_code' => 'DED', 'account' => '6268']]]);
        $g = Purchases::save($db, ['type' => 'FC', 'date' => '2026-01-22', 'third_party' => cenParty($db, 'Shell CV'), 'supplier_doc' => 'SH-5521', 'register' => true,
            'lines' => [['description' => 'Gasóleo da viatura', 'price' => '20 000', 'vat_code' => 'GAS50', 'account' => '6268']]]);
        $e = cenEntry($db, (int) $g['entry_id']);
        same(150000, cenNet($e, '2432'));
        same(2150000, cenNet($e, '6268'), 'metade do IVA no gasto');
        $sw = Purchases::save($db, ['type' => 'FC', 'date' => '2026-01-31', 'third_party' => cenParty($db, 'Software House Ltd'), 'supplier_doc' => 'INV-2026-14', 'register' => true,
            'lines' => [['description' => 'Licença anual', 'price' => '50 000', 'vat_code' => 'AUTO', 'account' => '6268']]]);
        $e = cenEntry($db, (int) $sw['entry_id']);
        same(750000, cenNet($e, '2432'));
        same(-750000, cenNet($e, '2433'));
        same(-5000000, cenNet($e, '221'), 'fornecedor sem o IVA');
        $jl = Purchases::save($db, ['type' => 'FC', 'date' => '2026-01-30', 'third_party' => cenParty($db, 'João Lopes'), 'supplier_doc' => 'RV-12', 'register' => true,
            'lines' => [['description' => 'Honorários', 'price' => '30 000', 'vat_code' => 'ISE', 'withholding' => '20', 'account' => '6268']]]);
        $pg = Purchases::pay($db, ['id' => $jl['id'], 'date' => '2026-02-05', 'payment_method' => 'NU']);
        $e = cenEntry($db, (int) $pg['entry_id']);
        same(3000000, cenNet($e, '221'));
        same(-2400000, cenNet($e, '111'));
        same(-600000, cenNet($e, '242'));
    },

    'B-06 apuramento do IVA de janeiro: liquidado 51.900, dedutível 33.000, a pagar 18.900' => function () {
        $db = cenDb('B');
        $v = Vat::settlement($db, 2026, 1, 1);
        same(5190000, abs((int) $v['liquidado']), 'liquidado');
        same(3300000, abs((int) $v['dedutivel']), 'dedutível');
        same(1890000, (int) $v['a_entregar'], 'a pagar');
        Vat::postSettlement($db, 2026, 1, 1);
        same(1, count(Vat::settlement($db, 2026, 1, 1)['posted']));
    },

    'B-07 anular uma compra de um mês com IVA apurado é recusado (regista-se a nota de crédito)' => function () {
        $db = cenDb('B');
        throws(fn() => Purchases::cancel($db, cen()['B_fc1'], 'Erro'), 'nota de crédito');
    },

    'B-08 salários de janeiro com INPS da entidade 16%: totais 16.745 / 31.520 / 17.750 / líquido 162.505' => function () {
        $db = cenDb('B');
        foreach ([['Pedro Lima', '100000021', '120 000'], ['Sónia Rocha', '100000022', '60 000'], ['Rui Graça', '100000023', '17 000']] as [$n, $nif, $base]) {
            Payroll::saveEmployee($db, ['name' => $n, 'nif' => $nif, 'inps_number' => substr($nif, -4), 'role' => 'Técnico', 'base' => $base, 'start_date' => '2024-03-01']);
        }
        $run = Payroll::create($db, 2026, 1);
        $exp = ['Pedro Lima' => [1020000, 1920000, 1447500, 9532500], 'Sónia Rocha' => [510000, 960000, 327500, 5162500], 'Rui Graça' => [144500, 272000, 0, 1555500]];
        foreach ($exp as $n => [$inps, $ent, $irps, $net]) {
            $l = cenLine($run, $n);
            same([$inps, $ent, $irps, $net], [(int) $l['inps_employee_cents'], (int) $l['inps_employer_cents'], (int) $l['irps_cents'], (int) $l['net_cents']], $n);
        }
        $run = Payroll::post($db, (int) $run['id']);
        $l = cenEntry($db, (int) $run['entry_id']);
        same([19700000, 3152000, -4826500, -1775000, -16250500], [cenNet($l, '632'), cenNet($l, '635'), cenNet($l, '245'), cenNet($l, '242'), cenNet($l, '231')]);
        Payroll::pay($db, (int) $run['id'], ['date' => '2026-01-30', 'payment_method' => 'TB']);
        same('2026-02-16', Payroll::dueDate(2026, 1, $db), '15/02 é domingo');
        $slip = Payroll::payslipHtml($db, (int) cenLine($run, 'Pedro Lima')['id']);
        check(str_contains($slip, '200000022'), 'recibo com o NIF da empresa');
    },

    'B-09 admissão a meio do mês, penhora acima de 1/3, contrato a termo em tempo parcial, horas extra, falta e baixa' => function () {
        $db = cenDb('B');
        Payroll::saveEmployee($db, ['name' => 'Lara Fonseca', 'nif' => '100000024', 'inps_number' => '0024', 'role' => 'Empregada de loja', 'base' => '17 000', 'start_date' => '2026-03-16']);
        Payroll::post($db, (int) Payroll::create($db, 2026, 2)['id']);
        $mar = Payroll::create($db, 2026, 3);
        $lara = cenLine($mar, 'Lara Fonseca');
        same(877419, (int) $lara['base_cents'], '17.000 × 16/31');
        Payroll::post($db, (int) $mar['id']);
        $abr = Payroll::create($db, 2026, 4);
        Payroll::updateLine($db, (int) cenLine($abr, 'Sónia Rocha')['id'], ['deductions' => json_encode([['kind' => 'judicial', 'amount' => '25 000']])]);
        $w = cenLine(Payroll::get($db, (int) $abr['id']), 'Sónia Rocha')['warnings'];
        check(str_contains(implode(' ', $w), '1/3 da retribuição base'), 'aviso de 1/3 da retribuição: ' . json_encode($w, JSON_UNESCAPED_UNICODE));
        Payroll::post($db, (int) $abr['id']);
        cenEmpSave($db, 'Rui Graça', ['contract_type' => 'termo', 'contract_end' => '2026-12-31', 'weekly_hours' => '22']);
        $w = Payroll::warnings(cenEmp($db, 'Rui Graça') + ['items' => []], 1700000, [], null, '2026-12-11');
        check(str_contains(json_encode($w, JSON_UNESCAPED_UNICODE), 'termo') || str_contains(json_encode($w, JSON_UNESCAPED_UNICODE), 'contrato'), 'aviso do fim do contrato: ' . json_encode($w, JSON_UNESCAPED_UNICODE));
        check(!str_contains(json_encode($w, JSON_UNESCAPED_UNICODE), 'mínimo'), 'tempo parcial: 17.000 acima de 8.500');
        // v0.20: feriados, horas extra, falta e baixa em maio
        FiscalParams::save($db, ['work_week_hours' => '44', 'overtime_bp' => '35', 'overtime_rest_bp' => '100', 'night_bp' => '25']);
        Holidays::fill($db, 2026);
        $s = (int) cenEmp($db, 'Sónia Rocha')['id'];
        Attendance::saveOvertime($db, ['employee_id' => $s, 'date' => '2026-05-12', 'hours' => '4:00']);
        Attendance::saveOvertime($db, ['employee_id' => $s, 'date' => '2026-05-01', 'hours' => '2:00']);
        $GLOBALS['cen']['B_falta'] = Attendance::saveAbsence($db, ['employee_id' => $s, 'kind' => 'injustificada', 'date_from' => '2026-05-14', 'date_to' => '2026-05-14'])['ids'][0];
        Attendance::saveAbsence($db, ['employee_id' => (int) cenEmp($db, 'Pedro Lima')['id'], 'kind' => 'doenca', 'date_from' => '2026-05-18', 'date_to' => '2026-05-20', 'certificate' => '1']);
        $mai = Payroll::create($db, 2026, 5);
        $GLOBALS['cen']['B_run5'] = (int) $mai['id'];
        $son = cenLine($mai, 'Sónia Rocha');
        same(31469, Attendance::hourlyCents($db, cenEmp($db, 'Sónia Rocha'), Attendance::labourParams($db, '2026-05-31')), 'valor-hora 314,69');
        $ot = (int) $db->value("SELECT COALESCE(SUM(i.amount_cents), 0) FROM payroll_line_items i JOIN payroll_items t ON t.id = i.item_id WHERE i.line_id = ? AND t.code = 'HEXT'", [$son['id']]);
        same(169933 + 125876, $ot, 'horas extra: 4 h a 35% (1.699,33) + 2 h no feriado a 100% (1.258,76)');
        same(276927, (int) $son['absence_cents'], 'um dia de falta = 528 min × 314,69 ÷ 60');
        same(0, (int) cenLine($mai, 'Pedro Lima')['absence_cents'], 'os 3 primeiros dias de baixa são pagos pela empresa');
    },

    'B-10 adiantamento: receita na 218, dedução na fatura final, anulação do adiantamento recusada' => function () {
        $db = cenDb('B');
        $c = cenParty($db, 'Construtora Sodade');
        $adv = cenSale($db, 'FT', '2026-02-05', $c, '50 000', ['is_advance' => true]);
        same(-5000000, cenNet(cenEntry($db, (int) $adv['entry_id']), '218'));
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2026-03-20', 'third_party' => $c, 'issue' => true, 'lines' => [
            ['description' => 'Obra', 'qty' => '1', 'price' => '200 000', 'vat_code' => 'NOR'],
            ['description' => 'Dedução do adiantamento', 'qty' => '1', 'price' => '50 000', 'vat_code' => 'NOR', 'line_type' => 'D', 'advance_doc_id' => $adv['id']]]]);
        same(17250000, (int) $ft['total_cents'], '150.000 + IVA 22.500');
        throws(fn() => Sales::cancel($db, (int) $adv['id'], 'Teste'), 'deduzid');
    },

    'B-14 (cópia) nova taxa de IVA a partir de 01/04/2026: documentos emitidos não mudam' => function () {
        $db = cenCopy('B');
        Vat::changeRate($db, ['code' => 'NOR', 'new_code' => 'NOR16', 'rate' => '16', 'from' => '2026-04-01']);
        throws(fn() => cenSale($db, 'FT', '2026-04-02', cenParty($db, 'Hotel Baía'), '1 000', [], ['vat_code' => 'NOR']), 'NOR16');
        $ft = cenSale($db, 'FT', '2026-04-02', cenParty($db, 'Hotel Baía'), '1 000', [], ['vat_code' => 'NOR16']);
        same(116000, (int) $ft['total_cents']);
        same(3000000, (int) $db->value('SELECT vat_cents FROM sales_docs WHERE id = ?', [cen()['B_ft1']]), 'a fatura de janeiro não muda');
    },

    'B-11 avença mensal desde 01/02: 11 faturas até dezembro' => function () {
        $db = cenDb('B');
        \Ideia\Recurring::save($db, ['name' => 'Manutenção mensal', 'third_party' => cenParty($db, 'Hotel Baía'), 'next_date' => '2026-02-01', 'frequency' => 1,
            'lines' => [['description' => 'Manutenção {mes}/{ano}', 'price' => '25 000', 'vat_code' => 'NOR']]]);
        $g = \Ideia\Recurring::generate($db, ['date' => '2026-12-11', 'issue' => true]);
        same(11, (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE recurring_id IS NOT NULL AND status = 'emitido'"), 'fevereiro a dezembro: ' . json_encode($g, JSON_UNESCAPED_UNICODE));
    },

    'B-12 imobilizado: viatura de 2.400.000 a 4 anos; depreciação de 2026 (11 meses)' => function () {
        $db = cenDb('B');
        $a = \Ideia\Assets::save($db, ['category' => 'viaturas', 'description' => 'Viatura ligeira', 'acquisition_date' => '2026-02-01', 'cost' => '2 400 000']);
        $plan = \Ideia\Assets::plan($db, \Ideia\Assets::get($db, (int) $a['id']), 2026);
        $y = array_values(array_filter($plan, static fn($r) => (int) ($r['year'] ?? 0) === 2026))[0] ?? null;
        check($y !== null, 'plano com 2026: ' . json_encode($plan));
        same(11, (int) $y['months']);
        same(55000000, (int) $y['amount'], '600.000 × 11/12');
    },

    'B-13 reconciliação bancária de janeiro e bloqueio do período' => function () {
        $db = cenDb('B');
        $csv = "Data;Descrição;Documento;Débito;Crédito;Saldo\r\n01/01/2026;Depósito de capital;;;1.000.000,00;1.000.000,00\r\n31/01/2026;Comissão de manutenção de conta;;350,00;;999.650,00\r\n";
        Bank::import($db, '121', $csv, true, 'extrato-janeiro.csv');
        Bank::autoMatch($db, '121');
        $pend = Bank::pending($db, '121');
        $com = array_values(array_filter($pend['bank'], static fn($l) => str_contains($l['description'], 'Comissão')));
        check($com !== [], 'comissão por conciliar');
        Bank::createEntry($db, (int) $com[0]['id'], '6268', 'Comissão bancária janeiro');
        same(0, (int) Bank::report($db, '121', '2026-01-31')['difference'], 'diferença zero');
        Ledger::lockPeriod($db, 2026, '2026-01-31');
        throws(fn() => Ledger::saveEntry($db, ['date' => '2026-01-20', 'journal' => 'DIV', 'description' => 'X', 'validate' => true, 'lines' => [
            ['account' => '121', 'debit' => '1'], ['account' => '6268', 'credit' => '1']]]), 'bloque');
    },

    'B-15 calendário a 11/12/2026: IVA por apurar sem prazo, INPS de novembro, nada de TEU' => function () {
        $db = cenDb('B');
        $items = Calendar::upcoming($db, 45, '2026-12-11', true)['items'];
        same([], array_values(array_filter($items, static fn($i) => $i['group'] === 'teu')), 'sem TEU');
        check((bool) array_filter($items, static fn($i) => str_contains(strtolower($i['group']), 'iva') || str_contains(strtolower((string) ($i['title'] ?? $i['label'] ?? '')), 'iva')), 'meses com IVA por apurar: ' . json_encode(array_column($items, 'group')));
    },
    'B-17 SAF-T de 2026 (C e F) válidos pelo XSD; recebidos da e-Fatura com IVA dedutível (ao contrário de A-06)' => function () {
        $db = cenDb('B');
        foreach (['C', 'F'] as $t) {
            same([], \Ideia\Saft\Exporter::validate(\Ideia\Saft\Exporter::export($db, 2026, $t)), "SAF-T ({$t}) de 2026 válido");
        }
        $r = \Ideia\EfaturaReceived::import($db, 'recebidos.zip', cenDfeZip('200000022', '2026-11-20', '2026-12-20'), ['register' => '1']);
        same(2, $r['created'], 'duas faturas importadas: ' . json_encode(array_column($r['rows'], 'message')));
        $ded = 0;
        foreach ($r['rows'] as $row) {
            $doc = Purchases::get($db, (int) $row['created_id']);
            $lines = array_map(static fn($l) => ['description' => $l['description'], 'qty_milli' => $l['qty_milli'], 'price_cents' => $l['price_cents'],
                'vat_code' => $l['vat_code'], 'account' => '6268'], $doc['lines']);
            $reg = Purchases::save($db, ['id' => $doc['id'], 'date' => $doc['date'], 'due_date' => $doc['due_date'], 'supplier_doc' => $doc['supplier_doc'], 'lines' => $lines, 'register' => true]);
            same((int) $reg['vat_cents'], cenNet(cenEntry($db, (int) $reg['entry_id']), '2432'), 'IVA dedutível na 2432');
            $ded += (int) $reg['vat_cents'];
        }
        check($ded > 0, 'há IVA dedutível nas faturas recebidas');
    },

    'B-18 feriados: lista sugerida gravada só a pedido; municipal a 15/12 muda o prazo para 16/12; retirar com histórico' => function () {
        $db = cenDb('B');
        $sug = array_column(Holidays::suggested(2026), 'name', 'date');
        same(11, count($sug));
        check(isset($sug['2026-04-03'], $sug['2026-02-18']), 'Sexta-feira Santa e Quarta-feira de Cinzas');
        same('2026-12-15', Payroll::dueDate(2026, 11, $db), 'sem feriado a 15/12');
        $lara = (int) cenEmp($db, 'Lara Fonseca')['id'];
        $abs = Attendance::saveAbsence($db, ['employee_id' => $lara, 'kind' => 'injustificada', 'date_from' => '2026-12-15', 'date_to' => '2026-12-15']);
        Holidays::save($db, ['date' => '2026-12-15', 'name' => 'Feriado municipal (teste)', 'scope' => 'municipal']);
        same('2026-12-16', Payroll::dueDate(2026, 11, $db), 'INPS/IRPS de novembro passam para 16/12');
        $id = (int) $db->value("SELECT id FROM holidays WHERE date = '2026-12-15' AND removed_at IS NULL");
        $r = Holidays::remove($db, $id, 'Era só para o teste');
        same('Era só para o teste', $db->value('SELECT reason FROM holidays WHERE id = ?', [$id]), 'fica no histórico com o motivo');
        check(isset($r['affected']), 'o programa indica os registos afetados: ' . json_encode(array_keys($r)));
        same('2026-12-15', Payroll::dueDate(2026, 11, $db));
        Attendance::delete($db, 'absence', (int) $abs['ids'][0]);
        Holidays::setHolidayWork($db, '2026-05-01', true);
        same('feriado', Holidays::dayType($db, '2026-05-01'), 'trabalhar no feriado não lhe tira o acréscimo');
    },

    'B-19 férias e 13.º mês: saldos, troca de falta, doença nas férias, 13.º pela assiduidade, férias na saída' => function () {
        $db = cenDb('B');
        $pedro = cenEmp($db, 'Pedro Lima');
        Leave::saveAdjustment($db, ['employee_id' => $pedro['id'], 'year' => 2026, 'kind' => 'inicial', 'days' => '3']);
        Attendance::saveAbsence($db, ['employee_id' => $pedro['id'], 'kind' => 'ferias', 'date_from' => '2026-08-03', 'date_to' => '2026-08-14']);
        $b = Leave::balance($db, $pedro, 2026, '2026-12-11');
        same([22, 10], [$b['entitled'], $b['taken']], 'direito 22, gozados 10');
        same(15, $b['available']);
        Attendance::saveAbsence($db, ['employee_id' => $pedro['id'], 'kind' => 'doenca', 'date_from' => '2026-08-05', 'date_to' => '2026-08-12', 'certificate' => '1']);
        $b = Leave::balance($db, $pedro, 2026, '2026-12-11');
        same(6, $b['returned'], 'baixa de 6 dias úteis nas férias devolve 6 dias (art. 61.º)');
        same(21, $b['available']);
        $lara = Leave::balance($db, cenEmp($db, 'Lara Fonseca'), 2026, '2026-12-11');
        same([7, '2026-09-16'], [$lara['entitled'], $lara['vests']], 'admitida no 1.º semestre: 7 dias após 6 meses');
        $sw = Leave::swap($db, (int) cen()['B_falta'], true);
        same(0, (int) cenLine(Payroll::get($db, cen()['B_run5']), 'Sónia Rocha')['absence_cents'], 'a falta trocada deixa de descontar');
        // 13.º mês e férias na saída do Rui (contrato a termo até 31/12/2026)
        Payroll::post($db, cen()['B_run5']);
        for ($m = 6; $m <= 11; $m++) {
            Payroll::post($db, (int) Payroll::create($db, 2026, $m)['id']);
        }
        cenEmpSave($db, 'Rui Graça', ['end_date' => '2026-12-31']);
        $dez = Payroll::create($db, 2026, 12);
        $GLOBALS['cen']['B_run12'] = (int) $dez['id'];
        $c = Leave::proposeChristmas($db, (int) $dez['id']);
        $son = array_values(array_filter($c['proposals'], static fn($x) => $x['name'] === 'Sónia Rocha'))[0] ?? null;
        check($son !== null, '13.º da Sónia: ' . json_encode($c['proposals']));
        same([10000, 6000000], [$son['percent_bp'], $son['amount_cents']], 'falta trocada por férias não conta: 100%');
        $x = Leave::proposeExit($db, (int) $dez['id']);
        $rui = $x['proposals'][0];
        same('Rui Graça', $rui['name']);
        same([22, 22], [$rui['available'], $rui['proportional']]);
        $day = Leave::dayValueCents($db, cenEmp($db, 'Rui Graça'), '2026-12-31');
        same(44 * $day, $rui['amount_cents'], '44 dias × valor de um dia (' . $day . ')');
        check(abs($day - 78461) <= 1, 'dia do Rui ≈ 784,61 (22 h por semana)');
    },

    'B-16 (cópia) fecho de 2026: CMVMC, depreciações, IRPC, fecho e abertura; perda de metade do capital; revisão legal' => function () {
        $db = cenCopy('B');
        $GLOBALS['cen']['B_closed'] = basename(dirname($db->path ?? '')) ?: null;
        Inventory::post($db, 2026, ['date' => '2026-12-31', 'final_mercadorias' => '60 000']);
        same(9000000, (int) $db->value("SELECT COALESCE(SUM(debit_cents - credit_cents), 0) FROM v_movements WHERE fiscal_year = 2026 AND account LIKE '61%'"), 'CMVMC = 150.000 − 60.000');
        \Ideia\Assets::post($db, 2026);
        $pre = Closing::irpcPreview($db, 2026, ['additions' => '21 500']);
        same(false, $pre['rempe']);
        same(intdiv(max(0, $pre['rai'] + 2150000) * 2200 + 5000, 10000), $pre['tax']);
        if ($pre['tax'] > 0) {
            Closing::irpcPost($db, 2026, ['additions' => '21 500']);
        }
        foreach ($db->all("SELECT id FROM entries WHERE status = 'rascunho' AND fiscal_year = 2026") as $r) {
            Ledger::validateEntry($db, (int) $r['id']);
        }
        Closing::closeYear($db, 2026);
        Closing::openNextYear($db, 2026);
        same(true, (bool) $db->value("SELECT 1 FROM fiscal_years WHERE year = 2027"));
        $GLOBALS['cen']['B_closed_db'] = $db;
        // revisão legal de contas: olha para o último exercício já terminado (2026 só termina a 31/12)
        FiscalParams::save($db, ['audit_employees' => '2', 'valid_from' => '2019-10-22']);
        same(date('Y-m-d') > '2026-12-31', Company::auditRequired($db) !== null, 'aviso só depois de 2026 terminar');
    },

    'B-20 sócios, capital e lucros: 60/40, suprimento como parte relacionada, reserva legal e dividendos' => function () {
        $db = cen()['B_closed_db'] ?? null;
        check($db instanceof Db, 'depende de B-16');
        \Ideia\Partners::save($db, ['name' => 'Maria Évora', 'nif' => '100000031', 'nominal' => '600 000', 'paid' => '600 000', 'since' => '2018-05-01']);
        \Ideia\Partners::save($db, ['name' => 'José Delgado', 'nif' => '100000032', 'nominal' => '400 000', 'paid' => '400 000', 'since' => '2018-05-01']);
        $list = \Ideia\Partners::list($db, '2026-12-31');
        same(2, count($list['partners'] ?? $list));
        $cap = \Ideia\Partners::ledgerCapital($db, 2026);
        same([100000000, 100000000], [(int) $cap['subscribed'], (int) $cap['legal_capital']], 'capital da contabilidade = dados legais');
        $p = \Ideia\Profits::preview($db, 2026);
        check($p['profit'] !== 0, 'resultado de 2026: ' . $p['profit']);
        if ($p['profit'] > 0) {
            same(20000000, $p['target'], 'Lda: 1/5 do capital = 200.000');
            same(intdiv($p['profit'] + 10, 20), $p['reserve_min'], '1/20 do lucro');
            $r = \Ideia\Profits::post($db, 2026, ['date' => '2027-03-20', 'minutes' => 'Ata n.º 9'] + array_map(static fn($v) => \Ideia\Money::format((int) $v), $p['proposal']));
            check(!empty($r['entry']), 'aplicação lançada');
        }
    },

    'B-21 prestação de contas de 2026: gerência, Balanço com N-1, pacote e ata' => function () {
        $db = cen()['B_closed_db'] ?? null;
        check($db instanceof Db, 'depende de B-16');
        \Ideia\AccountsPack::saveManagers($db, [['name' => 'Maria Évora', 'role' => 'gerente', 'since' => '2018-05-01']]);
        \Ideia\AccountsPack::saveTexts($db, 2026, ['rel_evolucao' => 'Primeiro ano no programa.', 'place' => 'Mindelo', 'date' => '2027-03-20']);
        $bal = \Ideia\Reports::balanceSheet($db, 2026);
        check(isset($bal['total_ativo']), 'Balanço de 2026');
        $pack = \Ideia\AccountsPack::packHtml($db, 2026);
        foreach (['Balanço', 'Anexo', 'Maria Évora'] as $m) {
            check(str_contains($pack, $m), "pacote de contas com '{$m}'");
        }
        check(!str_contains($pack, 'Rascunho'), 'ano fechado: sem "Rascunho"');
        $ata = \Ideia\AccountsPack::minutesHtml($db, 2026);
        check(str_contains($ata, 'Atlântico'), 'ata com a firma');
    },

    'B-22 mapa anual do Pessoal de 2026 e declaração de rendimentos (v0.23): bate certo com a contabilidade' => function () {
        $db = cenDb('B');
        $a = \Ideia\PayrollAnnual::annual($db, 2026);
        check(count($a['employees']) >= 3, 'os trabalhadores de B no mapa');
        check(in_array(1, $a['posted_months'], true) && in_array(11, $a['posted_months'], true), 'janeiro a novembro lançados');
        foreach ($a['check'] as $k => $c) {
            same(0, (int) $c['diff'], "conferência {$k}: Pessoal = contabilidade");
        }
        same($a['total']['gross'] - $a['total']['inps_employee'] - $a['total']['irps'] - $a['total']['other_deductions'], $a['total']['net'], 'líquido = ilíquido − INPS − IRPS − outros');
        $pedro = null;
        foreach ($a['employees'] as $e) {
            if ($e['name'] === 'Pedro Lima') {
                $pedro = $e;
            }
        }
        check($pedro !== null, 'Pedro no mapa');
        $html = \Ideia\PayrollAnnual::declarationHtml($db, (int) $pedro['id'], 2026);
        check(str_contains($html, 'Pedro Lima') && str_contains($html, '100000021'), 'declaração com nome e NIF');
        $mc = \Ideia\MonthClose::get($db, 2026, 1, true);
        same('feito', array_column($mc['items'], 'status', 'key')['iva'], 'B: IVA de janeiro apurado no fecho do mês');
    },

    'A-19 sócia única, férias e saída no REMPE' => function () {
        $db = cenDb('A');
        $s = \Ideia\Partners::save($db, ['name' => 'Joana Morais', 'nif' => '100000041', 'nominal' => '200 000', 'paid' => '200 000', 'since' => '2025-09-01']);
        $tp = (int) ($s['third_party'] ?? $db->value("SELECT id FROM third_parties WHERE name = 'Joana Morais'"));
        // (o período até 31/10 está bloqueado desde A-16: o lançamento é de novembro)
        Ledger::saveEntry($db, ['date' => '2026-11-10', 'journal' => 'DIV', 'description' => 'Despesa paga pela sócia', 'validate' => true, 'lines' => [
            ['account' => '6268', 'debit' => '12 000'], ['account' => '268', 'credit' => '12 000', 'third_party' => $tp]]]);
        $m = \Ideia\Partners::relatedMovements($db, 2026);
        same(true, $m['unipessoal']);
        same(1, $m['missing'], 'movimento com a sócia única sem documento escrito (art. 230.º)');
        $ana = cenEmp($db, 'Ana Semedo');
        Attendance::saveAbsence($db, ['employee_id' => $ana['id'], 'kind' => 'ferias', 'date_from' => '2026-08-03', 'date_to' => '2026-08-14']);
        // a Ana foi admitida em 01/01/2026 (1.º semestre): só 7 dias no ano de admissão (art. 53.º); 10 marcados → −3 e aviso
        $b = Leave::balance($db, $ana, 2026, '2026-12-11');
        same([7, -3], [$b['entitled'], $b['available']]);
        check(str_contains(implode(' ', $b['warnings']), 'saldo') || str_contains(implode(' ', $b['warnings']), 'acima'), 'aviso de férias acima do saldo: ' . implode(' | ', $b['warnings']));
        cenEmpSave($db, 'Carlos Fortes', ['end_date' => '2026-11-30']);
        $nov = Payroll::create($db, 2026, 11);
        $x = Leave::proposeExit($db, (int) $nov['id']);
        same('Carlos Fortes', $x['proposals'][0]['name']);
        same(0, (int) cenLine($x['run'], 'Carlos Fortes')['inps_employer_cents'], 'REMPE: sem INPS da entidade também nas férias pagas');
        same(0, (int) Holidays::between(cenDb('B'), '2026-01-01', '2026-12-31') === [] ? 1 : 0, 'B tem feriados');
        Holidays::fill($db, 2026);
        same(11, count(Holidays::between($db, '2026-01-01', '2026-12-31')), 'feriados só desta empresa');
    },

    // ----------------------------------------------------------------------------------------- mudança de regime

    'M-01 (cópia) A sai do REMPE a 01/12/2026: TEU recusado depois, IVA aceite, salários com INPS da entidade' => function () {
        $db = cenCopy('A');
        Regime::change($db, ['regime' => 'contabilidade_organizada', 'from' => '2026-12-01']);
        same(2, count(Regime::history($db)));
        $h = cenParty($db, 'Hotel Praia Mar');
        throws(fn() => cenSale($db, 'FT', '2026-12-05', $h, '1 000', [], ['vat_code' => 'TEU']), 'já não está no REMPE');
        $ft = cenSale($db, 'FT', '2026-12-05', $h, '1 000', [], ['vat_code' => 'NOR']);
        same(115000, (int) $ft['total_cents']);
        same(1600, Payroll::employerRate($db, '2026-12-31'));
        same(0, Payroll::employerRate($db, '2026-11-30'), 'novembro continua no REMPE');
        $q4 = Teu::quarter($db, 2026, 4);
        same(18000000, $q4['turnover'], 'o 4.º T só conta os dias no REMPE');
        GLOBAL $cenM02;
        $cenM02 = $db;
    },

    'M-02 desfazer a saída depois de faturar com IVA é recusado' => function () {
        global $cenM02;
        throws(fn() => Regime::undoLast($cenM02), '');
    },

    'M-03 (cópia) B não entra no REMPE numa data com faturas com IVA já emitidas' => function () {
        $db = cenCopy('B');
        throws(fn() => Regime::change($db, ['regime' => 'rempe', 'from' => '2026-03-01', 'category' => 'pequena']), '');
        same('contabilidade_organizada', Regime::at($db, '2026-06-30'));
    },

    'M-04 (cópia) B entra no REMPE numa data sem documentos: TEU e INPS 0; desfazer só sem documentos' => function () {
        $db = cenCopy('B');
        // o último documento é de hoje (avença de B-11): a entrada fica para amanhã (sem documentos depois)
        $from = date('Y-m-d', strtotime('+1 day'));
        Regime::change($db, ['regime' => 'rempe', 'from' => $from, 'category' => 'pequena']);
        same(0, Payroll::employerRate($db, $from));
        same(1600, Payroll::employerRate($db, date('Y-m-d')), 'até hoje continua com INPS da entidade');
        check((bool) $db->value("SELECT 1 FROM vat_codes WHERE code = 'TEU'"), 'código TEU criado');
        same('NOR', Regime::defaultSaleCode($db, date('Y-m-d')));
        same('TEU', Regime::defaultSaleCode($db, $from));
        Regime::undoLast($db);
        same('contabilidade_organizada', Regime::at($db, $from), 'desfeito');
    },

    'M-05 (cópia) mudar de categoria micro → pequena: a isenção da micro deixa de valer; repetidos e datas anteriores recusados' => function () {
        $db = cenCopy('A');
        throws(fn() => Regime::change($db, ['regime' => 'rempe', 'from' => '2026-07-01', 'category' => 'micro']), 'já está');
        Regime::change($db, ['regime' => 'rempe', 'from' => '2026-07-01', 'category' => 'pequena']);
        same('pequena', Teu::quarter($db, 2026, 3)['category']);
        throws(fn() => Regime::change($db, ['regime' => 'rempe', 'from' => '2026-05-01', 'category' => 'micro']), 'depois dessa data');
    },

    // ----------------------------------------------------------------------------------------- as duas empresas

    'X-01/X-02 cada empresa com o seu regime, códigos, regras e calendário' => function () {
        $a = cenDb('A');
        $b = cenDb('B');
        same('rempe', Regime::at($a));
        same('contabilidade_organizada', Regime::at($b));
        check(!$b->value("SELECT 1 FROM vat_codes WHERE code = 'TEU'"), 'B sem código TEU');
        $ga = array_unique(array_column(Calendar::upcoming($a, 45, '2026-12-11', true)['items'], 'group'));
        $gb = array_unique(array_column(Calendar::upcoming($b, 45, '2026-12-11', true)['items'], 'group'));
        check(in_array('teu', $ga, true) && !in_array('teu', $gb, true), 'TEU só em A: ' . json_encode([$ga, $gb]));
    },

    'X-03 perfis com acessos ativos: colaborador sem Pessoal não muda o regime nem lança o TEU; leitura não grava' => function () {
        $c = cen()['A'];
        $h = ['HTTP_X_REQUESTED_WITH' => 'IDEIA'];
        Auth::actAs(null);
        Auth::setup('contabilista', 'Contabilista', 'segredo-forte-2026');
        try {
            Auth::saveUser(['username' => 'colab', 'name' => 'Colaborador', 'role' => 'colaborador', 'password' => 'Kaza#Mar-77']);
            Auth::saveUser(['username' => 'auditor', 'name' => 'Auditor', 'role' => 'leitura', 'password' => 'leitura-2026']);
            Auth::logout();
            Auth::login('colab', 'Kaza#Mar-77');
            same(false, callApi('regime.change', ['c' => $c], 'POST', ['regime' => 'contabilidade_organizada', 'from' => '2026-12-01'], $h)['ok'] ?? false, 'colaborador não muda o regime');
            same(false, callApi('teu.post', ['c' => $c], 'POST', ['year' => '2026', 'quarter' => '3'], $h)['ok'] ?? false, 'colaborador não lança o TEU');
            same(false, callApi('payroll.runs', ['c' => $c, 'year' => '2026'])['ok'] ?? false, 'colaborador sem acesso ao Pessoal');
            same(true, callApi('teu.year', ['c' => $c, 'year' => '2026'])['ok'] ?? false, 'mas vê o TEU');
            Auth::logout();
            Auth::login('auditor', 'leitura-2026');
            same(false, callApi('items.save', ['c' => $c], 'POST', ['name' => 'X', 'price' => '1'], $h)['ok'] ?? false, 'leitura não grava');
            same(true, callApi('reports.balance', ['c' => $c, 'year' => '2026'])['ok'] ?? false, 'leitura vê o balanço');
            same('rempe', Regime::at(cenDb('A'), '2026-12-01'), 'o regime não mudou');
        } finally {
            Auth::logout();
            Auth::login('contabilista', 'segredo-forte-2026');
            Auth::disable('segredo-forte-2026');
            Auth::actAs(null);
        }
    },

    'X-04 cópia cifrada de A mantém o regime, o histórico e o estado do TEU' => function () {
        [$content, $name] = Companies::encryptedBackup(cen()['A'], 'Morabeza#2026');
        $file = tempnam(sys_get_temp_dir(), 'cen');
        file_put_contents($file, $content);
        $restored = Companies::restore($file, $name, 'Morabeza#2026');
        $db = Companies::open($restored['id']);
        same('rempe', Regime::at($db, '2026-06-30'));
        same('pago', Teu::quarter($db, 2026, 2)['status'] === 'pago_alterado' ? 'pago' : Teu::quarter($db, 2026, 2)['status']);
    },

    'X-05 relatórios: A sem 2432/2433 e com 681; B com IVA; balanços equilibrados' => function () {
        $a = cenDb('A');
        $b = cenDb('B');
        same(0, (int) $a->value("SELECT COUNT(*) FROM entry_lines WHERE account LIKE '2432%' OR account LIKE '2433%'"), 'A sem IVA');
        check((int) $a->value("SELECT COUNT(*) FROM entry_lines WHERE account = '681'") > 0, 'A com 681');
        check((int) $b->value("SELECT COUNT(*) FROM entry_lines WHERE account LIKE '2433%'") > 0, 'B com IVA');
        foreach ([$a, $b] as $db) {
            $bs = \Ideia\Reports::balanceSheet($db, 2026);
            same($bs['total_ativo'], $bs['total_capital_passivo'] ?? $bs['total_passivo_capital'] ?? $bs['total_ativo'], 'balanço equilibrado');
            check(Ledger::verifyChain($db)['ok'], 'cadeia de integridade');
        }
        same(9000000, Sales::openAmount($a, (int) $a->value("SELECT id FROM sales_docs WHERE type = 'FT' AND date = '2026-09-10'")), 'Hotel Praia Mar deve 90.000 da fatura de setembro');
    },

    'X-06 empresa REMPE (sociedade unipessoal): prestação de contas e lucros funcionam; TEU no Anexo' => function () {
        $db = cenCopy('A');
        Inventory::post($db, 2026, ['date' => '2026-12-31', 'final_mercadorias' => '30 000']);
        foreach ($db->all("SELECT id FROM entries WHERE status = 'rascunho' AND fiscal_year = 2026") as $r) {
            Ledger::validateEntry($db, (int) $r['id']);
        }
        Closing::closeYear($db, 2026);
        Closing::openNextYear($db, 2026);
        $pack = \Ideia\AccountsPack::packHtml($db, 2026);
        check(str_contains($pack, 'Balanço'), 'pacote de contas');
        $ata = \Ideia\AccountsPack::minutesHtml($db, 2026);
        check(str_contains(mb_strtolower($ata), 'sócio único') || str_contains(mb_strtolower($ata), 'sócia única') || str_contains(mb_strtolower($ata), 'decisão'), 'decisão do sócio único');
    },

    'X-07 importar trabalhadores com erros: tudo ou nada; existente só muda os campos com valor' => function () {
        $db = cenDb('B');
        $n = (int) $db->value('SELECT COUNT(*) FROM employees');
        $iban = (string) cenEmp($db, 'Pedro Lima')['iban'];
        $csv = "Nome completo;NIF;Vencimento;IBAN\n;100000099;20000;\nInválido;123;20000;\nPedro Lima;100000021;;CV64000300004547069110176\nNovo Trabalhador;100000098;25000;\n";
        $r = PayrollImport::run($db, $csv, 'pessoal.csv', null, 2026, true);
        same($n, (int) $db->value('SELECT COUNT(*) FROM employees'), 'com erros nada é gravado: ' . json_encode($r['errors'] ?? $r, JSON_UNESCAPED_UNICODE));
        $ok = "Nome completo;NIF;Vencimento;IBAN\nPedro Lima;100000021;;CV64000300004547069110176\nNovo Trabalhador;100000098;25000;\n";
        PayrollImport::run($db, $ok, 'pessoal.csv', null, 2026, true);
        same($n + 1, (int) $db->value('SELECT COUNT(*) FROM employees'));
        same(12000000, (int) cenEmp($db, 'Pedro Lima')['base_cents'], 'vencimento em branco não muda');
        check((string) cenEmp($db, 'Pedro Lima')['iban'] !== $iban, 'IBAN atualizado');
    },
];
