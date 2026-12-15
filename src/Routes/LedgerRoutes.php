<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\Assets;
use Ideia\Attachments;
use Ideia\Closing;
use Ideia\Company;
use Ideia\Db;
use Ideia\Dpr;
use Ideia\Download;
use Ideia\Inventory;
use Ideia\Ledger;
use Ideia\Revision;

/** Ações da API: Contabilidade: plano, terceiros, exercícios, lançamentos, anexos, imobilizado e inventário. Ver Route para as marcas de cada ação. */
final class LedgerRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        return [
            'inventory.status' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Inventory::status($db, $req->year(), ($in['date'] ?? '') ?: null)],
            'inventory.preview' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Inventory::preview($db, $req->year(), $in)],
            'inventory.post' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Inventory::post($db, $req->year(), $in)],
            'inventory.unpost' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Inventory::unpost($db, $req->year(), Request::int($in, 'entry', 0))],
            'assets.meta' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Assets::meta($db)],
            'assets.list' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Assets::list($db, ['year' => $req->year()] + $in)],
            'assets.get' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Assets::get($db, Request::int($in, 'id', 0))],
            'assets.save' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Assets::save($db, $in)],
            'assets.delete' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Assets::delete($db, Request::int($in, 'id', 0));
                return true;
            }],
            'assets.preview' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Assets::preview($db, $req->year())],
            'assets.post' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Assets::post($db, $req->year())],
            'assets.unpost' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Assets::unpost($db, $req->year())],
            'assets.dispose' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Assets::dispose($db, Request::int($in, 'id', 0), $in)],
            'accounts.list' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Ledger::accounts($db)],
            'accounts.save' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Ledger::saveAccount($db, $in)],
            'thirdparties.list' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Ledger::thirdParties($db, (string) ($in['q'] ?? ''))],
            'thirdparties.dpr_types' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Dpr::THIRD_TYPES],
            'thirdparties.save' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Ledger::saveThirdParty($db, $in)],
            'years.create' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Ledger::createFiscalYear($db, Request::int($in, 'year', 0))],
            'years.lock' => [Route::ADMIN, static function (Request $req, ?Db $db, array $in): mixed {
                Ledger::lockPeriod($db, $req->year(), ($in['until'] ?? '') !== '' ? (string) $in['until'] : null);
                return true;
            }],
            'years.close' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Closing::closeYear($db, $req->year())],
            'years.open_next' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Closing::openNextYear($db, $req->year())],
            'years.accounts' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Company::saveAnnualAccounts($db, $req->year(), $in)],
            'entries.list' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Ledger::listEntries($db, $in)],
            'entries.get' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $e = Ledger::getEntry($db, Request::int($in, 'id', 0));
                $e['attachments'] = Attachments::list($db, (int) $e['id']);
                return Request::withRev($db, 'entries', $e);
            }],
            'attachments.list' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Attachments::list($db, Request::int($in, 'entry_id', 0))],
            'attachments.upload' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                [, $name, $content] = Request::upload();
                return Attachments::add($db, Request::int($in, 'entry_id', 0), $name, $content);
            }],
            'attachments.download' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                [$content, $name, $mime] = Attachments::get($db, Request::int($in, 'id', 0));
                return new Download($content, $name, $mime, !empty($in['inline']) && (str_starts_with($mime, 'image/') || $mime === 'application/pdf'));
            }],
            'attachments.delete' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Attachments::delete($db, Request::int($in, 'id', 0));
                return true;
            }],
            'entries.save' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Revision::save($db, 'entries', $in, static fn() => Ledger::saveEntry($db, $in))],
            'entries.validate' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Ledger::validateEntry($db, Request::int($in, 'id', 0))],
            'entries.delete' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Ledger::deleteDraft($db, Request::int($in, 'id', 0));
                return true;
            }],
            'entries.reverse' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Ledger::reverseManual($db, Request::int($in, 'id', 0), ($in['date'] ?? '') ?: null)],
        ];
    }
}
