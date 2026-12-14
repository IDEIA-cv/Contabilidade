<?php
// v0.24.0: Decreto-Lei n.º 79/2020 (regime jurídico da fatura eletrónica): os 6 pontos da análise.
use Ideia\Companies;
use Ideia\Db;
use Ideia\Efatura;
use Ideia\EfaturaFiles;
use Ideia\EfaturaReceived;
use Ideia\Integrity;
use Ideia\Ledger;
use Ideia\Purchases;
use Ideia\Sales;
use Ideia\TechDoc;
use Ideia\Vat;

/** XML "assinado" de teste: o enviado com um bloco ds:Signature antes do fim (o Middleware assina com XAdES-BES). */
function signedOf(string $xml): string
{
    return str_replace('</Dfe>', '<Signature xmlns="http://www.w3.org/2000/09/xmldsig#"><SignedInfo/><SignatureValue>QUJD</SignatureValue></Signature></Dfe>', $xml);
}

/** Middleware de teste: autoriza tudo e guarda os XML enviados por IUD. */
function fakeMiddleware(array &$sent): array
{
    $post = function (string $url, string $zip, array $headers, bool $verify) use (&$sent) {
        $tmp = tempnam(sys_get_temp_dir(), 'z');
        file_put_contents($tmp, $zip);
        $z = new ZipArchive();
        $z->open($tmp);
        $sent[substr($z->getNameIndex(0), 0, 45)] = $z->getFromIndex(0);
        $z->close();
        unlink($tmp);
        return [200, '{"succeeded":true,"messages":[]}'];
    };
    $get = function (string $url, array $headers, bool $verify) use (&$sent) {
        $iud = substr($url, -45);
        return isset($sent[$iud]) ? [200, signedOf($sent[$iud])] : [404, ''];
    };
    return [$post, $get];
}

function cid(Db $db): string
{
    return basename($db->path, '.ideia');
}

const XHR = ['HTTP_X_REQUESTED_WITH' => 'IDEIA'];

