<?php
use Ideia\Recurring;
use Ideia\Reminders;
use Ideia\Sales;

return [
    'avenças: datas dos períodos, último dia do mês e textos do período' => function () {
        same('2025-02-28', Recurring::addMonths('2025-01-31', 1, 31));
        same('2025-03-31', Recurring::addMonths('2025-02-28', 1, 31));
        same('2026-01-15', Recurring::addMonths('2025-10-15', 3, 15));
        same('2026-01-01', Recurring::addMonths('2025-01-01', 12, 1));
        same('maio de 2025', Recurring::periodText('2025-05-01', 1));
        same('novembro de 2025 a janeiro de 2026', Recurring::periodText('2025-11-01', 3));
        same('Avença de maio/2025', Recurring::fill('Avença de {mes}/{ano}', '2025-05-10', 1));
    },
    'avenças: validação como numa fatura e total guardado' => function () {
        [$db, $cli, $prod, $serv] = salesSetup();
        throws(fn() => Recurring::save($db, ['name' => '', 'third_party' => $cli, 'next_date' => '2025-05-01', 'lines' => [['description' => 'X', 'price' => '100']]]), 'nome');
        throws(fn() => Recurring::save($db, ['name' => 'A', 'next_date' => '2025-05-01', 'lines' => [['description' => 'X', 'price' => '100']]]), 'cliente');
        throws(fn() => Recurring::save($db, ['name' => 'A', 'third_party' => $cli, 'next_date' => '2025-05-01', 'frequency' => 5, 'lines' => [['description' => 'X', 'price' => '100']]]), 'Periodicidade');
        throws(fn() => Recurring::save($db, ['name' => 'A', 'third_party' => $cli, 'next_date' => '2025-05-01', 'lines' => []]), 'pelo menos uma linha');
        // isenção sem motivo: a mesma regra da fatura, e nada fica gravado do ensaio
        throws(fn() => Recurring::save($db, ['name' => 'A', 'third_party' => $cli, 'next_date' => '2025-05-01', 'lines' => [['description' => 'X', 'price' => '100', 'vat_code' => 'ISE']]]), 'motivo de isenção');
        same(0, (int) $db->value('SELECT COUNT(*) FROM sales_docs'), 'o ensaio de validação não deixa rascunhos');
        $r = Recurring::save($db, ['name' => 'Avença contabilidade', 'third_party' => $cli, 'next_date' => '2025-05-01', 'frequency' => 1,
            'notes' => 'Serviços de {periodo}', 'lines' => [['description' => 'Contabilidade {mes} {ano}', 'qty' => '1', 'price' => '10 000,00']]]);
        same(1150000, (int) $r['total_cents'], 'total com IVA 15%');
        same(1, (int) $r['day']);
        same(0, (int) $db->value('SELECT COUNT(*) FROM sales_docs'));
        $s = Recurring::summary($db, '2025-05-01');
        same(1, $s['due']);
        same(1150000, $s['monthly_cents']);
    },
    'avenças: gerar rascunhos dos períodos em atraso sem duplicar, emitir e terminar na data de fim' => function () {
        [$db, $cli, $prod, $serv] = salesSetup();
        $r = Recurring::save($db, ['name' => 'Avença', 'third_party' => $cli, 'next_date' => '2025-03-01', 'end_date' => '2025-05-31', 'due_days' => '10',
            'notes' => 'Período: {periodo}', 'lines' => [['description' => 'Assistência {mes}', 'price' => '5 000,00']]]);
        throws(fn() => Recurring::generate($db, ['date' => date('Y-m-d', strtotime('+2 days'))]), 'data futura');
        $g = Recurring::generate($db, ['date' => '2025-04-10']);
        same(2, count($g['created']), 'março e abril');
        same([], $g['errors']);
        $docs = $db->all('SELECT * FROM sales_docs WHERE recurring_id = ? ORDER BY id', [$r['id']]);
        same('rascunho', $docs[0]['status']);
        same('2025-04-10', $docs[0]['date']);
        same('2025-04-20', $docs[0]['due_date'], 'prazo de 10 dias');
        same('Período: março de 2025', $docs[0]['notes']);
        same('Assistência abril', $db->value('SELECT description FROM sales_doc_lines WHERE doc_id = ?', [$docs[1]['id']]));
        same('2025-05-01', $db->value('SELECT next_date FROM sales_recurring WHERE id = ?', [$r['id']]));
        // gerar outra vez no mesmo dia não duplica
        same(0, count(Recurring::generate($db, ['date' => '2025-04-10'])['created']));
        // emitir os rascunhos gerados
        $i = Recurring::issueDrafts($db);
        same(2, count($i['issued']));
        same('FT 2025/1', $i['issued'][0]['doc_no']);
        // maio é o último período; junho já não
        $g = Recurring::generate($db, ['date' => '2025-06-15', 'issue' => true]);
        same(1, count($g['created']));
        same('emitido', $g['created'][0]['status']);
        same('FT 2025/3', $g['created'][0]['doc_no']);
        same(0, count(Recurring::generate($db, ['date' => '2025-07-15'])['created']));
        $l = Recurring::list($db, '2025-07-15')[0];
        same(true, $l['finished']);
        same(3, (int) $l['docs']);
        same('FT 2025/3', $l['last_doc_no']);
    },
    'avenças: um erro numa avença não trava as outras e a emissão falhada fica em rascunho' => function () {
        [$db, $cli, $prod, $serv] = salesSetup();
        $semNif = (int) \Ideia\Ledger::saveThirdParty($db, ['name' => 'Cliente sem NIF', 'kind' => 'C'])['id'];
        $a = Recurring::save($db, ['name' => 'FR sem NIF', 'third_party' => $semNif, 'doc_type' => 'FR', 'next_date' => '2025-04-01', 'lines' => [['description' => 'Serviço', 'price' => '1000']]]);
        $b = Recurring::save($db, ['name' => 'Normal', 'third_party' => $cli, 'next_date' => '2025-04-01', 'lines' => [['description' => 'Serviço', 'price' => '2000']]]);
        $g = Recurring::generate($db, ['date' => '2025-04-02', 'issue' => true]);
        same(2, count($g['created']));
        same(1, count($g['errors']));
        check(str_contains($g['errors'][0]['message'], 'NIF'), 'a fatura-recibo exige NIF: ' . $g['errors'][0]['message']);
        same('rascunho', $db->value('SELECT status FROM sales_docs WHERE recurring_id = ?', [$a['id']]));
        same('emitido', $db->value('SELECT status FROM sales_docs WHERE recurring_id = ?', [$b['id']]));
        // inativa: não gera; apagar mantém os documentos
        $cur = Recurring::get($db, (int) $b['id']);
        Recurring::save($db, ['active' => '0'] + $cur);
        same(0, count(Recurring::generate($db, ['date' => '2025-06-02', 'ids' => [$b['id']]])['created']), 'inativa não gera');
        Recurring::delete($db, (int) $b['id']);
        same(1, (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'emitido'"), 'apagar a avença mantém os documentos');
    },
    'lembretes: faturas vencidas, nível que sobe, registo sem duplicar e carta' => function () {
        [$db, $cli, $prod, $serv] = salesSetup();
        $db->setMeta('company_bank', 'CV64 0003 0000 1234 5678 9012 3');
        $db->run("UPDATE third_parties SET email = 'cliente@exemplo.cv' WHERE id = ?", [$cli]);
        $f1 = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-01', 'due_date' => '2025-04-30', 'third_party' => $cli, 'issue' => true, 'lines' => [['description' => 'Serviço', 'price' => '1000']]]);
        $f2 = Sales::save($db, ['type' => 'FT', 'date' => '2025-05-01', 'due_date' => '2025-07-31', 'third_party' => $cli, 'issue' => true, 'lines' => [['description' => 'Serviço', 'price' => '500']]]);
        $p = Reminders::preview($db, $cli, '2025-06-10');
        same(1, count($p['docs']), 'só a fatura vencida');
        same($f1['doc_no'], $p['docs'][0]['doc_no']);
        same(1, $p['level']);
        check(str_contains($p['body'], $f1['doc_no']) && str_contains($p['body'], 'CV64 0003') && str_contains($p['body'], \Ideia\Money::format(115000)), 'mensagem com fatura, valor e IBAN: ' . $p['body']);
        same(1, Reminders::summary($db, '2025-06-10')['due']);
        Reminders::record($db, ['third_party' => $cli, 'date' => '2025-06-10']);
        Reminders::record($db, ['third_party' => $cli, 'date' => '2025-06-10']); // abrir o email duas vezes
        same(1, (int) $db->value('SELECT COUNT(*) FROM sales_reminders'));
        same(0, Reminders::summary($db, '2025-06-20')['due'], 'lembrado há menos de 15 dias');
        same(1, Reminders::summary($db, '2025-06-30')['due']);
        $p2 = Reminders::preview($db, $cli, '2025-06-30');
        same(2, $p2['level']);
        check(str_contains($p2['subject'], 'Segundo aviso'), $p2['subject']);
        Reminders::record($db, ['third_party' => $cli, 'date' => '2025-06-30', 'channel' => 'carta']);
        same(3, Reminders::preview($db, $cli, '2025-07-15')['level']);
        $last = Reminders::lastByParty($db)[$cli];
        same('2025-06-30', $last['date']);
        same(2, $last['count']);
        $html = Reminders::letterHtml($db, $cli, '2025-07-15');
        check(str_contains($html, 'Último aviso') && str_contains($html, $f1['doc_no']) && !str_contains($html, $f2['doc_no']), 'carta com as faturas vencidas');
        // pago: deixa de haver o que lembrar
        Sales::pay($db, (int) $f1['id'], ['date' => '2025-07-16', 'payment_method' => 'NU']);
        throws(fn() => Reminders::record($db, ['third_party' => $cli, 'date' => '2025-07-16']), 'não tem faturas vencidas');
    },
];
