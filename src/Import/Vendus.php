<?php
declare(strict_types=1);

namespace Ideia\Import;

use Ideia\Db;
use Ideia\Efatura;
use Ideia\Ledger;
use Ideia\Money;
use Ideia\Regime;
use Ideia\Sales;
use Ideia\UserError;

/**
 * Importação da faturação do Vendus pela API (só leitura, ver VendusClient) e comparação dos resultados.
 *
 * Passos, comandados pelo ecrã: connect → masters (clientes e artigos) → listing (cabeçalhos do período) → import (detalhe
 * de poucos documentos de cada vez) → compare. Pode repetir-se: o que já entrou não entra outra vez.
 * Cada documento é gravado na sua transação; o que falhar fica marcado com o motivo e tenta-se de novo na passagem seguinte.
 * Ver docs/31-importacao-vendus.md.
 */
final class Vendus
{
    private const SRC = 'vendus';
    /** Tipo no Vendus => tipo aqui. Os outros (guias, encomendas, consultas de mesa…) não mexem nas contas e são ignorados. */
    public const TYPES = ['OT' => 'OR', 'PF' => 'PF', 'FT' => 'FT', 'FR' => 'FR', 'FS' => 'TV', 'ND' => 'ND', 'NC' => 'NC', 'RG' => 'RC'];
    /** Orçamentos e pró-formas: entram para consulta e conversão, sem lançamento e fora da comparação de valores. */
    private const QUOTES = ['OT', 'PF'];
    /** Ordem de entrada no mesmo dia: a fatura antes da nota de crédito e do recibo que a referem. */
    private const ORDER = ['OT' => 0, 'PF' => 0, 'FT' => 0, 'FR' => 0, 'FS' => 0, 'ND' => 1, 'NC' => 2, 'RG' => 3];
    /** NIF que os programas usam para consumidor final. */
    private const FINAL_CONSUMER = ['', '999999999', '999999990', '000000000'];
    /** Meio de pagamento oficial (SAF-T) => meio daqui. */
    private const METHODS = ['NU' => 'NU', 'TB' => 'TB', 'TR' => 'TB', 'CC' => 'CC', 'CD' => 'CC', 'MB' => 'CC', 'CH' => 'CH'];
    public const BATCH = 10;

    /** Dados da conta do Vendus, para confirmar que a chave é da empresa certa. */
    public static function connect(Db $db, VendusClient $api): array
    {
        $a = $api->get('account');
        $a = isset($a[0]) && is_array($a[0]) ? $a[0] : $a;
        $nif = preg_replace('/\D/', '', self::text($a['fiscal_id'] ?? ''));
        $own = (string) $db->meta('company_nif');
        return ['company' => self::text($a['company'] ?? ''), 'nif' => $nif, 'own_nif' => $own, 'same_nif' => $nif !== '' && $nif === $own] + self::situation($db);
    }

    /** O que a empresa já tem: vendas de outra origem no mesmo ano contariam a dobrar. */
    private static function situation(Db $db): array
    {
        return [
            'own_docs' => (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'emitido' AND type IN ('FT','FR','TV','ND','NC') AND id NOT IN (SELECT doc_id FROM ext_docs WHERE doc_id IS NOT NULL)"),
            'imported' => (int) $db->value("SELECT COUNT(*) FROM ext_docs WHERE source = ? AND state = 'importado'", [self::SRC]),
        ];
    }

    // ================================================================== clientes e artigos

    /** Importa clientes e artigos; guarda também as taxas e os meios de pagamento, precisos para ler os documentos. */
    public static function masters(Db $db, VendusClient $api): array
    {
        $rates = [];
        foreach ($api->all('taxes', ['all' => 'yes']) as $t) {
            // a lista traz também as taxas de Portugal, com os mesmos códigos (NOR = 23%)
            if (is_numeric($t['rate'] ?? null) && in_array(self::text($t['country'] ?? 'CV'), ['', 'CV'], true)) {
                $rates[self::text($t['id'] ?? '')] = (int) round((float) $t['rate'] * 100);
            }
        }
        $methods = [];
        foreach ($api->all('documents/paymentmethods') as $m) {
            $methods[self::text($m['id'] ?? '')] = self::METHODS[strtoupper(self::text($m['type'] ?? ''))] ?? 'OU';
        }
        $clients = $api->all('clients');
        $products = $api->all('products', ['status' => 'all']);
        $categories = array_column($api->all('products/categories'), 'title', 'id');
        return $db->transaction(static function () use ($db, $rates, $methods, $clients, $products, $categories) {
            $db->setMeta('vendus_methods', json_encode($methods));
            $r = ['clients' => ['read' => count($clients), 'new' => 0, 'matched' => 0], 'items' => ['read' => count($products), 'new' => 0, 'matched' => 0, 'categorised' => 0], 'warnings' => []];
            foreach ($clients as $c) {
                [, $how] = self::party($db, $c, $r['warnings']);
                if (isset($r['clients'][$how])) {
                    $r['clients'][$how]++;
                }
            }
            foreach ($products as $p) {
                $r['items'][self::item($db, $p, $rates, $r['warnings'])]++;
                $r['items']['categorised'] += self::categorise($db, $p, self::text($categories[self::text($p['category_id'] ?? '')] ?? ''));
            }
            $db->audit('importacao.vendus', ['clientes' => $r['clients'], 'artigos' => $r['items']]);
            return $r;
        });
    }

    private static function ref(Db $db, string $kind, string $extId): ?int
    {
        $v = $extId === '' ? null : $db->value('SELECT local_id FROM ext_refs WHERE source = ? AND kind = ? AND ext_id = ?', [self::SRC, $kind, $extId]);
        return $v === null ? null : (int) $v;
    }

    private static function saveRef(Db $db, string $kind, string $extId, int $id): void
    {
        if ($extId !== '') {
            $db->run('INSERT INTO ext_refs(source, kind, ext_id, local_id) VALUES(?,?,?,?) ON CONFLICT(source, kind, ext_id) DO UPDATE SET local_id = excluded.local_id', [self::SRC, $kind, $extId, $id]);
        }
    }

    /**
     * Cliente daqui para um cliente do Vendus: o já ligado, o que tem o mesmo NIF, ou um novo.
     * @return array{0: ?int, 1: string} [id (null = consumidor final), new|matched|known|final]
     */
    private static function party(Db $db, array $c, array &$warnings): array
    {
        $ext = self::text($c['id'] ?? '');
        $rawNif = self::text($c['fiscal_id'] ?? '');
        $name = self::text($c['name'] ?? '');
        $digits = (string) preg_replace('/\D/', '', $rawNif);
        $generic = in_array($digits, self::FINAL_CONSUMER, true);
        if ($generic && ($name === '' || preg_match('/^(cliente\s+|consumidor\s+)(indiferenciado|final)/iu', $name))) {
            return [null, 'final'];
        }
        if (($id = self::ref($db, 'cliente', $ext)) !== null && $db->value('SELECT 1 FROM third_parties WHERE id = ?', [$id])) {
            return [$id, 'known'];
        }
        $country = strtoupper(self::text($c['country'] ?? '')) ?: 'CV';
        $country = preg_match('/^[A-Z]{2}$/', $country) ? $country : 'CV';
        $nif = $generic ? '' : $digits;
        if ($nif !== '' && $country === 'CV' && (strlen($nif) !== 9 || preg_match('/[A-Za-z]/', $rawNif))) {
            $warnings[] = "Cliente \"{$name}\": o NIF \"{$rawNif}\" não tem 9 dígitos e ficou por preencher.";
            $nif = '';
        }
        if ($nif !== '' && ($id = $db->value("SELECT id FROM third_parties WHERE nif = ? AND kind IN ('C','A') ORDER BY id LIMIT 1", [$nif]))) {
            self::saveRef($db, 'cliente', $ext, (int) $id);
            return [(int) $id, 'matched'];
        }
        // sem NIF só se junta a uma ficha com o mesmo nome e também sem NIF
        if ($nif === '' && ($id = $db->value("SELECT id FROM third_parties WHERE COALESCE(nif,'') = '' AND kind IN ('C','A') AND name = ? COLLATE NOCASE ORDER BY id LIMIT 1", [$name]))) {
            self::saveRef($db, 'cliente', $ext, (int) $id);
            return [(int) $id, 'matched'];
        }
        $email = self::text($c['email'] ?? '');
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $warnings[] = "Cliente \"{$name}\": o email \"{$email}\" não parece válido e ficou por preencher.";
            $email = '';
        }
        if ($nif === '' && $generic) {
            $warnings[] = "Cliente \"{$name}\": sem NIF no Vendus.";
        }
        $t = Ledger::saveThirdParty($db, ['name' => $name !== '' ? $name : 'Cliente ' . $ext, 'nif' => $nif, 'kind' => 'C', 'country' => $country, 'email' => $email,
            'address' => self::text($c['address'] ?? '') ?: null, 'city' => self::text($c['city'] ?? '') ?: null,
            'phone' => self::text($c['phone'] ?? '') ?: (self::text($c['mobile'] ?? '') ?: null)]);
        self::saveRef($db, 'cliente', $ext, (int) $t['id']);
        return [(int) $t['id'], 'new'];
    }

