<?php
declare(strict_types=1);

namespace Ideia;

use Ideia\Routes\Request;
use Ideia\Routes\Route;

/**
 * Entrada da API: valida o pedido (origem, HTTPS, método, sessão, perfil), abre a empresa e chama a ação.
 * As ações estão em src/Routes/, um ficheiro por módulo, com as marcas de cada uma (Route).
 */
final class Api
{
    /** Sem sessão: ações públicas; no servidor (internet) o envio de erros não fica aberto a visitantes anónimos. */
    private static function isPublic(string $action): bool
    {
        return Route::has($action, Route::PUBLIC) || (!Server::isServer() && Route::has($action, Route::PUBLIC_LOCAL));
    }

    /** Ações de leitura (GET), para os testes e a documentação. */
    public static function readActions(): array
    {
        return Route::with(Route::READ);
    }

    public static function handle(): void
    {
        // uma lista onde se espera texto (pedido feito à mão) dá só um aviso do PHP e o valor "Array": passa a ser recusada
        // como os outros dados de tipo errado (\TypeError, mais abaixo), em vez de seguir com um valor inventado
        set_error_handler(static function (int $no, string $msg): bool {
            if ($msg === 'Array to string conversion') {
                throw new \TypeError($msg);
            }
            return false;
        }, E_WARNING);
        try {
            self::handleRequest();
        } finally {
            restore_error_handler();
        }
    }

