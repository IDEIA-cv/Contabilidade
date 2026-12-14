<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\Bank;
use Ideia\Db;
use Ideia\Download;

/** Ações da API: Reconciliação bancária. Ver Route para as marcas de cada ação. */
final class BankRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        $bankImport = static function (Request $req, ?Db $db, array $in): mixed {
            [, $name, $content] = Request::upload();
            return Bank::import($db, (string) ($in['account'] ?? ''), $content, $req->action === 'bank.import', $name, isset($in['opening']) ? (string) $in['opening'] : null);
        };
        return [
            'bank.accounts' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Bank::accounts($db)],
            'bank.template' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => new Download(Bank::template(), 'modelo_extrato_bancario.csv', 'text/csv; charset=utf-8')],
            'bank.preview' => [Route::WRITE, $bankImport],
            'bank.import' => [Route::WRITE, $bankImport],
            'bank.statements' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Bank::statements($db, (string) ($in['account'] ?? ''))],
            'bank.delete_statement' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Bank::deleteStatement($db, Request::int($in, 'id', 0));
                return true;
            }],
            'bank.set_start' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Bank::setStartDate($db, (string) ($in['account'] ?? ''), ($in['date'] ?? '') ?: null);
                return true;
            }],
            'bank.pending' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Bank::pending($db, (string) ($in['account'] ?? ''))],
            'bank.match' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => ['match_id' => Bank::match($db, (string) ($in['account'] ?? ''), (array) ($in['bank_ids'] ?? []), (array) ($in['ledger_ids'] ?? []))]],
            'bank.unmatch' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Bank::unmatch($db, Request::int($in, 'match_id', 0));
                return true;
            }],
            'bank.matches' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Bank::matches($db, (string) ($in['account'] ?? ''))],
            'bank.auto' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Bank::autoMatch($db, (string) ($in['account'] ?? ''))],
            'bank.create_entry' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Bank::createEntry($db, Request::int($in, 'bank_line_id', 0), (string) ($in['counterpart'] ?? ''), ($in['description'] ?? '') ?: null, Request::int($in, 'third_party', 0) ?: null)],
            'bank.report' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $acc = (string) ($in['account'] ?? '');
                $date = (string) (($in['date'] ?? '') ?: ($db->value('SELECT MAX(date) FROM bank_lines WHERE account = ?', [$acc]) ?: date('Y-m-d')));
                return Bank::report($db, $acc, $date);
            }],
        ];
    }
}
