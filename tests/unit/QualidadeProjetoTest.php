<?php
use Ideia\Api;
use Ideia\Ledger;
use Ideia\PrintPage;
use Ideia\Sales;
use Ideia\SalesPrint;

// Revisão de qualidade do projeto por categoria e por módulo (v0.25.0, docs/13-avaliacao-qualidade.md).
return [
    'páginas para imprimir: sem onclick, um só script (o do hash da política de segurança) e impressão automática pedida' => function () {
        [$db, $cli, $prod] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '2']], 'issue' => true]);
        $pages = [
            'fatura' => SalesPrint::html($db, (int) $ft['id']),
            'extrato' => SalesPrint::statement($db, $cli, 2025, '2025-01-01', '2025-12-31'),
            'lembrete' => \Ideia\Reminders::letterHtml($db, $cli, '2026-12-31', 1, true),
        ];
        foreach ($pages as $name => $html) {
            check(!preg_match('/\son[a-z]+\s*=/i', $html), "{$name}: sem atributos on…= (bloqueados pela política de segurança)");
            preg_match_all('#<script[^>]*>(.*?)</script>#s', $html, $m);
            check($m[1] !== [], "{$name}: tem o script dos botões");
            foreach ($m[1] as $body) {
                same(PrintPage::SCRIPT_BODY, $body, "{$name}: só o script conhecido");
            }
            check(str_contains($html, 'data-print') && (str_contains($html, 'data-close') || $name === 'recibo'), "{$name}: botões ligados pelo script");
        }
        check(str_contains($pages['lembrete'], '<script data-autoprint>'), 'impressão automática pedida no lembrete');
        check(!str_contains($pages['fatura'], 'data-autoprint'), 'fatura sem impressão automática (só com ?autoprint=1)');
        same("'sha256-" . base64_encode(hash('sha256', PrintPage::SCRIPT_BODY, true)) . "'", PrintPage::cspHash());
    },
    'API: listas no lugar de texto e anos fora do calendário são recusados (400), sem avisos do PHP' => function () {
        $db = demoCompany();
        $c = basename($db->path, '.ideia');
        $warnings = [];
        set_error_handler(static function (int $no, string $msg) use (&$warnings): bool {
            $warnings[] = $msg;
            return true;
        });
        try {
            $r = callApi('company.update', ['c' => $c], 'POST', ['name' => ['x']], ['HTTP_X_REQUESTED_WITH' => 'IDEIA']);
        } finally {
            restore_error_handler();
        }
        same(false, $r['ok']);
        same('Pedido com dados inválidos.', $r['error']);
        same([], $warnings, 'nenhum aviso do PHP');
        check($db->meta('company_name') !== 'Array', 'o nome não foi gravado como "Array"');
        $r = callApi('stats.sales', ['c' => $c, 'year' => '99999999']);
        same(false, $r['ok']);
        same('Ano inválido.', $r['error']);
    },
    'terceiros: sem tipo indicado fica cliente (antes: erro interno de base de dados)' => function () {
        $db = demoCompany();
        $t = Ledger::saveThirdParty($db, ['name' => 'Sem tipo']);
        same('C', $t['kind']);
        $t = Ledger::saveThirdParty($db, ['name' => 'Tipo errado', 'kind' => ['F']]);
        same('C', $t['kind']);
    },
    'base de dados: lançamentos validados e documentos emitidos não mudam nem se apagam; o estorno e os estados continuam' => function () {
        [$db, $cli, $prod] = salesSetup();
        $e = Ledger::saveEntry($db, ['date' => '2025-03-15', 'journal' => 'BCO', 'description' => 'Depósito', 'validate' => true,
            'lines' => [['account' => '121', 'debit' => '500'], ['account' => '51', 'credit' => '500']]]);
        throws(fn() => $db->run("UPDATE entries SET description = 'x' WHERE id = ?", [$e['id']]), 'não pode ser alterado');
        throws(fn() => $db->run('UPDATE entry_lines SET debit_cents = 1 WHERE entry_id = ?', [$e['id']]), 'não pode ser alterado');
        throws(fn() => $db->run('DELETE FROM entry_lines WHERE entry_id = ?', [$e['id']]), 'não pode ser alterado');
        throws(fn() => $db->run("INSERT INTO entry_lines(entry_id, line_no, account, debit_cents) VALUES(?, 9, '121', 1)", [$e['id']]), 'não pode ser alterado');
        throws(fn() => $db->run('DELETE FROM entries WHERE id = ?', [$e['id']]), 'não pode ser apagado');
        $rev = Ledger::reverseEntry($db, (int) $e['id'], '2025-03-16');
        check((int) $rev['reverses'] === (int) $e['id'], 'o estorno liga os dois lançamentos');
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '2']], 'issue' => true]);
        throws(fn() => $db->run('UPDATE sales_docs SET total_cents = 1 WHERE id = ?', [$ft['id']]), 'Documento emitido');
        throws(fn() => $db->run("UPDATE sales_doc_lines SET description = 'x' WHERE doc_id = ?", [$ft['id']]), 'Documento emitido');
        throws(fn() => $db->run('DELETE FROM sales_docs WHERE id = ?', [$ft['id']]), 'não pode ser apagado');
        $db->run("UPDATE sales_docs SET efatura_status = 'pendente' WHERE id = ?", [$ft['id']]); // estados continuam livres
        Sales::cancel($db, (int) $ft['id'], 'Erro na quantidade');
        same('anulado', $db->value('SELECT status FROM sales_docs WHERE id = ?', [$ft['id']]));
        same(true, Ledger::verifyChain($db)['ok']);
        // uma proteção tirada fora do programa volta ao abrir o ficheiro
        $db->pdo->exec('DROP TRIGGER entries_validated_no_delete');
        $again = new \Ideia\Db($db->path);
        throws(fn() => $again->run('DELETE FROM entries WHERE id = ?', [$e['id']]), 'não pode ser apagado');
        same(24, (int) $again->meta('schema_version'));
    },
    'e-Fatura: o motivo de contingência "0" (outro motivo) vai no XML como 0, não como 4' => function () {
        [$db, $cli, $prod] = efaturaSetup();
        $db->setMeta('efatura_contingency_reason', '0');
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id'], 'qty' => '1']], 'issue' => true]);
        $xml = \Ideia\Efatura::buildXml($db, (int) $ft['id'], 2);
        check(str_contains($xml, '<ReasonTypeCode>0</ReasonTypeCode>') && str_contains($xml, '<ReasonDescription>'), 'motivo 0 com a descrição');
        same(true, \Ideia\Input::flag('true'));
        same(false, \Ideia\Input::flag('false'));
        same(false, \Ideia\Input::flag(['x']));
        same(true, \Ideia\Input::flag(1));
    },
];
