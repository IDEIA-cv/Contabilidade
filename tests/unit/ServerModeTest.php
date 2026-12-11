<?php
use Ideia\Auth;
use Ideia\Companies;
use Ideia\Config;
use Ideia\Sales;
use Ideia\Server;
use Ideia\System;

/** Repõe o modo local e apaga os acessos (os testes partilham a pasta de dados). */
$GLOBALS['ideiaTestDataDir'] = Companies::dataDir();

function resetServerMode(): void
{
    $dir = $GLOBALS['ideiaTestDataDir'];
    foreach (['IDEIA_MODE', 'IDEIA_ALLOW_REMOTE', 'IDEIA_TRUSTED_PROXY', 'IDEIA_BUGCATCHER', 'IDEIA_SETUP_CODE', 'IDEIA_DATA_DIR', 'IDEIA_BACKUP_DIR'] as $k) {
        putenv($k);
        unset($_SERVER[$k]);
    }
    Config::reset();
    Config::override(['data_dir' => $dir, 'backup_dir' => $dir . '/backups', 'mode' => 'local', 'allow_remote' => false, 'trusted_proxies' => [], 'setup_code' => '']);
    @unlink($dir . '/acesso.json');
    @unlink($dir . '/codigo-instalacao.txt');
    @unlink($dir . '/ultima-copia-externa.json');
    Auth::actAs(null);
}

const POSTH = ['HTTP_X_REQUESTED_WITH' => 'IDEIA'];
const REMOTE = ['REMOTE_ADDR' => '203.0.113.7'];
const REMOTE_HTTPS = ['REMOTE_ADDR' => '203.0.113.7', 'HTTPS' => 'on'];

