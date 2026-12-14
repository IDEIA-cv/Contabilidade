<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\Db;
use Ideia\DocExport;
use Ideia\Download;
use Ideia\Efatura;
use Ideia\Integrity;
use Ideia\Recurring;
use Ideia\Reminders;
use Ideia\Reports;
use Ideia\Revision;
use Ideia\Sales;
use Ideia\SalesPrint;

/** Ações da API: Vendas, artigos, avenças, lembretes e extratos de terceiros. Ver Route para as marcas de cada ação. */
final class SalesRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        $partyStatementPrint = static function (Request $req, ?Db $db, array $in): mixed {
            $y = $req->year();
            $args = [$db, Request::int($in, 'id', 0), $y, (string) (($in['from'] ?? '') ?: "$y-01-01"), (string) (($in['to'] ?? '') ?: "$y-12-31"), (string) ($in['account'] ?? '')];
            return $req->action === 'party.statement' ? Reports::partyStatement(...$args) : new Download(SalesPrint::statement(...$args), 'extrato.html', 'text/html; charset=utf-8', true);
        };
        return [
            'sales.meta' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                return ['types' => Sales::TYPES, 'convert' => Sales::CONVERT, 'payment_methods' => Sales::PAYMENT_METHODS,
                    'exemptions' => Sales::exemptions(), 'units' => Efatura::codes()['units_common'], 'issue_reasons' => Efatura::ISSUE_REASONS,
                    'tv_id_limit' => Sales::TV_ID_LIMIT, 'efatura' => Efatura::enabled($db),
                    'cash_accounts' => Sales::treasuryAccounts($db), 'cash_defaults' => Sales::cashDefaults($db)];
            }],
            'items.list' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Sales::items($db, $in)],
            'items.families' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Sales::families($db)],
            'items.family_save' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Sales::saveFamily($db, $in)],
            'items.family_delete' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Sales::deleteFamily($db, Request::int($in, 'id', 0));
                return true;
            }],
            'items.save' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Sales::saveItem($db, $in)],
            'items.delete' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => ['result' => Sales::deleteItem($db, Request::int($in, 'id', 0))]],
            'sales.list' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Sales::list($db, $in)],
            'sales.export_zip' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                [$zip, $name] = DocExport::sales($db, $in);
                return new Download($zip, $name, 'application/zip');
            }],
            'sales.get' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Request::withRev($db, 'sales_docs', Sales::get($db, Request::int($in, 'id', 0)))],
            'sales.save' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Revision::save($db, 'sales_docs', $in, static fn() => Sales::save($db, $in))],
            'sales.issue' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Sales::issue($db, Request::int($in, 'id', 0))],
            'sales.cancel' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Sales::cancel($db, Request::int($in, 'id', 0), (string) ($in['reason'] ?? ''))],
            'sales.delete' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Sales::deleteDraft($db, Request::int($in, 'id', 0));
                return true;
            }],
            'sales.derive' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Sales::derive($db, Request::int($in, 'id', 0), (string) ($in['type'] ?? ''), (string) ($in['mode'] ?? 'convert'), !empty($in['link']))],
            'sales.link' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Sales::link($db, Request::int($in, 'id', 0), Request::int($in, 'other', 0))],
            'sales.unlink' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Sales::unlink($db, Request::int($in, 'id', 0), Request::int($in, 'other', 0))],
            'sales.pay' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Sales::pay($db, Request::int($in, 'id', 0), $in)],
            'sales.refund' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Sales::refund($db, Request::int($in, 'id', 0), $in)],
            'sales.advances' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Sales::openAdvances($db, Request::int($in, 'party', 0), ($in['exclude'] ?? '') !== '' ? Request::int($in, 'exclude', 0) : null)],
            'sales.series' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Sales::series($db)],
            'sales.summary' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Sales::summary($db, $req->year())],
            'sales.verify' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $r = Sales::verifyChain($db);
                if (!$r['ok']) {
                    Integrity::check($db);
                }
                return $r;
            }],
            'sales.debtors' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $r = Sales::debtors($db, $in);
                $last = Reminders::lastByParty($db);
                foreach ($r['rows'] as &$row) {
                    $row['reminder'] = $row['third_party'] ? ($last[(int) $row['third_party']] ?? null) : null;
                }
                unset($row);
                return $r;
            }],
            'recurring.list' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => ['rows' => Recurring::list($db, ($in['as_of'] ?? '') ?: null), 'summary' => Recurring::summary($db), 'frequencies' => Recurring::FREQUENCIES]],
            'recurring.get' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Request::withRev($db, 'sales_recurring', Recurring::get($db, Request::int($in, 'id', 0)))],
            'recurring.summary' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Recurring::summary($db)],
            'recurring.save' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Revision::save($db, 'sales_recurring', $in, static fn() => Recurring::save($db, $in))],
            'recurring.delete' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                Recurring::delete($db, Request::int($in, 'id', 0));
                return ['ok' => true];
            }],
            'recurring.generate' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Recurring::generate($db, $in)],
            'recurring.issue' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Recurring::issueDrafts($db, array_map('intval', (array) ($in['ids'] ?? [])))],
            'reminders.preview' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Reminders::preview($db, Request::int($in, 'party', 0), ($in['date'] ?? '') ?: null, ($in['level'] ?? '') !== '' ? Request::int($in, 'level', 1) : null)],
            'reminders.record' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Reminders::record($db, $in)],
            'reminders.summary' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Reminders::summary($db)],
            'reminders.print' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                return new Download(Reminders::letterHtml($db, Request::int($in, 'party', 0), ($in['date'] ?? '') ?: null, ($in['level'] ?? '') !== '' ? Request::int($in, 'level', 1) : null,
                    !empty($in['autoprint']), isset($in['body']) ? (string) $in['body'] : null), 'lembrete.html', 'text/html; charset=utf-8', true);
            }],
            'sales.customer' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Sales::customer($db, Request::int($in, 'id', 0), $req->year())],
            'sales.statement' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Sales::statement($db, Request::int($in, 'id', 0), (string) ($in['from'] ?? date('Y-01-01')), (string) ($in['to'] ?? date('Y-m-d')))],
            'party.statement' => [Route::READ, $partyStatementPrint],
            'party.statement_print' => [Route::READ, $partyStatementPrint],
            'sales.print' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $html = SalesPrint::html($db, Request::int($in, 'id', 0));
                return new Download($html, 'documento.html', 'text/html; charset=utf-8', true);
            }],
            'sales.manifest' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Sales::recordManifest($db, Request::int($in, 'id', 0), (string) ($in['status'] ?? ''), (string) ($in['date'] ?? ''))],
        ];
    }
}
