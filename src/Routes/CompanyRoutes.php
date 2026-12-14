<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\AccountsPack;
use Ideia\Activity;
use Ideia\Auth;
use Ideia\Companies;
use Ideia\Company;
use Ideia\Db;
use Ideia\Download;
use Ideia\ExternalBackup;
use Ideia\Input;
use Ideia\Integrity;
use Ideia\Ledger;
use Ideia\Onboarding;
use Ideia\Regime;
use Ideia\Search;
use Ideia\Stats;
use Ideia\System;

/** Ações da API: Empresas, dados da empresa, regime, cópias, integridade e auditoria. Ver Route para as marcas de cada ação. */
final class CompanyRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        $integrityCheck = static fn(Request $req, ?Db $db, array $in): mixed => Integrity::check($db);
        return [
            'companies.list' => [Route::READ | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Companies::list()],
            'companies.create' => [Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Companies::create($in)],
            'companies.restore' => [Route::ADMIN | Route::GLOBAL, static function (Request $req, ?Db $db, array $in): mixed {
                [$tmp, $name] = Request::upload();
                return Companies::restore($tmp, $name, (string) ($in['password'] ?? ''));
            }],
            'portfolio' => [Route::READ | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => Stats::portfolio()],
            // pesquisa global (v0.26): os trabalhadores só aparecem a quem tem acesso ao Pessoal
            'search.global' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Search::run($db, (string) ($in['q'] ?? ''), Request::int($in, 'limit', 6))],
            // assistente de arranque (v0.26)
            'onboarding.status' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Onboarding::status($db)],
            'onboarding.save' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Onboarding::save($db, $in)],
            'onboarding.opening' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Onboarding::opening($db, $in)],
            'company.info' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Company::info($db)],
            'company.update' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Company::update($db, $in)],
            'regime.change' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Regime::change($db, $in)],
            'regime.undo' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Regime::undoLast($db)],
            'company.logo' => [Route::ADMIN, static function (Request $req, ?Db $db, array $in): mixed {
                if (Input::flag($in['remove'] ?? null)) {
                    return Company::setLogo($db, null, '');
                }
                [, $name, $content] = Request::upload();
                return Company::setLogo($db, $content, $name);
            }],
            'integrity.status' => [Route::READ, $integrityCheck],
            'integrity.check' => [Route::READONLY_OK, $integrityCheck],
            'integrity.report' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Integrity::report($db)],
            'integrity.resolve' => [Route::ADMIN, static function (Request $req, ?Db $db, array $in): mixed {
                $file = $_FILES['file'] ?? null;
                $has = $file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;
                return Integrity::resolve($db, $in, $has ? (string) $file['name'] : null, $has ? (string) file_get_contents($file['tmp_name']) : null);
            }],
            'integrity.file' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Integrity::producerFile($db, Request::int($in, 'id', 0))],
            'company.managers' => [Route::ADMIN, static function (Request $req, ?Db $db, array $in): mixed {
                $list = $in['managers'] ?? [];
                return AccountsPack::saveManagers($db, is_array($list) ? $list : (json_decode((string) $list, true) ?: []));
            }],
            'chain.verify' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $r = Ledger::verifyChain($db);
                if (!$r['ok']) {
                    Integrity::check($db);
                }
                return $r;
            }],
            // colaborador e só leitura veem só as suas operações (como em activity.list)
            'audit.list' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                return Auth::role() === 'admin'
                    ? $db->all('SELECT * FROM audit_log ORDER BY id DESC LIMIT 300')
                    : $db->all('SELECT * FROM audit_log WHERE user IS ? ORDER BY id DESC LIMIT 300', [Auth::author()]);
            }],
            'activity.list' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Activity::list($db, $in)],
            'backup.create' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                $file = Companies::backup(basename($db->path, '.ideia'));
                return ['file' => $file];
            }],
            'backup.download' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $id = basename($db->path, '.ideia');
                $file = Companies::backup($id);
                System::markExternalBackup('descarga');
                return new Download(file_get_contents($file), basename($file), 'application/octet-stream');
            }],
            'backup.encrypted' => [Route::READONLY_OK, static function (Request $req, ?Db $db, array $in): mixed {
                [$content, $name] = Companies::encryptedBackup(basename($db->path, '.ideia'), (string) ($in['password'] ?? ''));
                System::markExternalBackup('descarga cifrada');
                return new Download($content, $name, 'application/octet-stream');
            }],
            'backup.external_status' => [Route::READ | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => ExternalBackup::status()],
            'backup.external_save' => [Route::ADMIN | Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => ExternalBackup::save((string) ($in['dir'] ?? ''))],
            'backup.external_now' => [Route::GLOBAL, static fn(Request $req, ?Db $db, array $in): mixed => ExternalBackup::copyAll()],
        ];
    }
}
