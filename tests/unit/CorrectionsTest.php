<?php
/**
 * Correções do relatório de testes funcionais de 2026-11-28 (docs/BUG_REPORT_2026-11-28_testes-funcionais.md):
 * anulação de documentos fiscais, várias notas de crédito, estorno manual, mapa do IVA, hash v2, conta de caixa/banco
 * e conta de rendimentos das vendas.
 */
use Ideia\Sales;
use Ideia\Purchases;
use Ideia\Ledger;
use Ideia\Vat;

return [
    'anular: documento autorizado na e-Fatura não se anula (usa-se nota de crédito)' => function () {
        [$db, $cli, $prod] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '2']]]);
        $db->run("UPDATE sales_docs SET efatura_status = 'autorizado' WHERE id = ?", [$ft['id']]);
        check(str_contains((string) Sales::get($db, (int) $ft['id'])['cancel_block'], 'comunicado à DNRE'), 'o ecrã recebe o motivo');
        throws(fn() => Sales::cancel($db, (int) $ft['id'], 'erro'), 'nota de crédito');
        $nc = Sales::save($db, ['type' => 'NC', 'date' => '2025-04-03', 'origin_id' => $ft['id'], 'issue_reason' => '2', 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '2']]]);
        same('emitido', $nc['status'], 'a nota de crédito continua possível');
    },
    'anular: IVA do mês já apurado ou período bloqueado impedem a anulação (vendas e compras)' => function () {
        [$db, $cli, $prod] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        $sup = Ledger::saveThirdParty($db, ['name' => 'Fornecedor', 'nif' => '200000019', 'kind' => 'F'])['id'];
        $fc = Purchases::save($db, ['type' => 'FC', 'date' => '2025-04-05', 'third_party' => $sup, 'supplier_doc' => 'A1', 'register' => true, 'lines' => [['description' => 'X', 'price' => '1000', 'account' => '6268']]]);
        Vat::postSettlement($db, 2025, 4, 4);
        throws(fn() => Sales::cancel($db, (int) $ft['id'], 'erro'), 'já foi apurado');
        throws(fn() => Purchases::cancel($db, (int) $fc['id'], 'erro'), 'já foi apurado');
        $ft2 = Sales::save($db, ['type' => 'FT', 'date' => '2025-05-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        Ledger::lockPeriod($db, 2025, '2025-05-31');
        throws(fn() => Sales::cancel($db, (int) $ft2['id'], 'erro'), 'bloqueado');
    },
    'anular: fatura com nota de débito ativa não se anula; erro imediato anula-se' => function () {
        [$db, $cli, $prod] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        Sales::save($db, ['type' => 'ND', 'date' => '2025-04-10', 'origin_id' => $ft['id'], 'third_party' => $cli, 'issue_reason' => 'DD', 'issue' => true,
            'lines' => [['description' => 'Juros', 'price' => '100', 'vat_code' => 'ISE', 'exemption' => '15', 'account' => '791']]]);
        throws(fn() => Sales::cancel($db, (int) $ft['id'], 'erro'), 'notas de débito');
        $ft2 = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-11', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        same('anulado', Sales::cancel($db, (int) $ft2['id'], 'cliente errado')['status']);
    },
    'notas de crédito: várias sobre a mesma fatura, rascunho com o que falta e limite na emissão' => function () {
        [$db, $cli, $prod] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '10']]]);
        $d1 = Sales::derive($db, (int) $ft['id'], 'NC', 'credit');
        same(10000, (int) $d1['lines'][0]['qty_milli'], 'primeira NC propõe as 10 unidades');
        $nc1 = Sales::save($db, ['id' => $d1['id'], 'date' => '2025-04-05', 'issue_reason' => '2', 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '3']]]);
        same('emitido', $nc1['status']);
        $d2 = Sales::derive($db, (int) $ft['id'], 'NC', 'credit');
        same(7000, (int) $d2['lines'][0]['qty_milli'], 'segunda NC propõe só as 7 por creditar');
        same(Sales::openAmount($db, (int) $ft['id']), (int) $d2['credit_info']['remaining'], 'mostra o valor ainda por creditar');
        throws(fn() => Sales::save($db, ['id' => $d2['id'], 'date' => '2025-04-06', 'issue_reason' => '2', 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '8']]]), 'ainda por creditar');
        same('rascunho', Sales::get($db, (int) $d2['id'])['status'], 'o rascunho fica para corrigir');
        $nc2 = Sales::save($db, ['id' => $d2['id'], 'date' => '2025-04-06', 'issue_reason' => '2', 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '7']]]);
        same('emitido', $nc2['status']);
        same(0, Sales::openAmount($db, (int) $ft['id']));
        throws(fn() => Sales::derive($db, (int) $ft['id'], 'NC', 'credit'), 'totalmente creditada');
    },
    'estorno manual: recusado em lançamentos gerados por documentos; permitido em manuais e apuramento do IVA' => function () {
        [$db, $cli, $prod] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        same('venda', Ledger::getEntry($db, (int) $ft['entry_id'])['origin_doc']['kind']);
        throws(fn() => Ledger::reverseManual($db, (int) $ft['entry_id']), 'documento de venda');
        $m = Ledger::saveEntry($db, ['date' => '2025-04-03', 'journal' => 'DIV', 'description' => 'Manual', 'validate' => true, 'lines' => [['account' => '111', 'debit' => '10'], ['account' => '51', 'credit' => '10']]]);
        same('validado', Ledger::reverseManual($db, (int) $m['id'])['status']);
        $apu = Vat::postSettlement($db, 2025, 4, 4);
        same('validado', Ledger::reverseManual($db, (int) $apu['id'])['status'], 'apuramento do IVA estorna-se para refazer');
        same('anulado', Sales::cancel($db, (int) $ft['id'], 'erro')['status'], 'a anulação do documento continua a estornar');
    },
    'mapa do IVA por código: operações isentas com IVA zero' => function () {
        [$db, $cli, $prod, $serv] = salesSetup();
        Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $serv['id'], 'qty' => '1'], ['item_id' => $prod['id'], 'qty' => '1']]]);
        $by = array_column(Vat::settlement($db, 2025, 4, 4)['by_code'], null, 'vat_code');
        same(200000, (int) $by['ISE']['base']);
        same(0, (int) $by['ISE']['vat'], 'isento não tem IVA');
        same(12750, (int) $by['NOR']['vat']);
    },
    'hash v2: alteração do IVA de uma linha e das linhas de uma fatura é detetada; lançamentos v1 continuam válidos' => function () {
        [$db, $cli, $prod] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        check(Ledger::verifyChain($db)['ok'], 'cadeia íntegra (lançamentos v2 de salesSetup)');
        $line = (int) $db->value("SELECT id FROM entry_lines WHERE entry_id = ? AND account = '2433'", [$ft['entry_id']]);
        outsideEdit($db, 'UPDATE entry_lines SET vat_base_cents = 1 WHERE id = ?', [$line]);
        check(!Ledger::verifyChain($db)['ok'], 'base de IVA alterada é detetada');
        outsideEdit($db, 'UPDATE entry_lines SET vat_base_cents = 85000 WHERE id = ?', [$line]);
        check(Ledger::verifyChain($db)['ok']);
        outsideEdit($db, "UPDATE sales_doc_lines SET description = 'Trocado' WHERE doc_id = ?", [$ft['id']]);
        check(!Sales::verifyChain($db)['ok'], 'linha da fatura alterada é detetada');
        outsideEdit($db, "UPDATE sales_doc_lines SET description = 'Cimento 50 kg' WHERE doc_id = ?", [$ft['id']]);
        check(Sales::verifyChain($db)['ok']);
        // ficheiros antigos: lançamentos com hash v1 continuam a verificar-se com o cálculo antigo
        $prev = '';
        foreach ($db->all("SELECT id FROM entries WHERE status = 'validado' ORDER BY validated_seq") as $r) {
            $e = Ledger::getEntry($db, (int) $r['id']);
            $h = Ledger::hashEntry($e, $prev, 1);
            outsideEdit($db, 'UPDATE entries SET hash = ?, prev_hash = ?, hash_v = 1 WHERE id = ?', [$h, $prev, $r['id']]);
            $prev = $h;
        }
        check(Ledger::verifyChain($db)['ok'], 'cadeia v1 aceite');
    },
    'conta de caixa/banco: escolhida no documento, por omissão configurável e erro claro com subcontas' => function () {
        [$db, $cli, $prod] = salesSetup();
        Ledger::saveAccount($db, ['code' => '1221', 'name' => 'BCA', 'new' => true]);
        Ledger::saveAccount($db, ['code' => '1222', 'name' => 'CECV', 'new' => true]);
        $fr = Sales::save($db, ['type' => 'FR', 'date' => '2025-04-02', 'third_party' => $cli, 'payment_method' => 'TB', 'cash_account' => '1222', 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        same('1222', Ledger::getEntry($db, (int) $fr['entry_id'])['lines'][0]['account']);
        $db->setMeta('sales_bank_account', '122');
        throws(fn() => Sales::save($db, ['type' => 'FR', 'date' => '2025-04-02', 'third_party' => $cli, 'payment_method' => 'TB', 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]), 'Empresa e cópias');
        $db->setMeta('sales_bank_account', '1221');
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-03', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']]]);
        $rc = Sales::pay($db, (int) $ft['id'], ['date' => '2025-04-04', 'payment_method' => 'TB', 'amount' => '100,00']);
        same('1221', Ledger::getEntry($db, (int) $rc['entry_id'])['lines'][0]['account'], 'usa a conta por omissão');
        throws(fn() => Sales::pay($db, (int) $ft['id'], ['date' => '2025-04-04', 'payment_method' => 'TB', 'cash_account' => '211']), 'caixa ou banco');
        $sup = Ledger::saveThirdParty($db, ['name' => 'Fornecedor', 'nif' => '200000019', 'kind' => 'F'])['id'];
        $fc = Purchases::save($db, ['type' => 'FC', 'date' => '2025-04-05', 'third_party' => $sup, 'supplier_doc' => 'A1', 'register' => true, 'lines' => [['description' => 'X', 'price' => '1000', 'account' => '6268']]]);
        $pg = Purchases::pay($db, ['id' => $fc['id'], 'date' => '2025-04-06', 'payment_method' => 'TB', 'cash_account' => '1222']);
        same('1222', Ledger::getEntry($db, (int) $pg['entry_id'])['lines'][1]['account']);
    },
    'vendas: só contas de rendimentos (classe 7)' => function () {
        [$db, $cli] = salesSetup();
        throws(fn() => Sales::saveItem($db, ['name' => 'Errado', 'price' => '10', 'account' => '111']), 'não é de rendimentos');
        throws(fn() => Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'lines' => [['description' => 'X', 'price' => '10', 'vat_code' => 'NOR', 'account' => '111']]]), 'não é de rendimentos');
        $ok = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['description' => 'Juros de mora', 'price' => '10', 'vat_code' => 'ISE', 'exemption' => '15', 'account' => '791']]]);
        same('emitido', $ok['status'], 'juros obtidos (791) são aceites');
    },
];
