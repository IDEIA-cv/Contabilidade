<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\AccountsPack;
use Ideia\Company;
use Ideia\Db;
use Ideia\Download;
use Ideia\Money;
use Ideia\Partners;
use Ideia\Profits;
use Ideia\UserError;

/** Ações da API: Sócios, capital, aplicação de resultados e prestação de contas. Ver Route para as marcas de cada ação. */
final class CorporateRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        return [
            'partners.list' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                return ['partners' => Partners::list($db), 'warnings' => Partners::warnings($db), 'capital' => Partners::ledgerCapital($db, $req->year()),
                    'allocations' => Profits::list($db), 'unpaid_dividends' => Profits::unpaidDividends($db)];
            }],
            'partners.save' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Partners::save($db, $in)],
            'partners.delete' => [Route::ADMIN, static function (Request $req, ?Db $db, array $in): mixed {
                Partners::delete($db, Request::int($in, 'id', 0));
                return true;
            }],
            'partners.related' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Partners::relatedMovements($db, $req->year())],
            'capital.operation' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Partners::capitalOperation($db, $in)],
            'capital.sync' => [Route::ADMIN, static function (Request $req, ?Db $db, array $in): mixed {
                // capital social e realizado dos dados legais = os da contabilidade (51; 261 + 262)
                $c = Partners::ledgerCapital($db, $req->year());
                if ($c['subscribed'] <= 0) {
                    throw new UserError('A conta 51 não tem capital lançado neste exercício.');
                }
                $w = Company::saveLegal($db, ['capital' => Money::format($c['subscribed']), 'capital_paid' => $c['paid'] !== $c['subscribed'] ? Money::format($c['paid']) : '']);
                $db->audit('capital.sincronizado', ['capital' => $c['subscribed'], 'realizado' => $c['paid']]);
                return ['ok' => true, 'warnings' => $w];
            }],
            'contas.get' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                return ['texts' => AccountsPack::texts($db, $req->year()), 'labels' => array_map(static fn($d) => ['section' => $d[0], 'title' => $d[1], 'default' => $d[2]], AccountsPack::TEXTS),
                    'status' => AccountsPack::status($db, $req->year()), 'managers' => AccountsPack::managers($db), 'roles' => AccountsPack::ROLES,
                    'employees' => $db->all('SELECT id, name, role, end_date FROM employees ORDER BY name')];
            }],
            'contas.save' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => AccountsPack::saveTexts($db, $req->year(), $in)],
            'contas.print' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => new Download(AccountsPack::packHtml($db, $req->year(), !empty($in['autoprint'])), 'contas-' . $req->year() . '.html', 'text/html; charset=utf-8', true)],
            'contas.minutes' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => new Download(AccountsPack::minutesHtml($db, $req->year(), !empty($in['autoprint'])), 'ata-contas-' . $req->year() . '.html', 'text/html; charset=utf-8', true)],
            'profits.preview' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Profits::preview($db, $req->year())],
            'profits.post' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Profits::post($db, $req->year(), $in)],
            'profits.undo' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Profits::undo($db, $req->year(), ($in['date'] ?? '') !== '' ? (string) $in['date'] : null)],
        ];
    }
}
