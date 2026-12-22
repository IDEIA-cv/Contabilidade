<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\Db;
use Ideia\Download;
use Ideia\Import\Csv;
use Ideia\Import\Vendus;
use Ideia\Import\VendusBusy;
use Ideia\Import\VendusClient;
use Ideia\Import\VendusKey;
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
        // a chave da API vem em cada pedido, ou é a que o utilizador quis guardar neste computador (VendusKey); com o limite do Vendus atingido o ecrã espera e repete
        $vendus = static function (Db $db, array $in, \Closure $run): mixed {
            $key = is_string($in['key'] ?? null) ? trim($in['key']) : '';
            try {
                return $run(new VendusClient($key !== '' ? $key : (string) VendusKey::read($db)));
            } catch (VendusBusy $e) {
                return ['wait' => $e->wait];
            }
        };
        return [
            'vendus.connect' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => $vendus($db, $in, static function (VendusClient $api) use ($db, $in): array {
                $r = Vendus::connect($db, $api);
                if (!empty($in['remember']) && is_string($in['key'] ?? null) && trim($in['key']) !== '') {
                    VendusKey::save($db, $in['key']); // só depois de o Vendus a aceitar
                }
                return $r + ['key' => VendusKey::status($db)];
            })],
            'vendus.key' => [Route::READ | Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => VendusKey::status($db)],
            'vendus.forget' => [Route::ADMIN, static function (Request $req, ?Db $db, array $in): mixed {
                VendusKey::forget($db);
                return VendusKey::status($db);
            }],
            'vendus.masters' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => $vendus($db, $in, static fn(VendusClient $api) => Vendus::masters($db, $api))],
            'vendus.listing' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => $vendus($db, $in, static fn(VendusClient $api) => Vendus::listing($db, $api, (string) ($in['from'] ?? ''), (string) ($in['to'] ?? '')))],
            'vendus.import' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => $vendus($db, $in, static fn(VendusClient $api) => Vendus::import($db, $api, (array) ($in['ids'] ?? [])))],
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