return [
    'configuração pelo ambiente do servidor (IDEIA_*) ganha ao config.php' => function () {
        $dir = $GLOBALS['ideiaTestDataDir'];
        try {
            putenv('IDEIA_MODE=servidor');
            putenv('IDEIA_DATA_DIR=/srv/dados/');
            putenv('IDEIA_TRUSTED_PROXY=10.0.0.1, 10.0.0.2');
            $_SERVER['IDEIA_SETUP_CODE'] = 'abc-123'; // SetEnv do Apache chega em $_SERVER
            Config::reset();
            same('servidor', Server::mode());
            same('/srv/dados', Config::get('data_dir'));
            same('/srv/dados/backups', Config::get('backup_dir'));
            same(true, Config::get('allow_remote'), 'no servidor aceita pedidos de fora');
            same(['10.0.0.1', '10.0.0.2'], Config::get('trusted_proxies'));
            same(false, Config::get('bugcatcher_enabled'), 'envio de erros desligado no servidor por omissão');
            same('abc-123', Config::get('setup_code'));
            putenv('IDEIA_BUGCATCHER=1');
            putenv('IDEIA_BACKUP_DIR=/srv/copias');
            putenv('IDEIA_MODE=local');
            putenv('IDEIA_ALLOW_REMOTE=0');
            Config::reset();
            same('local', Server::mode());
            same(true, Config::get('bugcatcher_enabled'));
            same('/srv/copias', Config::get('backup_dir'));
            same(false, Config::get('allow_remote'));
        } finally {
            resetServerMode();
        }
        same($dir, Companies::dataDir());
    },
    'modo local: no próprio computador abre sem palavra-passe; na rede local exige utilizadores' => function () {
        resetServerMode();
        try {
            same(true, callApi('companies.list')['ok'], 'mesmo computador, sem utilizadores');
            same(true, callApi('ping')['data']['data_dir'] !== null, 'no próprio computador o ping mostra a pasta (lançador)');
            check(str_contains(callApi('ping', [], 'GET', [], REMOTE)['error'], 'apenas a partir deste computador'), 'rede fechada por omissão');
            Config::override(['allow_remote' => true]);
            $r = callApi('companies.list', [], 'GET', [], REMOTE);
            same(true, $r['auth'] ?? null, 'outro computador sem utilizadores não entra');
            same(true, callApi('auth.status', [], 'GET', [], REMOTE)['data']['remote_blocked']);
            check(!isset(callApi('ping', [], 'GET', [], REMOTE)['data']['data_dir']), 'ping sem a pasta para outros computadores');
            $r = callApi('auth.setup', [], 'POST', ['username' => 'intruso', 'name' => 'X', 'password' => 'segredo-forte'], REMOTE + POSTH);
            check(str_contains($r['error'], 'computador onde o programa está instalado'), 'acessos não se ativam pela rede');
            same(false, Auth::enabled());
            // um pedido que chega pelo endereço local mas veio de fora através de um proxy não conta como local
            same(true, callApi('companies.list', [], 'GET', [], ['HTTP_X_FORWARDED_FOR' => '203.0.113.9'])['auth'] ?? null);
            $_SERVER = [];
            Auth::setup('chefe', 'Chefe', 'segredo-forte');
            Auth::actAs(null);
            $_SESSION = [];
            same(true, callApi('companies.list', [], 'GET', [], REMOTE)['auth'] ?? null, 'com utilizadores, sem sessão');
        } finally {
            resetServerMode();
        }
    },
    'modo servidor: HTTPS obrigatório, primeiro contabilista com código, sem desligar acessos' => function () {
        resetServerMode();
        try {
            Config::override(['mode' => 'servidor', 'allow_remote' => true]);
            $r = callApi('ping', [], 'GET', [], REMOTE);
            check(str_contains($r['error'], 'HTTPS'), 'HTTP recusado');
            same(true, callApi('ping', [], 'GET', [], REMOTE_HTTPS)['ok']);
            same(['app', 'version', 'mode'], array_keys(callApi('ping', [], 'GET', [], REMOTE_HTTPS)['data']), 'sem versões do PHP nem pastas');
            same(true, callApi('ping')['ok'], 'pedido do próprio servidor (127.0.0.1) aceite em HTTP');
            $st = callApi('auth.status', [], 'GET', [], REMOTE_HTTPS)['data'];
            same(true, $st['needs_setup']);
            same(false, $st['logged']);
            same(true, callApi('companies.list', [], 'GET', [], REMOTE_HTTPS)['auth'] ?? null, 'sem utilizadores nada abre');
            same(true, callApi('companies.list')['auth'] ?? null, 'nem no próprio servidor');
            $file = Companies::dataDir() . '/codigo-instalacao.txt';
            check(is_file($file), 'código de instalação criado na pasta de dados');
            $code = trim((string) file_get_contents($file));
            check((bool) preg_match('/^[A-Z2-9]{4}-[A-Z2-9]{4}-[A-Z2-9]{4}$/', $code), 'formato do código');
            $body = ['username' => 'bruno', 'name' => 'Bruno', 'password' => 'segredo-forte'];
            check(str_contains(callApi('auth.setup', [], 'POST', $body, REMOTE_HTTPS + POSTH)['error'], 'Código de instalação errado'), 'sem código');
            check(str_contains(callApi('auth.setup', [], 'POST', $body + ['code' => 'XXXX-XXXX-XXXX'], REMOTE_HTTPS + POSTH)['error'], 'errado'), 'código errado');
            same(false, Auth::enabled());
            $r = callApi('auth.setup', [], 'POST', $body + ['code' => strtolower(str_replace('-', ' ', $code))], REMOTE_HTTPS + POSTH);
            same(true, $r['ok'], 'código aceite sem distinguir maiúsculas nem separadores');
            check(!is_file($file), 'código apagado depois de usado');
            same(true, callApi('companies.list', [], 'GET', [], REMOTE_HTTPS)['ok'], 'contabilista com sessão');
            check(str_contains(callApi('auth.disable', [], 'POST', ['password' => 'segredo-forte'], REMOTE_HTTPS + POSTH)['error'], 'não podem ser desligados'));
            same(true, Auth::enabled());
            // IDEIA_SETUP_CODE em vez do ficheiro
            @unlink(Companies::dataDir() . '/acesso.json');
            Auth::actAs(null);
            Config::override(['setup_code' => 'meu-codigo-longo']);
            same(true, callApi('auth.setup', [], 'POST', $body + ['code' => 'MEU-CODIGO-LONGO'], REMOTE_HTTPS + POSTH)['ok']);
        } finally {
            resetServerMode();
        }
    },
    'modo servidor: erros internos sem pormenores e diagnóstico do servidor' => function () {
        resetServerMode();
        try {
            $id = 'estragada-' . uniqid();
            file_put_contents(Companies::dataDir() . "/$id.ideia", str_repeat('lixo', 200));
            $local = callApi('company.info', ['c' => $id]);
            check(str_starts_with($local['error'], 'Erro interno: '), 'no modo local a mensagem do PHP ajuda a resolver');
            $_SERVER = [];
            Auth::setup('bruno', 'Bruno', 'segredo-forte'); // ainda em modo local, no próprio computador
            Config::override(['mode' => 'servidor', 'allow_remote' => true]);
            $r = callApi('company.info', ['c' => $id], 'GET', [], REMOTE_HTTPS);
            check((bool) preg_match('/^Erro interno\. Indique ao administrador a referência [0-9A-F]{8}/', $r['error']), 'só a referência: ' . $r['error']);
            check(!str_contains($r['error'], Companies::dataDir()), 'sem caminhos');
            @unlink(Companies::dataDir() . "/$id.ideia");

            $_SERVER = ['REMOTE_ADDR' => '203.0.113.7', 'HTTPS' => 'on'];
            $ids = array_column(System::check()['checks'], 'ok', 'id');
            same(true, $ids['https']);
            same(false, $ids['external_backup'], 'ainda sem cópia descarregada');
            same(true, $ids['data_outside'], 'pasta de testes em /tmp, fora da aplicação');
            System::markExternalBackup('teste');
            same(true, array_column(System::check()['checks'], 'ok', 'id')['external_backup']);
            Config::override(['data_dir' => IDEIA_ROOT . '/data']);
            same(false, array_column(System::check()['checks'], 'ok', 'id')['data_outside'], 'dados dentro da pasta do site');
            Config::override(['data_dir' => $GLOBALS['ideiaTestDataDir']]);
            Auth::actAs(['username' => 'lia', 'name' => 'Lia', 'role' => 'leitura']);
            same([], callApi('system.check', [], 'GET', [], REMOTE_HTTPS)['data']['checks'], 'diagnóstico só para o contabilista');
        } finally {
            resetServerMode();
        }
    },
    'proxy de confiança: IP do cliente e HTTPS a partir de X-Forwarded-*' => function () {
        resetServerMode();
        try {
            $_SERVER = ['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '198.51.100.4, 10.0.0.1', 'HTTP_X_FORWARDED_PROTO' => 'https'];
            same('10.0.0.1', Server::clientIp(), 'sem proxy configurado ignora X-Forwarded-For');
            same(false, Server::isHttps(), 'nem X-Forwarded-Proto');
            Config::override(['trusted_proxies' => ['10.0.0.1']]);
            same('198.51.100.4', Server::clientIp());
            same(true, Server::isHttps());
            same(false, Server::isLocalRequest());
            $_SERVER = ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_FORWARDED_FOR' => '127.0.0.1'];
            Config::override(['trusted_proxies' => ['127.0.0.1']]);
            same(true, Server::isLocalRequest(), 'pedido do próprio servidor através do proxy local');
        } finally {
            resetServerMode();
        }
    },
    'conflito de edição: o rascunho alterado noutro separador não é gravado por cima' => function () {
        resetServerMode();
        $db = demoCompany();
        $c = basename($db->path, '.ideia');
        $cli = (int) $db->value("SELECT id FROM third_parties WHERE kind = 'C' LIMIT 1");
        $draft = Sales::save($db, ['type' => 'FT', 'date' => '2025-03-10', 'third_party' => $cli, 'lines' => [['description' => 'Serviço', 'qty' => '1', 'price' => '1000']]]);
        $a = callApi('sales.get', ['c' => $c, 'id' => $draft['id']])['data'];
        $b = callApi('sales.get', ['c' => $c, 'id' => $draft['id']])['data'];
        check(is_string($a['rev']) && strlen($a['rev']) === 20, 'revisão devolvida ao abrir');
        same($a['rev'], $b['rev']);
        $save = fn(array $doc, string $price) => callApi('sales.save', ['c' => $c], 'POST', ['id' => $doc['id'], 'rev' => $doc['rev'], 'type' => 'FT', 'date' => '2025-03-10',
            'third_party' => $cli, 'lines' => [['description' => 'Serviço', 'qty' => '1', 'price' => $price]]], POSTH);
        Auth::actAs(['username' => 'rui', 'name' => 'Rui', 'role' => 'colaborador']);
        $r1 = $save($a, '1200');
        same(true, $r1['ok']);
        check($r1['data']['rev'] !== $a['rev'], 'nova revisão depois de gravar');
        Auth::actAs(['username' => 'ana', 'name' => 'Ana', 'role' => 'colaborador']);
        $r2 = $save($b, '900');
        same(false, $r2['ok'], 'a segunda gravação, com a versão antiga, é recusada');
        check(str_contains($r2['error'], 'foi alterado por rui às'), $r2['error']);
        same(120000, (int) $db->value('SELECT net_cents FROM sales_docs WHERE id = ?', [$draft['id']]), 'fica o que o Rui gravou');
        $b['rev'] = $r1['data']['rev']; // depois de recarregar
        same(true, $save($b, '900')['ok']);
        // sem rev (versão anterior da interface, scripts): grava como antes
        same(true, callApi('sales.save', ['c' => $c], 'POST', ['id' => $draft['id'], 'type' => 'FT', 'date' => '2025-03-10', 'third_party' => $cli,
            'lines' => [['description' => 'Serviço', 'qty' => '1', 'price' => '950']]], POSTH)['ok']);
        // lançamentos e avenças também
        $e = callApi('entries.save', ['c' => $c], 'POST', ['date' => '2025-04-01', 'journal' => 'DIV', 'description' => 'Rascunho',
            'lines' => [['account' => '6268', 'debit' => '10'], ['account' => '111', 'credit' => '10']]], POSTH)['data'];
        $old = $e['rev'];
        same(true, callApi('entries.save', ['c' => $c], 'POST', ['id' => $e['id'], 'rev' => $old, 'date' => '2025-04-01', 'journal' => 'DIV', 'description' => 'Rascunho 2',
            'lines' => [['account' => '6268', 'debit' => '10'], ['account' => '111', 'credit' => '10']]], POSTH)['ok']);
        check(str_contains(callApi('entries.save', ['c' => $c], 'POST', ['id' => $e['id'], 'rev' => $old, 'date' => '2025-04-01', 'journal' => 'DIV', 'description' => 'Rascunho 3',
            'lines' => [['account' => '6268', 'debit' => '10'], ['account' => '111', 'credit' => '10']]], POSTH)['error'] ?? '', 'Este lançamento foi alterado'));
        Auth::actAs(null);
    },
];
