<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\Db;
use Ideia\Download;
use Ideia\Import\Csv;
use Ideia\Import\Vendus;
use Ideia\Import\VendusBusy;
use Ideia\Import\VendusClient;
use Ideia\Input;
use Ideia\Saft\Exporter;
use Ideia\Saft\Importer;

/** Ações da API: SAF-T e importação de folhas. Ver Route para as marcas de cada ação. */
final class ImportRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        $csvImport = static function (Request $req, ?Db $db, array $in): mixed {
            [, $name, $content] = Request::upload();
            return Csv::import($db, (string) ($in['type'] ?? ''), $content, $req->action === 'csv.import',
                ['year' => Request::int($in, 'year', 0), 'validate' => ($in['validate'] ?? '1') !== '0'], $name);
        };
        // a chave da API vem em cada pedido e não é guardada; com o limite do Vendus atingido o ecrã espera e repete
        $vendus = static function (array $in, \Closure $run): mixed {
            try {
                return $run(new VendusClient(is_string($in['key'] ?? null) ? $in['key'] : ''));
            } catch (VendusBusy $e) {
                return ['wait' => $e->wait];
            }
        };
        return [
            'vendus.connect' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => $vendus($in, static fn(VendusClient $api) => Vendus::connect($db, $api))],
            'vendus.masters' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => $vendus($in, static fn(VendusClient $api) => Vendus::masters($db, $api))],
            'vendus.listing' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => $vendus($in, static fn(VendusClient $api) => Vendus::listing($db, $api, (string) ($in['from'] ?? ''), (string) ($in['to'] ?? '')))],
            'vendus.import' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => $vendus($in, static fn(VendusClient $api) => Vendus::import($db, $api, (array) ($in['ids'] ?? [])))],
            'vendus.compare' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Vendus::compare($db, (string) ($in['from'] ?? ''), (string) ($in['to'] ?? ''))],
            'imports.list' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => $db->all('SELECT id, ts, source, filename, summary FROM import_log ORDER BY id DESC')],
            'saft.export' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $y = $req->year();
                $nif = (string) $db->meta('company_nif');
                $t = strtoupper((string) ($in['type'] ?? 'C')) === 'F' ? 'F' : 'C';
                return new Download(Exporter::export($db, $y, $t), "SAFT_CV_{$nif}_{$y}_{$t}.xml", 'application/xml');
            }],
            'saft.validate' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $xml = Exporter::export($db, $req->year(), (string) ($in['type'] ?? 'C'));
                $errors = Exporter::validate($xml);
                return ['ok' => !$errors, 'errors' => $errors, 'bytes' => strlen($xml)];
            }],
            'saft.preview' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                [, $name, $content] = Request::upload();
                return Importer::preview($db, $content) + ['filename' => $name];
            }],
            'saft.import' => [Route::ADMIN, static function (Request $req, ?Db $db, array $in): mixed {
                [, $name, $content] = Request::upload();
                return Importer::commit($db, $content, ['create_opening' => Input::flag($in['create_opening'] ?? null), 'map' => (array) ($in['map'] ?? [])], $name);
            }],
            'import.template' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $type = (string) ($in['type'] ?? '');
                return new Download(Csv::template($type), "modelo_{$type}.csv", 'text/csv; charset=utf-8');
            }],
            'csv.preview' => [Route::WRITE, $csvImport],
            'csv.import' => [Route::ADMIN, $csvImport],
        ];
    }
}
