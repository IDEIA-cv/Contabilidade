<?php
/**
 * Lacunas do relatório de testes funcionais (v0.9.0): códigos de IVA, IVA não dedutível / pro rata, autoliquidação,
 * retenção na fonte, moeda estrangeira, devolução a clientes, adiantamentos, estimativa de IRPC e salários.
 */
use Ideia\Sales;
use Ideia\Purchases;
use Ideia\Ledger;
use Ideia\Vat;
use Ideia\FiscalParams;

/** Linhas de um lançamento como [conta => [débito, crédito]] (somadas por conta). */
function entrySums(\Ideia\Db $db, int $entryId): array
{
    $out = [];
    foreach (Ledger::getEntry($db, $entryId)['lines'] as $l) {
        $out[$l['account']] ??= [0, 0];
        $out[$l['account']][0] += (int) $l['debit_cents'];
        $out[$l['account']][1] += (int) $l['credit_cents'];
    }
    ksort($out, SORT_STRING);
    return $out;
}

function supplier(\Ideia\Db $db): int
{
    return (int) Ledger::saveThirdParty($db, ['name' => 'Fornecedor Teste', 'nif' => '200000019', 'kind' => 'F'])['id'];
}

return [
    'códigos de IVA: criar taxa nova, usar em vendas, não mudar a taxa depois de usada, desativar' => function () {
        [$db, $cli] = salesSetup();
        Vat::saveCode($db, ['code' => 'RED', 'name' => 'IVA liquidado — taxa reduzida', 'kind' => 'liquidado', 'rate' => '8', 'new' => '1']);
        throws(fn() => Vat::saveCode($db, ['code' => 'RED', 'name' => 'X', 'kind' => 'liquidado', 'rate' => '8', 'new' => '1']), 'já existe');
        throws(fn() => Vat::saveCode($db, ['code' => 'MAU CODIGO', 'name' => 'X', 'kind' => 'liquidado', 'rate' => '8']), '1 a 10');
        throws(fn() => Vat::saveCode($db, ['code' => 'X1', 'name' => 'X', 'kind' => 'liquidado', 'rate' => '8', 'account' => '2432']), '2433');
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['description' => 'Serviço', 'price' => '1000', 'vat_code' => 'RED']]]);
        same(8000, (int) $ft['vat_cents']);
        throws(fn() => Vat::saveCode($db, ['code' => 'RED', 'name' => 'X', 'kind' => 'liquidado', 'rate' => '10']), 'já foi usado');
        Vat::saveCode($db, ['code' => 'RED', 'name' => 'Taxa reduzida (antiga)', 'kind' => 'liquidado', 'rate' => '8', 'account' => '2433', 'active' => '0']);
        throws(fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-04-03', 'third_party' => $cli, 'lines' => [['description' => 'Serviço', 'price' => '1000', 'vat_code' => 'RED']]]), 'desativado');
        $by = array_column(Vat::settlement($db, 2025, 4, 4)['by_code'], null, 'vat_code');
        same(8000, (int) $by['RED']['vat_liq']);
        check(empty(\Ideia\Saft\Exporter::validate(\Ideia\Saft\Exporter::export($db, 2025, 'F'))), 'SAF-T válido com o código novo');
    },
    'compras: IVA não dedutível vai para o gasto; dedução parcial reparte entre 2432 e o gasto' => function () {
        [$db] = salesSetup();
        $f = supplier($db);
        Vat::saveCode($db, ['code' => 'DND', 'name' => 'IVA não dedutível 15%', 'kind' => 'dedutivel', 'rate' => '15', 'deductible' => '0', 'new' => '1']);
        Vat::saveCode($db, ['code' => 'D50', 'name' => 'IVA dedutível 50%', 'kind' => 'dedutivel', 'rate' => '15', 'deductible' => '50', 'new' => '1']);
        $a = Purchases::save($db, ['type' => 'FC', 'date' => '2025-04-05', 'third_party' => $f, 'supplier_doc' => 'A1', 'register' => true, 'lines' => [['description' => 'Combustível viatura ligeira', 'price' => '10 000', 'vat_code' => 'DND', 'account' => '6268']]]);
        same(1150000, (int) $a['total_cents']);
        same(['221' => [0, 1150000], '6268' => [1150000, 0]], entrySums($db, (int) $a['entry_id']), 'sem 2432; o IVA vai para o gasto');
        $b = Purchases::save($db, ['type' => 'FC', 'date' => '2025-04-06', 'third_party' => $f, 'supplier_doc' => 'A2', 'register' => true, 'lines' => [['description' => 'Despesa mista', 'price' => '10 000', 'vat_code' => 'D50', 'account' => '6268']]]);
        same(['221' => [0, 1150000], '2432' => [75000, 0], '6268' => [1075000, 0]], entrySums($db, (int) $b['entry_id']));
        $s = Vat::settlement($db, 2025, 4, 4);
        same(75000, $s['dedutivel'], 'só a parte dedutível entra no apuramento');
        $by = array_column($s['by_code'], null, 'vat_code');
        same(1000000, (int) $by['DND']['base'], 'a base do não dedutível aparece no mapa');
        same(0, (int) $by['DND']['vat_ded']);
        same(1000000, (int) $by['D50']['base']);
        same(75000, (int) $by['D50']['vat_ded']);
    },
    'compras: autoliquidação liquida e deduz o IVA; o fornecedor recebe só o valor sem IVA' => function () {
        [$db] = salesSetup();
        $f = supplier($db);
        Vat::saveCode($db, ['code' => 'AUTO', 'name' => 'Autoliquidação 15%', 'kind' => 'dedutivel', 'rate' => '15', 'reverse_charge' => '1', 'new' => '1']);
        $p = Purchases::save($db, ['type' => 'FC', 'date' => '2025-04-05', 'third_party' => $f, 'supplier_doc' => 'INV-77', 'register' => true, 'lines' => [['description' => 'Licença de software (estrangeiro)', 'price' => '10 000', 'vat_code' => 'AUTO', 'account' => '6268']]]);
        same(1000000, (int) $p['total_cents'], 'o fornecedor não cobra IVA');
        same(['221' => [0, 1000000], '2432' => [150000, 0], '2433' => [0, 150000], '6268' => [1000000, 0]], entrySums($db, (int) $p['entry_id']));
        $s = Vat::settlement($db, 2025, 4, 4);
        same(150000, $s['liquidado']);
        same(150000, $s['dedutivel']);
        $by = array_column($s['by_code'], null, 'vat_code');
        same(1000000, (int) $by['AUTO']['base'], 'base contada uma vez');
        same(150000, (int) $by['AUTO']['vat_liq']);
        same(150000, (int) $by['AUTO']['vat_ded']);
    },
    'compras: retenção na fonte ao fornecedor retida no pagamento (242); despesa paga com retenção' => function () {
        [$db] = salesSetup();
        $f = supplier($db);
        $fc = Purchases::save($db, ['type' => 'FC', 'date' => '2025-04-05', 'third_party' => $f, 'supplier_doc' => 'R1', 'register' => true,
            'lines' => [['description' => 'Honorários', 'price' => '10 000', 'vat_code' => 'DED', 'withholding' => '20', 'account' => '622']]]);
        same(200000, (int) $fc['withholding_cents']);
        same(1150000, (int) $fc['total_cents'], 'a retenção não reduz o total da fatura');
        $half = Purchases::pay($db, ['id' => $fc['id'], 'amount' => '5 750', 'date' => '2025-04-10', 'payment_method' => 'TB']);
        same(100000, (int) $half['withholding_cents'], 'retenção proporcional ao valor liquidado');
        same(['121' => [0, 475000], '221' => [575000, 0], '242' => [0, 100000]], entrySums($db, (int) $half['entry_id']));
        same(575000, Purchases::openAmount($db, (int) $fc['id']));
        $fp = Purchases::save($db, ['type' => 'FP', 'date' => '2025-04-11', 'third_party' => $f, 'supplier_doc' => 'R2', 'payment_method' => 'NU', 'register' => true,
            'lines' => [['description' => 'Serviço pontual', 'price' => '1 000', 'vat_code' => 'ISE', 'withholding' => '10', 'account' => '622']]]);
        same(['111' => [0, 90000], '242' => [0, 10000], '622' => [100000, 0]], entrySums($db, (int) $fp['entry_id']));
    },
    'compras em moeda estrangeira: diferença de câmbio no pagamento; só em faturas em moeda estrangeira' => function () {
        [$db] = salesSetup();
        $f = supplier($db);
        $fc = Purchases::save($db, ['type' => 'FC', 'date' => '2025-04-05', 'third_party' => $f, 'supplier_doc' => 'EU-1', 'register' => true, 'fx_currency' => 'EUR', 'fx_rate' => '110,265',
            'lines' => [['description' => 'Mercadoria importada', 'price' => '110 265', 'vat_code' => 'ISE', 'account' => '311']]]);
        same('EUR', $fc['fx_currency']);
        same(100000, (int) $fc['fx_total_cents'], '1 000,00 EUR');
        $pg = Purchases::pay($db, ['id' => $fc['id'], 'date' => '2025-05-05', 'payment_method' => 'TB', 'cash_paid' => '110 500']);
        same(['121' => [0, 11050000], '221' => [11026500, 0], '698' => [23500, 0]], entrySums($db, (int) $pg['entry_id']), 'perda de câmbio na 698');
        same(0, Purchases::openAmount($db, (int) $fc['id']));
        $cve = Purchases::save($db, ['type' => 'FC', 'date' => '2025-04-05', 'third_party' => $f, 'supplier_doc' => 'CV-1', 'register' => true, 'lines' => [['description' => 'X', 'price' => '1 000', 'vat_code' => 'ISE', 'account' => '311']]]);
        throws(fn() => Purchases::pay($db, ['id' => $cve['id'], 'date' => '2025-05-05', 'payment_method' => 'TB', 'cash_paid' => '900']), 'moeda estrangeira');
        throws(fn() => Purchases::save($db, ['type' => 'FC', 'date' => '2025-04-05', 'third_party' => $f, 'supplier_doc' => 'EU-2', 'fx_currency' => 'EURO', 'fx_rate' => '110', 'lines' => [['description' => 'X', 'price' => '1', 'account' => '311']]]), 'ISO');
    },
    'parâmetros fiscais: taxas em branco até serem definidas; contas validadas' => function () {
        [$db] = salesSetup();
        same(null, FiscalParams::get($db, 'irpc_rate_bp'));
        throws(fn() => FiscalParams::rate($db, 'irpc_rate_bp'), 'Parâmetros fiscais');
        FiscalParams::save($db, ['irpc_rate_bp' => '21,5', 'acc_fx_loss' => '698']);
        same(2150, FiscalParams::rate($db, 'irpc_rate_bp'));
        throws(fn() => FiscalParams::save($db, ['acc_fx_gain' => '78']), 'não é de movimento');
        throws(fn() => FiscalParams::save($db, ['inps_employee_bp' => '150']), 'entre 0 e 100');
    },
    'vendas: retenção na fonte nas linhas (XML com IR), recibo com valor retido (241) e fatura-recibo com retenção' => function () {
        [$db, $cli] = efaturaSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true,
            'lines' => [['description' => 'Consultoria', 'qty' => '1', 'price' => '10 000', 'vat_code' => 'NOR', 'withholding' => '20']]]);
        same(200000, (int) $ft['withholding_cents']);
        same(1150000, (int) $ft['total_cents'], 'o total a pagar não desconta a retenção (manual da e-Fatura)');
        $xml = assertValid($db, (int) $ft['id'], 'FT com retenção');
        check(str_contains($xml, 'TaxTypeCode="IR"') && str_contains($xml, '<WithholdingTaxTotalAmount>2000</WithholdingTaxTotalAmount>'), 'XML com IR e total de retenção');
        $rc = Sales::pay($db, (int) $ft['id'], ['date' => '2025-04-10', 'payment_method' => 'TB']);
        same(200000, (int) $rc['withholding_cents'], 'retenção proposta pela fatura');
        same(['121' => [950000, 0], '211' => [0, 1150000], '241' => [200000, 0]], entrySums($db, (int) $rc['entry_id']));
        same(0, Sales::openAmount($db, (int) $ft['id']));
        $fr = Sales::save($db, ['type' => 'FR', 'date' => '2025-04-11', 'third_party' => $cli, 'payment_method' => 'NU', 'issue' => true,
            'lines' => [['description' => 'Formação', 'qty' => '1', 'price' => '1 000', 'vat_code' => 'NOR', 'withholding' => '10']]]);
        same(['111' => [105000, 0], '241' => [10000, 0], '2433' => [0, 15000], '711' => [0, 100000]], entrySums($db, (int) $fr['entry_id']));
        assertValid($db, (int) $fr['id'], 'FR com retenção');
    },
    'vendas: devolução a cliente de saldo a favor (NC sobre fatura paga) repõe a dívida a zero' => function () {
        [$db, $cli, $prod] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '2']]]);
        Sales::pay($db, (int) $ft['id'], ['date' => '2025-04-03', 'payment_method' => 'TB']);
        Sales::save($db, ['type' => 'NC', 'date' => '2025-04-04', 'origin_id' => $ft['id'], 'issue_reason' => '2', 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        same(-97750, Sales::openAmount($db, (int) $ft['id']), 'saldo a favor do cliente');
        throws(fn() => Sales::refund($db, (int) $ft['id'], ['amount' => '2 000', 'date' => '2025-04-05']), 'saldo a favor');
        $dc = Sales::refund($db, (int) $ft['id'], ['date' => '2025-04-05', 'payment_method' => 'TB']);
        same('DC 2025/1', $dc['doc_no']);
        same(null, $dc['efatura_status'], 'documento interno, não vai à e-Fatura');
        same(['121' => [0, 97750], '211' => [97750, 0]], entrySums($db, (int) $dc['entry_id']));
        same(0, Sales::openAmount($db, (int) $ft['id']));
        throws(fn() => Sales::refund($db, (int) $ft['id'], []), 'não tem saldo');
        $st = Sales::statement($db, $cli, '2025-01-01', '2025-12-31');
        same(0, $st['closing'], 'extrato do cliente a zero');
    },
    'vendas: moeda alternativa informativa (XML com PayableAlternativeAmount) e diferença de câmbio no recebimento' => function () {
        [$db, $cli] = efaturaSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'fx_currency' => 'EUR', 'fx_rate' => '110,265',
            'lines' => [['description' => 'Serviço a cliente com pagamento em euros', 'qty' => '1', 'price' => '110 265', 'vat_code' => 'ISE', 'exemption' => '13']]]);
        same('EUR', $ft['fx_currency']);
        $xml = assertValid($db, (int) $ft['id'], 'FT com moeda alternativa');
        check(str_contains($xml, 'CurrencyCode="EUR"') && str_contains($xml, 'ExchangeRate="110.265"'), 'XML com moeda alternativa');
        $rc = Sales::pay($db, (int) $ft['id'], ['date' => '2025-05-02', 'payment_method' => 'TB', 'cash_received' => '111 000']);
        same(['121' => [11100000, 0], '211' => [0, 11026500], '788' => [0, 73500]], entrySums($db, (int) $rc['entry_id']), 'ganho de câmbio');
        throws(fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-04-03', 'third_party' => $cli, 'fx_currency' => 'EUR', 'lines' => [['description' => 'X', 'price' => '1', 'vat_code' => 'NOR']]]), 'câmbio');
    },
    'adiantamentos: fatura-recibo de adiantamento com IVA (218), dedução na fatura final, XML válido e limites' => function () {
        [$db, $cli] = efaturaSetup();
        $adv = Sales::save($db, ['type' => 'FR', 'date' => '2025-04-01', 'third_party' => $cli, 'payment_method' => 'TB', 'is_advance' => true, 'issue' => true,
            'lines' => [['description' => 'Adiantamento — encomenda 25/04', 'qty' => '1', 'price' => '30 000', 'vat_code' => 'NOR']]]);
        same(['121' => [3450000, 0], '218' => [0, 3000000], '2433' => [0, 450000]], entrySums($db, (int) $adv['entry_id']), 'adiantamento na 218 com IVA');
        assertValid($db, (int) $adv['id'], 'FR de adiantamento');
        same(1, count(Sales::openAdvances($db, $cli)));
        throws(fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-04-20', 'third_party' => $cli, 'lines' => [
            ['description' => 'Encomenda', 'qty' => '1', 'price' => '100 000', 'vat_code' => 'NOR'],
            ['description' => 'Dedução', 'qty' => '1', 'price' => '40 000', 'vat_code' => 'NOR', 'line_type' => 'D', 'advance_doc_id' => $adv['id']]]]), 'ainda por deduzir');
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-20', 'third_party' => $cli, 'issue' => true, 'lines' => [
            ['description' => 'Encomenda 25/04', 'qty' => '1', 'price' => '100 000', 'vat_code' => 'NOR'],
            ['description' => 'Dedução do adiantamento ' . $adv['doc_no'], 'qty' => '1', 'price' => '30 000', 'vat_code' => 'NOR', 'line_type' => 'D', 'advance_doc_id' => $adv['id']]]]);
        same(7000000, (int) $ft['net_cents']);
        same(1050000, (int) $ft['vat_cents']);
        same(8050000, (int) $ft['total_cents'], 'o cliente deve só o resto');
        same(['211' => [8050000, 0], '218' => [3000000, 0], '2433' => [0, 1050000], '711' => [0, 10000000]], entrySums($db, (int) $ft['entry_id']));
        $xml = assertValid($db, (int) $ft['id'], 'FT com dedução de adiantamento');
        check(str_contains($xml, 'LineTypeCode="D"'), 'linha de dedução no XML');
        same([], Sales::openAdvances($db, $cli), 'adiantamento totalmente deduzido');
        check(str_contains((string) Sales::get($db, (int) $adv['id'])['cancel_block'], 'deduzido'), 'adiantamento deduzido não se anula');
        $by = array_column(Vat::settlement($db, 2025, 4, 4)['by_code'], null, 'vat_code');
        same(1500000, (int) $by['NOR']['vat_liq'], 'IVA total da operação: 4 500 no adiantamento + 10 500 na final');
    },
    'estimativa de IRPC: exige a taxa, abate retenções sofridas, lança 812/241 uma vez e entra no fecho' => function () {
        [$db, $cli] = salesSetup();
        // demoCompany: vendas 100 000 (721) − energia 20 000 (624) → RAI 80 000
        Sales::save($db, ['type' => 'FR', 'date' => '2025-04-02', 'third_party' => $cli, 'payment_method' => 'NU', 'issue' => true,
            'lines' => [['description' => 'Serviço', 'qty' => '1', 'price' => '10 000', 'vat_code' => 'NOR', 'withholding' => '10', 'account' => '721']]]);
        $p = \Ideia\Closing::irpcPreview($db, 2025, ['additions' => '5 000', 'deductions' => '15 000']);
        same(9000000, $p['rai']);
        same(8000000, $p['base']);
        same(null, $p['tax'], 'sem taxa definida não calcula');
        throws(fn() => \Ideia\Closing::irpcPost($db, 2025), 'Parâmetros fiscais');
        FiscalParams::save($db, ['irpc_rate_bp' => '20']);
        $p = \Ideia\Closing::irpcPreview($db, 2025, ['additions' => '5 000', 'deductions' => '15 000']);
        same(1600000, $p['tax']);
        same(100000, $p['prepaid'], 'retenção de 10% sobre 10 000 já sofrida');
        same(1500000, $p['to_pay']);
        $e = \Ideia\Closing::irpcPost($db, 2025, ['additions' => '5 000', 'deductions' => '15 000']);
        same(['241' => [0, 1600000], '812' => [1600000, 0]], entrySums($db, (int) $e['id']));
        throws(fn() => \Ideia\Closing::irpcPost($db, 2025), 'já foi lançada');
        \Ideia\Closing::closeYear($db, 2025);
        $rl = -(int) $db->value("SELECT COALESCE(SUM(debit_cents-credit_cents),0) FROM v_movements WHERE fiscal_year = 2025 AND account = '818'");
        same(9000000 - 1600000, $rl, 'resultado líquido depois do imposto estimado');
    },
    'salários: taxas obrigatórias, processamento, lançamento SAL, pagamento, anulação e recibo' => function () {
        [$db] = salesSetup();
        $a = \Ideia\Payroll::saveEmployee($db, ['name' => 'Ana Lopes', 'nif' => '123456789', 'inps_number' => '1001', 'base' => '60 000', 'allowance' => '5 000', 'irps' => '10']);
        \Ideia\Payroll::saveEmployee($db, ['name' => 'Rui Tavares', 'base' => '40 000', 'allowance' => '4 000', 'allowance_taxable' => '0', 'irps_mode' => 'taxa']); // v0.10: modo taxa sem taxa = IRPS só indicado à mão
        throws(fn() => \Ideia\Payroll::create($db, 2025, 4), 'Parâmetros fiscais');
        FiscalParams::save($db, ['inps_employee_bp' => '8', 'inps_employer_bp' => '16']);
        $r = \Ideia\Payroll::create($db, 2025, 4);
        same(2, count($r['lines']));
        $ana = array_values(array_filter($r['lines'], fn($l) => $l['name'] === 'Ana Lopes'))[0];
        same(6500000, (int) $ana['gross_cents']);
        same(520000, (int) $ana['inps_employee_cents'], '8% de 65 000');
        same(650000, (int) $ana['irps_cents'], 'IRPS pela taxa da ficha');
        same(5330000, (int) $ana['net_cents']);
        $rui = array_values(array_filter($r['lines'], fn($l) => $l['name'] === 'Rui Tavares'))[0];
        same(320000, (int) $rui['inps_employee_cents'], 'subsídio fora da base: 8% de 40 000');
        $r = \Ideia\Payroll::updateLine($db, (int) $rui['id'], ['other' => '2 000', 'absence' => '1 000', 'irps' => '1 500']);
        $rui = array_values(array_filter($r['lines'], fn($l) => $l['name'] === 'Rui Tavares'))[0];
        same(4500000, (int) $rui['gross_cents']);
        same(150000, (int) $rui['irps_cents'], 'IRPS indicado à mão');
        // alterar só outro campo não transforma o IRPS calculado em manual (defeito visto no browser)
        $r = \Ideia\Payroll::updateLine($db, (int) $ana['id'], ['other' => '2 000']);
        $ana2 = array_values(array_filter($r['lines'], fn($l) => $l['name'] === 'Ana Lopes'))[0];
        same(670000, (int) $ana2['irps_cents'], 'IRPS recalculado: 10% de 67 000');
        $r = \Ideia\Payroll::updateLine($db, (int) $rui['id'], ['absence' => '0']);
        $rui = array_values(array_filter($r['lines'], fn($l) => $l['name'] === 'Rui Tavares'))[0];
        same(150000, (int) $rui['irps_cents'], 'IRPS manual mantém-se quando se altera outro campo');
        $r = \Ideia\Payroll::updateLine($db, (int) $rui['id'], ['irps' => '']);
        $rui = array_values(array_filter($r['lines'], fn($l) => $l['name'] === 'Rui Tavares'))[0];
        same(0, (int) $rui['irps_cents'], 'sem taxa na ficha e IRPS apagado → 0');
        $r = \Ideia\Payroll::updateLine($db, (int) $rui['id'], ['irps' => '1 500']);
        $r = \Ideia\Payroll::updateLine($db, (int) $ana['id'], ['other' => '0']);
        throws(fn() => \Ideia\Payroll::create($db, 2025, 4), 'Já existe');
        $r = \Ideia\Payroll::post($db, (int) $r['id']);
        $t = $r['totals'];
        same(['231' => [0, $t['net']], '242' => [0, $t['irps']], '245' => [0, $t['inps_employee'] + $t['inps_employer']], '632' => [$t['gross'], 0], '635' => [$t['inps_employer'], 0]],
            entrySums($db, (int) $r['entry_id']));
        throws(fn() => Ledger::reverseManual($db, (int) $r['entry_id']), 'processamento de salários');
        $r = \Ideia\Payroll::unpost($db, (int) $r['id']);
        same('rascunho', $r['status']);
        $r = \Ideia\Payroll::post($db, (int) $r['id']);
        $r = \Ideia\Payroll::pay($db, (int) $r['id'], ['date' => '2025-04-30', 'payment_method' => 'TB']);
        same(['121' => [0, $t['net']], '231' => [$t['net'], 0]], entrySums($db, (int) $r['payment_entry_id']));
        throws(fn() => \Ideia\Payroll::unpost($db, (int) $r['id']), 'já foram pagos');
        $html = \Ideia\Payroll::payslipHtml($db, (int) $ana['id']);
        check(str_contains($html, 'Ana Lopes') && str_contains($html, '53 300,00'), 'recibo com o líquido');
        check(Ledger::verifyChain($db)['ok']);
    },
];
