<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Pesquisa global da empresa aberta (v0.26, barra do topo e Ctrl+K): clientes e fornecedores, documentos de venda e
 * de compra, artigos, contas, lançamentos e, para quem tem acesso ao Pessoal, trabalhadores.
 *
 * Sem distinguir maiúsculas nem acentos ("joao" encontra "João"). Um valor ("115 000" ou "1150,50") também procura
 * documentos e lançamentos com esse total. Só leitura; cada grupo devolve no máximo $limit resultados, os mais recentes
 * primeiro. Os ecrãs do menu procuram-se no browser (não precisam do servidor).
 */
final class Search
{
    public const MIN = 2;
    private const ACCENTS = ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'è' => 'e', 'ê' => 'e', 'ë' => 'e',
        'í' => 'i', 'ì' => 'i', 'î' => 'i', 'ï' => 'i', 'ó' => 'o', 'ò' => 'o', 'ô' => 'o', 'õ' => 'o', 'ö' => 'o', 'ú' => 'u', 'ù' => 'u',
        'û' => 'u', 'ü' => 'u', 'ç' => 'c', 'ñ' => 'n'];

    /** Texto para comparar: minúsculas, sem acentos e com os espaços normalizados. */
    public static function norm(?string $s): string
    {
        $s = mb_strtolower(trim((string) $s), 'UTF-8');
        return strtr(preg_replace('/\s+/u', ' ', $s) ?? $s, self::ACCENTS);
    }

    /** @return array{q: string, groups: list<array{key: string, label: string, items: list<array<string, mixed>>}>} */
    public static function run(Db $db, string $q, int $limit = 6): array
    {
        $q = mb_substr(trim($q), 0, 80);
        if (mb_strlen($q) < self::MIN) {
            return ['q' => $q, 'groups' => []];
        }
        $limit = max(1, min($limit, 20));
        self::register($db);
        $like = '%' . str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], self::norm($q)) . '%';
        $digits = preg_replace('/\D/', '', $q) ?? '';
        $amount = self::amount($q);
        $groups = [];
        $add = static function (string $key, string $label, array $items) use (&$groups): void {
            if ($items) {
                $groups[] = ['key' => $key, 'label' => $label, 'items' => $items];
            }
        };
        $kinds = ['C' => 'Cliente', 'F' => 'Fornecedor', 'A' => 'Cliente e fornecedor', 'O' => 'Outro'];
        $add('terceiros', 'Clientes e fornecedores', array_map(static fn($r) => [
            'label' => $r['name'], 'sub' => trim(($kinds[$r['kind']] ?? '') . ($r['nif'] ? ' · NIF ' . $r['nif'] : '')), 'href' => 'terceiro/' . $r['id'],
        ], $db->all("SELECT id, name, nif, kind FROM third_parties WHERE ideia_norm(name) LIKE ? ESCAPE '\\' OR (? <> '' AND nif LIKE ?) ORDER BY name LIMIT {$limit}",
            [$like, $digits, $digits . '%'])));
        $add('vendas', 'Documentos de venda', array_map(static fn($r) => [
            'label' => $r['doc_no'] ?: 'Rascunho de ' . Sales::TYPES[$r['type']]['name'], 'sub' => self::sub([$r['customer_name'] ?? $r['party'], self::dmy($r['date']), Money::format((int) $r['total_cents']) . ' CVE',
                $r['status'] === 'anulado' ? 'anulado' : null]), 'href' => 'vendas/' . $r['id'],
        ], $db->all("SELECT d.id, d.type, d.doc_no, d.status, d.date, d.total_cents, d.customer_name, t.name AS party FROM sales_docs d LEFT JOIN third_parties t ON t.id = d.third_party
            WHERE ideia_norm(d.doc_no) LIKE ? ESCAPE '\\' OR ideia_norm(COALESCE(d.customer_name, t.name)) LIKE ? ESCAPE '\\' OR ideia_norm(d.reference) LIKE ? ESCAPE '\\'
               OR (? <> '' AND d.customer_nif LIKE ?) OR d.total_cents = ?
            ORDER BY d.date DESC, d.id DESC LIMIT {$limit}", [$like, $like, $like, $digits, $digits . '%', $amount ?? -1])));
        $add('compras', 'Documentos de compra', array_map(static fn($r) => [
            'label' => trim(($r['doc_no'] ?: 'Rascunho') . ($r['supplier_doc'] ? ' · ' . $r['supplier_doc'] : '')), 'sub' => self::sub([$r['party'], self::dmy($r['date']), Money::format((int) $r['total_cents']) . ' CVE',
                $r['status'] === 'anulado' ? 'anulado' : null]), 'href' => 'compras/' . $r['id'],
        ], $db->all("SELECT d.id, d.doc_no, d.supplier_doc, d.status, d.date, d.total_cents, t.name AS party FROM purchase_docs d LEFT JOIN third_parties t ON t.id = d.third_party
            WHERE ideia_norm(d.doc_no) LIKE ? ESCAPE '\\' OR ideia_norm(d.supplier_doc) LIKE ? ESCAPE '\\' OR ideia_norm(t.name) LIKE ? ESCAPE '\\' OR d.total_cents = ?
            ORDER BY d.date DESC, d.id DESC LIMIT {$limit}", [$like, $like, $like, $amount ?? -1])));
        $add('artigos', 'Artigos', array_map(static fn($r) => [
            'label' => $r['name'], 'sub' => self::sub([$r['code'], ($r['kind'] === 'S' ? 'Serviço' : 'Produto'), Money::format((int) $r['price_cents']) . ' CVE', $r['active'] ? null : 'inativo']),
            'href' => 'artigos?q=' . rawurlencode((string) $r['code']),
        ], $db->all("SELECT id, code, name, kind, price_cents, active FROM items WHERE ideia_norm(name) LIKE ? ESCAPE '\\' OR ideia_norm(code) LIKE ? ESCAPE '\\' OR barcode = ?
            ORDER BY active DESC, name LIMIT {$limit}", [$like, $like, $q])));
        $add('contas', 'Plano de contas', array_map(static fn($r) => [
            'label' => $r['code'] . ' ' . $r['name'], 'sub' => $r['movement'] ? 'Conta de movimento' : 'Conta agregadora', 'href' => 'relatorios/razao?account=' . rawurlencode((string) $r['code']),
        ], $db->all("SELECT a.code, a.name, NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parent = a.code) AS movement FROM accounts a
            WHERE a.active = 1 AND ((? <> '' AND a.code LIKE ?) OR ideia_norm(a.name) LIKE ? ESCAPE '\\') ORDER BY a.code LIMIT {$limit}",
            [$digits === $q ? $digits : '', $digits . '%', $like])));
        $add('lancamentos', 'Lançamentos', array_map(static fn($r) => [
            'label' => $r['description'], 'sub' => self::sub([$r['number'] ? $r['journal'] . '/' . $r['number'] : $r['journal'] . ' · rascunho', self::dmy($r['date']), $r['document'],
                Money::format((int) $r['total_cents']) . ' CVE']), 'href' => 'lancamento/' . $r['id'],
        ], $db->all("SELECT id, journal, number, date, description, document, total_cents FROM entries
            WHERE ideia_norm(description) LIKE ? ESCAPE '\\' OR ideia_norm(document) LIKE ? ESCAPE '\\' OR total_cents = ?
            ORDER BY date DESC, id DESC LIMIT {$limit}", [$like, $like, $amount ?? -1])));
        if (Auth::canPayroll()) {
            $add('trabalhadores', 'Trabalhadores', array_map(static fn($r) => [
                'label' => $r['name'], 'sub' => self::sub([$r['role'], $r['nif'] ? 'NIF ' . $r['nif'] : null, $r['active'] ? null : 'inativo']), 'href' => 'pessoal?trabalhador=' . $r['id'],
            ], $db->all("SELECT id, name, nif, role, active FROM employees WHERE ideia_norm(name) LIKE ? ESCAPE '\\' OR (? <> '' AND (nif LIKE ? OR inps_number LIKE ?))
                ORDER BY active DESC, name LIMIT {$limit}", [$like, $digits, $digits . '%', $digits . '%'])));
        }
        return ['q' => $q, 'groups' => $groups];
    }

    /** "115 000", "1.150,50" ou "1150,5" (com pelo menos um separador ou só dígitos, 4 ou mais) → centavos; outro texto → null. */
    private static function amount(string $q): ?int
    {
        $t = trim($q);
        if (!preg_match('/^\d{1,3}([ .]\d{3})+(,\d{1,2})?$|^\d+,\d{1,2}$|^\d{4,}$/', $t)) {
            return null;
        }
        try {
            $c = Money::toCents($t);
        } catch (\Throwable) {
            return null;
        }
        return $c > 0 ? $c : null;
    }

    private static function sub(array $parts): string
    {
        return implode(' · ', array_filter(array_map(static fn($p) => $p === null ? '' : trim((string) $p), $parts), static fn($p) => $p !== ''));
    }

    private static function dmy(?string $iso): string
    {
        return $iso && preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $iso, $m) ? "{$m[3]}/{$m[2]}/{$m[1]}" : '';
    }

    /** Função SQL ideia_norm() na ligação (registar de novo é barato e substitui a anterior). */
    private static function register(Db $db): void
    {
        $fn = static fn($s) => $s === null ? null : self::norm((string) $s);
        // PHP 8.4 tem Pdo\Sqlite::createFunction; até lá, o método do driver
        if (method_exists($db->pdo, 'createFunction')) {
            $db->pdo->createFunction('ideia_norm', $fn, 1, \PDO::SQLITE_DETERMINISTIC);
        } else {
            $db->pdo->sqliteCreateFunction('ideia_norm', $fn, 1, \PDO::SQLITE_DETERMINISTIC);
        }
    }
}