    private static function item(Db $db, array $p, array $rates, array &$warnings): string
    {
        $ext = self::text($p['id'] ?? '');
        if (($id = self::ref($db, 'artigo', $ext)) !== null && $db->value('SELECT 1 FROM items WHERE id = ?', [$id])) {
            return 'matched';
        }
        $name = self::text($p['title'] ?? '') ?: 'Artigo ' . $ext;
        $code = mb_strtoupper(self::text($p['reference'] ?? ''));
        if ($code === '' || mb_strlen($code) > 30) {
            $code = 'V' . $ext;
        }
        if ($id = $db->value('SELECT id FROM items WHERE code = ? AND name = ? COLLATE NOCASE', [$code, $name])) {
            self::saveRef($db, 'artigo', $ext, (int) $id);
            return 'matched';
        }
        if ($db->value('SELECT 1 FROM items WHERE code = ?', [$code])) {
            $warnings[] = "Artigo \"{$name}\": o código {$code} já é de outro artigo; ficou com o código V{$ext}.";
            $code = 'V' . $ext;
        }
        $service = strtoupper(self::text($p['type_id'] ?? '')) === 'S';
        $taxId = self::text($p['tax_id'] ?? '');
        $today = date('Y-m-d');
        try {
            [$vat, , $exemption] = self::vat($db, $rates[$taxId] ?? (in_array($taxId, ['ISE', 'NS'], true) ? 0 : 1500), self::text($p['tax_exemption'] ?? ''), self::text($p['tax_exemption_law'] ?? ''), $today);
        } catch (UserError $e) {
            $warnings[] = "Artigo \"{$name}\": " . $e->getMessage();
            [$vat, $exemption] = [Regime::defaultSaleCode($db, $today), null];
        }
        $id = $db->insert('items', [
            'code' => $code, 'name' => $name, 'kind' => $service ? 'S' : 'P', 'unit' => $service ? 'E48' : 'EA',
            'price_cents' => max(0, VendusClient::cents($p['price_without_tax'] ?? null) ?? 0), 'vat_code' => $vat, 'exemption' => $exemption,
            'account' => $service ? '721' : '711', 'barcode' => self::text($p['barcode'] ?? '') ?: null,
            'active' => in_array(self::text($p['status'] ?? 'on'), ['off', '0', 'inactive'], true) ? 0 : 1,
        ]);
        self::saveRef($db, 'artigo', $ext, $id);
        return 'new';
    }

    /** Põe no artigo o tipo de artigo com o nome da categoria do Vendus (cria-o se faltar). O que já tem tipo de artigo fica como está. */
    private static function categorise(Db $db, array $p, string $category): int
    {
        $id = $category === '' ? null : self::ref($db, 'artigo', self::text($p['id'] ?? ''));
        if ($id === null || $db->value('SELECT family_id FROM items WHERE id = ?', [$id]) !== null) {
            return 0;
        }
        $family = $db->value('SELECT id FROM item_families WHERE name = ? COLLATE NOCASE', [$category])
            ?? Sales::saveFamily($db, ['name' => $category, 'kind' => strtoupper(self::text($p['type_id'] ?? ''))])['id'];
        $db->run('UPDATE items SET family_id = ? WHERE id = ?', [(int) $family, $id]);
        return 1;
    }

