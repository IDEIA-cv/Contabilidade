<?php
use Ideia\BugCatcher;
use Ideia\Companies;
use Ideia\Config;
use Ideia\UserError;

/** Fila de erros por enviar, lida diretamente do ficheiro. */
function bugQueue(): array
{
    $f = Companies::dataDir() . '/erros/fila.jsonl';
    return is_file($f) ? array_map(static fn($l) => json_decode($l, true), file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES)) : [];
}

function bugClean(): void
{
    BugCatcher::reset();
    BugCatcher::useTransport(null);
    Config::override(['bugcatcher_key' => '', 'bugcatcher_enabled' => true]);
    BugCatcher::setEnabled(true);
    @unlink(Companies::dataDir() . '/erros/fila.jsonl');
}

return [
    'erros: exceção vai para a fila local sem dados da empresa (NIF, montantes, e-mails, textos, caminhos)' => function () {
        bugClean();
        $data = Companies::dataDir();
        try {
            throw new RuntimeException("Falhou o NIF 254123456 de 'Mercearia Boa Vista' (ana@empresa.cv), total 1.250.000,50 em {$data}/mercearia-boa-vista.ideia", 0, new LogicException('causa 987654'));
        } catch (Throwable $e) {
            BugCatcher::notify($e, 'error', false);
        }
        $q = bugQueue();
        same(1, count($q));
        $ev = $q[0];
        // as linhas de código à volta dos frames são o código-fonte (aqui, este teste), não dados
        $noCode = $ev;
        array_walk_recursive($noCode, static function (&$v, $k) { if (is_string($v) && preg_match('/^\d+$/', (string) $k)) { $v = ''; } });
        $json = json_encode($noCode, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        foreach (['254123456', 'Mercearia', 'ana@empresa.cv', '1.250.000', 'mercearia-boa-vista', $data, '987654'] as $secret) {
            check(!str_contains($json, $secret), "não pode sair: {$secret}");
        }
        same('RuntimeException', $ev['exception']['class']);
        check(str_contains($ev['exception']['message'], '[n]') && str_contains($ev['exception']['message'], '[email]'), $ev['exception']['message']);
        same('LogicException', $ev['exception']['previous'][0]['class']);
        same('tests/unit/BugCatcherTest.php', $ev['exception']['stacktrace'][0]['file'], 'caminho relativo à aplicação');
        same(true, $ev['exception']['stacktrace'][0]['in_project']);
        check(!empty($ev['exception']['stacktrace'][0]['code']), 'linhas de código à volta do frame');
        check(!str_contains($json, '"args"'), 'sem argumentos das funções');
        same('error', $ev['severity']);
        same(false, $ev['handled']);
        same(IDEIA_VERSION, $ev['app_version']);
        same(32, strlen($ev['user']['id']), 'só um identificador aleatório da instalação');
        check(!isset($ev['request']), 'sem pedido nem corpo');
    },
    'erros: mensagens do Pessoal com o nome do trabalhador nunca saem (CL art. 47.º, n.º 2)' => function () {
        bugClean();
        // os erros de validação do Pessoal trazem o nome do trabalhador: são UserError e ficam fora da fila
        $db = demoCompany();
        Ideia\FiscalParams::save($db, ['inps_employee_bp' => '8,5', 'inps_employer_bp' => '16']);
        $emp = Ideia\Payroll::saveEmployee($db, ['name' => 'Trabalhadora Secreta', 'base' => '20 000', 'irps_mode' => 'taxa']);
        $run = Ideia\Payroll::create($db, 2025, 9);
        $line = array_values(array_filter($run['lines'], static fn($l) => $l['name'] === 'Trabalhadora Secreta'))[0];
        try {
            Ideia\Payroll::updateLine($db, (int) $line['id'], ['absence' => '30 000']);
            check(false, 'faltas maiores do que o vencimento deviam ser recusadas');
        } catch (Throwable $e) {
            check($e instanceof UserError && str_contains($e->getMessage(), 'Trabalhadora Secreta'), 'a mensagem para o utilizador tem o nome');
            BugCatcher::notify($e, 'error', false);
        }
        same(0, count(bugQueue()), 'UserError com o nome não vai para a fila');
        // um erro inesperado com o nome entre aspas sai sem o nome
        BugCatcher::notify(new RuntimeException("Falhou o recibo de 'Trabalhadora Secreta' (NIF 254123456)"), 'error', false);
        $q = bugQueue();
        same(1, count($q));
        $msg = $q[0]['exception']['message']; // (as linhas de código à volta dos frames são este teste, não dados)
        check(!str_contains($msg, 'Trabalhadora Secreta') && !str_contains($msg, '254123456'), "nome e NIF limpos: {$msg}");
    },
    'erros: avisos ao utilizador (UserError) não são erros da aplicação; repetidos e excesso ficam de fora' => function () {
        bugClean();
        BugCatcher::notify(new UserError('Escolha um ficheiro.'));
        same(0, count(bugQueue()));
        $e = new RuntimeException('igual');
        BugCatcher::notify($e);
        BugCatcher::notify($e);
        same(1, count(bugQueue()), 'o mesmo erro só uma vez por pedido');
        for ($i = 0; $i < 30; $i++) {
            BugCatcher::notify(new RuntimeException('erro ' . chr(65 + $i)));
        }
        same(BugCatcher::MAX_PER_REQUEST, count(bugQueue()), 'no máximo ' . BugCatcher::MAX_PER_REQUEST . ' por pedido');
    },
    'erros: desligado não guarda nada e desligar apaga a fila' => function () {
        bugClean();
        BugCatcher::notify(new RuntimeException('antes'));
        same(1, count(bugQueue()));
        $st = BugCatcher::setEnabled(false);
        same(false, $st['enabled']);
        same(0, count(bugQueue()), 'desligar apaga o que ainda não saiu');
        BugCatcher::reset();
        BugCatcher::notify(new RuntimeException('depois'));
        same(0, count(bugQueue()));
        same('O envio de erros está desligado.', BugCatcher::flush()['message']);
        BugCatcher::setEnabled(true);
        Config::override(['bugcatcher_enabled' => false]);
        same(false, BugCatcher::enabled(), 'config.php desliga sempre');
        same(true, BugCatcher::status()['forced_off']);
        Config::override(['bugcatcher_enabled' => true]);
    },
    'erros: envio só com chave e internet; sem ligação fica tudo guardado; lotes de 50' => function () {
        bugClean();
        for ($i = 0; $i < 3; $i++) {
            BugCatcher::reset();
            for ($j = 0; $j < 10; $j++) {
                BugCatcher::notify(new RuntimeException("e{$i}-" . chr(65 + $j)));
            }
        }
        same(30, count(bugQueue()));
        Config::override(['bugcatcher_key' => null]);
        same(BugCatcher::DEFAULT_KEY, BugCatcher::key(), 'por omissão usa a chave pública do projeto');
        Config::override(['bugcatcher_key' => '']);
        $r = BugCatcher::flush();
        same(30, $r['pending'], 'sem chave nada sai');
        check(str_contains($r['message'], 'chave'));

        Config::override(['bugcatcher_key' => 'chave-de-teste', 'bugcatcher_endpoint' => 'https://bug.exemplo/']);
        $calls = [];
        BugCatcher::useTransport(function ($url, $json, $headers) use (&$calls) { $calls[] = compact('url', 'json', 'headers'); return [0, '']; });
        $r = BugCatcher::flush();
        same(30, $r['pending'], 'sem internet fica guardado');
        check(str_contains($r['message'], 'Sem ligação'));
        same('https://bug.exemplo/api/v1/events', $calls[0]['url']);
        check(in_array('X-IdeiaBug-Key: chave-de-teste', $calls[0]['headers'], true));
        same(30, count(json_decode($calls[0]['json'], true)['events']));

        BugCatcher::reset();
        for ($k = 0; $k < 3; $k++) { // passa dos 50 para testar os lotes
            for ($j = 0; $j < 10; $j++) {
                BugCatcher::notify(new RuntimeException("f{$k}-" . chr(65 + $j)));
            }
            BugCatcher::reset();
        }
        same(60, count(bugQueue()));
        $calls = [];
        BugCatcher::useTransport(function ($url, $json, $headers) use (&$calls) { $calls[] = count(json_decode($json, true)['events']); return [202, '{"status":"accepted","id":1}']; });
        $r = BugCatcher::flush();
        same([50, 10], $calls);
        same(60, $r['sent']);
        same(0, $r['pending']);
        same(0, count(bugQueue()));
        check(BugCatcher::status()['last_sent'] !== null);

        BugCatcher::notify(new RuntimeException('chave revogada'));
        BugCatcher::useTransport(fn() => [401, '{}']);
        $r = BugCatcher::flush();
        same(1, $r['pending'], 'chave recusada: fica guardado');
        check(str_contains((string) BugCatcher::status()['last_error'], '401'));
        bugClean();
    },
    'erros: API — erro inesperado do servidor e erro do browser entram na fila; definições só para o administrador' => function () {
        bugClean();
        // ficheiro de empresa estragado: erro interno (500), não um aviso
        $id = 'estragada-' . uniqid();
        file_put_contents(Companies::dataDir() . "/{$id}.ideia", str_repeat('lixo', 100));
        $r = callApi('company.info', ['c' => $id]);
        same(false, $r['ok']);
        $q = bugQueue();
        same(1, count($q), 'o erro interno ficou registado');
        same('GET company.info', $q[0]['context']);
        check(!str_contains(json_encode($q), $id), 'sem o nome do ficheiro da empresa');
        @unlink(Companies::dataDir() . "/{$id}.ideia");

        BugCatcher::reset();
        $h = ['HTTP_X_REQUESTED_WITH' => 'IDEIA', 'HTTP_USER_AGENT' => 'Teste/1.0'];
        $r = callApi('bugs.report', [], 'POST', ['class' => 'TypeError', 'message' => "x is undefined (cliente 'Ana')", 'route' => '#/c/:empresa/vendas/:id',
            'stack' => [['file' => 'http://127.0.0.1:8765/assets/js/views/sales.js?v=1', 'line' => 10, 'column' => 3, 'method' => 'render']]], $h);
        same(true, $r['ok']);
        $ev = bugQueue()[1];
        same('TypeError', $ev['exception']['class']);
        same('assets/js/views/sales.js', $ev['exception']['stacktrace'][0]['file']);
        same('browser', $ev['metadata']['ideia']['origem']);
        check(!str_contains($ev['exception']['message'], 'Ana'));
        same(2, callApi('bugs.status')['data']['pending']);

        Ideia\Auth::actAs(['username' => 'col', 'role' => 'colaborador', 'name' => 'Colaborador']);
        try {
            $r = callApi('bugs.save', [], 'POST', ['enabled' => '0'], $h);
            check(str_contains((string) ($r['error'] ?? ''), 'administrador') || ($r['ok'] ?? false) === true, 'resposta inesperada');
        } finally {
            Ideia\Auth::actAs(null);
        }
        $r = callApi('bugs.save', [], 'POST', ['enabled' => '0'], $h);
        same(false, $r['data']['enabled']);
        bugClean();
    },
    'erros: handlers globais apanham avisos, exceções não apanhadas e erros fatais (processo à parte)' => function () {
        $dir = sys_get_temp_dir() . '/ideia-bug-' . uniqid();
        mkdir($dir);
        $boot = var_export(IDEIA_ROOT . '/src/bootstrap.php', true);
        $out = [];
        $cases = [
            'aviso' => "\$a = []; echo \$a['nao_existe'];",
            'excecao' => "throw new RuntimeException('rebentou');",
            'fatal' => "nao_existe_esta_funcao_x();", // Error não apanhado
            'memoria' => "ini_set('memory_limit', '8M'); \$s = []; while (true) { \$s[] = str_repeat('x', 100000); }",
        ];
        foreach ($cases as $name => $code) {
            $script = "$dir/$name.php";
            file_put_contents($script, "<?php require $boot;\n$code\n");
            // o mesmo php.ini e pasta de extensões do processo de testes (no Windows o PHP portátil não as encontra sozinho)
            $ini = php_ini_loaded_file();
            $cmd = escapeshellarg(PHP_BINARY) . ($ini ? ' -c ' . escapeshellarg($ini) : '')
                . (ini_get('extension_dir') ? ' -d extension_dir=' . escapeshellarg((string) ini_get('extension_dir')) : '')
                . ' -d display_errors=0 -d log_errors=0 ' . escapeshellarg($script) . ' 2>&1';
            putenv("IDEIA_DATA_DIR=$dir");
            $caseOut = [];
            exec($cmd, $caseOut);
            $out = array_merge($out, ["[$name]"], array_slice($caseOut, 0, 3));
            putenv('IDEIA_DATA_DIR');
        }
        $lines = is_file("$dir/erros/fila.jsonl") ? (file("$dir/erros/fila.jsonl", FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        check($lines !== [], 'nenhum erro na fila; saída do PHP: ' . implode(' | ', array_slice($out, 0, 5)));
        $classes = array_map(static fn($l) => json_decode($l, true)['exception']['class'], $lines);
        // PHP 8.0: depois de esgotar a memória o PHP já não deixa o registo correr (fica só no registo de erros do PHP);
        // o pacote portátil e os servidores usam versões mais recentes
        $expected = PHP_VERSION_ID >= 80100 ? ['PHP Warning', 'RuntimeException', 'Error', 'PHP Fatal error'] : ['PHP Warning', 'RuntimeException', 'Error'];
        same($expected, $classes, 'saída do PHP: ' . implode(' | ', $out) . ' · memory_limit ' . ini_get('memory_limit'));
        same('cli', json_decode($lines[1], true)['context']);
        array_map('unlink', glob("$dir/erros/{,.}[!.]*", GLOB_BRACE) ?: []);
        @rmdir("$dir/erros");
        array_map('unlink', glob("$dir/*") ?: []);
        @rmdir($dir);
    },
    'erros: problema descrito na Ajuda vai para a fila com o texto ocultado e tenta enviar logo (v0.28)' => function () {
        bugClean();
        Config::override(['bugcatcher_key' => 'chave-de-teste', 'bugcatcher_endpoint' => 'https://bug.exemplo/']);
        $sent = [];
        BugCatcher::useTransport(function ($url, $json, $headers) use (&$sent) { $sent[] = json_decode($json, true)['events']; return [0, '']; });
        $r = BugCatcher::feedback("Ao emitir a fatura do cliente 'Loja Sal' (NIF 254123456, ana@loja.cv) o total ficou 1.250,00 e não 1.500", '#/c/:empresa/ajuda/contacto');
        same(1, $r['pending'], 'sem internet fica na fila');
        same(1, count($sent), 'tentou enviar logo');
        $ev = bugQueue()[0];
        same('ComunicadoPeloUtilizador', $ev['exception']['class']);
        same('info', $ev['severity']);
        same(true, $ev['handled']);
        same('ajuda', $ev['metadata']['ideia']['origem']);
        $json = json_encode($ev, JSON_UNESCAPED_UNICODE);
        foreach (['Loja Sal', '254123456', 'ana@loja.cv', '1.250,00', '1.500'] as $secret) {
            check(!str_contains($json, $secret), "não pode sair: {$secret}");
        }
        check(str_contains($ev['exception']['message'], 'Ao emitir a fatura'), $ev['exception']['message']);
        throws(fn() => BugCatcher::feedback('erro'), 'numa frase');
        BugCatcher::setEnabled(false);
        throws(fn() => BugCatcher::feedback('A fatura não imprime no Safari.'), 'desligado');
        bugClean();
    },
];
