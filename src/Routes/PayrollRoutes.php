<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\Attendance;
use Ideia\Calendar;
use Ideia\Db;
use Ideia\Download;
use Ideia\Dpr;
use Ideia\Holidays;
use Ideia\Leave;
use Ideia\MonthClose;
use Ideia\Payroll;
use Ideia\PayrollAnnual;
use Ideia\PayrollHistory;
use Ideia\PayrollImport;

/** Ações da API: Pessoal, calendário e fecho do mês. Ver Route para as marcas de cada ação. */
final class PayrollRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        $payrollImport = static function (Request $req, ?Db $db, array $in): mixed {
            [, $name, $content] = Request::upload();
            $map = $in['map'] ?? null;
            $map = is_string($map) ? (json_decode($map, true) ?: null) : (is_array($map) ? $map : null);
            return PayrollImport::run($db, $content, $name, $map, Request::int($in, 'year', (int) date('Y')), $req->action === 'payroll.import');
        };
        $payrollHistory = static function (Request $req, ?Db $db, array $in): mixed {
            [, $name, $content] = Request::upload();
            return PayrollHistory::run($db, $content, $name, $req->action === 'payroll.history_import');
        };
        return [
            'payroll.employees' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::employees($db)],
            'payroll.employee_save' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::saveEmployee($db, $in)],
            'payroll.runs' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::runs($db, ($in['year'] ?? '') !== '' ? Request::int($in, 'year', 0) : null)],
            'payroll.get' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::get($db, Request::int($in, 'id', 0))],
            'payroll.create' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::create($db, Request::int($in, 'year', 0), Request::int($in, 'month', 0), ($in['date'] ?? '') ?: null)],
            'payroll.line_save' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::updateLine($db, Request::int($in, 'id', 0), $in)],
            'payroll.post' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::post($db, Request::int($in, 'id', 0))],
            'payroll.pay' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::pay($db, Request::int($in, 'id', 0), $in)],
            'payroll.unpost' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::unpost($db, Request::int($in, 'id', 0))],
            'payroll.delete' => [Route::PAYROLL, static function (Request $req, ?Db $db, array $in): mixed {
                Payroll::delete($db, Request::int($in, 'id', 0));
                return true;
            }],
            'payroll.items' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::items($db)],
            'payroll.item_save' => [Route::ADMIN | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::saveItem($db, $in)],
            'payroll.refresh' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::refreshRates($db, Request::int($in, 'id', 0))],
            'payroll.obligations' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::obligations($db, ($in['year'] ?? '') !== '' ? Request::int($in, 'year', 0) : null)],
            'payroll.pay_obligation' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::payObligation($db, Request::int($in, 'id', 0), (string) ($in['kind'] ?? ''), $in)],
            'payroll.payslip' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => new Download(Payroll::payslipHtml($db, Request::int($in, 'line', 0), !empty($in['autoprint'])), 'recibo-vencimento.html', 'text/html; charset=utf-8', true)],
            'payroll.payslips' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => new Download(Payroll::payslipsHtml($db, Request::int($in, 'id', 0), !empty($in['autoprint'])), 'recibos-vencimento.html', 'text/html; charset=utf-8', true)],
            'payroll.simulate' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::simulate($db, $in)],
            'payroll.setup' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::setupStatus($db)],
            'payroll.setup_later' => [Route::PAYROLL, static function (Request $req, ?Db $db, array $in): mixed {
                $db->setMeta('payroll_setup_later', date('Y-m-d H:i:s'));
                return Payroll::setupStatus($db);
            }],
            'calendar.holidays' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Holidays::overview($db, Request::int($in, 'year', (int) date('Y')))],
            'calendar.holiday_save' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Request::calendarResult(Holidays::save($db, $in))],
            'calendar.holiday_remove' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Request::calendarResult(Holidays::remove($db, Request::int($in, 'id', 0), (string) ($in['reason'] ?? '')))],
            'calendar.holidays_fill' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Request::calendarResult(Holidays::fill($db, Request::int($in, 'year', (int) date('Y'))))],
            'calendar.workweek_save' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Request::calendarResult(Holidays::saveWorkweek($db, $in['weekdays'] ?? '', (string) ($in['valid_from'] ?? '')))],
            'calendar.holiday_work' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Request::calendarResult(Holidays::setHolidayWork($db, (string) ($in['date'] ?? ''), !empty($in['works']) && !in_array($in['works'], ['0', 'false'], true)))],
            'month.close' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => MonthClose::get($db, Request::int($in, 'year', (int) date('Y')), Request::int($in, 'month', (int) date('n')))],
            'month.close_year' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => MonthClose::year($db, Request::int($in, 'year', (int) date('Y')))],
            'month.close_mark' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                return MonthClose::mark($db, Request::int($in, 'year', 0), Request::int($in, 'month', 0), (string) ($in['item'] ?? ''),
                    !empty($in['done']) && !in_array($in['done'], ['0', 'false'], true), (string) ($in['note'] ?? ''));
            }],
            'month.close_items' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => ['items' => MonthClose::saveCustomItems($db, $in['items'] ?? [])]],
            'payroll.attendance' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Attendance::list($db, Request::int($in, 'year', (int) date('Y')), ($in['employee_id'] ?? '') !== '' ? Request::int($in, 'employee_id', 0) : null)],
            'payroll.absence_save' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Attendance::saveAbsence($db, $in)],
            'payroll.overtime_save' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Attendance::saveOvertime($db, $in)],
            'payroll.absence_delete' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Attendance::delete($db, 'absence', Request::int($in, 'id', 0))],
            'payroll.overtime_delete' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Attendance::delete($db, 'overtime', Request::int($in, 'id', 0))],
            'payroll.leave' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Leave::overview($db, Request::int($in, 'year', (int) date('Y')))],
            'payroll.leave_adjust' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Leave::saveAdjustment($db, $in)],
            'payroll.leave_adjust_delete' => [Route::PAYROLL, static function (Request $req, ?Db $db, array $in): mixed {
                Leave::deleteAdjustment($db, Request::int($in, 'id', 0));
                return ['ok' => true];
            }],
            'payroll.absence_swap' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Leave::swap($db, Request::int($in, 'id', 0), !empty($in['swap']) && !in_array($in['swap'], ['0', 'false'], true))],
            'payroll.christmas' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Leave::proposeChristmas($db, Request::int($in, 'id', 0))],
            'payroll.import_preview' => [Route::ADMIN | Route::PAYROLL, $payrollImport],
            'payroll.import' => [Route::ADMIN | Route::PAYROLL, $payrollImport],
            'payroll.history_template' => [Route::READ | Route::ADMIN | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => PayrollHistory::template($db)],
            'payroll.history_preview' => [Route::ADMIN | Route::PAYROLL, $payrollHistory],
            'payroll.history_import' => [Route::ADMIN | Route::PAYROLL, $payrollHistory],
            'payroll.annual' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => PayrollAnnual::annual($db, Request::int($in, 'year', (int) date('Y')))],
            'payroll.declaration' => [Route::READ | Route::PAYROLL, static function (Request $req, ?Db $db, array $in): mixed {
                return new Download(PayrollAnnual::declarationHtml($db, Request::int($in, 'employee_id', 0), Request::int($in, 'year', (int) date('Y')), !empty($in['autoprint'])),
                    'declaracao-rendimentos.html', 'text/html; charset=utf-8', true);
            }],
            'payroll.exit_leave' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Leave::proposeExit($db, Request::int($in, 'id', 0))],
            'payroll.sync' => [Route::PAYROLL, static function (Request $req, ?Db $db, array $in): mixed {
                Attendance::syncRun($db, Request::int($in, 'id', 0));
                return Payroll::get($db, Request::int($in, 'id', 0));
            }],
            'payroll.recalculate' => [Route::PAYROLL, static function (Request $req, ?Db $db, array $in): mixed {
                $refs = $in['items'] ?? [];
                return Attendance::recalculate($db, is_array($refs) ? $refs : (json_decode((string) $refs, true) ?? []));
            }],
            'calendar.upcoming' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Calendar::upcoming($db, max(1, min(366, Request::int($in, 'days', 45))))],
            // v0.27: DPR (Declaração Periódica de Rendimentos) em XML para o Porton di Nos Ilha
            'payroll.dpr' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Dpr::preview($db, Request::int($in, 'year', (int) date('Y')), Request::int($in, 'month', (int) date('n')))],
            'payroll.dpr_export' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Dpr::export($db, Request::int($in, 'year', 0), Request::int($in, 'month', 0), $in)],
            'payroll.dpr_classify' => [Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Dpr::classify($db, $in)],
            'payroll.dpr_file' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Dpr::download($db, Request::int($in, 'id', 0), (string) ($in['file'] ?? 'zip'))],
            'payroll.transfers' => [Route::READ | Route::PAYROLL, static fn(Request $req, ?Db $db, array $in): mixed => Payroll::transfers($db, Request::int($in, 'id', 0))],
            'payroll.transfers_csv' => [Route::READ | Route::PAYROLL, static function (Request $req, ?Db $db, array $in): mixed {
                $t = Payroll::transfers($db, Request::int($in, 'id', 0));
                return new Download(Payroll::transfersCsv($db, Request::int($in, 'id', 0)), sprintf('transferencias-salarios-%d-%02d.csv', $t['year'], $t['month']), 'text/csv; charset=utf-8');
            }],
        ];
    }
}
