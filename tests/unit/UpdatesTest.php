<?php
use Ideia\Auth;
use Ideia\Companies;
use Ideia\Config;
use Ideia\Db;
use Ideia\Notifications;
use Ideia\Sales;
use Ideia\Updates;

/** Par de chaves de teste (a pública é aceite só através de IDEIA_TEST_UPDATE_KEY). */
function updTestKeys(): array
{
    static $k = null;
    if ($k === null) {
        $dir = sys_get_temp_dir() . '/ideia-upd-keys-' . getmypid();
        @mkdir($dir, 0700, true);
        $res = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($res, $priv);
        file_put_contents($dir . '/pub.pem', openssl_pkey_get_details($res)['key']);
        $k = [$priv, $dir . '/pub.pem'];
    }
    return $k;
}

/** Escreve um manifesto assinado num ficheiro e aponta a aplicação para ele. */
function updManifest(array $data, ?string $priv = null): string
{
    [$p, $pub] = updTestKeys();
    putenv('IDEIA_TEST_UPDATE_KEY=' . $pub);
    $file = sys_get_temp_dir() . '/ideia-manifesto-' . getmypid() . '.json';
    file_put_contents($file, Updates::sign($data + ['nivel' => 'normal'], $priv ?? $p));
    putenv('IDEIA_UPDATE_URL=' . $file);
    @unlink(Companies::dataDir() . '/atualizacao.json');
    return $file;
}

function updReset(): void
{
    foreach (['IDEIA_TEST_UPDATE_KEY', 'IDEIA_UPDATE_URL', 'IDEIA_TODAY', 'IDEIA_UPDATE_CHANNEL', 'IDEIA_UPDATE_STRATEGY', 'IDEIA_UPDATE_CHECK'] as $k) {
        putenv($k);
    }
    $d = Companies::dataDir();
    @unlink($d . '/atualizacao.json');
    @unlink($d . '/.atualizacao.lock');
    @unlink($d . '/atualizacao-opcoes.json');
    Updates::removeTree($d . '/atualizacao');
    Auth::actAs(null);
}

