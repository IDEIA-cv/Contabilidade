<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\Auth;
use Ideia\BugCatcher;
use Ideia\Companies;
use Ideia\Db;
use Ideia\Input;
use Ideia\Notifications;
use Ideia\Server;
use Ideia\System;
use Ideia\TechDoc;
use Ideia\Terms;
use Ideia\Updates;

/** Ações da API: Programa: diagnóstico, envio de erros, acessos, termos, notificações e atualizações. Ver Route para as marcas de cada ação. */
final class SystemRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        $notificationsDelete = static function (Request $req, ?Db $db, array $in): mixed {
            $n = 0;
            $all = !empty($in['all']);
            foreach (['empresa', 'sistema'] as $scope) {
                $ids = array_map('intval', (array) ($in['ids'][$scope] ?? []));
                if (!$ids && !($all && in_array($in['scope'] ?? 'ambos', [$scope, 'ambos'], true))) {
                    continue;
                }
                $pdo = $scope === 'sistema' ? Notifications::systemPdo() : Request::companyPdo($in);
                if ($pdo !== null) {
                    $n += $req->action === 'notifications.read' ? Notifications::markRead($pdo, $ids, $all) : Notifications::delete($pdo, $ids, $all);
                }
            }
            return ['changed' => $n] + Request::notificationCount($in, false);
        };
        return [
            'ping' => [Route::READ | Route::GLOBAL | Route::PUBLIC, static function (Request $req, ?Db $db, array $in): mixed {
                if (!Server::exposeDetails()) { // no servidor não se revelam versões do PHP nem caminhos de pastas
                    return ['app' => 'IDEIA Contabilidade', 'version' => IDEIA_VERSION, 'mode' => Server::mode()];
                }
                return ['app' => 'IDEIA Contabilidade', 'version' => IDEIA_VERSION, 'mode' => Server::mode(), 'php' => PHP_VERSION, 'sqlite' => (new \PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn(), 'data_dir' => Companies::dataDir()];
            }],
            'bugs.report' => [Route::GLOBAL | Route::PUBLIC_LOCAL, static function (Request $req, ?Db $db, array $in): mixed {
                BugCatcher::notifyBrowser($in);
                return true;
            }],
            'bugs.flush' => [Route::GLOBAL | Route::PUBLIC_LOCAL, static fn(Request $req, ?Db $db, array $in): mixed => BugCatcher::flush()],
            'bugs.feedback' => [Route::GLOBAL | Route::READONLY_OK, static fn(Request $req, ?Db $db, array $in): mixed => BugCatcher::feedback((string) ($in['message'] ?? ''), (string) ($in['route'] ?? ''))],
            'bugs.status' => [Route::READ | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => BugCatcher::status()],
            'bugs.save' => [Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => BugCatcher::setEnabled(Input::flag($in['enabled'] ?? null))],
            'bugs.test' => [Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => BugCatcher::test()],
            'auth.status' => [Route::READ | Route::GLOBAL | Route::PUBLIC, static fn(Request $req, ?Db $db, array $in): mixed => Auth::status()],
            'auth.login' => [Route::GLOBAL | Route::PUBLIC | Route::READONLY_OK, static fn(Request $req, ?Db $db, array $in): mixed => Auth::login((string) ($in['username'] ?? ''), (string) ($in['password'] ?? ''))],
            'auth.logout' => [Route::GLOBAL | Route::READONLY_OK, static function (Request $req, ?Db $db, array $in): mixed {
                Auth::logout();
                return true;
            }],
            'auth.setup' => [Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Auth::setup((string) ($in['username'] ?? ''), (string) ($in['name'] ?? ''), (string) ($in['password'] ?? ''), (string) ($in['code'] ?? ''))],
            'auth.users' => [Route::READ | Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => ['users' => Auth::users(), 'roles' => Auth::ROLES]],
            'auth.log' => [Route::READ | Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Auth::accessLog()],
            'auth.user_save' => [Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Auth::saveUser($in)],
            'auth.user_delete' => [Route::ADMIN | Route::GLOBAL, static function (Request $req, ?Db $db, array $in): mixed {
                Auth::deleteUser((string) ($in['username'] ?? ''));
                return true;
            }],
            'auth.disable' => [Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Auth::disable((string) ($in['password'] ?? ''))],
            'auth.profile' => [Route::GLOBAL | Route::READONLY_OK, static fn(Request $req, ?Db $db, array $in): mixed => Auth::updateProfile((string) ($in['name'] ?? ''))],
            'auth.password' => [Route::GLOBAL | Route::READONLY_OK, static function (Request $req, ?Db $db, array $in): mixed {
                Auth::changePassword((string) ($in['current'] ?? ''), (string) ($in['password'] ?? ''));
                return true;
            }],
            'system.check' => [Route::READ | Route::GLOBAL, static function (Request $req, ?Db $db, array $in): mixed {
                if (Server::isServer() && Auth::role() !== 'admin') {
                    return ['ok' => true, 'checks' => [], 'data_dir' => null, 'mode' => 'servidor']; // pormenores da instalação só para o contabilista
                }
                return System::check();
            }],
            'system.techdoc' => [Route::READ | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => TechDoc::document($db)],
            'terms.status' => [Route::READ | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Terms::status()],
            'terms.accept' => [Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Terms::accept(Request::int($in, 'version', 0))],
            'notifications.count' => [Route::READ | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Request::notificationCount($in)],
            'notifications.list' => [Route::READ | Route::GLOBAL, static function (Request $req, ?Db $db, array $in): mixed {
                $scope = ($in['scope'] ?? 'empresa') === 'sistema' ? 'sistema' : 'empresa';
                $pdo = $scope === 'sistema' ? Notifications::systemPdo() : Request::companyPdo($in);
                if ($pdo === null) {
                    return ['rows' => [], 'total' => 0, 'limit' => 50, 'offset' => 0];
                }
                return Notifications::list($pdo, $scope, [
                    'unread' => Input::flag($in['unread'] ?? null), 'history' => Input::flag($in['history'] ?? null),
                    'type' => $in['type'] ?? null, 'from' => $in['from'] ?? null, 'to' => $in['to'] ?? null,
                    'limit' => Request::int($in, 'limit', 50), 'offset' => Request::int($in, 'offset', 0),
                ]);
            }],
            'notifications.read' => [Route::GLOBAL | Route::READONLY_OK, $notificationsDelete],
            'notifications.delete' => [Route::GLOBAL | Route::READONLY_OK, $notificationsDelete],
            'updates.status' => [Route::READ | Route::GLOBAL, static function (Request $req, ?Db $db, array $in): mixed {
                $s = Updates::status();
                // vista Atualizações: mostra já o que impede de atualizar (e-Fatura por enviar, espaço, permissões)
                if (!empty($in['preflight']) && $s['available'] && !$s['locked'] && Auth::role() === 'admin') {
                    $s['problems'] = Updates::preflight($s['latest']);
                }
                return $s;
            }],
            'updates.check' => [Route::READ | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Updates::check(Input::flag($in['force'] ?? null))],
            'updates.start' => [Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Updates::start(($in['when'] ?? 'agora') === 'ao_fechar' ? 'ao_fechar' : 'agora')],
            'updates.rollback' => [Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Updates::rollback()],
            'updates.resume' => [Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Updates::resume()],
            'updates.settings' => [Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Updates::setEnabled(filter_var($in['check'] ?? true, FILTER_VALIDATE_BOOLEAN))],
        ];
    }
}