    private static function handleRequest(): void
    {
        try {
            self::guard();
            // primeiro pedido depois de trocar a versão: migra as empresas, faz o autoteste e liberta o bloqueio
            Updates::finishIfNeeded();
            $action = (string) ($_GET['action'] ?? '');
            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            if ($action === '') {
                throw new UserError('Ação em falta.');
            }
            BugCatcher::setContext($method . ' ' . preg_replace('/[^\w.]/', '', $action));
            if (!Route::has($action, Route::READ) && $method !== 'POST') {
                throw new UserError('Esta ação exige POST.');
            }
            $in = $_GET;
            // o browser nunca manda listas no endereço (?x[]=1): só um pedido feito à mão, que daria avisos do PHP
            foreach ($in as $v) {
                if (is_array($v)) {
                    throw new UserError('Pedido com dados inválidos.');
                }
            }
            if ($method === 'POST') {
                $ct = $_SERVER['CONTENT_TYPE'] ?? '';
                if (str_starts_with($ct, 'application/json')) {
                    $raw = trim((string) file_get_contents('php://input'));
                    $body = $raw === '' ? [] : json_decode($raw, true);
                    if (!is_array($body)) {
                        throw new UserError('Pedido JSON inválido.');
                    }
                    $in = array_merge($in, $body);
                } else {
                    $in = array_merge($in, $_POST);
                    foreach (['options', 'map'] as $k) {
                        if (isset($in[$k]) && is_string($in[$k])) {
                            $in[$k] = json_decode($in[$k], true) ?: [];
                        }
                    }
                }
            }
            // primeiro contabilista (modo servidor, ainda sem utilizadores): a única escrita aceite sem sessão
            $firstSetup = $action === 'auth.setup' && !Auth::enabled();
            if (!self::isPublic($action) && !$firstSetup && !Auth::loggedIn()) {
                self::json(['ok' => false, 'auth' => true, 'error' => Auth::enabled() ? 'A sessão terminou. Introduza a palavra-passe.' : 'É preciso criar o primeiro utilizador antes de usar o programa.'], 401);
                return;
            }
            self::authorize($action);
            // durante uma atualização só passam leituras (e as ações do próprio atualizador)
            Updates::guard($action, $method);
            $db = null;
            if (!Route::has($action, Route::GLOBAL)) {
                $db = Companies::open((string) ($in['c'] ?? ''));
            }
            // versão que já não conhece uma regra fiscal em vigor: confirmação antes de emitir, processar ou exportar
            Updates::requireFiscalConfirm($action, $db, $in);
            // DL 79/2020, art. 9.º: com a integridade quebrada a empresa fica só de leitura até ao relato técnico do produtor
            Integrity::guard($action, $db, $method);
            Sales::takeIssued();
            $result = self::dispatch($action, $db, $in);
            $issued = Sales::takeIssued();
            if ($db && $issued) {
                // art. 7.º, n.º 1: documento fiscal emitido vai logo à e-Fatura (sem ligação fica pendente, em contingência)
                $auto = Efatura::autoSend($db, $issued);
                if ($auto && is_array($result)) {
                    $result['efatura_auto'] = $auto;
                }
            }
            Notifications::afterAction($action, $db, $in, $result);
            if ($result instanceof Download) {
                $result->send();
                return;
            }
            self::json(['ok' => true, 'data' => $result]);
        } catch (UpdatingError $e) {
            self::json(['ok' => false, 'error' => $e->getMessage(), 'updating' => true], 503);
        } catch (OutdatedError $e) {
            self::json(['ok' => false, 'error' => $e->getMessage(), 'outdated' => true], 409);
        } catch (UserError $e) {
            if ($e->getCode() === 423) {
                self::json(['ok' => false, 'error' => $e->getMessage(), 'locked' => true], 423);
                return;
            }
            self::json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() === 403 ? 403 : 400);
        } catch (\TypeError $e) {
            // parâmetros com o tipo errado (ex.: lista onde se espera uma data) só chegam de pedidos feitos à mão;
            // fica registado como erro para não esconder uma falha do próprio programa
            error_log('[IDEIA] ' . $e);
            BugCatcher::notify($e, 'warning', false);
            self::json(['ok' => false, 'error' => 'Pedido com dados inválidos.'], 400);
        } catch (\Throwable $e) {
            error_log('[IDEIA] ' . $e);
            BugCatcher::notify($e, 'error', false);
            $msg = $e->getMessage();
            $perm = str_contains($msg, 'readonly database') || str_contains($msg, 'unable to open database');
            if (!Server::exposeDetails()) {
                // no servidor (ou para outro computador) não se mostram caminhos nem mensagens internas do PHP
                $ref = Server::errorRef();
                error_log("[IDEIA] ref {$ref}: {$msg}");
                self::json(['ok' => false, 'error' => ($perm ? 'A pasta de dados do servidor não tem permissão de escrita. ' : 'Erro interno. ')
                    . "Indique ao administrador a referência {$ref} (fica no registo de erros do servidor)."], 500);
                return;
            }
            if ($perm) {
                // causa mais comum no XAMPP: a pasta de dados não pertence ao utilizador do Apache
                $dir = Companies::dataDir();
                self::json(['ok' => false, 'error' => "Sem permissão para escrever na pasta de dados ({$dir}). "
                    . "No Mac, abra o Terminal e corra: sudo chown -R daemon \"{$dir}\" — no Windows, dê permissão de escrita à pasta. Depois recarregue a página."], 500);
                return;
            }
            self::json(['ok' => false, 'error' => 'Erro interno: ' . $msg], 500);
        }
    }

    private static function guard(): void
    {
        if (!Config::get('allow_remote', false) && !Server::isLocalRequest()) {
            throw new UserError('Acesso permitido apenas a partir deste computador. Para usar na rede local, ative allow_remote em config.php (ou IDEIA_ALLOW_REMOTE=1).');
        }
        if (Server::requiresHttps()) {
            throw new UserError('Ligação insegura: este servidor só aceita ligações HTTPS. Abra o endereço começado por https://.', 403);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'IDEIA') {
            throw new UserError('Pedido recusado (cabeçalho em falta).');
        }
    }

    public static function json(array $data, int $status = 200): void
    {
        if (!headers_sent()) { // nos testes (CLI) a saída já começou
            http_response_code($status);
            Server::headers();
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Permissões por perfil (só quando há utilizadores configurados). */
    private static function authorize(string $action): void
    {
        if (self::isPublic($action) || !Auth::enabled()) {
            return;
        }
        $role = Auth::role();
        if ($role === 'leitura' && !Route::has($action, Route::READ) && !Route::has($action, Route::READONLY_OK)) {
            throw new UserError('O seu perfil é "Só leitura": pode consultar, imprimir e exportar, mas não alterar dados.');
        }
        if ($role !== 'admin' && Route::has($action, Route::ADMIN)) {
            throw new UserError('Esta operação é reservada ao contabilista (administrador). O seu perfil é "' . (Auth::ROLES[$role]['name'] ?? $role) . '".');
        }
        if (Route::has($action, Route::PAYROLL) && !Auth::canPayroll()) {
            throw new UserError('Não tem acesso ao Pessoal (salários e dados dos trabalhadores). Peça ao administrador para lho dar em Dados e configuração → Empresa e cópias → Utilizadores e acessos.', 403);
        }
    }

    private static function dispatch(string $action, ?Db $db, array $in): mixed
    {
        $route = Route::find($action);
        if ($route === null) {
            throw new UserError("Ação desconhecida: {$action}");
        }
        return ($route[1])(new Request($action, $db, $in), $db, $in);
    }
}