return [
    'art. 10.º: na autorização guarda o XML enviado e a resposta, e o XML assinado pedido ao Middleware; o botão XML serve o guardado' => function () {
        [$db, $cli, $prod] = efaturaSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id']]]]);
        $sent = [];
        [$post, $get] = fakeMiddleware($sent);
        $r = Efatura::send($db, [$ft['id']], $post, $get);
        same('autorizado', $r[0]['status']);
        $files = EfaturaFiles::forDoc($db, (int) $ft['id']);
        same(['enviado', 'assinado'], array_column($files, 'kind'));
        $sentXml = $sent[$ft['iud']];
        $stored = $db->one("SELECT * FROM efatura_files WHERE sales_doc_id = ? AND kind = 'enviado'", [$ft['id']]);
        same($sentXml, $stored['xml'], 'o XML guardado é exatamente o enviado');
        same(hash('sha256', $sentXml), $stored['sha256']);
        check(str_contains((string) $stored['response'], 'succeeded'), 'resposta da e-Fatura guardada');
        // o botão XML serve o assinado guardado, não um XML gerado de novo
        $db->setMeta('company_phone', '+238 999 99 99'); // dados mudaram depois da autorização
        same(signedOf($sentXml), EfaturaFiles::issuedXml($db, (int) $ft['id'])['xml']);
        ob_start();
        $_GET = ['action' => 'efatura.xml', 'c' => cid($db), 'id' => $ft['id']];
        $_SERVER = ['REQUEST_METHOD' => 'GET', 'REMOTE_ADDR' => '127.0.0.1'];
        @\Ideia\Api::handle(); // cabeçalhos HTTP já enviados pela linha de comandos
        $out = (string) ob_get_clean();
        same(signedOf($sentXml), $out, 'efatura.xml devolve o XML assinado guardado');
        // nada se altera nem se apaga
        throws(fn() => $db->run("UPDATE efatura_files SET xml = 'x' WHERE id = ?", [$stored['id']]), 'não podem ser alterados');
        throws(fn() => $db->run('DELETE FROM efatura_files WHERE id = ?', [$stored['id']]), 'não podem ser apagados');
        // enviar de novo não duplica
        same('Já tratado.', Efatura::send($db, [$ft['id']], $post, $get)[0]['message']);
        same(2, count(EfaturaFiles::forDoc($db, (int) $ft['id'])));
        same(0, EfaturaFiles::summary($db)['authorized_without_signed']);
    },
    'art. 10.º: sem o XML assinado no Middleware, fica o enviado; obtém-se depois ou carrega-se o da Plataforma (só o deste IUD e assinado)' => function () {
        [$db, $cli, $prod] = efaturaSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id']]]]);
        $other = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id']]]]);
        $sent = [];
        [$post] = fakeMiddleware($sent);
        Efatura::send($db, [$ft['id'], $other['id']], $post, fn() => [404, 'not found']);
        same(['enviado'], array_column(EfaturaFiles::forDoc($db, (int) $ft['id']), 'kind'));
        same(2, EfaturaFiles::summary($db)['authorized_without_signed']);
        same('enviado', EfaturaFiles::issuedXml($db, (int) $ft['id'])['kind']);
        $r = EfaturaFiles::fetchSigned($db, (int) $ft['id'], fn() => throw new RuntimeException('down', Efatura::OFFLINE));
        check(!$r['ok'] && str_contains($r['message'], 'Sem ligação'));
        $r = EfaturaFiles::fetchSigned($db, (int) $ft['id'], fn() => [200, $sent[$ft['iud']]]);
        check(!$r['ok'], 'XML sem assinatura não conta como assinado');
        throws(fn() => EfaturaFiles::attachSigned($db, (int) $ft['id'], 'x.xml', signedOf($sent[$other['iud']])), 'outro documento');
        throws(fn() => EfaturaFiles::attachSigned($db, (int) $ft['id'], 'x.xml', $sent[$ft['iud']]), 'assinatura');
        throws(fn() => EfaturaFiles::attachSigned($db, (int) $ft['id'], 'x.xml', 'isto não é xml'), 'não é um DFE');
        same(true, EfaturaFiles::attachSigned($db, (int) $ft['id'], $ft['iud'] . '.xml', signedOf($sent[$ft['iud']]))['ok']);
        same('assinado', EfaturaFiles::issuedXml($db, (int) $ft['id'])['kind']);
        same(true, EfaturaFiles::fetchSigned($db, (int) $other['id'], fn() => [200, signedOf($sent[$other['iud']])])['ok']);
        same(0, EfaturaFiles::summary($db)['authorized_without_signed']);
        $pending = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id']]]]);
        throws(fn() => EfaturaFiles::fetchSigned($db, (int) $pending['id']), 'autorizados');
        same(null, EfaturaFiles::issuedXml($db, (int) $pending['id']), 'documento não enviado: não há ficheiro');
    },
    'art. 10.º e 11.º: os XML recebidos ficam guardados tal como vieram (também os já importados antes)' => function () {
        [$seller, $db, $xml] = receivedSetup();
        $r1 = EfaturaReceived::import($db, 'ft.xml', $xml['ft']);
        Purchases::register($db, (int) $r1['rows'][0]['created_id']);
        $r = EfaturaReceived::import($db, 'nc.xml', $xml['nc']);
        same(1, $r['created']);
        foreach (array_merge($r1['rows'], $r['rows']) as $row) {
            $f = EfaturaFiles::receivedXml($db, (int) $row['created_id']);
            check($f !== null, 'XML guardado da compra ' . $row['created_id']);
            same($row['file'] === 'ft.xml' ? $xml['ft'] : $xml['nc'], $f['xml'], 'conteúdo igual ao recebido');
        }
        // documento importado antes da v0.24 (sem XML): importar de novo guarda o original sem duplicar a compra
        $fr = EfaturaReceived::import($db, 'fr.xml', $xml['fr']);
        $frId = (int) $fr['rows'][0]['created_id'];
        $db->pdo->exec('DROP TRIGGER efatura_files_no_delete');
        $db->run("DELETE FROM efatura_files WHERE purchase_doc_id = ?", [$frId]);
        $db->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
        same(null, EfaturaFiles::receivedXml($db, $frId));
        $again = EfaturaReceived::import($db, 'fr.xml', $xml['fr']);
        same(0, $again['created']);
        check(str_contains($again['rows'][0]['message'], 'XML original guardado'));
        same($xml['fr'], EfaturaFiles::receivedXml($db, $frId)['xml']);
        same(3, EfaturaFiles::summary($db)['received']);
        // a compra (rascunho) apagada não leva o XML recebido
        $draft = (int) $db->value("SELECT id FROM purchase_docs WHERE status = 'rascunho' LIMIT 1");
        if ($draft) {
            Purchases::deleteDraft($db, $draft);
            same(3, EfaturaFiles::summary($db)['received']);
        }
    },
    'art. 9.º, n.º 2, c): XML guardado alterado bloqueia a empresa; relatório técnico; desbloqueio só com o relato do produtor' => function () {
        [$db, $cli, $prod] = efaturaSetup();
        $c = cid($db);
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id']]]]);
        $sent = [];
        [$post, $get] = fakeMiddleware($sent);
        Efatura::send($db, [$ft['id']], $post, $get);
        same(true, Integrity::check($db)['ok']);
        // alguém altera o ficheiro fora do programa
        $db->pdo->exec('DROP TRIGGER efatura_files_no_update');
        $db->run("UPDATE efatura_files SET xml = replace(xml, '<IssueDate>', '<IssueDate>') || ' ' WHERE kind = 'enviado'");
        $chk = Integrity::check($db);
        check(!$chk['ok'] && Integrity::locked($db), 'empresa bloqueada');
        check(str_contains($chk['failures'][0]['message'], 'SHA-256'), 'falha descrita');
        $db->pdo->exec((string) file_get_contents(IDEIA_ROOT . '/database/schema.sql'));
        throws(fn() => EfaturaFiles::get($db, (int) $db->value("SELECT id FROM efatura_files WHERE kind = 'enviado'")), 'alterado fora do programa');
        // pela API: escritas recusadas (423), leituras e o relatório continuam
        $r = callApi('sales.save', ['c' => $c], 'POST', ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id']]]], XHR);
        check(!$r['ok'] && !empty($r['locked']) && str_contains($r['error'], 'Empresa bloqueada'), 'emitir recusado');
        $r = callApi('efatura.send', ['c' => $c], 'POST', ['ids' => [$ft['id']]], XHR);
        check(!empty($r['locked']), 'envio à e-Fatura recusado');
        same(true, callApi('sales.list', ['c' => $c])['ok'], 'consultar continua');
        same(true, callApi('company.info', ['c' => $c])['data']['integrity_locked']);
        throws(fn() => Integrity::resolve($db, ['producer_ref' => 'RT-2026-01', 'producer_text' => 'Ficheiro alterado por um programa externo; dados conferidos.']), 'relatório técnico');
        $rep = json_decode(Integrity::report($db)->content, true);
        same(IDEIA_VERSION, $rep['programa']['versao']);
        same(1, count($rep['falhas']));
        check(isset($rep['falhas'][0]['stored'], $rep['falhas'][0]['computed'], $rep['empresa']['sha256']), 'hashes no relatório');
        throws(fn() => Integrity::resolve($db, ['producer_ref' => 'RT', 'producer_text' => 'curto']), 'referência');
        throws(fn() => Integrity::resolve($db, ['producer_ref' => 'RT-2026-01', 'producer_text' => 'curto']), '20 caracteres');
        $res = Integrity::resolve($db, ['producer_ref' => 'RT-2026-01', 'producer_text' => 'Ficheiro alterado por um programa externo; dados conferidos.'], 'relato.pdf', '%PDF-1.4 relato');
        check($res['ok'] && !$res['locked'], 'desbloqueada');
        same(1, count(Integrity::history($db)));
        same('relato.pdf', Integrity::history($db)[0]['producer_file_name']);
        check((bool) $db->value("SELECT 1 FROM audit_log WHERE action = 'integridade.desbloqueio'"), 'na auditoria');
        $r = callApi('sales.save', ['c' => $c], 'POST', ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'lines' => [['item_id' => $prod['id']]]], XHR);
        same(true, $r['ok'], 'depois do relato volta a gravar');
    },
    'art. 9.º, n.º 2, c): lançamento alterado bloqueia; depois do relato a cadeia continua e uma alteração nova volta a bloquear' => function () {
        $db = demoCompany();
        $c = cid($db);
        $id = (int) $db->value("SELECT id FROM entries WHERE description = 'Fatura FTE 1'");
        outsideEdit($db, "UPDATE entry_lines SET credit_cents = credit_cents + 100 WHERE entry_id = ? AND account = '721'", [$id]);
        outsideEdit($db, "UPDATE entry_lines SET debit_cents = debit_cents + 100 WHERE entry_id = ? AND account = '211'", [$id]);
        $db->setMeta('integrity_check', ''); // a próxima escrita verifica
        $r = callApi('entries.save', ['c' => $c], 'POST', ['date' => '2025-03-10', 'journal' => 'DIV', 'description' => 'x', 'lines' => []], XHR);
        check(!empty($r['locked']), 'a escrita seguinte encontra a falha e recusa');
        $inc = Integrity::incident($db);
        same('entries#' . $id, $inc['failures'][0]['record']);
        $db->run('UPDATE integrity_incidents SET report_at = ? WHERE id = ?', [date('Y-m-d H:i:s'), $inc['id']]);
        same(true, Integrity::resolve($db, ['producer_ref' => 'RT-7', 'producer_text' => 'Alteração de 1,00 confirmada pelo contabilista; corrigida por estorno.'])['ok']);
        same(true, Ledger::verifyChain($db)['ok'], 'falha aceite: a cadeia continua');
        Ledger::saveEntry($db, ['date' => '2025-03-15', 'journal' => 'BCO', 'description' => 'Depósito', 'validate' => true, 'lines' => [['account' => '121', 'debit' => '500'], ['account' => '51', 'credit' => '500']]]);
        same(true, Integrity::check($db)['ok'], 'lançamentos novos conferem');
        outsideEdit($db, "UPDATE entries SET description = 'mudado' WHERE description = 'Depósito'");
        check(!Integrity::check($db)['ok'] && Integrity::locked($db), 'alteração nova volta a bloquear');
    },
    'art. 9.º, n.º 2, c): documento de venda alterado e cópia restaurada com falhas ficam bloqueados' => function () {
        [$db, $cli, $prod] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-01', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id']]]]);
        outsideEdit($db, 'UPDATE sales_doc_lines SET description = ? WHERE doc_id = ?', ['Outra coisa', $ft['id']]);
        $chk = Integrity::check($db);
        check(!$chk['ok'] && str_contains($chk['failures'][0]['message'], 'alterado depois de emitido'));
        same(1, count($chk['sales']['errors']));
        // cópia de uma empresa com falhas: ao restaurar fica bloqueada
        $copy = tempnam(sys_get_temp_dir(), 'cp') . '.ideia';
        copy($db->path, $copy);
        $tmp = new Db($copy);
        $tmp->run('DELETE FROM integrity_incidents');
        $tmp->setMeta('integrity_check', '');
        unset($tmp);
        $r = Companies::restore($copy, 'copia.ideia');
        check(!$r['chain_ok'] && $r['locked'], 'restaurada e bloqueada');
        check(Integrity::locked(Companies::open($r['id'])));
    },
    'art. 7.º, n.º 1: emitir pela API envia logo à e-Fatura (sem ligação fica em contingência); pode desligar-se' => function () {
        [$db, $cli, $prod] = efaturaSetup();
        $c = cid($db);
        $db->setMeta('efatura_mw_url', 'https://127.0.0.1:1'); // nada a escutar: falha logo
        $r = callApi('sales.save', ['c' => $c], 'POST', ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'issue' => '1', 'lines' => [['item_id' => $prod['id']]]], XHR);
        same(true, $r['ok']);
        same('pendente', $r['data']['efatura_auto'][0]['status']);
        check(str_contains($r['data']['efatura_auto'][0]['message'], 'Sem ligação'), 'mensagem de contingência');
        same(2, (int) $db->value('SELECT efatura_mode FROM sales_docs WHERE id = ?', [$r['data']['id']]));
        // sem a chave: não tenta e explica
        $db->setMeta('efatura_mw_key', '');
        $r = callApi('sales.save', ['c' => $c], 'POST', ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'issue' => '1', 'lines' => [['item_id' => $prod['id']]]], XHR);
        check(str_contains($r['data']['efatura_auto'][0]['message'], 'chave de transmissor'));
        // desligado nas definições: não envia
        Efatura::saveSettings($db, ['enabled' => '1', 'led' => '7', 'software_code' => 'IDEIA01', 'mw_key' => str_repeat('b', 64), 'auto_send' => '0', 'since' => '2025-01-01']);
        same('0', Efatura::settings($db)['auto_send']);
        $r = callApi('sales.save', ['c' => $c], 'POST', ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'issue' => '1', 'lines' => [['item_id' => $prod['id']]]], XHR);
        check(!isset($r['data']['efatura_auto']), 'sem envio automático');
        // com o Middleware a responder: autorizado logo
        $sent = [];
        [$post, $get] = fakeMiddleware($sent);
        $db->setMeta('efatura_auto_send', '1');
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id']]]]);
        $or = Sales::save($db, ['type' => 'OR', 'date' => '2025-06-02', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id']]]]);
        $res = Efatura::autoSend($db, [$ft['id'], $or['id']], $post, $get);
        same(1, count($res), 'só documentos fiscais');
        same('autorizado', $res[0]['status']);
        same([], Efatura::autoSend($db, [$ft['id']], $post, $get), 'já autorizado não se reenvia');
    },
    'art. 8.º, n.º 2: notas de crédito com IVA aguardam a manifestação do cliente; recebidas pedem a da empresa; aviso no apuramento' => function () {
        [$db, $cli, $prod, $serv] = salesSetup();
        $ft = Sales::save($db, ['type' => 'FT', 'date' => '2025-04-01', 'third_party' => $cli, 'issue' => true, 'lines' => [['item_id' => $prod['id'], 'qty' => '2'], ['item_id' => $serv['id']]]]);
        $nc = Sales::derive($db, (int) $ft['id'], 'NC', 'credit');
        $nc = Sales::save($db, ['id' => $nc['id'], 'date' => '2025-04-05', 'issue_reason' => '2', 'lines' => [['item_id' => $prod['id'], 'qty' => '1']], 'issue' => true]);
        same('pendente', $nc['credit_manifest']);
        $nc2 = Sales::derive($db, (int) $ft['id'], 'NC', 'credit');
        $nc2 = Sales::save($db, ['id' => $nc2['id'], 'date' => '2025-04-06', 'issue_reason' => '2', 'lines' => [['item_id' => $serv['id']]], 'issue' => true]);
        same(null, $nc2['credit_manifest'], 'sem IVA não precisa');
        $s = Vat::settlement($db, 2025, 4, 4);
        same([(int) $nc['id']], array_map('intval', array_column($s['manifests']['sales'], 'id')));
        same([], Vat::settlement($db, 2025, 5, 5)['manifests']['sales'], 'só o período');
        throws(fn() => Sales::recordManifest($db, (int) $nc['id'], 'aceite', '2025-04-01'), 'data da manifestação');
        throws(fn() => Sales::recordManifest($db, (int) $nc['id'], 'talvez', '2025-04-08'), 'inválido');
        throws(fn() => Sales::recordManifest($db, (int) $nc2['id'], 'aceite', '2025-04-08'), 'Só as notas de crédito');
        $d = Sales::recordManifest($db, (int) $nc['id'], 'aceite', '2025-04-08');
        same(['aceite', '2025-04-08'], [$d['credit_manifest'], $d['credit_manifest_at']]);
        same([], Vat::settlement($db, 2025, 4, 4)['manifests']['sales']);
        // recebida (com IUD): a empresa manifesta-se na Plataforma e regista a data
        [$seller, $buyer, $xml] = receivedSetup();
        $r = EfaturaReceived::import($buyer, 'ft.xml', $xml['ft']);
        Purchases::register($buyer, (int) $r['rows'][0]['created_id']);
        $r = EfaturaReceived::import($buyer, 'nc.xml', $xml['nc']);
        $id = (int) $r['rows'][0]['created_id'];
        if ($buyer->value('SELECT status FROM purchase_docs WHERE id = ?', [$id]) !== 'registado') {
            Purchases::register($buyer, $id);
        }
        same(1, count(Efatura::manifests($buyer)['purchases']));
        throws(fn() => Purchases::recordManifest($buyer, $id, '2099-01-01'), 'Indique a data');
        Purchases::recordManifest($buyer, $id, '2025-04-07');
        same([], Efatura::manifests($buyer)['purchases']);
        // migração: notas já emitidas antes da v0.24 ficam a aguardar
        $db->run('UPDATE sales_docs SET credit_manifest = NULL');
        $db->setMeta('schema_version', '22');
        $path = $db->path;
        unset($db);
        $db2 = new Db($path);
        same((string) Db::SCHEMA_VERSION, $db2->meta('schema_version'));
        same('pendente', $db2->value('SELECT credit_manifest FROM sales_docs WHERE id = ?', [$nc['id']]));
        same(null, $db2->value('SELECT credit_manifest FROM sales_docs WHERE id = ?', [$nc2['id']]));
    },
    'art. 13.º: estabelecimento e programa a comunicar à AT; aviso quando mudam' => function () {
        [$db] = efaturaSetup();
        $c = Efatura::communication($db);
        check($c['needed'] && $c['communicated'] === null, 'ainda não confirmado');
        same('IDEIA Contabilidade', $c['current']['software']);
        same('Avenida Cidade de Lisboa, Praia', $c['current']['establishment']);
        $c = Efatura::markCommunicated($db);
        check(!$c['needed'] && !$c['changes']);
        $db->setMeta('company_address', 'Rua Nova 5');
        $c = Efatura::communication($db);
        check($c['needed'], 'morada mudou');
        same('establishment', $c['changes'][0]['field']);
        Efatura::markCommunicated($db);
        // versão diferente: aparece, mas não obriga
        $saved = json_decode($db->meta('efatura_communicated'), true);
        $saved['data']['version'] = '0.23.1';
        $db->setMeta('efatura_communicated', json_encode($saved));
        $c = Efatura::communication($db);
        check(!$c['needed'] && $c['changes'][0]['field'] === 'version' && !$c['changes'][0]['required']);
        Efatura::saveSettings($db, ['enabled' => '0', 'led' => '7']);
        $db->setMeta('company_address', 'Outra');
        check(!Efatura::communication($db)['needed'], 'sem e-Fatura ativa não avisa');
        $db2 = demoCompany();
        throws(fn() => Efatura::markCommunicated($db2), 'morada');
    },
    'art. 9.º, n.os 3 e 5: documentação técnica da versão atual arquivada e com o dicionário de dados completo' => function () {
        $file = TechDoc::archivePath();
        check(is_file($file), 'falta docs/tecnica/documentacao-tecnica-v' . IDEIA_VERSION . '.md: corra php tools/doc-tecnica.php');
        same(TechDoc::markdown(), str_replace("\r\n", "\n", (string) file_get_contents($file)), 'a cópia arquivada não corresponde ao código: corra php tools/doc-tecnica.php');
        $db = demoCompany();
        $tables = array_column($db->all("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name"), 'name');
        $doc = array_column(TechDoc::dictionary(), 'name');
        same([], array_values(array_diff($tables, $doc)), 'tabelas sem documentação');
        foreach (TechDoc::dictionary() as $t) {
            $cols = array_column($db->all("PRAGMA table_info({$t['name']})"), 'name');
            same([], array_values(array_diff($cols, array_column($t['columns'], 'name'))), "colunas de {$t['name']} sem documentação");
        }
        $html = TechDoc::html(TechDoc::markdown());
        check(str_contains($html, '<h2>7. Dicionário de dados</h2>') && str_contains($html, '<td>efatura_files</td>') === false && str_contains($html, '<h3>efatura_files</h3>'));
        check(str_contains(TechDoc::document()->content, 'Documentação técnica do IDEIA Contabilidade'), 'disponível no programa');
    },
];
