<?php
use Ideia\Api;

/**
 * Percurso de todas as ações da API dentro do processo dos testes (conta para a cobertura): cada ação, chamada com
 * parâmetros simples sobre uma empresa com dados, responde em JSON (ou como download) e nunca com "Erro interno".
 */
function apiPercurso(string $action, array $in, bool $read): array
{
    $_GET = ['action' => $action] + ($read ? $in : ['c' => $in['c']]);
    $_POST = $read ? [] : $in;
    $_SERVER = ['REQUEST_METHOD' => $read ? 'GET' : 'POST', 'REMOTE_ADDR' => '127.0.0.1', 'HTTP_X_REQUESTED_WITH' => 'IDEIA', 'CONTENT_TYPE' => 'application/x-www-form-urlencoded'];
    ob_start();
    @Api::handle(); // cabeçalhos HTTP já enviados pela linha de comandos
    $out = (string) ob_get_clean();
    $json = json_decode($out, true);
    return is_array($json) ? $json : ['download' => strlen($out)];
}

return [
    'API: todas as ações respondem sem erro interno (leitura com dados e escrita com pedido vazio)' => function () {
        $db = demoCompany('Percurso API');
        $c = basename($db->path, '.ideia');
        $src = (string) file_get_contents(__DIR__ . '/../../src/Api.php');
        preg_match_all("/case '([a-z_]+(?:\\.[a-z_]+)?)'/", $src, $m);
        $actions = array_values(array_unique($m[1]));
        check(count($actions) > 200, 'lista de ações encontrada');
        $read = (new ReflectionClassConstant(Api::class, 'READ'))->getValue();
        // mudam o estado global (sessões, atualizações, restauro) e têm testes próprios
        $skip = ['auth.setup', 'auth.logout', 'auth.disable', 'auth.login', 'updates.start', 'updates.rollback', 'updates.resume', 'updates.check', 'companies.restore', 'system.reset', 'companies.delete', 'company.delete', 'backup.external_run',
            // enviam ao serviço de erros (rede): BugCatcherTest cobre-as com o envio simulado
            'bugs.report', 'bugs.flush', 'bugs.test'];
        $in = ['c' => $c, 'year' => 2025, 'id' => 1, 'from' => '2025-01-01', 'to' => '2025-12-31', 'month' => '2025-02', 'type' => 'FT', 'account' => '211', 'code' => '211'];
        $internal = [];
        $answered = 0;
        foreach ($actions as $a) {
            if (in_array($a, $skip, true)) {
                continue;
            }
            $r = apiPercurso($a, $in, in_array($a, $read, true));
            $answered++;
            if (str_starts_with((string) ($r['error'] ?? ''), 'Erro interno') || isset($r['raw'])) {
                $internal[] = $a . ': ' . ($r['error'] ?? '');
            }
        }
        same([], $internal, 'ações sem erro interno');
        check($answered > 200);
        same(true, apiPercurso('company.info', ['c' => $c], true)['ok'], 'a empresa continua utilizável');
    },
];
