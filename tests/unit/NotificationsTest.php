<?php
use Ideia\Auth;
use Ideia\Companies;
use Ideia\ExternalBackup;
use Ideia\Notifications;
use Ideia\Sales;
use Ideia\System;

return [
    'notificações: evento, aviso de estado sem repetições, fecha sozinho e fica no histórico' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        $pdo = $db->pdo;
        Notifications::event($pdo, 'teste.evento', 'Evento A', 'corpo', 'vendas');
        $k1 = Notifications::state($pdo, 'estado:x', 'teste.estado', '3 faturas vencidas');
        $k2 = Notifications::state($pdo, 'estado:x', 'teste.estado', '4 faturas vencidas');
        same($k1, $k2, 'a mesma chave atualiza o aviso existente');
        same(2, Notifications::count($pdo)['unread']);
        Notifications::resolve($pdo, 'estado:x');
        $l = Notifications::list($pdo, 'empresa');
        same(1, $l['total'], 'o aviso fechado sai da lista principal');
        $h = Notifications::list($pdo, 'empresa', ['history' => 1]);
        check((bool) array_filter($h['rows'], fn($r) => $r['title'] === '4 faturas vencidas' && $r['resolved']), 'fica no histórico como fechado');
        // o mesmo estado volta: nova notificação (a anterior está fechada)
        Notifications::state($pdo, 'estado:x', 'teste.estado', '1 fatura vencida');
        same(2, Notifications::count($pdo)['unread']);
    },

    'notificações: marcar uma e todas como lidas, apagar, por utilizador' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        $pdo = $db->pdo;
        $a = Notifications::event($pdo, 't', 'A');
        $b = Notifications::event($pdo, 't', 'B');
        Notifications::event($pdo, 't', 'C');
        Notifications::markRead($pdo, [$a]);
        same(2, Notifications::count($pdo)['unread']);
        same(2, Notifications::list($pdo, 'empresa', ['unread' => 1])['total']);
        Notifications::delete($pdo, [$b]);
        same(2, Notifications::list($pdo, 'empresa')['total'], 'apagada sai da lista');
        // outro utilizador tem o seu próprio estado
        Auth::actAs(['username' => 'rui', 'name' => 'Rui', 'role' => 'colaborador']);
        same(3, Notifications::count($pdo)['unread']);
        Notifications::markRead($pdo, [], true);
        same(0, Notifications::count($pdo)['unread']);
        Auth::actAs(null);
        same(1, Notifications::count($pdo)['unread'], 'o estado de cada utilizador é independente');
    },

    'notificações: perfis, autor não é notificado e eventos só com utilizadores' => function () {
        $db = demoCompany();
        $pdo = $db->pdo;
        Auth::actAs(null);
        same(null, Notifications::userEvent($pdo, 'venda.emitida', 'X'), 'sem utilizadores não há eventos de "outro utilizador"');
        Notifications::event($pdo, 'pessoal.obrigacoes', 'Só para o contabilista', null, null, 'atencao', null, ['admin']);
        Notifications::event($pdo, 'venda.emitida', 'Emitida pela Ana', null, null, 'info', null, null, 'ana');
        Auth::setup('ana', 'Ana', 'segredo-forte-1'); // com utilizadores, o perfil conta
        Auth::actAs(['username' => 'ana', 'name' => 'Ana', 'role' => 'admin']);
        $titles = array_column(Notifications::list($pdo, 'empresa')['rows'], 'title');
        check(in_array('Só para o contabilista', $titles, true) && !in_array('Emitida pela Ana', $titles, true), 'a Ana não vê a sua própria ação');
        Auth::actAs(['username' => 'rui', 'name' => 'Rui', 'role' => 'colaborador']);
        $titles = array_column(Notifications::list($pdo, 'empresa')['rows'], 'title');
        check(!in_array('Só para o contabilista', $titles, true) && in_array('Emitida pela Ana', $titles, true), 'o Rui vê a fatura da Ana, não o aviso do contabilista');
        @unlink(Companies::dataDir() . '/acesso.json');
        Auth::actAs(null);
    },

    'notificações: lidas apagadas 3 meses depois, eventos antigos removidos' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        $pdo = $db->pdo;
        $old = Notifications::event($pdo, 't', 'Lida há 4 meses');
        $recent = Notifications::event($pdo, 't', 'Lida ontem');
        Notifications::event($pdo, 't', 'Por ler');
        Notifications::markRead($pdo, [$old, $recent]);
        $pdo->prepare('UPDATE notification_states SET read_at = ? WHERE notification_id = ?')->execute([date('Y-m-d H:i:s', strtotime('-120 days')), $old]);
        $ancient = Notifications::event($pdo, 't', 'Evento de há 2 anos');
        $pdo->prepare('UPDATE notifications SET created_at = ? WHERE id = ?')->execute([date('Y-m-d H:i:s', strtotime('-730 days')), $ancient]);
        Notifications::cleanup($pdo);
        $titles = array_column(Notifications::list($pdo, 'empresa')['rows'], 'title');
        check(!in_array('Lida há 4 meses', $titles, true), 'lida há mais de 3 meses apagada');
        check(in_array('Lida ontem', $titles, true) && in_array('Por ler', $titles, true), 'as outras ficam');
        same(false, (bool) $pdo->query("SELECT 1 FROM notifications WHERE id = $ancient")->fetchColumn(), 'evento com mais de um ano removido do ficheiro');
    },

    'avisos de estado da empresa: faturas vencidas aparecem e fecham quando pagas' => function () {
        Auth::actAs(null);
        [$db, $cli, $prod] = salesSetup();
        $doc = Sales::save($db, ['type' => 'FT', 'date' => '2025-03-01', 'due_date' => '2025-03-31', 'third_party' => $cli, 'lines' => [['item_id' => $prod, 'qty' => '2']]]);
        Sales::issue($db, (int) $doc['id']);
        Notifications::refreshCompany($db, true);
        $rows = Notifications::list($db->pdo, 'empresa')['rows'];
        $v = array_values(array_filter($rows, fn($r) => $r['type'] === 'vendas.vencidas'));
        check($v && str_contains($v[0]['title'], 'vencida'), 'aviso de faturas vencidas');
        same('dividas', $v[0]['link']);
        // pagamento total: o aviso fecha-se sozinho
        $db->run("UPDATE sales_docs SET due_date = '2999-01-01'");
        Notifications::refreshCompany($db, true);
        $rows = Notifications::list($db->pdo, 'empresa')['rows'];
        check(!array_filter($rows, fn($r) => $r['type'] === 'vendas.vencidas'), 'fechado quando deixa de haver atraso');
        // no máximo de hora a hora
        $db->run("UPDATE sales_docs SET due_date = '2025-03-31'");
        Notifications::refreshCompany($db);
        check(!array_filter(Notifications::list($db->pdo, 'empresa')['rows'], fn($r) => $r['type'] === 'vendas.vencidas'), 'ainda dentro da hora');
    },

    'API: contagem do sino, lista por âmbito, marcar todas e apagar' => function () {
        Auth::actAs(null);
        $db = demoCompany();
        $c = basename($db->path, '.ideia');
        Notifications::event($db->pdo, 'teste', 'Da empresa');
        Notifications::event(Notifications::systemPdo(), 'teste', 'Do sistema');
        $r = callApi('notifications.count', ['c' => $c]);
        same(true, $r['ok']);
        check($r['data']['empresa']['unread'] >= 1 && $r['data']['sistema']['unread'] >= 1, 'conta empresa e sistema');
        check(array_key_exists('update', $r['data']), 'resumo da atualização para a faixa');
        $l = callApi('notifications.list', ['c' => $c, 'scope' => 'empresa']);
        $id = $l['data']['rows'][0]['id'];
        $r = callApi('notifications.delete', ['c' => $c], 'POST', ['ids' => ['empresa' => [$id]]], ['HTTP_X_REQUESTED_WITH' => 'IDEIA']);
        same(1, $r['data']['changed']);
        $r = callApi('notifications.read', ['c' => $c], 'POST', ['all' => 1, 'scope' => 'ambos'], ['HTTP_X_REQUESTED_WITH' => 'IDEIA']);
        same(0, $r['data']['unread'], 'todas lidas');
        same(true, callApi('notifications.list', [])['ok'], 'sem empresa aberta: lista vazia');
    },

    'eventos: fatura emitida por outro utilizador chega aos restantes' => function () {
        [$db, $cli, $prod] = salesSetup();
        $c = basename($db->path, '.ideia');
        $doc = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-01', 'third_party' => $cli, 'lines' => [['item_id' => $prod, 'qty' => '1']]]);
        Auth::setup('maria', 'Maria Silva', 'segredo-forte-1');
        try {
            Auth::actAs(Auth::users()[0]);
            same(true, callApi('sales.issue', ['c' => $c], 'POST', ['id' => $doc['id']], ['HTTP_X_REQUESTED_WITH' => 'IDEIA'])['ok'] ?? null);
            $n = $db->one("SELECT * FROM notifications WHERE type = 'venda.emitida'");
            check($n && str_contains($n['title'], 'Maria Silva') && $n['actor'] === 'maria', 'evento com autor');
            same("vendas/{$doc['id']}", $n['link']);
        } finally {
            @unlink(Companies::dataDir() . '/acesso.json');
            Auth::actAs(null);
        }
    },

    'cópia fora deste computador: segundo destino, cópia diária copiada e lembrete' => function () {
        Auth::actAs(null);
        @unlink(Companies::dataDir() . '/ultima-copia-externa.json');
        $ext = sys_get_temp_dir() . '/ideia-pen-' . getmypid();
        @mkdir($ext);
        throws(fn() => ExternalBackup::save('relativa/pasta'), 'caminho completo');
        throws(fn() => ExternalBackup::save($ext . '/nao-existe'), 'não existe');
        throws(fn() => ExternalBackup::save(Companies::dataDir()), 'fora da pasta de dados');
        same('nunca', ExternalBackup::status()['level']);
        ExternalBackup::syncNotification();
        check((bool) Notifications::systemPdo()->query("SELECT 1 FROM notifications WHERE key = 'sistema:copia-externa' AND resolved_at IS NULL")->fetchColumn(), 'lembrete: nunca houve cópia externa');
        $s = ExternalBackup::save($ext);
        same(true, $s['reachable']);
        $db = demoCompany();
        $id = basename($db->path, '.ideia');
        $db->run("DELETE FROM audit_log WHERE action = 'copia.seguranca'");
        $file = Companies::autoBackup($id);
        check($file !== null && is_file($ext . '/' . basename($file)), 'a cópia automática também foi para o segundo destino');
        same('ok', ExternalBackup::status()['level']);
        ExternalBackup::syncNotification();
        same(false, (bool) Notifications::systemPdo()->query("SELECT 1 FROM notifications WHERE key = 'sistema:copia-externa' AND resolved_at IS NULL")->fetchColumn(), 'lembrete fechado');
        $r = ExternalBackup::copyAll();
        check(in_array($db->meta('company_name'), $r['copied'], true));
        ExternalBackup::save('');
        same(false, ExternalBackup::status()['configured']);
        @unlink(Companies::dataDir() . '/ultima-copia-externa.json');
        \Ideia\Updates::removeTree($ext);
    },
];
