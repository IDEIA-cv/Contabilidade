<?php
use Ideia\Auth;
use Ideia\Companies;
use Ideia\Config;
use Ideia\Notifications;
use Ideia\Updates;

/**
 * Atualizador de ponta a ponta numa instalação descartável (IDEIA_UPDATE_ROOT): cópia por cima, troca de pasta pelo
 * lançador do pacote portátil, primeiro arranque da versão nova, autoteste, continuar, interrupções e voltar atrás.
 * Cada teste usa uma pasta de dados própria, para as empresas dos outros testes não entrarem nas cópias.
 */

/** Pasta de dados e instalação descartáveis. Devolve [dados, pasta app, função que repõe tudo]. */
function updSandbox(string $appVersion = '0.1.0'): array
{
    updReset();
    $prev = [Config::get('data_dir'), Config::get('backup_dir')];
    $base = sys_get_temp_dir() . '/ideia-upd-fluxo-' . getmypid() . '-' . uniqid();
    $data = $base . '/dados';
    $root = $base . '/app';
    mkdir($data, 0775, true);
    mkdir($root . '/src', 0775, true);
    mkdir($root . '/data', 0775, true);
    file_put_contents($root . '/src/bootstrap.php', "<?php define('IDEIA_VERSION', '{$appVersion}');");
    file_put_contents($root . '/index.php', "versão {$appVersion}");
    file_put_contents($root . '/config.php', '<?php return [];');
    file_put_contents($root . '/data/.gitkeep', '');
    Config::override(['data_dir' => $data, 'backup_dir' => $data . '/backups']);
    Notifications::resetSystem();
    putenv('IDEIA_UPDATE_ROOT=' . $root);
    $restore = function () use ($prev, $base): void {
        updReset();
        Config::override(['data_dir' => $prev[0], 'backup_dir' => $prev[1]]);
        Notifications::resetSystem();
        Updates::removeTree($base);
    };
    return [$data, $root, $restore];
}

/** Pacote assinado da versão $v (zip com app/) e manifesto a apontar para ele. */
function updPackage(string $v, array $extra = []): array
{
    $zip = sys_get_temp_dir() . '/ideia-upd-pacote-' . getmypid() . '-' . uniqid() . '.zip';
    $z = new ZipArchive();
    $z->open($zip, ZipArchive::CREATE);
    $z->addFromString('app/src/bootstrap.php', "<?php define('IDEIA_VERSION', '{$v}');");
    $z->addFromString('app/index.php', "versão {$v}");
    $z->addFromString('app/novo.txt', 'só na versão nova');
    $z->close();
    $m = ['versao' => $v, 'resumo' => 'Teste do atualizador', 'novidades' => ['Uma novidade'],
        'download' => ['url' => $zip, 'sha256' => hash_file('sha256', $zip), 'tamanho' => filesize($zip)]] + $extra;
    updManifest($m);
    Updates::check(true);
    return [$zip, $m];
}

function updHistory(): array
{
    return json_decode((string) @file_get_contents(Updates::dir() . '/historico.json'), true)['items'] ?? [];
}

function updLast(): array
{
    $h = updHistory();
    return $h ? $h[count($h) - 1] : [];
}

function updTitles(): array
{
    return array_column(Notifications::list(Notifications::systemPdo(), 'sistema')['rows'], 'title');
}

/** Simula o primeiro pedido da versão nova: o bloqueio diz que a atualização "para" esta versão foi aplicada. */
function updAppliedLock(string $from, string $backup, ?string $previous, string $etapa = 'aplicada'): void
{
    file_put_contents(Companies::dataDir() . '/.atualizacao.lock', json_encode(['etapa' => $etapa, 'de' => $from, 'para' => IDEIA_VERSION,
        'backup' => $backup, 'anterior' => $previous, 'at' => date('Y-m-d H:i:s'), 'updated_at' => date('Y-m-d H:i:s')]));
}

