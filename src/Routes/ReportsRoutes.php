<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\Closing;
use Ideia\Db;
use Ideia\FiscalParams;
use Ideia\Input;
use Ideia\Reports;
use Ideia\Teu;
use Ideia\Vat;

/** Ações da API: Relatórios, IVA, TEU, IRPC e parâmetros fiscais. Ver Route para as marcas de cada ação. */
final class ReportsRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        return [
            'teu.year' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Teu::year($db, (int) ($in['year'] ?? date('Y')))],
            'teu.ficha' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Teu::saveFicha($db, $in)],
            'teu.post' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Teu::post($db, (int) ($in['year'] ?? 0), (int) ($in['quarter'] ?? 0))],
            'teu.pay' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Teu::pay($db, (int) ($in['year'] ?? 0), (int) ($in['quarter'] ?? 0), $in)],
            'teu.declare' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Teu::declare($db, (int) ($in['year'] ?? 0), isset($in['date']) ? (string) $in['date'] : null)],
            'reports.trial' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Reports::trialBalance($db, $req->year(), $req->from, $req->to, isset($in['level']) && $in['level'] !== '' ? (int) $in['level'] : null)],
            'reports.ledger' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Reports::ledger($db, (string) ($in['account'] ?? ''), $req->year(), $req->from, $req->to, Request::int($in, 'limit', 0), Request::int($in, 'offset', 0))],
            'reports.journal' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Reports::journal($db, $req->year(), $req->from, $req->to, ($in['journal'] ?? '') ?: null, Request::int($in, 'limit', 0), Request::int($in, 'offset', 0))],
            'reports.balance' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                // v0.21: coluna do ano anterior (valores comparativos, art. 57.º do Código Comercial), como na DR
                // v0.35: soma os anos anteriores ainda sem abertura, como o Painel
                $bs = Reports::balanceSheet($db, $req->year(), $req->to, true);
                $bs['carried_years'] = array_slice(Reports::balanceYears($db, $req->year()), 0, -1);
                $bs['previous'] = $db->value('SELECT 1 FROM fiscal_years WHERE year = ?', [$req->year() - 1]) ? Reports::balanceSheet($db, $req->year() - 1, $req->to, true) : null;
                return $bs;
            }],
            'reports.income' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $cur = Reports::incomeStatement($db, $req->year(), $req->from, $req->to);
                $prevYear = $req->year() - 1;
                $cur['previous'] = $db->value('SELECT 1 FROM fiscal_years WHERE year = ?', [$prevYear]) ? Reports::incomeStatement($db, $prevYear, $req->from, $req->to) : null;
                return $cur;
            }],
            'irpc.preview' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Closing::irpcPreview($db, $req->year(), $in)],
            'irpc.post' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Closing::irpcPost($db, $req->year(), $in)],
            'vat.codes' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Vat::codes($db)],
            'vat.code_save' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Vat::saveCode($db, $in)],
            'fiscal.params' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => FiscalParams::all($db, ($in['date'] ?? '') !== '' ? (string) $in['date'] : null)],
            'fiscal.rules' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => ['rules' => FiscalParams::rules($db), 'pending' => FiscalParams::pendingRules($db)]],
            'fiscal.rule_decide' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => FiscalParams::decideRule($db, (string) ($in['id'] ?? ''), Input::flag($in['accept'] ?? null))],
            'fiscal.rule_delete' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => FiscalParams::deleteRule($db, Request::int($in, 'id', 0))],
            'vat.change_rate' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Vat::changeRate($db, $in)],
            'fiscal.published' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => FiscalParams::published()],
            'fiscal.save' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => FiscalParams::save($db, $in)],
            'vat.settlement' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Vat::settlement($db, $req->year(), $req->from, $req->to)],
            'vat.post' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Vat::postSettlement($db, $req->year(), $req->from, $req->to)],
        ];
    }
}
