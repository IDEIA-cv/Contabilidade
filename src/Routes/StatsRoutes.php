<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\BusinessStats;
use Ideia\Db;
use Ideia\PayrollStats;
use Ideia\Stats;

/** Ações da API: Estatísticas. Ver Route para as marcas de cada ação. */
final class StatsRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        return [
            'stats.dashboard' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Stats::dashboard($db, $req->year(), isset($in['to']) ? $req->to : null)],
            'stats.ratios' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Stats::ratios($db, $req->year(), isset($in['to']) ? $req->to : null)],
            'stats.costs' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Stats::costs($db, $req->year(), $req->from, $req->to)],
            'stats.sales' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => BusinessStats::sales($db, $req->year(), $req->from, $req->to, ['family' => $in['family'] ?? '', 'party' => $in['party'] ?? ''])],
            'stats.purchases' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => BusinessStats::purchases($db, $req->year(), $req->from, $req->to)],
            'stats.terms' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => BusinessStats::terms($db, $req->year(), $req->from, $req->to)],
            'stats.top' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Stats::topParties($db, $req->year(), ($in['kind'] ?? 'C') === 'F' ? 'F' : 'C', Request::int($in, 'limit', 10))],
            'stats.panel' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => BusinessStats::panel($db, $req->year(), isset($in['to']) ? $req->to : Stats::lastMonth($db, $req->year()))],
            'stats.debts' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Stats::debts($db, $req->year())],
            'stats.open' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Stats::openBalances($db, $req->year(), ($in['kind'] ?? 'C') === 'F' ? 'F' : 'C')],
            'stats.forecast' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Stats::forecast($db, $req->year())],
            'stats.payroll' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => PayrollStats::year($db, $req->year())],
            'stats.budget' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Stats::budgetVsActual($db, $req->year(), isset($in['to']) ? $req->to : null)],
            'stats.budget_save' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Stats::saveBudget($db, $req->year(), (string) ($in['account'] ?? ''), (array) ($in['months'] ?? []));
                return true;
            }],
            'stats.custom' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Stats::customIndicators($db, $req->year(), isset($in['to']) ? $req->to : null)],
            'stats.custom_save' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Stats::saveCustomIndicators($db, (array) ($in['items'] ?? []));
                return Stats::customIndicators($db, $req->year());
            }],
        ];
    }
}
