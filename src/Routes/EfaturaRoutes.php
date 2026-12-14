<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\Db;
use Ideia\Download;
use Ideia\Efatura;
use Ideia\EfaturaFiles;
use Ideia\EfaturaReceived;
use Ideia\UserError;

/** Ações da API: Fatura eletrónica (e-Fatura). Ver Route para as marcas de cada ação. */
final class EfaturaRoutes
{
    /** @return array<string, array{0: int, 1: \Closure}> */
    public static function routes(): array
    {
        return [
            'efatura.overview' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                return [
                    'settings' => Efatura::settings($db), 'readiness' => Efatura::readiness($db), 'enabled' => Efatura::enabled($db),
                    'counts' => Efatura::documents($db, ['status' => '__none__'])['counts'],
                    'repositories' => Efatura::REPOSITORIES, 'contingency_reasons' => Efatura::CONTINGENCY_REASONS,
                    'docs' => array_map(static fn($d) => ['title' => $d[1], 'size' => (int) @filesize(IDEIA_ROOT . '/resources/efatura/docs/' . $d[0]), 'file' => $d[0]], Efatura::DOCS),
                    'links' => Efatura::LINKS, 'middleware' => Efatura::MIDDLEWARE_DOWNLOADS,
                    'php' => ['curl' => function_exists('curl_init'), 'zip' => class_exists(\ZipArchive::class), 'dom' => class_exists(\DOMDocument::class)],
                    // v0.24 (DL 79/2020): XML guardados, comunicação à AT e notas de crédito por manifestar
                    'files' => EfaturaFiles::summary($db), 'communication' => Efatura::communication($db), 'manifests' => Efatura::manifests($db),
                ];
            }],
            'efatura.codes' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                return ['exemptions' => Efatura::codes()['exemptions'], 'units' => Efatura::codes()['units'], 'units_common' => Efatura::codes()['units_common'],
                    'issue_reasons' => Efatura::ISSUE_REASONS];
            }],
            'efatura.save' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Efatura::saveSettings($db, $in)],
            'efatura.test' => [Route::WRITE, static fn(Request $req, ?Db $db, array $in): mixed => Efatura::test($db)],
            'efatura.documents' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Efatura::documents($db, $in)],
            'efatura.check' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $id = Request::int($in, 'id', 0);
                try {
                    $errors = Efatura::validate(Efatura::buildXml($db, $id));
                } catch (UserError $e) {
                    return ['ok' => false, 'errors' => array_values(array_filter(array_map(static fn($l) => trim($l, " •\t"), explode("\n", $e->getMessage()))))];
                }
                return ['ok' => !$errors, 'errors' => $errors];
            }],
            'efatura.xml' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                // v0.24 (DL 79/2020, art. 10.º): o XML guardado tal como foi enviado ou, quando existe, o assinado e autorizado;
                // só um documento ainda não enviado é gerado de novo (pré-visualização)
                $id = Request::int($in, 'id', 0);
                $iud = (string) $db->value('SELECT iud FROM sales_docs WHERE id = ?', [$id]);
                if ($f = EfaturaFiles::issuedXml($db, $id)) {
                    $f = EfaturaFiles::get($db, (int) $f['id']);
                    return new Download((string) $f['xml'], $iud . ($f['kind'] === 'assinado' ? '' : '-enviado') . '.xml', 'application/xml');
                }
                return new Download(Efatura::buildXml($db, $id), $iud . '-nao-enviado.xml', 'application/xml');
            }],
            'efatura.files' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                return ['files' => EfaturaFiles::forDoc($db, ($in['sale'] ?? '') !== '' ? Request::int($in, 'sale', 0) : null, ($in['purchase'] ?? '') !== '' ? Request::int($in, 'purchase', 0) : null),
                    'kinds' => EfaturaFiles::KINDS];
            }],
            'efatura.file' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $f = EfaturaFiles::get($db, Request::int($in, 'id', 0));
                return new Download((string) $f['xml'], (string) ($f['file_name'] ?: ($f['iud'] ?: 'dfe') . '.xml'), 'application/xml');
            }],
            'efatura.received_xml' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $f = EfaturaFiles::receivedXml($db, Request::int($in, 'id', 0));
                if (!$f) {
                    throw new UserError('Esta compra não tem o XML da e-Fatura guardado.');
                }
                $f = EfaturaFiles::get($db, (int) $f['id']);
                return new Download((string) $f['xml'], (string) ($f['file_name'] ?: $f['iud'] . '.xml'), 'application/xml');
            }],
            'efatura.fetch_signed' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                if (!empty($in['all'])) {
                    $ok = 0;
                    $ids = array_column($db->all("SELECT d.id FROM sales_docs d WHERE d.efatura_status = 'autorizado'
                        AND NOT EXISTS (SELECT 1 FROM efatura_files f WHERE f.sales_doc_id = d.id AND f.kind = 'assinado') ORDER BY d.id LIMIT 200"), 'id');
                    $last = '';
                    foreach ($ids as $sid) {
                        $r = EfaturaFiles::fetchSigned($db, (int) $sid);
                        $ok += $r['ok'] ? 1 : 0;
                        $last = $r['ok'] ? $last : $r['message'];
                    }
                    return ['ok' => $ok === count($ids), 'fetched' => $ok, 'total' => count($ids),
                        'message' => "{$ok} de " . count($ids) . ' XML assinado(s) obtido(s).' . ($last !== '' ? ' ' . $last : '')];
                }
                return EfaturaFiles::fetchSigned($db, Request::int($in, 'id', 0));
            }],
            'efatura.attach_signed' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                [, $name, $content] = Request::upload();
                return EfaturaFiles::attachSigned($db, Request::int($in, 'id', 0), $name, $content);
            }],
            'efatura.communicated' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => Efatura::markCommunicated($db)],
            'efatura.send' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                $ids = array_map('intval', (array) ($in['ids'] ?? []));
                if (!$ids && !empty($in['pending'])) {
                    $ids = array_column(array_filter(Efatura::documents($db, ['status' => 'pendente'])['rows'], static fn($r) => $r['status'] === 'emitido'), 'id');
                }
                if (!$ids) {
                    throw new UserError('Não há documentos para enviar.');
                }
                return Efatura::send($db, $ids);
            }],
            'efatura.exclude' => [Route::ADMIN, static fn(Request $req, ?Db $db, array $in): mixed => ['changed' => Efatura::exclude($db, array_map('intval', (array) ($in['ids'] ?? [])), !isset($in['exclude']) || !in_array($in['exclude'], [false, 0, '0', 'false'], true))]],
            'efatura.received_preview' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                [, $name, $content] = Request::upload();
                return EfaturaReceived::preview($db, $name, $content);
            }],
            'efatura.received_import' => [Route::WRITE, static function (Request $req, ?Db $db, array $in): mixed {
                [, $name, $content] = Request::upload();
                return EfaturaReceived::import($db, $name, $content, $in);
            }],
            'efatura.conference' => [Route::READ, static fn(Request $req, ?Db $db, array $in): mixed => Efatura::conference($db, $req->year())],
            'efatura.doc' => [Route::READ, static function (Request $req, ?Db $db, array $in): mixed {
                $key = (string) ($in['id'] ?? '');
                if (!isset(Efatura::DOCS[$key])) {
                    throw new UserError('Documento não encontrado.');
                }
                [$file, , $mime] = Efatura::DOCS[$key];
                return new Download((string) file_get_contents(IDEIA_ROOT . '/resources/efatura/docs/' . $file), $file, $mime, $mime === 'application/pdf');
            }],
        ];
    }
}