    /** Código de IVA daqui para uma taxa do Vendus. @return array{0:string,1:int,2:?string} [código, taxa, motivo de isenção] */
    private static function vat(Db $db, int $rateBp, string $exemption, string $law, string $date): array
    {
        if ($rateBp === 0) {
            if (Regime::isRempe($db, $date)) {
                return [Regime::TEU_CODE, 0, Regime::TEU_EXEMPTION];
            }
            // o Vendus de Cabo Verde usa os códigos da DNRE (ex.: 13); sem correspondência fica o texto de origem, só informativo
            return ['ISE', 0, Efatura::exemptionCode($exemption) ?? Efatura::exemptionCode($law) ?? (trim($exemption . ' ' . $law) ?: null)];
        }
        $code = $db->value("SELECT code FROM vat_codes WHERE kind = 'liquidado' AND rate_bp = ? AND (valid_from IS NULL OR valid_from <= ?) AND (valid_to IS NULL OR valid_to >= ?)
            ORDER BY active DESC, code = 'NOR' DESC, code LIMIT 1", [$rateBp, $date, $date]);
        if (!$code) {
            throw new UserError('não há um código de IVA de vendas a ' . rtrim(rtrim(number_format($rateBp / 100, 2, ',', ''), '0'), ',') . '% nesta empresa. Crie-o em Empresa e cópias → IVA e volte a importar.');
        }
        return [(string) $code, $rateBp, null];
    }

    // ================================================================== lista de documentos

    /** Lê os cabeçalhos do período e diz o que há a fazer. Atualiza o estado (anulado, por receber) dos já importados. */
    public static function listing(Db $db, VendusClient $api, string $from, string $to): array
    {
        self::period($db, $from, $to);
        $rows = $api->all('documents', ['since' => $from, 'until' => $to, 'mode' => 'normal']);
        if (!array_filter($rows, static fn($r) => ($r['type'] ?? '') === 'RG')) {
            array_push($rows, ...$api->all('documents', ['since' => $from, 'until' => $to, 'mode' => 'normal', 'type' => 'RG']));
        }
        $now = date('Y-m-d H:i:s');
        return $db->transaction(static function () use ($db, $rows, $from, $to, $now) {
            foreach ($rows as $r) {
                $ext = self::text($r['id'] ?? '');
                $type = strtoupper(self::text($r['type'] ?? ''));
                $date = substr(self::text($r['date'] ?? ''), 0, 10);
                if ($ext === '' || $date < $from || $date > $to) {
                    continue;
                }
                $abs = static fn(mixed $v): ?int => ($c = VendusClient::cents($v)) === null ? null : abs($c);
                $unpaid = VendusClient::cents($r['total_unpaid'] ?? null);
                if ($unpaid === null && in_array(strtolower(self::text($r['payment_status'] ?? '')), ['paid', 'pago'], true)) {
                    $unpaid = 0;
                }
                $db->run('INSERT INTO ext_docs(source, ext_id, type, number, date, cancelled, gross_cents, net_cents, unpaid_cents, state, seen_at) VALUES(?,?,?,?,?,?,?,?,?,?,?)
                    ON CONFLICT(source, ext_id) DO UPDATE SET number = excluded.number, date = excluded.date, cancelled = excluded.cancelled, gross_cents = excluded.gross_cents,
                        net_cents = excluded.net_cents, unpaid_cents = COALESCE(excluded.unpaid_cents, unpaid_cents), seen_at = excluded.seen_at,
                        state = CASE WHEN state = \'ignorado\' THEN excluded.state ELSE state END', // tipos que uma versão anterior saltava
                    [self::SRC, $ext, $type, self::text($r['number'] ?? '') ?: $type . ' ' . $ext, $date, self::cancelled($r['status'] ?? null) ? 1 : 0,
                     $abs($r['amount_gross'] ?? null) ?? 0, $abs($r['amount_net'] ?? null), $unpaid, isset(self::TYPES[$type]) ? 'pendente' : 'ignorado', $now]);
            }
            // apareceu aqui numa leitura anterior e já não vem na lista: não se apaga, mas avisa-se
            $gone = array_column($db->all('SELECT number FROM ext_docs WHERE source = ? AND date BETWEEN ? AND ? AND seen_at < ? ORDER BY date LIMIT 20', [self::SRC, $from, $to, $now]), 'number');
            return ['read' => count($rows), 'todo' => self::todo($db, $from, $to), 'gone' => $gone,
                'ignored' => self::counts($db->all("SELECT type, COUNT(*) AS n FROM ext_docs WHERE source = ? AND state = 'ignorado' AND date BETWEEN ? AND ? GROUP BY type ORDER BY type", [self::SRC, $from, $to]))];
        });
    }

    /** O estado vem como texto na lista e como objeto no detalhe. */
    private static function cancelled(mixed $status): bool
    {
        return strtoupper(self::text(is_array($status) ? ($status['id'] ?? '') : $status)) === 'A';
    }

    /** Documentos por importar (e os anulados entretanto), pela ordem em que têm de entrar. @return list<string> */
    private static function todo(Db $db, string $from, string $to): array
    {
        $case = 'CASE type';
        foreach (self::ORDER as $t => $n) {
            $case .= " WHEN '{$t}' THEN {$n}";
        }
        $case .= ' ELSE 9 END';
        $cancel = $db->all("SELECT x.ext_id FROM ext_docs x JOIN sales_docs d ON d.id = x.doc_id WHERE x.source = ? AND x.cancelled = 1 AND d.status = 'emitido'
            AND x.date BETWEEN ? AND ? ORDER BY x.date DESC, " . str_replace('type', 'x.type', $case) . ' DESC', [self::SRC, $from, $to]);
        $new = $db->all("SELECT ext_id FROM ext_docs WHERE source = ? AND state IN ('pendente','erro') AND date BETWEEN ? AND ? ORDER BY date, $case, CAST(ext_id AS INTEGER)", [self::SRC, $from, $to]);
        return array_map('strval', [...array_column($cancel, 'ext_id'), ...array_column($new, 'ext_id')]);
    }

    /** O PHP 8.0 devolve os números do SQLite como texto. */
    private static function counts(array $rows): array
    {
        return array_map(static fn($r) => ['type' => $r['type'], 'n' => (int) $r['n']], $rows);
    }

    private static function period(Db $db, string $from, string $to): void
    {
        foreach ([$from, $to] as $d) {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) || !checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4))) {
                throw new UserError('Data inválida.');
            }
        }
        if ($from > $to) {
            throw new UserError('A data inicial é posterior à data final.');
        }
        if (substr($from, 0, 4) !== substr($to, 0, 4)) {
            throw new UserError('Escolha datas do mesmo ano.');
        }
        $year = (int) substr($from, 0, 4);
        if (!$db->value('SELECT 1 FROM fiscal_years WHERE year = ?', [$year])) {
            throw new UserError("Não existe o exercício {$year} nesta empresa. Crie-o primeiro em Exercícios e fecho.");
        }
    }

    // ================================================================== importação

    /**
     * Importa até BATCH documentos. Devolve o resultado de cada um e, se o Vendus pedir para abrandar, os segundos a esperar
     * (wait) antes do pedido seguinte; os que ficaram por fazer voltam em left.
     */
    public static function import(Db $db, VendusClient $api, array $ids): array
    {
        $ids = array_slice(array_values(array_unique(array_map(static fn($v) => self::text($v), $ids))), 0, self::BATCH);
        $done = [];
        $wait = 0;
        foreach ($ids as $i => $ext) {
            if ($i > 0 && $api->remaining !== null && $api->remaining < 1) {
                $wait = $api->reset ?: 20;
                break;
            }
            $x = $db->one('SELECT * FROM ext_docs WHERE source = ? AND ext_id = ?', [self::SRC, $ext]);
            if (!$x || !isset(self::TYPES[$x['type']])) {
                throw new UserError('Documento desconhecido: leia primeiro a lista do Vendus.');
            }
            try {
                $done[$ext] = self::importOne($db, $api, $x);
            } catch (VendusBusy $e) {
                $wait = $e->wait;
                break;
            } catch (UserError $e) {
                $db->run("UPDATE ext_docs SET state = CASE WHEN doc_id IS NULL THEN 'erro' ELSE state END, message = ? WHERE source = ? AND ext_id = ?", [$e->getMessage(), self::SRC, $ext]);
                $done[$ext] = ['number' => $x['number'], 'ok' => false, 'message' => $e->getMessage()];
            }
        }
        return ['done' => array_values($done), 'left' => array_values(array_diff($ids, array_map('strval', array_keys($done)))), 'wait' => $wait];
    }

    private static function importOne(Db $db, VendusClient $api, array $x): array
    {
        if ($x['doc_id'] !== null) {
            if ((int) $x['cancelled']) {
                Sales::cancelImported($db, (int) $x['doc_id']);
                $db->run('UPDATE ext_docs SET message = NULL WHERE source = ? AND ext_id = ?', [self::SRC, $x['ext_id']]);
            }
            return ['number' => $x['number'], 'ok' => true, 'message' => null];
        }
        $d = $api->get('documents/' . rawurlencode((string) $x['ext_id']));
        return $db->transaction(static function () use ($db, $x, $d) {
            $warnings = [];
            $type = self::TYPES[$x['type']];
            $cancelled = (int) $x['cancelled'] === 1 || self::cancelled($d['status'] ?? null);
            $client = is_array($d['client'] ?? null) ? $d['client'] : [];
            $ignore = [];
            [$party] = self::party($db, $client, $ignore);
            $gross = VendusClient::cents($d['amount_gross'] ?? null) ?? (int) $x['gross_cents'];
            $net = VendusClient::cents($d['amount_net'] ?? null) ?? $x['net_cents'];
            $total = abs($gross);
            $withheld = abs(VendusClient::cents(is_array($d['irs'] ?? null) ? ($d['irs']['amount'] ?? null) : null) ?? 0);
            $obs = self::text($d['observations'] ?? '');
            $due = substr(self::text($d['date_due'] ?? ''), 0, 10);
            $row = [
                'type' => $type, 'doc_no' => $x['number'], 'date' => $x['date'],
                'due_date' => preg_match('/^[1-9]\d{3}-\d\d-\d\d$/', $due) && $due >= $x['date'] ? $due : (in_array($type, ['FT', 'ND'], true) ? $x['date'] : null),
                'issued_at' => self::text($d['local_time'] ?? '') ?: (self::text($d['system_time'] ?? '') ?: $x['date'] . ' 00:00:00'),
                'third_party' => $party, 'customer_name' => self::text($client['name'] ?? '') ?: null,
                'customer_nif' => self::nif($client), 'customer_address' => trim(implode(', ', array_filter([self::text($client['address'] ?? ''), self::text($client['city'] ?? '')]))) ?: null,
                'reference' => self::text($d['external_reference'] ?? '') ?: null, 'notes' => $obs ?: null, 'iud' => self::iud($db, $d),
                'total_cents' => $total,
            ];
            if (in_array($type, ['FR', 'TV', 'RC'], true)) {
                $row['payment_method'] = self::paymentMethod($db, $d);
            }
            $lines = [];
            $settle = [];
            if ($type === 'RC') {
                $settle = $cancelled ? [] : self::settlements($db, $d, $total, $party, $x, $warnings);
                $row['withholding_cents'] = min($withheld, $total);
            } else {
                [$lines, $row['net_cents'], $row['vat_cents'], $row['discount_cents']] = self::lines($db, $d, $total, $net === null ? null : abs((int) $net), (string) $x['date'], $warnings);
                $row['withholding_cents'] = min($withheld, $total);
            }
            if (in_array($type, ['NC', 'ND'], true)) {
                $row['origin_id'] = self::origin($db, $d);
                if ($row['origin_id'] === null && $type === 'NC') {
                    $warnings[] = 'A fatura que esta nota corrige não está importada (será de outro ano?): a nota conta nas vendas, mas não abate a dívida de uma fatura.';
                }
            }
            $id = Sales::importIssued($db, $row, $lines, $settle, $cancelled);
            if ($type !== 'RC') {
                self::linkQuotes($db, $id, $x['type'], $party, $d);
            }
            $message = $warnings ? implode(' ', $warnings) : null;
            $unpaid = VendusClient::cents(is_array($d['debt'] ?? null) ? ($d['debt']['unpaid'] ?? null) : null);
            $db->run("UPDATE ext_docs SET doc_id = ?, state = 'importado', message = ?, cancelled = ?, unpaid_cents = COALESCE(unpaid_cents, ?) WHERE source = ? AND ext_id = ?",
                [$id, $message, $cancelled ? 1 : 0, $unpaid, self::SRC, $x['ext_id']]);
            return ['number' => $x['number'], 'ok' => true, 'message' => $message];
        });
    }

    private static function nif(array $client): ?string
    {
        $n = (string) preg_replace('/\D/', '', self::text($client['fiscal_id'] ?? ''));
        return in_array($n, self::FINAL_CONSUMER, true) ? null : $n;
    }

    /** IUD da e-Fatura escrito nas observações (ou noutro campo de texto do documento), se for válido e ainda não usado. */
    private static function iud(Db $db, array $d): ?string
    {
        foreach (['observations', 'tax_authority_id', 'atcud', 'qrcode_data', 'output_data'] as $k) {
            if (preg_match('/CV\d{43}(?!\d)/', self::text($d[$k] ?? ''), $m) && Efatura::validIud($m[0])
                && !$db->value('SELECT 1 FROM sales_docs WHERE iud = ?', [$m[0]])) {
                return $m[0];
            }
        }
        return null;
    }

    /** Meio de pagamento com o maior valor (o documento aqui só tem um). */
    private static function paymentMethod(Db $db, array $d): string
    {
        $map = json_decode((string) $db->meta('vendus_methods'), true) ?: [];
        $best = null;
        $max = -1;
        foreach (is_array($d['payments'] ?? null) ? $d['payments'] : [] as $p) {
            $v = is_array($p) ? abs(VendusClient::cents($p['amount'] ?? null) ?? 0) : -1;
            if ($v > $max) {
                $max = $v;
                $title = mb_strtolower(self::text($p['title'] ?? ''));
                $best = $map[self::text($p['id'] ?? '')] ?? match (true) {
                    (bool) preg_match('/dinheiro|numer/u', $title) => 'NU',
                    str_contains($title, 'transf') => 'TB',
                    str_contains($title, 'cheque') => 'CH',
                    (bool) preg_match('/cart|vinti4|visa|pos\b/u', $title) => 'CC',
                    default => 'OU',
                };
            }
        }
        return $best ?? 'OU';
    }

    // ------------------------------------------------------------------ linhas

    /**
     * Linhas com valores acertados aos totais do documento do Vendus (que são os que o cliente e a DNRE têm): os arredondamentos
     * e o desconto global são repartidos pelas linhas; se não for possível chegar aos totais, o documento não entra.
     * @return array{0: list<array>, 1: int, 2: int, 3: int} [linhas, base, IVA, desconto]
     */
    private static function lines(Db $db, array $d, int $total, ?int $net, string $date, array &$warnings): array
    {
        $lines = [];
        $sum = 0;
        foreach (is_array($d['items'] ?? null) ? $d['items'] : [] as $it) {
            if (!is_array($it)) {
                continue;
            }
            $a = self::first($it['amounts'] ?? null);
            $tax = is_array($it['tax'] ?? null) ? $it['tax'] : [];
            $rate = is_numeric($tax['rate'] ?? null) ? (int) round((float) $tax['rate'] * 100)
                : (in_array(self::text($tax['id'] ?? ''), ['ISE', 'NS'], true) ? 0 : null); // as linhas isentas vêm sem a taxa
            $qty = is_numeric($it['qty'] ?? null) ? (int) round((float) $it['qty'] * 1000) : 1000;
            $value = VendusClient::cents($a['net_total'] ?? null);
            if ($value === null && ($g = VendusClient::cents($a['gross_total'] ?? null)) !== null && $rate !== null) {
                $value = (int) round($g * 10000 / (10000 + $rate));
            }
            if ($value === null || $rate === null) {
                throw new UserError('Uma linha veio do Vendus sem valor ou sem taxa de IVA.');
            }
            $unit = VendusClient::cents($a['net_unit'] ?? null);
            $lines[] = ['src' => $it, 'tax' => $tax, 'rate' => $rate, 'qty' => $qty === 0 ? 1000 : $qty, 'net' => $value, 'unit' => $unit === null ? null : abs($unit)];
            $sum += $value;
        }
        if (!$lines) {
            throw new UserError('O documento veio do Vendus sem linhas.');
        }
        if ($sum < 0) { // notas de crédito com valores negativos: aqui guardam-se positivos
            foreach ($lines as &$l) {
                $l['net'] = -$l['net'];
            }
            unset($l);
        }
        // base e IVA por taxa: do quadro de impostos do documento ou, na falta dele, das linhas
        $groups = [];
        foreach (is_array($d['taxes'] ?? null) ? $d['taxes'] : [] as $t) {
            if (is_array($t) && is_numeric($t['rate'] ?? null) && ($b = VendusClient::cents($t['base'] ?? null)) !== null) {
                $k = (int) round((float) $t['rate'] * 100);
                $groups[$k] ??= [0, 0];
                $groups[$k][0] += abs($b);
                $groups[$k][1] += abs(VendusClient::cents($t['amount'] ?? null) ?? 0);
            }
        }
        $rates = array_values(array_unique(array_column($lines, 'rate')));
        if (array_diff($rates, array_keys($groups)) || array_diff(array_keys(array_filter($groups, static fn($g) => $g[0] !== 0)), $rates)) {
            $groups = [];
            foreach ($lines as $l) {
                $groups[$l['rate']] ??= [0, 0];
                $groups[$l['rate']][0] += $l['net'];
            }
            foreach ($groups as $k => &$g) {
                $g[1] = (int) round($g[0] * $k / 10000);
            }
            unset($g);
        }
        $net ??= array_sum(array_column($groups, 0));
        $vat = $total - $net;
        // o que faltar para os totais do documento só pode ser arredondamento
        $big = array_keys($groups)[0];
        foreach ($groups as $k => $g) {
            $big = $g[0] > $groups[$big][0] ? $k : $big;
        }
        $slack = 100 * max(1, count($lines));
        $dNet = $net - array_sum(array_column($groups, 0));
        $dVat = $vat - array_sum(array_column($groups, 1));
        if (abs($dNet) > $slack || abs($dVat) > $slack) {
            throw new UserError('Os valores por taxa de IVA (' . Money::format(array_sum(array_column($groups, 0)) + array_sum(array_column($groups, 1))) . ') não batem com o total do documento (' . Money::format($total) . ').');
        }
        $groups[$big][0] += $dNet;
        $vatRates = array_filter(array_keys($groups), static fn($k) => $k > 0);
        if ($dVat !== 0 && !$vatRates) {
            throw new UserError('O documento tem IVA no total, mas nenhuma linha com IVA.');
        }
        if ($dVat !== 0) {
            $groups[$big > 0 ? $big : max($vatRates)][1] += $dVat;
        }

        $out = [];
        $discount = 0;
        $spread = false;
        foreach ($groups as $rate => [$base, $tax]) {
            $idx = array_keys(array_filter($lines, static fn($l) => $l['rate'] === $rate));
            if (!$idx) {
                continue;
            }
            $weights = array_map(static fn($i) => $lines[$i]['net'], $idx);
            $s = array_sum($weights);
            if ($base - $s > 100 * count($idx)) {
                throw new UserError('As linhas somam menos do que a base do documento (' . Money::format($s) . ' e ' . Money::format($base) . ').');
            }
            $spread = $spread || $s - $base > 100 * count($idx);
            $nets = self::share($base, $weights);
            $vats = self::share($tax, $nets);
            foreach ($idx as $n => $i) {
                $l = $lines[$i];
                [$code, $bp, $exemption] = self::vat($db, $rate, self::text($l['tax']['exemption'] ?? ''), self::text($l['tax']['exemption_law'] ?? ''), $date);
                $item = self::ref($db, 'artigo', self::text($l['src']['id'] ?? ''));
                $it = $item ? $db->one('SELECT id, code, unit, account FROM items WHERE id = ?', [$item]) : null;
                $service = strtoupper(self::text($l['src']['type_id'] ?? '')) === 'S';
                // preço e desconto só para mostrar: contam a base e o IVA da linha
                $qty = abs($l['qty']);
                $price = $l['unit'] ?? (int) round(abs($nets[$n]) * 1000 / $qty);
                $full = intdiv($qty * $price + 500, 1000);
                $off = $full - abs($nets[$n]);
                if ($off < 0 || $full === 0 || $nets[$n] < 0) {
                    $price = (int) round($nets[$n] * 1000 / $qty);
                    $off = 0;
                }
                $discount += $off;
                $text = self::text($l['src']['text'] ?? '');
                $out[$i] = [
                    'item_id' => $it ? (int) $it['id'] : null, 'code' => self::text($l['src']['reference'] ?? '') ?: ($it['code'] ?? null),
                    'description' => (self::text($l['src']['title'] ?? '') ?: 'Artigo do Vendus') . ($text !== '' ? ' — ' . $text : ''),
                    'qty_milli' => $qty, 'unit' => $it['unit'] ?? ($service ? 'E48' : 'EA'), 'price_cents' => $price,
                    'discount_bp' => $full > 0 ? (int) round($off * 10000 / $full) : 0, 'vat_code' => $code, 'vat_rate_bp' => $bp, 'exemption' => $exemption,
                    'account' => $it['account'] ?? ($service ? '721' : '711'), 'net_cents' => $nets[$n], 'vat_cents' => $vats[$n],
                ];
            }
        }
        if ($spread) {
            $warnings[] = 'O desconto global do documento foi repartido pelas linhas.';
        }
        ksort($out);
        return [array_values($out), $net, $vat, $discount];
    }

    /** Reparte $total na proporção dos pesos, em centavos inteiros e sem sobras (o acerto fica na maior parcela). @return list<int> */
    private static function share(int $total, array $weights): array
    {
        $s = array_sum($weights);
        if ($s === $total) {
            return array_values($weights);
        }
        $big = array_keys($weights, max($weights), true)[0];
        $out = array_map(static fn($w) => $s === 0 ? 0 : (int) round($total * ($w / $s)), $weights);
        $out[$big] += $total - array_sum($out);
        return array_values($out);
    }

    // ------------------------------------------------------------------ ligações entre documentos

    /** Documentos a que este se refere (related_docs). @return list<array{number: string, amount: ?int}> */
    private static function related(array $d): array
    {
        $out = [];
        foreach (is_array($d['related_docs'] ?? null) ? $d['related_docs'] : [] as $r) {
            if (is_array($r) && self::text($r['number'] ?? '') !== '') {
                $out[] = ['number' => self::text($r['number']), 'amount' => VendusClient::cents($r['amount'] ?? null)];
            }
        }
        return $out;
    }

    /**
     * Associa orçamentos e pró-formas às faturas (e entre si) pelos documentos relacionados. O Vendus dá a relação nos dois
     * sentidos, por isso liga-se o que já cá estiver e o resto fica para quando o outro documento entrar.
     */
    private static function linkQuotes(Db $db, int $id, string $type, ?int $party, array $d): void
    {
        foreach (array_column(self::related($d), 'number') as $n) {
            $o = $db->one("SELECT x.type, s.id, s.third_party FROM ext_docs x JOIN sales_docs s ON s.id = x.doc_id WHERE x.source = ? AND x.number = ? AND x.type IN ('OT','PF','FT','FR','FS')", [self::SRC, $n]);
            if (!$o || (int) $o['id'] === $id || (int) $o['third_party'] !== (int) $party
                || (!in_array($type, self::QUOTES, true) && !in_array($o['type'], self::QUOTES, true))) {
                continue;
            }
            $db->run('INSERT OR IGNORE INTO sales_doc_links(a_id, b_id) VALUES(?, ?)', [min($id, (int) $o['id']), max($id, (int) $o['id'])]);
        }
    }

    /** Fatura de origem de uma nota: a referida nas linhas ou nos documentos relacionados. */
    private static function origin(Db $db, array $d): ?int
    {
        $numbers = [];
        foreach (is_array($d['items'] ?? null) ? $d['items'] : [] as $it) {
            $ref = is_array($it) ? ($it['reference_document'] ?? '') : '';
            $numbers[] = self::text(is_array($ref) ? ($ref['document_number'] ?? '') : $ref);
        }
        foreach ([...$numbers, ...array_column(self::related($d), 'number')] as $n) {
            if ($n === '') {
                continue;
            }
            $o = $db->one("SELECT x.doc_id, x.state FROM ext_docs x WHERE x.source = ? AND x.number = ? AND x.type IN ('FT','FR','FS','ND')", [self::SRC, $n]);
            if ($o && $o['doc_id'] === null) {
                throw new UserError("A fatura {$n}, que esta nota corrige, ainda não foi importada.");
            }
            if ($o) {
                return (int) $o['doc_id'];
            }
        }
        return null;
    }

    /**
     * Faturas que o recibo paga: as linhas do recibo trazem a fatura (reference_document) e o valor pago. Sem elas usam-se os
     * documentos relacionados. Se a soma não der o valor do recibo, paga-se por ordem de data, com aviso.
     */
    private static function settlements(Db $db, array $d, int $total, ?int $party, array $x, array &$warnings): array
    {
        $found = [];
        $missing = [];
        $paid = [];
        foreach (is_array($d['items'] ?? null) ? $d['items'] : [] as $it) {
            $n = is_array($it) ? self::text($it['reference_document'] ?? '') : '';
            if ($n !== '') {
                $paid[$n] = ['number' => $n, 'amount' => ($paid[$n]['amount'] ?? 0) + (VendusClient::cents(self::first($it['amounts'] ?? null)['gross_total'] ?? null) ?? 0)];
            }
        }
        foreach ($paid ?: self::related($d) as $r) {
            $o = $db->one("SELECT x.doc_id, x.type, x.date, s.third_party, s.status FROM ext_docs x LEFT JOIN sales_docs s ON s.id = x.doc_id WHERE x.source = ? AND x.number = ?", [self::SRC, $r['number']]);
            if (!$o) {
                $missing[] = $r['number'];
            } elseif (in_array($o['type'], ['FT', 'ND'], true)) {
                if ($o['doc_id'] === null) {
                    throw new UserError("A fatura {$r['number']}, que este recibo paga, ainda não foi importada.");
                }
                $found[(int) $o['doc_id']] = ['amount' => abs($r['amount'] ?? 0), 'date' => $o['date'], 'open' => max(0, Sales::openAmount($db, (int) $o['doc_id']))];
            }
        }
        if ($missing) {
            $warnings[] = 'O recibo paga documentos que não estão importados (' . implode(', ', $missing) . '): essa parte entra na conta do cliente, sem fatura.';
        }
        if (!$found) {
            if (!$missing) {
                $warnings[] = 'O Vendus não disse que faturas este recibo paga: entrou na conta do cliente, sem fatura.';
            }
            return [];
        }
        $exact = !$missing && array_sum(array_column($found, 'amount')) === $total
            && !array_filter($found, static fn($f) => $f['amount'] > $f['open'] || $f['amount'] === 0);
        if (!$exact) {
            uasort($found, static fn($a, $b) => $a['date'] <=> $b['date']);
            $left = $total;
            foreach ($found as &$f) {
                $f['amount'] = min($left, $f['open']);
                $left -= $f['amount'];
            }
            unset($f);
            if (count($found) > 1 && $left >= 0 && array_sum(array_column($found, 'open')) !== $total) {
                $warnings[] = 'O valor pago em cada fatura foi estimado, da mais antiga para a mais recente.';
            }
            if ($left > 0 && !$missing) {
                $warnings[] = 'O recibo é maior do que a dívida das faturas que refere (sobram ' . Money::format($left) . ').';
            }
        }
        $out = [];
        foreach ($found as $id => $f) {
            if ($f['amount'] > 0) {
                $out[] = ['invoice_id' => $id, 'amount_cents' => $f['amount']];
            }
        }
        return $out;
    }

    // ================================================================== comparação

    /** Compara o que o Vendus indicou com o que ficou nos documentos e na contabilidade daqui (sem ligar ao Vendus). */
    public static function compare(Db $db, string $from, string $to): array
    {
        self::period($db, $from, $to);
        $zero = ['v_n' => 0, 'v_net' => 0, 'v_vat' => 0, 'v_total' => 0, 'n' => 0, 'net' => 0, 'vat' => 0, 'total' => 0, 'l_net' => 0, 'l_vat' => 0, 'v_rec' => 0, 'rec' => 0];
        /** @var array<int, array<string, mixed>> $months */
        $months = [];
        for ($m = (int) substr($from, 5, 2); $m <= (int) substr($to, 5, 2); $m++) {
            $months[$m] = ['month' => $m] + $zero;
        }
        $p = [self::SRC, $from, $to];
        $sales = "'FT','FR','FS','ND','NC'";
        foreach ($db->all("SELECT CAST(substr(date,6,2) AS INTEGER) AS m, type = 'RG' AS rec, COUNT(*) AS n, SUM(CASE WHEN type = 'NC' THEN -1 ELSE 1 END * gross_cents) AS t,
                SUM(CASE WHEN type = 'NC' THEN -1 ELSE 1 END * COALESCE(net_cents, gross_cents)) AS b
            FROM ext_docs WHERE source = ? AND date BETWEEN ? AND ? AND cancelled = 0 AND type IN ($sales,'RG') GROUP BY 1, 2", $p) as $r) {
            $x = &$months[(int) $r['m']];
            if ((int) $r['rec']) {
                $x['v_rec'] = (int) $r['t'];
            } else {
                [$x['v_n'], $x['v_total'], $x['v_net'], $x['v_vat']] = [(int) $r['n'], (int) $r['t'], (int) $r['b'], (int) $r['t'] - (int) $r['b']];
            }
            unset($x);
        }
        $mine = "d.id IN (SELECT doc_id FROM ext_docs WHERE source = ? AND doc_id IS NOT NULL) AND d.date BETWEEN ? AND ? AND d.status = 'emitido' AND d.type NOT IN ('OR','PF')";
        foreach ($db->all("SELECT CAST(substr(d.date,6,2) AS INTEGER) AS m, d.type = 'RC' AS rec, COUNT(*) AS n, SUM(CASE WHEN d.type = 'NC' THEN -d.total_cents ELSE d.total_cents END) AS t,
                SUM(CASE WHEN d.type = 'NC' THEN -d.net_cents ELSE d.net_cents END) AS b, SUM(CASE WHEN d.type = 'NC' THEN -d.vat_cents ELSE d.vat_cents END) AS v
            FROM sales_docs d WHERE $mine GROUP BY 1, 2", $p) as $r) {
            $x = &$months[(int) $r['m']];
            if ((int) $r['rec']) {
                $x['rec'] = (int) $r['t'];
            } else {
                [$x['n'], $x['total'], $x['net'], $x['vat']] = [(int) $r['n'], (int) $r['t'], (int) $r['b'], (int) $r['v']];
            }
            unset($x);
        }
        // contabilidade: rendimentos (classe 7) e IVA liquidado de todos os lançamentos do período, também os que não vieram do Vendus
        foreach ($db->all("SELECT m.month AS m, SUM(CASE WHEN m.account LIKE '7%' THEN m.credit_cents - m.debit_cents ELSE 0 END) AS b,
                SUM(CASE WHEN m.account LIKE '2433%' THEN m.credit_cents - m.debit_cents ELSE 0 END) AS v
            FROM v_movements m WHERE m.date BETWEEN ? AND ? AND m.journal_kind = 'normal' AND (m.account LIKE '7%' OR m.account LIKE '2433%') GROUP BY 1", [$from, $to]) as $r) {
            $months[(int) $r['m']]['l_net'] = (int) $r['b'];
            $months[(int) $r['m']]['l_vat'] = (int) $r['v'];
        }
        $tot = $zero;
        $ok = true;
        foreach ($months as &$r) {
            $r['ok'] = $r['v_n'] === $r['n'] && $r['v_net'] === $r['net'] && $r['v_vat'] === $r['vat'] && $r['v_total'] === $r['total'] && $r['v_rec'] === $r['rec']
                && $r['l_net'] === $r['net'] && $r['l_vat'] === $r['vat'];
            $ok = $ok && $r['ok'];
            foreach ($zero as $k => $_) {
                $tot[$k] += $r[$k];
            }
        }
        unset($r);
        // por receber, fatura a fatura (valor atual nos dois programas)
        $debt = ['v' => 0, 'own' => 0, 'unknown' => 0, 'diffs' => []];
        foreach ($db->all("SELECT x.number, x.date, x.unpaid_cents, x.doc_id, d.customer_name FROM ext_docs x JOIN sales_docs d ON d.id = x.doc_id
            WHERE x.source = ? AND x.date BETWEEN ? AND ? AND x.cancelled = 0 AND x.type IN ('FT','ND') AND d.status = 'emitido' ORDER BY x.date, x.number", $p) as $r) {
            $own = Sales::openAmount($db, (int) $r['doc_id']);
            if ($r['unpaid_cents'] === null) {
                $debt['unknown']++;
                continue;
            }
            $debt['v'] += (int) $r['unpaid_cents'];
            $debt['own'] += $own;
            if ($own !== (int) $r['unpaid_cents']) {
                $debt['diffs'][] = ['doc_id' => (int) $r['doc_id'], 'number' => $r['number'], 'date' => $r['date'], 'customer' => $r['customer_name'], 'v' => (int) $r['unpaid_cents'], 'own' => $own];
            }
        }
        $debt['more'] = max(0, count($debt['diffs']) - 200);
        $debt['diffs'] = array_slice($debt['diffs'], 0, 200);
        $by = static fn(string $where) => $db->all("SELECT x.number, x.date, x.type, x.gross_cents, x.doc_id, x.state, x.message FROM ext_docs x WHERE x.source = ? AND x.date BETWEEN ? AND ? AND $where ORDER BY x.date, x.number LIMIT 500", $p);
        $missing = $by("x.state IN ('pendente','erro')");
        $missingSales = array_filter($missing, static fn($r) => !in_array($r['type'], self::QUOTES, true));
        return ['from' => $from, 'to' => $to, 'rows' => array_values($months), 'totals' => $tot, 'debt' => $debt, 'missing' => $missing,
            'warnings' => $by("x.state = 'importado' AND x.message IS NOT NULL"),
            'ignored' => self::counts($db->all("SELECT type, COUNT(*) AS n FROM ext_docs WHERE source = ? AND date BETWEEN ? AND ? AND state = 'ignorado' GROUP BY type ORDER BY type", $p)),
            'quotes' => self::counts($db->all("SELECT type, COUNT(*) AS n FROM ext_docs WHERE source = ? AND date BETWEEN ? AND ? AND state = 'importado' AND type IN ('OT','PF') GROUP BY type ORDER BY type", $p)),
            'diffs' => $db->all("SELECT x.number, x.date, x.gross_cents, x.net_cents, d.id AS doc_id, d.total_cents, d.net_cents AS own_net FROM ext_docs x JOIN sales_docs d ON d.id = x.doc_id
                WHERE x.source = ? AND x.date BETWEEN ? AND ? AND ((x.cancelled = 1) <> (d.status = 'anulado') OR (x.cancelled = 0 AND (d.total_cents <> x.gross_cents
                    OR (d.type <> 'RC' AND x.net_cents IS NOT NULL AND d.net_cents <> x.net_cents)))) ORDER BY x.date LIMIT 200", $p),
            'read' => (int) $db->value('SELECT COUNT(*) FROM ext_docs WHERE source = ? AND date BETWEEN ? AND ?', $p),
            'read_at' => $db->value('SELECT MAX(seen_at) FROM ext_docs WHERE source = ? AND date BETWEEN ? AND ?', $p),
            'sales_ok' => $ok && !$missingSales, 'debt_ok' => !$debt['diffs'] && !$debt['unknown']] + self::situation($db);
    }

    // ------------------------------------------------------------------ utilidades

    /** Texto simples de um valor da API (nunca listas nem objetos). */
    private static function text(mixed $v): string
    {
        return is_scalar($v) ? trim(html_entity_decode((string) $v, ENT_QUOTES | ENT_HTML5, 'UTF-8')) : '';
    }

    /** Alguns campos vêm como objeto ou como lista com um só objeto. */
    private static function first(mixed $v): array
    {
        return is_array($v) ? (isset($v[0]) && is_array($v[0]) ? $v[0] : $v) : [];
    }
}