return [
    'cópia por cima: copia os dados, descarrega, guarda a versão atual e põe a nova sem tocar em config.php nem em data/' => function () {
        [$data, $root, $restore] = updSandbox();
        try {
            putenv('IDEIA_UPDATE_STRATEGY=no-local');
            $db = demoCompany('Antes de atualizar');
            [, $m] = updPackage('99.1.0');
            same(true, Updates::status()['can_update']);
            same([], Updates::preflight($m));
            $r = Updates::start();
            same(['reload' => true, 'to' => '99.1.0'], $r);
            same('versão 99.1.0', file_get_contents($root . '/index.php'), 'ficheiros novos no lugar');
            check(is_file($root . '/novo.txt'), 'ficheiro novo');
            same('<?php return [];', file_get_contents($root . '/config.php'), 'config.php intacto');
            check(is_file($root . '/data/.gitkeep'), 'data/ intacta');
            $lock = Updates::lock();
            same('aplicada', $lock['etapa']);
            same('99.1.0', $lock['para']);
            same('versão 0.1.0', file_get_contents($lock['anterior'] . '/index.php'), 'versão anterior guardada');
            check(!is_file($lock['anterior'] . '/config.php'), 'a cópia da versão anterior não leva a configuração');
            check(is_file($lock['backup'] . '/' . basename($db->path)), 'cópia da empresa antes de atualizar');
            check(str_contains((string) file_get_contents($lock['backup'] . '/lista.sha256'), 'config.php'), 'config.php na lista da cópia');
            // ainda é a versão antiga a correr (este processo): não termina nem liberta o bloqueio
            Updates::finishIfNeeded();
            same('aplicada', Updates::lock()['etapa']);
            throws(fn() => Updates::start(), 'Já há uma atualização em curso');
            same(true, Updates::status()['locked']);
        } finally {
            $restore();
        }
    },

    'primeiro arranque da versão nova: autoteste, histórico, notificação a todos, limpeza das versões antigas e voltar atrás' => function () {
        [$data, $root, $restore] = updSandbox();
        try {
            putenv('IDEIA_UPDATE_STRATEGY=no-local');
            $db = demoCompany('Vai e volta');
            $id = basename($db->path, '.ideia');
            $backup = Updates::backupAll(IDEIA_VERSION);
            $prev = Updates::dir() . '/anterior-0.1.0';
            Updates::copyTree($root, $prev, ['config.php', 'data']);
            file_put_contents($root . '/index.php', 'versão atual');
            // restos de atualizações antigas: são apagados no fim, fica só a da última
            mkdir(Updates::dir() . '/anterior-0.0.9', 0775, true);
            mkdir($data . '/backups/antes-de-0.0.5_20250101_000000', 0775, true);
            mkdir(Updates::dir() . '/novo-' . IDEIA_VERSION . '/app', 0775, true);
            file_put_contents(Updates::dir() . '/pendente.json', json_encode(['versao' => IDEIA_VERSION, 'de' => '0.1.0', 'app' => Updates::dir() . '/novo-' . IDEIA_VERSION . '/app',
                'backup' => $backup, 'manifest' => ['versao' => IDEIA_VERSION, 'resumo' => 'Resumo da versão', 'novidades' => ['A', 'B']]]));
            file_put_contents(Updates::dir() . '/pacote.zip', 'x');
            updAppliedLock('0.1.0', $backup, $prev);
            Updates::finishIfNeeded();
            same(false, Updates::locked(), 'bloqueio libertado');
            $h = updHistory();
            same('ok', end($h)['resultado']);
            same('0.1.0', end($h)['de']);
            same(['version' => '0.1.0', 'at' => end($h)['at'], 'backup' => basename($backup)], Updates::previousInstall());
            check(in_array('Atualizado para a versão ' . IDEIA_VERSION, updTitles(), true), 'notificação "Atualizado para"');
            check(!is_dir(Updates::dir() . '/novo-' . IDEIA_VERSION), 'pasta extraída apagada');
            check(!is_file(Updates::dir() . '/pacote.zip') && !is_file(Updates::dir() . '/pendente.json'), 'zip e pendente apagados');
            check(!is_dir(Updates::dir() . '/anterior-0.0.9') && is_dir($prev), 'só fica a versão anterior da última atualização');
            check(!is_dir($data . '/backups/antes-de-0.0.5_20250101_000000') && is_dir($backup), 'só fica a cópia da última atualização');
            // depois de atualizar: uma empresa nova e um registo novo
            $db->run("INSERT INTO meta(key, value) VALUES ('depois_de_atualizar', '1')");
            $novo = demoCompany('Criada depois');
            $novoId = basename($novo->path, '.ideia');
            Auth::actAs(['username' => 'ana', 'role' => 'colaborador']);
            file_put_contents($data . '/acesso.json', json_encode(['users' => [['username' => 'ana', 'role' => 'colaborador', 'active' => true]]]));
            throws(fn() => Updates::rollback(), 'Só o administrador');
            @unlink($data . '/acesso.json');
            Auth::actAs(null);
            // no Windows um ficheiro aberto não se apaga: fecha as ligações como no fim de um pedido
            unset($novo, $db);
            gc_collect_cycles();
            $r = Updates::rollback();
            same(['reload' => true, 'to' => '0.1.0'], $r);
            same('versão 0.1.0', file_get_contents($root . '/index.php'), 'programa anterior reposto');
            check(!is_file($data . "/{$novoId}.ideia"), 'empresa criada depois sai da pasta de dados');
            $after = glob($data . '/backups/depois-de-' . IDEIA_VERSION . '_*')[0] ?? '';
            check(is_file("$after/{$novoId}.ideia") && is_file("$after/{$id}.ideia"), 'estado de depois guardado');
            $p = new PDO('sqlite:' . $data . "/{$id}.ideia");
            same(false, $p->query("SELECT value FROM meta WHERE key = 'depois_de_atualizar'")->fetchColumn(), 'dados de antes repostos');
            same('revertida', updLast()['resultado']);
            same(false, Updates::locked());
        } finally {
            $restore();
        }
    },

    'autoteste falhado: fica bloqueado com aviso urgente; o administrador pode continuar' => function () {
        [$data, , $restore] = updSandbox();
        try {
            demoCompany('Boa');
            file_put_contents($data . '/estragada.ideia', 'isto não é uma base de dados SQLite');
            // a cópia antes de atualizar diz qual é o ficheiro estragado (e não que há uma gravação demorada)
            throws(fn() => Updates::backupAll(IDEIA_VERSION), 'estragada.ideia não é uma base de dados válida');
            rename($data . '/estragada.ideia', $data . '/estragada.tmp');
            $backup = Updates::backupAll(IDEIA_VERSION);
            rename($data . '/estragada.tmp', $data . '/estragada.ideia');
            updAppliedLock('0.1.0', $backup, null);
            Updates::finishIfNeeded();
            $lock = Updates::lock();
            same('autoteste-falhou', $lock['etapa']);
            check(count(array_filter($lock['problems'], fn($p) => str_starts_with($p, 'estragada:'))) === 1, 'problema da empresa estragada');
            same(true, Updates::status()['interrupted'], 'aparece como interrompida');
            check((bool) array_filter(updTitles(), fn($t) => str_contains($t, 'autoteste')), 'notificação do autoteste');
            // um segundo pedido não repete o autoteste
            Updates::finishIfNeeded();
            same('autoteste-falhou', Updates::lock()['etapa']);
            Updates::guard('updates.resume', 'POST'); // continuar é aceite durante o bloqueio
            throws(fn() => Updates::guard('items.save', 'POST'), 'Atualização em curso');
            Updates::resume();
            same(false, Updates::locked());
            same('ok', updLast()['resultado']);
        } finally {
            $restore();
        }
    },

    'interrompida antes da troca: retomar repõe os ficheiros antigos e regista "interrompida"' => function () {
        [$data, $root, $restore] = updSandbox();
        try {
            putenv('IDEIA_UPDATE_STRATEGY=no-local');
            $prev = Updates::dir() . '/anterior-0.1.0';
            Updates::copyTree($root, $prev, ['config.php', 'data']);
            file_put_contents($root . '/index.php', 'meio copiado');
            file_put_contents(Companies::dataDir() . '/.atualizacao.lock', json_encode(['etapa' => 'aplicar', 'de' => IDEIA_VERSION, 'para' => '99.2.0',
                'anterior' => $prev, 'backup' => null, 'at' => date('Y-m-d H:i:s', time() - 3600), 'updated_at' => date('Y-m-d H:i:s', time() - 3600)]));
            same(true, Updates::status()['interrupted'], 'parada há uma hora');
            Updates::resume();
            same('versão 0.1.0', file_get_contents($root . '/index.php'), 'ficheiros antigos repostos');
            same(false, Updates::locked());
            same('interrompida', updLast()['resultado']);
            // sem bloqueio, retomar não faz nada
            same(false, Updates::resume()['locked']);
            // bloqueio recente de outra versão a meio: ainda não conta como interrompido
            file_put_contents(Companies::dataDir() . '/.atualizacao.lock', json_encode(['etapa' => 'download', 'de' => IDEIA_VERSION, 'para' => '99.2.0', 'updated_at' => date('Y-m-d H:i:s')]));
            same(false, Updates::status()['interrupted']);
            // à espera do lançador: nunca é interrompida
            file_put_contents(Companies::dataDir() . '/.atualizacao.lock', json_encode(['etapa' => 'a-reiniciar', 'de' => IDEIA_VERSION, 'para' => '99.2.0', 'updated_at' => '2020-01-01 00:00:00']));
            same(false, Updates::status()['interrupted']);
        } finally {
            $restore();
        }
    },

    'pacote portátil: "ao fechar" fica pendente, o lançador troca a pasta app/ e volta atrás' => function () {
        [$data, $root, $restore] = updSandbox();
        try {
            putenv('IDEIA_UPDATE_STRATEGY=pasta');
            $db = demoCompany('Portátil');
            [, $m] = updPackage('99.3.0');
            same(true, Updates::status()['can_defer']);
            $r = Updates::start('ao_fechar');
            same(true, $r['scheduled']);
            same(false, Updates::locked(), 'ao fechar não bloqueia já');
            same('99.3.0', Updates::status()['pending']['versao']);
            same('versão 0.1.0', file_get_contents($root . '/index.php'), 'nada trocado antes de fechar');
            // o lançador, ao arrancar: cópia de segurança e troca da pasta
            $msg = Updates::launcherApply();
            check(str_contains((string) $msg, '99.3.0 aplicada'), (string) $msg);
            same('versão 99.3.0', file_get_contents($root . '/index.php'));
            $old = dirname($root) . '/app.anterior-' . IDEIA_VERSION;
            same('versão 0.1.0', file_get_contents($old . '/index.php'), 'pasta anterior guardada ao lado');
            same('<?php return [];', file_get_contents($old . '/config.php'), 'a pasta anterior leva a configuração (é a pasta inteira)');
            $lock = Updates::lock();
            same('aplicada', $lock['etapa']);
            check(is_file($lock['backup'] . '/' . basename($db->path)), 'cópia feita pelo lançador');
            // voltar atrás pelo lançador
            $lock['de'] = '99.3.0';
            $lock['para'] = IDEIA_VERSION;
            file_put_contents(Companies::dataDir() . '/.atualizacao.lock', json_encode($lock));
            touch(Updates::dir() . '/reverter');
            $msg = Updates::launcherApply();
            same('Voltou à versão ' . IDEIA_VERSION . '.', $msg);
            same('versão 0.1.0', file_get_contents($root . '/index.php'));
            check(is_dir(dirname($root) . '/app.revertida-99.3.0'), 'versão revertida guardada');
            same(false, Updates::locked());
            same('revertida', updLast()['resultado']);
            // pendente de uma versão igual ou anterior à atual: descartado
            file_put_contents(Updates::dir() . '/pendente.json', json_encode(['versao' => '0.0.1', 'de' => IDEIA_VERSION, 'app' => $root]));
            same(null, Updates::launcherApply());
            check(!is_file(Updates::dir() . '/pendente.json'));
            same(null, Updates::launcherApply(), 'sem nada pendente');
        } finally {
            $restore();
        }
    },

    'pacote portátil: atualizar agora pede ao lançador para reiniciar; falhas ficam no histórico e avisam' => function () {
        [$data, $root, $restore] = updSandbox();
        try {
            putenv('IDEIA_UPDATE_STRATEGY=pasta');
            demoCompany('Reinício');
            updPackage('99.4.0');
            $r = Updates::start();
            same(['restart' => true, 'to' => '99.4.0'], $r);
            check(is_file(Updates::dir() . '/reiniciar'), 'sinal para o lançador');
            same('a-reiniciar', Updates::lock()['etapa']);
            same(false, Updates::status()['interrupted'], 'à espera do lançador');
            // a pasta nova desapareceu entretanto: nada a aplicar
            $p = json_decode((string) file_get_contents(Updates::dir() . '/pendente.json'), true);
            Updates::removeTree(dirname($p['app']));
            same(null, Updates::launcherApply());
            // pasta app/ que não se consegue mudar de nome (a pasta nova é um ficheiro): falha registada, sem bloqueio
            @unlink(Companies::dataDir() . '/.atualizacao.lock');
            mkdir($p['app'], 0775, true);
            Updates::removeTree($root);
            $msg = Updates::launcherApply();
            check(str_starts_with((string) $msg, 'A atualização não foi aplicada'), (string) $msg);
            same('falhou', updLast()['resultado']);
            same(false, Updates::locked());
            check((bool) array_filter(updTitles(), fn($t) => str_contains($t, 'não foi aplicada')), 'aviso urgente');
            // voltar atrás sem versão anterior guardada
            file_put_contents(Companies::dataDir() . '/.atualizacao.lock', json_encode(['etapa' => 'reverter', 'de' => '99.4.0', 'para' => IDEIA_VERSION, 'anterior' => $data . '/nao-existe']));
            touch(Updates::dir() . '/reverter');
            same('Não foi possível voltar atrás: a versão anterior já não existe.', Updates::launcherApply());
            same(false, Updates::locked());
        } finally {
            $restore();
        }
    },

    'recusas: sem versão nova, não administrador, "ao fechar" fora do portátil, cópia impossível e voltar atrás sem cópia' => function () {
        [$data, $root, $restore] = updSandbox();
        try {
            putenv('IDEIA_UPDATE_STRATEGY=no-local');
            updManifest(['versao' => '0.0.1']);
            Updates::check(true);
            throws(fn() => Updates::start(), 'Não há nenhuma versão nova');
            [$zip] = updPackage('99.5.0');
            throws(fn() => Updates::start('ao_fechar'), 'tem de ser feita agora');
            file_put_contents($data . '/acesso.json', json_encode(['users' => [['username' => 'rui', 'role' => 'leitura', 'active' => true]]]));
            Auth::actAs(['username' => 'rui', 'role' => 'leitura']);
            throws(fn() => Updates::start(), 'Só o administrador');
            throws(fn() => Updates::resume(), 'Só o administrador');
            same(false, Updates::status()['can_update']);
            @unlink($data . '/acesso.json');
            Auth::actAs(null);
            // a cópia antes de atualizar não se consegue criar: nada muda e o bloqueio sai
            file_put_contents($data . '/ficheiro', 'x');
            Config::override(['backup_dir' => $data . '/ficheiro/backups']);
            throws(fn() => Updates::start(), 'cópia antes de atualizar');
            same(false, Updates::locked());
            same('versão 0.1.0', file_get_contents($root . '/index.php'));
            Config::override(['backup_dir' => $data . '/backups']);
            // pacote alterado depois de assinado o manifesto
            file_put_contents($zip, 'outra coisa');
            throws(fn() => Updates::start(), 'não confere');
            same(false, Updates::locked());
            throws(fn() => Updates::rollback(), 'Não há uma versão anterior');
            // manifesto sem ficheiro: impedimento antes de começar
            same(true, in_array('O manifesto não indica o ficheiro da atualização.', Updates::preflight(['versao' => '99.5.0']), true));
            // pasta do programa sem escrita (aqui: que já não existe): impedimento
            putenv('IDEIA_UPDATE_ROOT=' . $data . '/nao-existe');
            check((bool) array_filter(Updates::preflight(['versao' => '99.5.0']), fn($p) => str_contains($p, 'pasta do programa')), 'pasta do programa sem escrita');
        } finally {
            $restore();
        }
    },

    'cópia de árvores: ignora as pastas pedidas, escreve cada ficheiro inteiro e recusa destino impossível' => function () {
        $base = sys_get_temp_dir() . '/ideia-copytree-' . getmypid();
        Updates::removeTree($base);
        mkdir("$base/a/sub/fundo", 0775, true);
        mkdir("$base/a/.git", 0775, true);
        file_put_contents("$base/a/um.txt", '1');
        file_put_contents("$base/a/sub/fundo/dois.txt", '2');
        file_put_contents("$base/a/.git/HEAD", 'ref');
        file_put_contents("$base/a/config.php", 'segredo');
        Updates::copyTree("$base/a", "$base/b", ['.git', 'config.php']);
        same('2', file_get_contents("$base/b/sub/fundo/dois.txt"));
        check(!is_dir("$base/b/.git") && !is_file("$base/b/config.php"), 'pastas e ficheiros ignorados');
        same([], glob("$base/b/*.ideia-tmp") ?: [], 'sem ficheiros temporários');
        file_put_contents("$base/ficheiro", 'x');
        throws(fn() => Updates::copyTree("$base/a", "$base/ficheiro/c"), 'Não foi possível criar');
        Updates::removeTree($base);
        check(!is_dir($base), 'árvore apagada');
        Updates::removeTree($base); // apagar o que não existe não dá erro
    },
];
