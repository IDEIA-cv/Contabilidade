<?php
use Ideia\Routes\Request;
use Ideia\Routes\Route;
use Ideia\UserError;

/**
 * Tabela de ações da API (src/Routes): cada módulo num ficheiro, sem nomes repetidos, marcas coerentes e o mesmo prefixo
 * sempre no mesmo módulo (quem procura "sales.*" encontra tudo em SalesRoutes).
 */
return [
    'API: cada ação tem marcas válidas e uma função; prefixos não se espalham por vários módulos' => function () {
        $all = Route::FLAGS_ALL;
        $owner = [];
        $total = 0;
        foreach (Route::MODULES as $module) {
            $routes = $module::routes();
            check($routes !== [], "{$module} tem ações");
            foreach ($routes as $action => $r) {
                $total++;
                check((bool) preg_match('/^[a-z_]+(\.[a-z_0-9]+)?$/', $action), "nome válido: {$action}");
                check(is_int($r[0]) && ($r[0] & ~$all) === 0, "marcas conhecidas: {$action}");
                check($r[1] instanceof \Closure, "função: {$action}");
                $prefix = explode('.', $action)[0];
                check(!isset($owner[$prefix]) || $owner[$prefix] === $module, "prefixo {$prefix} só em {$module}");
                $owner[$prefix] = $module;
            }
        }
        same($total, count(Route::table()));
        check($total > 250, 'todas as ações carregadas');
    },

    'API: marcas sensíveis — públicas só as de entrada, Pessoal com acesso próprio, só leitura nunca em tarefas de administrador' => function () {
        same(['auth.login', 'auth.status', 'ping'], (function () { $a = Route::with(Route::PUBLIC); sort($a); return $a; })());
        same(['bugs.flush', 'bugs.report'], (function () { $a = Route::with(Route::PUBLIC_LOCAL); sort($a); return $a; })());
        foreach (array_keys(Route::table()) as $a) {
            same(str_starts_with($a, 'payroll.'), Route::has($a, Route::PAYROLL), "acesso ao Pessoal: {$a}");
            check(!(Route::has($a, Route::ADMIN) && Route::has($a, Route::READONLY_OK)), "administrador e só leitura ao mesmo tempo: {$a}");
            check(!(Route::has($a, Route::READ) && Route::has($a, Route::READONLY_OK)), "marca READONLY_OK só em escritas: {$a}");
        }
        check(Route::find('nao.existe') === null && !Route::has('nao.existe', Route::READ), 'ação desconhecida');
        same(Route::with(Route::READ), \Ideia\Api::readActions());
    },

    'API: pedido valida o ano e o intervalo de meses antes de chamar o módulo' => function () {
        $r = new Request('reports.trial', null, ['year' => '2025', 'from' => '3', 'to' => '5']);
        same(2025, $r->year());
        same([3, 5], [$r->from, $r->to]);
        throws(fn() => (new Request('x', null, ['year' => 'abc']))->year(), 'Ano inválido');
        throws(fn() => new Request('x', null, ['from' => 6, 'to' => 2]), 'mês inicial');
        same(7, Request::int(['id' => '7'], 'id', 0));
        same(0, Request::int([], 'id', 0));
    },

    'API: GET numa escrita é recusado e ação desconhecida dá mensagem clara' => function () {
        $db = demoCompany('Rotas');
        $c = basename($db->path, '.ideia');
        $call = function (string $method, string $action) use ($c): array {
            $_GET = ['action' => $action, 'c' => $c];
            $_POST = [];
            $_SERVER = ['REQUEST_METHOD' => $method, 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REQUESTED_WITH' => 'IDEIA', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
            ob_start();
            @\Ideia\Api::handle();
            return (array) json_decode((string) ob_get_clean(), true);
        };
        $r = $call('GET', 'sales.save');
        check(!$r['ok'] && str_contains($r['error'], 'POST'), 'escrita por GET');
        $r = $call('POST', 'nao.existe');
        check(!$r['ok'] && str_contains($r['error'], 'desconhecida'), 'ação desconhecida');
        $r = $call('GET', 'ping');
        check($r['ok'] === true, 'ping');
    },
];