return [
    'manifesto: assinatura válida aceite, assinatura errada ou alterada recusada' => function () {
        updReset();
        [$priv, $pub] = updTestKeys();
        putenv('IDEIA_TEST_UPDATE_KEY=' . $pub);
        $raw = Updates::sign(['versao' => '9.0.0', 'nivel' => 'fiscal', 'vigencia' => '2027-01-01', 'afeta' => ['irps']], $priv);
        $m = Updates::parseManifest($raw);
        same('9.0.0', $m['versao']);
        same(['irps'], $m['afeta']);
        // dados alterados depois de assinados
        $j = json_decode($raw, true);
        $j['dados'] = str_replace('9.0.0', '9.0.1', $j['dados']);
        throws(fn() => Updates::parseManifest(json_encode($j)), 'assinatura inválida');
        // assinado por outra chave
        $other = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1']);
        openssl_pkey_export($other, $otherPriv);
        throws(fn() => Updates::parseManifest(Updates::sign(['versao' => '9.0.0'], $otherPriv)), 'assinatura inválida');
        // sem a chave de teste, só valem as chaves da IDEIA
        putenv('IDEIA_TEST_UPDATE_KEY');
        throws(fn() => Updates::parseManifest($raw), 'assinatura inválida');
        throws(fn() => Updates::parseManifest('{"x":1}'), 'formato inválido');
        updReset();
    },

    'verificação: sem rede não bloqueia, versão igual ou antiga não avisa, versão nova cria notificação de sistema' => function () {
        updReset();
        putenv('IDEIA_UPDATE_URL=https://127.0.0.1:1/manifesto.json'); // ninguém responde
        $t = microtime(true);
        $s = Updates::check(true);
        check(microtime(true) - $t < 5, 'a verificação sem rede demora no máximo o limite');
        same(false, $s['available']);
        check($s['error'] !== null, 'erro registado');
        same(null, $s['checked_at'], 'sem verificação bem sucedida');

        updManifest(['versao' => IDEIA_VERSION]);
        same(false, Updates::check(true)['available'], 'mesma versão');
        updManifest(['versao' => '0.1.0']);
        same(false, Updates::check(true)['available'], 'versão mais antiga');

        updManifest(['versao' => '99.0.0', 'resumo' => 'Melhorias.']);
        $s = Updates::check(true);
        same(true, $s['available']);
        same('normal', $s['level']);
        $n = Notifications::list(Notifications::systemPdo(), 'sistema')['rows'];
        $u = array_values(array_filter($n, fn($r) => $r['type'] === 'atualizacao.normal'));
        check($u && str_contains($u[0]['title'], '99.0.0'), 'notificação "Nova versão 99.0.0"');
        // no máximo uma vez por dia: um manifesto novo só é lido com force
        $file = updManifest(['versao' => '99.0.1']);
        file_put_contents(Companies::dataDir() . '/atualizacao.json', json_encode(['tried_at' => date('Y-m-d H:i:s'), 'checked_at' => date('Y-m-d H:i:s'), 'manifest' => $s['latest']]));
        same('99.0.0', Updates::check()['latest']['versao'], 'cache do dia');
        same('99.0.1', Updates::check(true)['latest']['versao'], 'verificar agora');
        updReset();
        Updates::syncNotifications();
    },

    'níveis: fiscal com contagem, fiscal vencido pede confirmação nas ações afetadas' => function () {
        updReset();
        [$db, $cli, $prod] = salesSetup();
        updManifest(['versao' => '99.1.0', 'nivel' => 'fiscal', 'vigencia' => '2030-01-01', 'afeta' => ['irps', 'inps'], 'minima_correta' => ['irps' => '99.1.0']]);
        $s = Updates::check(true);
        same('fiscal', $s['level']);
        same(false, $s['expired']);
        $pinned = array_values(array_filter(Notifications::list(Notifications::systemPdo(), 'sistema')['rows'], fn($r) => $r['pinned']));
        check($pinned && $pinned[0]['severity'] === 'urgente', 'aviso fiscal fixado e urgente');
        throws(fn() => Notifications::delete(Notifications::systemPdo(), [$pinned[0]['id']]), 'até a aplicação ser atualizada');
        Updates::requireFiscalConfirm('payroll.post', $db, []); // ainda não está em vigor: passa

        putenv('IDEIA_TODAY=2030-01-02');
        $s = Updates::status();
        same('fiscal-vencido', $s['level']);
        same(['irps'], $s['outdated_topics']);
        throws(fn() => Updates::requireFiscalConfirm('payroll.post', $db, []), 'não conhece as regras de IRPS');
        Updates::requireFiscalConfirm('vat.post', $db, []); // o IVA não foi afetado
        Updates::requireFiscalConfirm('payroll.post', $db, ['confirmar_desatualizado' => 1]);
        check((bool) $db->value("SELECT 1 FROM audit_log WHERE action = 'versao.desatualizada_confirmada'"), 'confirmação na auditoria');
        updReset();
        Updates::syncNotifications();
    },

    'lançamento por etapas e regras revistas até' => function () {
        updReset();
        updManifest(['versao' => '99.2.0', 'disponivel_para_todos_em' => '2999-01-01']);
        putenv('IDEIA_UPDATE_CHANNEL=estavel');
        $s = Updates::check(true);
        same(false, $s['available']);
        same(true, $s['waiting_rollout']);
        putenv('IDEIA_UPDATE_CHANNEL=develop');
        same(true, Updates::status()['available'], 'o canal de testes recebe logo');
        putenv('IDEIA_UPDATE_CHANNEL=estavel');
        updManifest(['versao' => '99.2.0', 'nivel' => 'seguranca', 'disponivel_para_todos_em' => '2999-01-01']);
        same(true, Updates::check(true)['available'], 'segurança não espera');
        updReset();
        putenv('IDEIA_TODAY=' . date('Y-m-d', strtotime(Updates::RULES_REVIEWED_UNTIL . ' +1 day')));
        same(true, Updates::status()['rules_expired']);
        Updates::syncNotifications();
        $rows = Notifications::list(Notifications::systemPdo(), 'sistema')['rows'];
        check((bool) array_filter($rows, fn($r) => $r['type'] === 'atualizacao.regras'), 'pede para confirmar se há versão com as regras deste ano');
        updReset();
        Updates::syncNotifications();
    },

    'bloqueio: durante a atualização a API recusa gravações e aceita leituras' => function () {
        updReset();
        [$db, $cli, $prod] = salesSetup();
        $c = basename($db->path, '.ideia');
        file_put_contents(Companies::dataDir() . '/.atualizacao.lock', json_encode(['etapa' => 'copias', 'de' => IDEIA_VERSION, 'para' => '99.0.0', 'at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]));
        try {
            $r = callApi('items.save', ['c' => $c], 'POST', ['name' => 'Durante a atualização', 'price' => '1'], ['HTTP_X_REQUESTED_WITH' => 'IDEIA']);
            same(false, $r['ok']);
            same(true, $r['updating'] ?? null);
            check(!$db->value("SELECT 1 FROM items WHERE name = 'Durante a atualização'"), 'nada gravado');
            foreach (['sales.save', 'attachments.upload', 'csv.import', 'auth.user_save', 'company.update', 'notifications.read'] as $a) {
                same(true, callApi($a, ['c' => $c], 'POST', [], ['HTTP_X_REQUESTED_WITH' => 'IDEIA'])['updating'] ?? null, "$a recusada");
            }
            same(true, callApi('sales.list', ['c' => $c])['ok'], 'leituras continuam');
            $before = (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'copia.seguranca'");
            $db->run("DELETE FROM audit_log WHERE action = 'copia.seguranca'");
            same(true, callApi('company.info', ['c' => $c])['ok']);
            same(0, (int) $db->value("SELECT COUNT(*) FROM audit_log WHERE action = 'copia.seguranca'"), 'sem cópia automática durante a atualização');
        } finally {
            @unlink(Companies::dataDir() . '/.atualizacao.lock');
        }
        same(true, callApi('items.save', ['c' => $c], 'POST', ['name' => 'Depois', 'price' => '1'], ['HTTP_X_REQUESTED_WITH' => 'IDEIA'])['ok'], 'depois do bloqueio grava');
    },

    'cópias antes de atualizar: todas as empresas, utilizadores e lista SHA-256 verificada; espera pela gravação em curso' => function () {
        updReset();
        $db = demoCompany();
        $id = basename($db->path, '.ideia');
        Notifications::systemPdo();
        file_put_contents(Companies::dataDir() . '/termos.json', '{"version":1}');
        $dir = Updates::backupAll('99.0.0');
        check(str_contains(basename($dir), 'antes-de-99.0.0_'), 'nome da pasta');
        check(is_file("$dir/$id.ideia") && is_file("$dir/notificacoes.sqlite") && is_file("$dir/termos.json"), 'ficheiros copiados');
        check(Db::fileIntegrityOk("$dir/$id.ideia"), 'cópia íntegra');
        foreach (file("$dir/lista.sha256", FILE_IGNORE_NEW_LINES) as $line) {
            [$h, $name] = explode('  ', $line, 2);
            same($h, hash_file('sha256', "$dir/$name"), $name);
        }
        same((int) $db->value('SELECT COUNT(*) FROM entries'), (int) (new PDO('sqlite:' . "$dir/$id.ideia"))->query('SELECT COUNT(*) FROM entries')->fetchColumn());
        // gravação longa noutro processo: a cópia espera que termine e inclui-a
        $script = sys_get_temp_dir() . '/ideia-escrita-longa-' . getmypid() . '.php';
        file_put_contents($script, '<?php $p = new PDO("sqlite:" . $argv[1]); $p->exec("PRAGMA busy_timeout=5000"); $p->exec("BEGIN IMMEDIATE");'
            . ' $p->exec("INSERT INTO meta(key, value) VALUES (\'escrita_longa\', \'feita\')"); touch($argv[2]); sleep(2); $p->exec("COMMIT");');
        $flag = $script . '.started';
        @unlink($flag);
        $proc = proc_open([PHP_BINARY, $script, $db->path, $flag], [], $pipes);
        for ($i = 0; $i < 50 && !is_file($flag); $i++) {
            usleep(100000);
        }
        $t = microtime(true);
        $dir2 = Updates::backupAll('99.0.1');
        proc_close($proc);
        check(microtime(true) - $t >= 1, 'esperou pela gravação');
        $p = new PDO('sqlite:' . "$dir2/$id.ideia");
        same('feita', $p->query("SELECT value FROM meta WHERE key = 'escrita_longa'")->fetchColumn(), 'a gravação ficou completa na cópia');
        Updates::removeTree($dir);
        Updates::removeTree($dir2);
    },

    'pacote da atualização: só app/, sem dados, sem caminhos perigosos' => function () {
        $tmp = sys_get_temp_dir() . '/ideia-zip-' . getmypid();
        @mkdir($tmp);
        $make = function (array $files) use ($tmp): string {
            $f = $tmp . '/' . uniqid() . '.zip';
            $z = new ZipArchive();
            $z->open($f, ZipArchive::CREATE);
            foreach ($files as $name => $content) {
                $z->addFromString($name, $content);
            }
            $z->close();
            return $f;
        };
        Updates::extract($make(['app/index.php' => '<?php', 'app/data/.gitkeep' => '']), $tmp . '/ok');
        check(is_file($tmp . '/ok/app/index.php'));
        throws(fn() => Updates::extract($make(['app/../../evil.php' => 'x']), $tmp . '/x1'), 'caminhos inválidos');
        throws(fn() => Updates::extract($make(['dados/empresa.ideia' => 'x']), $tmp . '/x2'), 'fora da pasta app/');
        throws(fn() => Updates::extract($make(['app/data/empresa.ideia' => 'x']), $tmp . '/x3'), 'traz dados');
        throws(fn() => Updates::extract($make(['app/config.php' => 'x']), $tmp . '/x4'), 'traz dados ou configuração');
        throws(fn() => Updates::extract($make(['/etc/passwd' => 'x']), $tmp . '/x5'));
        check(!is_dir($tmp . '/x3'), 'nada extraído de um pacote recusado');
        Updates::removeTree($tmp);
    },

    'descarregar: SHA-256 errado ou versão diferente recusados sem alterar nada' => function () {
        updReset();
        $tmp = sys_get_temp_dir() . '/ideia-dl-' . getmypid();
        @mkdir($tmp);
        $zip = $tmp . '/a.zip';
        $z = new ZipArchive();
        $z->open($zip, ZipArchive::CREATE);
        $z->addFromString('app/src/bootstrap.php', "<?php define('IDEIA_VERSION', '99.3.0');");
        $z->close();
        throws(fn() => Updates::download(['versao' => '99.3.0', 'download' => ['url' => $zip, 'sha256' => str_repeat('0', 64)]]), 'não confere');
        throws(fn() => Updates::download(['versao' => '99.4.0', 'download' => ['url' => $zip, 'sha256' => hash_file('sha256', $zip)]]), 'não corresponde à versão');
        $app = Updates::download(['versao' => '99.3.0', 'download' => ['url' => $zip, 'sha256' => hash_file('sha256', $zip)]]);
        check(is_file($app . '/src/bootstrap.php'));
        Updates::removeTree(dirname($app));
        Updates::removeTree($tmp);
    },

    'antes de atualizar: e-Fatura com documentos por comunicar impede a atualização' => function () {
        updReset();
        [$db, $cli, $prod] = efaturaSetup();
        $doc = Sales::save($db, ['type' => 'FT', 'date' => '2025-06-10', 'third_party' => $cli, 'lines' => [['item_id' => $prod, 'qty' => '1']]]);
        Sales::issue($db, (int) $doc['id']);
        putenv('IDEIA_UPDATE_STRATEGY=no-local');
        $p = Updates::preflight(['versao' => '99.0.0', 'download' => ['url' => 'https://x/a.zip', 'sha256' => str_repeat('a', 64)]]);
        $name = (string) $db->meta('company_name');
        check((bool) array_filter($p, fn($x) => str_contains($x, $name . ': ') && str_contains($x, 'por comunicar à e-Fatura')), 'impedimento do e-Fatura: ' . implode(' | ', $p));
        $db->run("UPDATE sales_docs SET efatura_status = 'autorizado'");
        $p = Updates::preflight(['versao' => '99.0.0', 'download' => ['url' => 'https://x/a.zip', 'sha256' => str_repeat('a', 64)]]);
        check(!array_filter($p, fn($x) => str_contains($x, $name . ': ')), 'sem pendentes, sem impedimento');
        updReset();
    },

    'estratégia: cópia do repositório (git) e dados dentro da pasta do programa recusam o atualizador' => function () {
        updReset();
        same('git', Updates::strategy()['id'], 'os testes correm numa cópia git');
        putenv('IDEIA_UPDATE_STRATEGY=no-local');
        $dir = Companies::dataDir();
        try {
            Config::override(['data_dir' => IDEIA_ROOT . '/data']);
            same('dados-dentro', Updates::strategy()['id']);
        } finally {
            Config::override(['data_dir' => $dir]);
        }
        same('no-local', Updates::strategy()['id']);
        updReset();
    },

    'migração de esquema: cópia antes, numa só transação, e a cópia não é migrada' => function () {
        $db = demoCompany();
        $id = basename($db->path, '.ideia');
        $count = (int) $db->value('SELECT COUNT(*) FROM entries');
        // simula um ficheiro da versão anterior (v15, sem as tabelas de notificações)
        $db->pdo->exec('DROP TABLE notification_states; DROP TABLE notifications');
        $db->setMeta('schema_version', '15');
        unset($db);
        $backups = (string) Config::get('backup_dir');
        foreach (glob("$backups/{$id}_antes-esquema-*") ?: [] as $f) {
            unlink($f);
        }
        $db = Companies::open($id);
        same((string) Db::SCHEMA_VERSION, $db->meta('schema_version'));
        check((bool) $db->value("SELECT 1 FROM sqlite_master WHERE name = 'notifications'"), 'tabela nova criada');
        $copies = glob("$backups/{$id}_antes-esquema-v15-v" . Db::SCHEMA_VERSION . '_*.ideia');
        same(1, count($copies), 'uma cópia antes da migração');
        $p = new PDO('sqlite:' . $copies[0]);
        same('15', $p->query("SELECT value FROM meta WHERE key = 'schema_version'")->fetchColumn(), 'a cópia ficou na versão anterior');
        same($count, (int) $p->query('SELECT COUNT(*) FROM entries')->fetchColumn());
        // abrir de novo não faz outra cópia
        Companies::open($id);
        same(1, count(glob("$backups/{$id}_antes-esquema-*")));
    },

    'termos de utilização: aceitação pelo administrador, registada e pedida de novo quando a versão muda' => function () {
        @unlink(Companies::dataDir() . '/termos.json');
        Auth::actAs(null);
        same(false, \Ideia\Terms::status()['accepted']);
        check(str_contains(\Ideia\Terms::status()['text'], 'Cópias de segurança'), 'texto dos termos');
        throws(fn() => \Ideia\Terms::accept(0), 'mudaram');
        $s = \Ideia\Terms::accept(\Ideia\Terms::VERSION);
        same(true, $s['accepted']);
        file_put_contents(Companies::dataDir() . '/termos.json', json_encode(['version' => \Ideia\Terms::VERSION - 1]));
        same(false, \Ideia\Terms::accepted(), 'versão nova dos termos pede nova aceitação');
        @unlink(Companies::dataDir() . '/termos.json');
    },
];
