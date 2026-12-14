<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\Db;
use Ideia\DocExport;
use Ideia\Download;
use Ideia\Purchases;
use Ideia\Revision;
use Ideia\Sales;

/** Ações da API: Compras. Ver Route para as marcas de cada ação. */
final class PurchasesRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        return [
            'purchases.export_zip' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                [$zip, $name] = DocExport::purchases($db, $in);
                return new Download($zip, $name, 'application/zip');
            }],
            'purchases.manifest' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Purchases::recordManifest($db, Request::int($in, 'id', 0), (string) ($in['date'] ?? ''))],
            'purchases.meta' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                return ['types' => Purchases::TYPES, 'payment_methods' => Sales::PAYMENT_METHODS,
                    'cash_accounts' => Sales::treasuryAccounts($db), 'cash_defaults' => Sales::cashDefaults($db),
                    'vat_codes' => $db->all("SELECT code, name, rate_bp, kind, deductible_bp, reverse_charge FROM vat_codes WHERE kind IN ('dedutivel','isento') AND active = 1 ORDER BY rate_bp DESC, code"),
                    'accounts' => $db->all("SELECT a.code, a.name FROM accounts a WHERE (a.code LIKE '3%' OR a.code LIKE '4%' OR a.code LIKE '6%') AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parent = a.code) ORDER BY a.code")];
            }],
            'purchases.list' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Purchases::list($db, $in)],
            'purchases.get' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Request::withRev($db, 'purchase_docs', Purchases::get($db, Request::int($in, 'id', 0)))],
            'purchases.save' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Revision::save($db, 'purchase_docs', $in, static fn() => Purchases::save($db, $in))],
            'purchases.register' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Purchases::register($db, Request::int($in, 'id', 0))],
            'purchases.cancel' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Purchases::cancel($db, Request::int($in, 'id', 0), (string) ($in['reason'] ?? ''))],
            'purchases.delete' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Purchases::deleteDraft($db, Request::int($in, 'id', 0));
                return true;
            }],
            'purchases.credit' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Purchases::creditFrom($db, Request::int($in, 'id', 0))],
            'purchases.pay' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Purchases::pay($db, $in)],
            'purchases.creditors' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Purchases::creditors($db, $in)],
            'purchases.schedule' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Purchases::schedule($db, (string) ($in['as_of'] ?? '') ?: null)],
            'purchases.supplier' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Purchases::supplier($db, Request::int($in, 'id', 0), $req->year())],
            'purchases.summary' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Purchases::summary($db, $req->year())],
            'purchases.last_account' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => ['account' => Purchases::lastAccount($db, Request::int($in, 'id', 0))]],
        ];
    }
}
