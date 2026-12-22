<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Vendas: artigos e documentos comerciais (orçamentos, pró-formas, guias, faturas, faturas-recibo, notas de débito e
 * de crédito, recibos). Numeração automática sem saltos por tipo e série, cadeia de hash por série, e lançamento
 * contabilístico automático dos documentos com efeito nas contas.
 *
 * Os documentos fiscais ficam na fila da e-Fatura (efatura_status = 'pendente'); a comunicação faz-se em Efatura.
 */
final class Sales
{
    /**
     * name: nome; short: nome curto; party: exige cliente; accounting: gera lançamento; sign: +1 venda, -1 crédito;
     * efatura: tipo de documento eletrónico na e-Fatura (comunicação pendente); due: dias até ao vencimento/validade.
     */
    public const TYPES = [
        'OR' => ['name' => 'Orçamento', 'plural' => 'Orçamentos', 'party' => true, 'accounting' => false, 'sign' => 0, 'efatura' => null, 'due' => 30, 'due_label' => 'Válido até'],
        'PF' => ['name' => 'Fatura pró-forma', 'plural' => 'Faturas pró-forma', 'party' => true, 'accounting' => false, 'sign' => 0, 'efatura' => null, 'due' => 15, 'due_label' => 'Válida até'],
        'GE' => ['name' => 'Guia de entrega', 'plural' => 'Guias de entrega', 'party' => true, 'accounting' => false, 'sign' => 0, 'efatura' => 'DTE', 'due' => 0, 'due_label' => ''],
        'GT' => ['name' => 'Guia de transporte', 'plural' => 'Guias de transporte', 'party' => true, 'accounting' => false, 'sign' => 0, 'efatura' => 'DTE', 'due' => 0, 'due_label' => ''],
        'FT' => ['name' => 'Fatura', 'plural' => 'Faturas', 'party' => true, 'accounting' => true, 'sign' => 1, 'efatura' => 'FTE', 'due' => 30, 'due_label' => 'Vencimento'],
        'FR' => ['name' => 'Fatura-recibo', 'plural' => 'Faturas-recibo', 'party' => false, 'accounting' => true, 'sign' => 1, 'efatura' => 'FRE', 'due' => 0, 'due_label' => ''],
        'TV' => ['name' => 'Talão de venda', 'plural' => 'Talões de venda', 'party' => false, 'accounting' => true, 'sign' => 1, 'efatura' => 'TVE', 'due' => 0, 'due_label' => ''],
        'ND' => ['name' => 'Nota de débito', 'plural' => 'Notas de débito', 'party' => true, 'accounting' => true, 'sign' => 1, 'efatura' => 'NDE', 'due' => 30, 'due_label' => 'Vencimento'],
        'NC' => ['name' => 'Nota de crédito', 'plural' => 'Notas de crédito', 'party' => true, 'accounting' => true, 'sign' => -1, 'efatura' => 'NCE', 'due' => 0, 'due_label' => ''],
        'RC' => ['name' => 'Recibo', 'plural' => 'Recibos', 'party' => true, 'accounting' => true, 'sign' => 0, 'efatura' => 'RCE', 'due' => 0, 'due_label' => ''],
        // v0.9: documento interno (não fiscal) que devolve ao cliente um saldo a seu favor (ex.: nota de crédito sobre fatura já paga)
        'DC' => ['name' => 'Devolução a cliente', 'plural' => 'Devoluções a clientes', 'party' => true, 'accounting' => true, 'sign' => 0, 'efatura' => null, 'due' => 0, 'due_label' => ''],
    ];

    /** Para que tipos se pode converter cada documento. */
    public const CONVERT = [
        'OR' => ['FT', 'FR', 'TV', 'PF', 'GE'],
        'PF' => ['FT', 'FR', 'TV', 'GE'],
        'GE' => ['FT', 'FR', 'TV'],
        'GT' => ['FT', 'FR', 'TV'],
        'FT' => ['GE', 'GT', 'ND'],
        'FR' => ['ND'],
        'TV' => ['ND'],
    ];

    public const PAYMENT_METHODS = ['NU' => 'Numerário', 'TB' => 'Transferência bancária', 'CC' => 'Cartão', 'CH' => 'Cheque', 'OU' => 'Outro'];

    /** Tipos cujo pagamento é no ato (meio de pagamento obrigatório; lançamento a débito de caixa/banco). */
    public const PAID_ON_ISSUE = ['FR', 'TV'];

    /** Tipos que partilham um contador: a e-Fatura numera as guias (DTE) numa só sequência por ano. */
    public const SHARED_COUNTER = ['GT' => 'GE'];

    /** Talão de venda: a partir deste total (centavos) o adquirente tem de ser identificado. */
    public const TV_ID_LIMIT = 2000000;

    /** Códigos de motivo de isenção (lista oficial da DNRE). @return array<string,string> código => menção */
    public static function exemptions(): array
    {
        return array_map(static fn($e) => $e[1], Efatura::codes()['exemptions']);
    }

    /** Normaliza o motivo de isenção para o código oficial; lança erro se não for reconhecido. */
    private static function exemptionOrFail(string $value, string $where = ''): string
    {
        $code = Efatura::exemptionCode($value);
        if ($code === null) {
            throw new UserError('Escolha o motivo de isenção da lista oficial da e-Fatura' . ($where !== '' ? " ({$where})" : '') . '.');
        }
        return $code;
    }

    /** Normaliza a unidade para o código oficial (UN/ECE); lança erro se não for reconhecida. */
    private static function unitOrFail(string $value, string $default): string
    {
        $code = Efatura::unitCode($value !== '' ? $value : $default);
        if ($code === '') {
            throw new UserError("A unidade \"{$value}\" não está na lista oficial de unidades de medida. Escolha uma da lista (ex.: EA unidade, KGM quilograma, HUR hora).");
        }
        return $code;
    }

    // ================================================================== famílias de artigos

    public static function families(Db $db): array
    {
        return $db->all('SELECT f.*, (SELECT COUNT(*) FROM items i WHERE i.family_id = f.id) AS items FROM item_families f ORDER BY f.name');
    }

    public static function saveFamily(Db $db, array $d): array
    {
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new UserError('Indique o nome do tipo de artigo.');
        }
        $id = !empty($d['id']) ? (int) $d['id'] : null;
        if ($db->value('SELECT 1 FROM item_families WHERE name = ? COLLATE NOCASE AND id IS NOT ?', [$name, $id])) {
            throw new UserError("Já existe o tipo de artigo {$name}.");
        }
        $kind = ($d['kind'] ?? 'P') === 'S' ? 'S' : 'P';
        $vat = (string) ($d['vat_code'] ?? '');
        $exemption = trim((string) ($d['exemption'] ?? ''));
        if ($vat !== '') {
            $v = self::saleVat($db, $vat);
            if ((int) $v['rate_bp'] === 0) {
                if ($exemption === '') {
                    throw new UserError('Indique o motivo de isenção do IVA.');
                }
                $exemption = self::exemptionOrFail($exemption);
            }
        }
        $account = preg_replace('/\D/', '', (string) ($d['account'] ?? '')) ?: null;
        if ($account) {
            self::requireRevenueAccount($db, $account);
        }
        $row = ['name' => $name, 'kind' => $kind, 'vat_code' => $vat ?: null, 'exemption' => $vat !== '' && $exemption !== '' ? $exemption : null, 'account' => $account,
            'active' => isset($d['active']) && in_array($d['active'], [false, 0, '0', 'false'], true) ? 0 : 1];
        if ($id) {
            $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
            $db->run("UPDATE item_families SET $sets WHERE id = ?", [...array_values($row), $id]);
        } else {
            $id = $db->insert('item_families', $row);
        }
        return $db->one('SELECT * FROM item_families WHERE id = ?', [$id]);
    }

    /** Apaga uma família; os artigos dessa família ficam sem família. */
    public static function deleteFamily(Db $db, int $id): void
    {
        $db->transaction(static function () use ($db, $id) {
            $db->run('UPDATE items SET family_id = NULL WHERE family_id = ?', [$id]);
            $db->run('DELETE FROM item_families WHERE id = ?', [$id]);
        });
    }

    // ================================================================== artigos

    public static function items(Db $db, array $f = []): array
    {
        $where = ['1=1'];
        $p = [];
        if (($f['q'] ?? '') !== '') {
            $where[] = '(i.code LIKE ? OR i.name LIKE ? OR i.barcode = ?)';
            $q = '%' . $f['q'] . '%';
            array_push($p, $q, $q, $f['q']);
        }
        if (($f['kind'] ?? '') !== '') {
            $where[] = 'i.kind = ?';
            $p[] = $f['kind'];
        }
        if (($f['family'] ?? '') !== '') {
            $where[] = $f['family'] === 'none' ? 'i.family_id IS NULL' : 'i.family_id = ?';
            if ($f['family'] !== 'none') {
                $p[] = (int) $f['family'];
            }
        }
        if (($f['active'] ?? '1') !== 'all') {
            $where[] = 'i.active = ?';
            $p[] = ($f['active'] ?? '1') === '0' ? 0 : 1;
        }
        return $db->all(
            'SELECT i.*, v.rate_bp, v.name AS vat_name, fam.name AS family_name,
                    (SELECT COUNT(*) FROM sales_doc_lines l WHERE l.item_id = i.id) AS uses
             FROM items i LEFT JOIN vat_codes v ON v.code = i.vat_code LEFT JOIN item_families fam ON fam.id = i.family_id
             WHERE ' . implode(' AND ', $where) . ' ORDER BY i.name',
            $p
        );
    }

    public static function saveItem(Db $db, array $d): array
    {
        $code = strtoupper(trim((string) ($d['code'] ?? '')));
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new UserError('Indique a descrição do artigo.');
        }
        $family = !empty($d['family_id']) ? $db->one('SELECT * FROM item_families WHERE id = ?', [(int) $d['family_id']]) : null;
        if (!empty($d['family_id']) && !$family) {
            throw new UserError('Tipo de artigo não encontrado.');
        }
        // a família sugere tipo, IVA e conta quando o artigo não os indica
        $kind = in_array($d['kind'] ?? '', ['P', 'S'], true) ? $d['kind'] : ($family['kind'] ?? 'P');
        if (($d['vat_code'] ?? '') === '' && !empty($family['vat_code'])) {
            $d['vat_code'] = $family['vat_code'];
            $d['exemption'] = ($d['exemption'] ?? '') !== '' ? $d['exemption'] : $family['exemption'];
        }
        if (($d['account'] ?? '') === '' && !empty($family['account'])) {
            $d['account'] = $family['account'];
        }
        $id = !empty($d['id']) ? (int) $d['id'] : null;
        if ($code === '') {
            // código automático: P0001 / S0001
            $n = (int) $db->value("SELECT COUNT(*) FROM items WHERE code LIKE ?", [$kind . '%']) + 1;
            do {
                $code = $kind . str_pad((string) $n++, 4, '0', STR_PAD_LEFT);
            } while ($db->value('SELECT 1 FROM items WHERE code = ?', [$code]));
        }
        if (strlen($code) > 30) {
            throw new UserError('O código do artigo tem no máximo 30 caracteres.');
        }
        if ($db->value('SELECT 1 FROM items WHERE code = ? AND id IS NOT ?', [$code, $id])) {
            throw new UserError("Já existe um artigo com o código {$code}.");
        }
        $price = isset($d['price_cents']) ? (int) $d['price_cents'] : Money::toCents((string) ($d['price'] ?? '0'));
        if ($price < 0) {
            throw new UserError('O preço não pode ser negativo.');
        }
        $vat = (string) (($d['vat_code'] ?? '') ?: Regime::defaultSaleCode($db, date('Y-m-d'))); // v0.17: REMPE propõe TEU
        $vatRow = self::saleVat($db, $vat);
        $exemption = trim((string) ($d['exemption'] ?? ''));
        if ($vat === Regime::TEU_CODE && $exemption === '') {
            $exemption = Regime::TEU_EXEMPTION;
        }
        if ((int) $vatRow['rate_bp'] === 0) {
            if ($exemption === '') {
                throw new UserError('Indique o motivo de isenção do IVA.');
            }
            $exemption = self::exemptionOrFail($exemption);
        }
        $account = preg_replace('/\D/', '', (string) ($d['account'] ?? '')) ?: ($kind === 'S' ? '721' : '711');
        self::requireRevenueAccount($db, $account);
        $row = [
            'code' => $code, 'name' => $name, 'kind' => $kind,
            'unit' => self::unitOrFail(trim((string) ($d['unit'] ?? '')), $kind === 'S' ? 'E48' : 'EA'),
            'price_cents' => $price, 'vat_code' => $vat, 'exemption' => (int) $vatRow['rate_bp'] === 0 ? $exemption : null,
            'account' => $account, 'barcode' => trim((string) ($d['barcode'] ?? '')) ?: null, 'family_id' => $family ? (int) $family['id'] : null,
            'active' => isset($d['active']) && in_array($d['active'], [false, 0, '0', 'false'], true) ? 0 : 1,
        ];
        if ($id) {
            $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
            $db->run("UPDATE items SET $sets WHERE id = ?", [...array_values($row), $id]);
        } else {
            $id = $db->insert('items', $row);
        }
        $db->audit('artigo.guardado', ['id' => $id, 'code' => $code]);
        return $db->one('SELECT * FROM items WHERE id = ?', [$id]);
    }

    /** Apaga um artigo nunca usado; se já foi usado, fica apenas inativo. */
    public static function deleteItem(Db $db, int $id): string
    {
        if ($db->value('SELECT 1 FROM sales_doc_lines WHERE item_id = ?', [$id])) {
            $db->run('UPDATE items SET active = 0 WHERE id = ?', [$id]);
            return 'inativo';
        }
        $db->run('DELETE FROM items WHERE id = ?', [$id]);
        return 'apagado';
    }

    private static function saleVat(Db $db, string $code): array
    {
        $v = $db->one('SELECT * FROM vat_codes WHERE code = ?', [$code]);
        if (!$v || !in_array($v['kind'], ['liquidado', 'isento'], true)) {
            throw new UserError('Escolha uma taxa de IVA de vendas (liquidado ou isento).');
        }
        if (!(int) $v['active']) {
            throw new UserError("O código de IVA {$code} está desativado.");
        }
        return $v;
    }

    private static function requireRevenueAccount(Db $db, string $account): void
    {
        if (!$db->value('SELECT 1 FROM accounts WHERE code = ?', [$account])) {
            throw new UserError("A conta {$account} não existe no plano de contas.");
        }
        if (!Ledger::isMovementAccount($db, $account)) {
            throw new UserError("A conta {$account} tem subcontas. Escolha uma conta de movimento (por exemplo 711 ou 721).");
        }
        if ($account[0] !== '7') {
            throw new UserError("A conta {$account} não é de rendimentos. As vendas lançam-se em contas da classe 7 (ex.: 711 mercadorias, 721 serviços, 791 juros).");
        }
    }

    // ================================================================== documentos

    public static function typeInfo(string $type): array
    {
        if (!isset(self::TYPES[$type])) {
            throw new UserError('Tipo de documento desconhecido.');
        }
        return self::TYPES[$type];
    }

    /** Lista com filtros. f: type (um tipo ou "faturas"), status, pay (aberto|pago|vencido), party, q, from, to, limit, offset. */
    public static function list(Db $db, array $f = []): array
    {
        $where = ['1=1'];
        $p = [];
        $type = (string) ($f['type'] ?? '');
        if ($type === 'faturas') {
            $where[] = "d.type IN ('FT','FR','TV','ND','NC')";
        } elseif ($type === 'creditaveis') {
            // documentos a que se pode emitir nota de crédito
            $where[] = "d.type IN ('FT','FR','TV','ND')";
        } elseif ($type !== '') {
            self::typeInfo($type);
            $where[] = 'd.type = ?';
            $p[] = $type;
        }
        if (($f['status'] ?? '') !== '') {
            $where[] = 'd.status = ?';
            $p[] = $f['status'];
        }
        if (!empty($f['party'])) {
            $where[] = 'd.third_party = ?';
            $p[] = (int) $f['party'];
        }
        if (($f['from'] ?? '') !== '') {
            $where[] = 'd.date >= ?';
            $p[] = $f['from'];
        }
        if (($f['to'] ?? '') !== '') {
            $where[] = 'd.date <= ?';
            $p[] = $f['to'];
        }
        if (($f['q'] ?? '') !== '') {
            $where[] = '(d.doc_no LIKE ? OR COALESCE(t.name, d.customer_name) LIKE ? OR COALESCE(t.nif, d.customer_nif) LIKE ? OR d.reference LIKE ?)';
            $q = '%' . $f['q'] . '%';
            array_push($p, $q, $q, $q, $q);
        }
        $open = self::openSql();
        $pay = (string) ($f['pay'] ?? '');
        if ($pay !== '') {
            $where[] = "d.type IN ('FT','ND') AND d.status = 'emitido'";
            $where[] = match ($pay) {
                'aberto' => "($open) > 0",
                'vencido' => "($open) > 0 AND d.due_date < date('now','localtime')",
                'pago' => "($open) <= 0",
                default => '1=1',
            };
        }
        $base = 'FROM sales_docs d LEFT JOIN third_parties t ON t.id = d.third_party WHERE ' . implode(' AND ', $where);
        $limit = max(0, (int) ($f['limit'] ?? 100));
        $offset = max(0, (int) ($f['offset'] ?? 0));
        $sums = $db->one(
            "SELECT COUNT(*) AS n,
                    COALESCE(SUM(CASE WHEN d.status = 'emitido' AND d.type IN ('FT','FR','TV','ND') THEN d.total_cents
                                      WHEN d.status = 'emitido' AND d.type = 'NC' THEN -d.total_cents ELSE 0 END), 0) AS invoiced,
                    COALESCE(SUM(CASE WHEN d.status = 'emitido' AND d.type IN ('FT','ND') THEN ($open) ELSE 0 END), 0) AS open
             $base",
            $p
        );
        $rows = $db->all(
            "SELECT d.id, d.type, d.doc_no, d.status, d.date, d.due_date, d.total_cents, d.vat_cents, d.net_cents, d.reference,
                    d.efatura_status, d.origin_id, d.third_party,
                    COALESCE(t.name, d.customer_name) AS customer, COALESCE(t.nif, d.customer_nif) AS nif,
                    CASE WHEN d.type IN ('FT','ND') AND d.status = 'emitido' THEN ($open) END AS open_cents,
                    (SELECT GROUP_CONCAT(x.doc_no, ', ') FROM sales_docs x WHERE x.origin_id = d.id AND x.status <> 'anulado' AND x.doc_no IS NOT NULL) AS derived
             $base ORDER BY d.date DESC, d.id DESC" . ($limit ? " LIMIT $limit OFFSET $offset" : ''),
            $p
        );
        return ['rows' => $rows, 'total' => (int) $sums['n'], 'invoiced' => (int) $sums['invoiced'], 'open' => (int) $sums['open'], 'limit' => $limit, 'offset' => $offset];
    }

    /** SQL (correlacionado com d) do valor em dívida de uma fatura / nota de débito. */
    private static function openSql(): string
    {
        return "d.total_cents
            - COALESCE((SELECT SUM(CASE WHEN r.type = 'DC' THEN -s.amount_cents ELSE s.amount_cents END) FROM sales_settlements s JOIN sales_docs r ON r.id = s.receipt_id
                        WHERE s.invoice_id = d.id AND r.status = 'emitido'), 0)
            - COALESCE((SELECT SUM(n.total_cents) FROM sales_docs n WHERE n.origin_id = d.id AND n.type = 'NC' AND n.status = 'emitido'), 0)";
    }

    public static function openAmount(Db $db, int $id): int
    {
        return (int) $db->value('SELECT ' . self::openSql() . ' FROM sales_docs d WHERE d.id = ?', [$id]);
    }

    public static function get(Db $db, int $id): array
    {
        $d = $db->one('SELECT d.*, t.name AS party_name, t.nif AS party_nif, t.address AS party_address, t.city AS party_city, t.email AS party_email
                       FROM sales_docs d LEFT JOIN third_parties t ON t.id = d.third_party WHERE d.id = ?', [$id]);
        if (!$d) {
            throw new UserError('Documento não encontrado.');
        }
        $d['type_name'] = self::TYPES[$d['type']]['name'];
        $d['lines'] = $db->all('SELECT * FROM sales_doc_lines WHERE doc_id = ? ORDER BY line_no', [$id]);
        $d['settlements'] = $db->all(
            "SELECT s.invoice_id, s.amount_cents, i.doc_no, i.date, i.total_cents FROM sales_settlements s JOIN sales_docs i ON i.id = s.invoice_id WHERE s.receipt_id = ?",
            [$id]
        );
        $d['origin'] = $d['origin_id'] ? $db->one('SELECT id, type, doc_no, date, status FROM sales_docs WHERE id = ?', [$d['origin_id']]) : null;
        $d['derived'] = $db->all('SELECT id, type, doc_no, date, status, total_cents FROM sales_docs WHERE origin_id = ? ORDER BY id', [$id]);
        $d['links'] = $db->all('SELECT d.id, d.type, d.doc_no, d.date, d.status, d.total_cents FROM sales_doc_links l
            JOIN sales_docs d ON d.id = CASE WHEN l.a_id = ? THEN l.b_id ELSE l.a_id END WHERE l.a_id = ? OR l.b_id = ? ORDER BY d.date, d.id', [$id, $id, $id]);
        $d['receipts'] = $db->all(
            "SELECT r.id, r.doc_no, r.date, r.status, s.amount_cents FROM sales_settlements s JOIN sales_docs r ON r.id = s.receipt_id WHERE s.invoice_id = ? ORDER BY r.date",
            [$id]
        );
        $d['open_cents'] = in_array($d['type'], ['FT', 'ND'], true) && $d['status'] === 'emitido' ? self::openAmount($db, $id) : null;
        $d['vat_summary'] = $db->all(
            "SELECT vat_code, vat_rate_bp, exemption, SUM(CASE WHEN line_type = 'D' THEN -net_cents ELSE net_cents END) AS base,
                    SUM(CASE WHEN line_type = 'D' THEN -vat_cents ELSE vat_cents END) AS vat FROM sales_doc_lines WHERE doc_id = ? GROUP BY vat_code, vat_rate_bp, exemption ORDER BY vat_rate_bp DESC",
            [$id]
        );
        $d['entry'] = $d['entry_id'] ? $db->one('SELECT id, journal, number FROM entries WHERE id = ?', [$d['entry_id']]) : null;
        $d['can_convert'] = $d['status'] === 'emitido' ? (self::CONVERT[$d['type']] ?? []) : [];
        $d['advance_info'] = (int) $d['is_advance'] ? self::advanceRemaining($db, $id) : null;
        $d['external'] = $db->one('SELECT source, ext_id, number, message FROM ext_docs WHERE doc_id = ?', [$id]); // importado de outro programa
        $d['cancel_block'] = self::cancelBlock($db, $d);
        $d['credit_info'] = $d['type'] === 'NC' && $d['origin_id'] ? self::creditInfo($db, (int) $d['origin_id'], (int) $d['id']) : null;
        return $d;
    }

    /** Cálculo de uma linha: devolve [net, desconto, iva]. */
    public static function lineAmounts(int $qtyMilli, int $price, int $discountBp, int $rateBp): array
    {
        if (abs((float) $qtyMilli * $price) >= 9.0e17) {
            throw new UserError('O valor da linha é demasiado grande. Confirme a quantidade e o preço.');
        }
        $gross = intdiv($qtyMilli * $price + 500, 1000);
        $discount = intdiv($gross * $discountBp + 5000, 10000);
        $net = $gross - $discount;
        $vat = intdiv($net * $rateBp + 5000, 10000);
        return [$net, $discount, $vat];
    }

    /**
     * Cria ou altera um rascunho. d: id?, type, date, due_date?, third_party?, customer_name?, customer_nif?, reference?, notes?,
     * origin_id?, payment_method?, delivery_place?, lines: [{item_id?, code?, description, qty, price|price_cents, discount, vat_code, exemption?, account?}],
     * settlements (recibos): [{invoice_id, amount|amount_cents}]. Com issue = true emite logo.
     */
    public static function save(Db $db, array $d): array
    {
        return $db->transaction(static function () use ($db, $d) {
            $id = !empty($d['id']) ? (int) $d['id'] : null;
            if ($id) {
                $cur = $db->one('SELECT type, status, third_party, origin_id FROM sales_docs WHERE id = ?', [$id]);
                if (!$cur) {
                    throw new UserError('Documento não encontrado.');
                }
                if ($cur['status'] !== 'rascunho') {
                    throw new UserError('Um documento emitido não pode ser alterado. Para corrigir uma fatura, emita uma nota de crédito.');
                }
                $type = $cur['type'];
            } else {
                $type = (string) ($d['type'] ?? '');
            }
            $info = self::typeInfo($type);
            $date = (string) ($d['date'] ?? '');
            if (!self::validDate($date)) {
                throw new UserError('Data inválida.');
            }
            $due = (string) ($d['due_date'] ?? '');
            if ($due !== '' && !self::validDate($due)) {
                throw new UserError('Data de vencimento inválida.');
            }
            if ($due !== '' && $due < $date) {
                throw new UserError('A data de vencimento/validade não pode ser anterior à data do documento.');
            }
            if ($due === '' && $info['due'] > 0) {
                $due = date('Y-m-d', strtotime($date . ' +' . $info['due'] . ' days'));
            }
            $party = !empty($d['third_party']) ? (int) $d['third_party'] : null;
            if ($id && !array_key_exists('third_party', $d)) {
                $party = $cur['third_party'] ? (int) $cur['third_party'] : null;
            }
            if ($id && !array_key_exists('origin_id', $d)) {
                $d['origin_id'] = $cur['origin_id'];
            }
            if (in_array($type, ['NC', 'ND'], true) && !$party && !empty($d['origin_id'])) { // v0.23.1: a nota de débito também fica com o cliente da fatura
                $party = ((int) $db->value('SELECT third_party FROM sales_docs WHERE id = ?', [(int) $d['origin_id']])) ?: null;
            }
            if ($party && !$db->value('SELECT 1 FROM third_parties WHERE id = ?', [$party])) {
                throw new UserError('Cliente não encontrado.');
            }
            if ($info['party'] && !$party && !($type === 'NC' && !empty($d['origin_id']))) {
                throw new UserError('Escolha o cliente. ' . ($type === 'FT' ? 'Para vendas a consumidor final use um talão de venda.' : ''));
            }
            $method = (string) ($d['payment_method'] ?? '');
            $cashAccount = null;
            if (in_array($type, ['FR', 'TV', 'RC', 'DC'], true)) {
                $method = $method ?: 'NU';
                if (!isset(self::PAYMENT_METHODS[$method])) {
                    throw new UserError('Meio de pagamento inválido.');
                }
                $chosen = preg_replace('/\D/', '', (string) ($d['cash_account'] ?? '')) ?: null;
                if ($id && !array_key_exists('cash_account', $d)) {
                    $chosen = $db->value('SELECT cash_account FROM sales_docs WHERE id = ?', [$id]) ?: null;
                }
                $cashAccount = $chosen !== null ? self::cashAccount($db, $method, $chosen) : null;
            }
            $origin = !empty($d['origin_id']) ? (int) $d['origin_id'] : null;
            if ($type === 'NC' || ($type === 'ND' && $origin)) {
                $o = $origin ? $db->one('SELECT * FROM sales_docs WHERE id = ?', [$origin]) : null;
                if (!$o || !in_array($o['type'], ['FT', 'FR', 'TV', 'ND'], true) || $o['status'] !== 'emitido') {
                    throw new UserError($type === 'NC' ? 'A nota de crédito tem de indicar a fatura emitida que corrige.' : 'A nota de débito tem de indicar uma fatura emitida.');
                }
                $party = $party ?: ($o['third_party'] ? (int) $o['third_party'] : null);
                if ($date < $o['date']) {
                    throw new UserError('A ' . ($type === 'NC' ? 'nota de crédito' : 'nota de débito') . " não pode ter data anterior à da fatura {$o['doc_no']} (" . date('d/m/Y', strtotime($o['date'])) . ').');
                }
            }
            $reason = null;
            if (in_array($type, ['NC', 'ND'], true)) {
                $reason = trim((string) ($d['issue_reason'] ?? ''));
                if ($id && !array_key_exists('issue_reason', $d)) {
                    $reason = (string) $db->value('SELECT issue_reason FROM sales_docs WHERE id = ?', [$id]);
                }
                if ($reason !== '' && !str_contains(Efatura::ISSUE_REASONS[$reason][1] ?? '', $type)) {
                    throw new UserError('Motivo de emissão inválido para ' . self::TYPES[$type]['name'] . '.');
                }
                $reason = $reason ?: null;
            }

            $lines = [];
            $settlements = [];
            $isAdvance = in_array($type, ['FT', 'FR'], true) && Input::flag($d['is_advance'] ?? null);
            if ($id && !array_key_exists('is_advance', $d)) {
                $isAdvance = (bool) $db->value('SELECT is_advance FROM sales_docs WHERE id = ?', [$id]);
            }
            $extra = ['withholding' => 0, 'cash' => null];
            if ($type === 'DC') {
                foreach ((array) ($d['settlements'] ?? []) as $s) {
                    $inv = (int) ($s['invoice_id'] ?? 0);
                    $amount = isset($s['amount_cents']) ? (int) $s['amount_cents'] : Money::toCents((string) ($s['amount'] ?? ''));
                    $row = $db->one('SELECT * FROM sales_docs WHERE id = ?', [$inv]);
                    if (!$row || !in_array($row['type'], ['FT', 'ND'], true) || $row['status'] !== 'emitido' || (int) $row['third_party'] !== $party) {
                        throw new UserError('A devolução tem de indicar uma fatura emitida deste cliente.');
                    }
                    $credit = -self::openAmount($db, $inv);
                    if ($credit <= 0) {
                        throw new UserError("A fatura {$row['doc_no']} não tem saldo a favor do cliente.");
                    }
                    if ($amount <= 0 || $amount > $credit) {
                        throw new UserError('O valor a devolver tem de estar entre 0 e o saldo a favor do cliente (' . Money::format($credit) . ').');
                    }
                    $settlements[] = ['invoice_id' => $inv, 'amount_cents' => $amount];
                }
                if (!$settlements) {
                    throw new UserError('Indique a fatura e o valor a devolver.');
                }
                $totals = ['net' => 0, 'discount' => 0, 'vat' => 0, 'total' => array_sum(array_column($settlements, 'amount_cents'))];
            } elseif ($type === 'RC') {
                foreach ((array) ($d['settlements'] ?? []) as $s) {
                    $inv = (int) ($s['invoice_id'] ?? 0);
                    $amount = isset($s['amount_cents']) ? (int) $s['amount_cents'] : Money::toCents((string) ($s['amount'] ?? ''));
                    if ($amount === 0) {
                        continue;
                    }
                    $row = $db->one('SELECT * FROM sales_docs WHERE id = ?', [$inv]);
                    if (!$row || !in_array($row['type'], ['FT', 'ND'], true) || $row['status'] !== 'emitido') {
                        throw new UserError('O recibo só pode liquidar faturas ou notas de débito emitidas.');
                    }
                    if ((int) $row['third_party'] !== $party) {
                        throw new UserError("A fatura {$row['doc_no']} é de outro cliente.");
                    }
                    if ($date < $row['date']) {
                        throw new UserError("O recibo não pode ter data anterior à da fatura {$row['doc_no']} (" . date('d/m/Y', strtotime($row['date'])) . ').');
                    }
                    if ($amount < 0 || $amount > self::openAmount($db, $inv)) {
                        throw new UserError("O valor a receber da fatura {$row['doc_no']} é maior do que o valor em dívida (" . Money::format(self::openAmount($db, $inv)) . ').');
                    }
                    $settlements[] = ['invoice_id' => $inv, 'amount_cents' => $amount];
                }
                if (!$settlements) {
                    throw new UserError('Indique as faturas que o recibo liquida e os valores recebidos.');
                }
                $total = array_sum(array_column($settlements, 'amount_cents'));
                // retenção feita pelo cliente: por omissão a parte proporcional da retenção das faturas liquidadas
                $wDefault = 0;
                foreach ($settlements as $st) {
                    $inv = $db->one('SELECT withholding_cents, total_cents FROM sales_docs WHERE id = ?', [$st['invoice_id']]);
                    if ((int) $inv['withholding_cents'] && (int) $inv['total_cents']) {
                        $wDefault += intdiv((int) $inv['withholding_cents'] * $st['amount_cents'] + intdiv((int) $inv['total_cents'], 2), (int) $inv['total_cents']);
                    }
                }
                $w = ($d['withholding'] ?? '') !== '' ? Money::toCents((string) $d['withholding']) : (isset($d['withholding_cents']) ? (int) $d['withholding_cents'] : $wDefault);
                if ($w < 0 || $w > $total) {
                    throw new UserError('O valor retido pelo cliente não pode ser negativo nem maior do que o valor liquidado.');
                }
                $cash = ($d['cash_received'] ?? '') !== '' ? Money::toCents((string) $d['cash_received']) : (isset($d['cash_cents']) ? (int) $d['cash_cents'] : $total - $w);
                if ($cash <= 0) {
                    throw new UserError('Indique o valor recebido.');
                }
                if ($cash !== $total - $w) {
                    $ids = implode(',', array_map('intval', array_column($settlements, 'invoice_id')));
                    if ((int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE id IN ($ids) AND fx_currency IS NOT NULL") !== count($settlements)) {
                        throw new UserError('O valor recebido só pode ser diferente do valor liquidado (menos a retenção) em faturas com moeda estrangeira (diferença de câmbio).');
                    }
                }
                $extra = ['withholding' => $w, 'cash' => $cash];
                $totals = ['net' => 0, 'discount' => 0, 'vat' => 0, 'total' => $total];
            } else {
                [$lines, $totals] = self::normalizeLines($db, (array) ($d['lines'] ?? []), $info['efatura'] !== null || $info['accounting'], $party, $type, $isAdvance, $id, $date);
                if ($type !== 'NC') { // a nota de crédito corrige a fatura com o IVA dela, mesmo depois de a taxa mudar
                    Vat::assertValid($db, array_column($lines, 'vat_code'), $date);
                }
                $extra['withholding'] = $totals['withholding'];
                if ($totals['total'] < 0) {
                    throw new UserError('As deduções de adiantamentos não podem ser maiores do que o valor da fatura.');
                }
                if (!$lines) {
                    throw new UserError('Acrescente pelo menos uma linha ao documento.');
                }
            }
            // O limite das notas de crédito (soma das NC emitidas ≤ total da fatura) é verificado na emissão, para que o rascunho
            // possa ser gravado e corrigido (ex.: segunda devolução sobre a mesma fatura).

            $row = [
                'type' => $type, 'date' => $date, 'due_date' => $due ?: null, 'third_party' => $party,
                'customer_name' => $party ? null : (trim((string) ($d['customer_name'] ?? '')) ?: null),
                'customer_nif' => $party ? null : (preg_replace('/\D/', '', (string) ($d['customer_nif'] ?? '')) ?: null),
                'reference' => trim((string) ($d['reference'] ?? '')) ?: null,
                'notes' => trim((string) ($d['notes'] ?? '')) ?: null,
                'origin_id' => $origin, 'payment_method' => $method ?: null, 'cash_account' => $cashAccount,
                'delivery_place' => trim((string) ($d['delivery_place'] ?? '')) ?: null,
                'issue_reason' => $reason,
                'net_cents' => $totals['net'], 'discount_cents' => $totals['discount'], 'vat_cents' => $totals['vat'], 'total_cents' => $totals['total'],
                'withholding_cents' => $extra['withholding'], 'cash_cents' => $extra['cash'], 'is_advance' => $isAdvance ? 1 : 0,
            ] + self::fxFields($d, $type);
            if ($row['customer_nif'] !== null && strlen($row['customer_nif']) !== 9) {
                throw new UserError('O NIF do cliente deve ter 9 dígitos.');
            }
            if ($id) {
                $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
                $db->run("UPDATE sales_docs SET $sets WHERE id = ?", [...array_values($row), $id]);
                $db->run('DELETE FROM sales_doc_lines WHERE doc_id = ?', [$id]);
                $db->run('DELETE FROM sales_settlements WHERE receipt_id = ?', [$id]);
            } else {
                $id = $db->insert('sales_docs', $row);
            }
            foreach ($lines as $i => $l) {
                $db->insert('sales_doc_lines', ['doc_id' => $id, 'line_no' => $i + 1] + $l);
            }
            foreach ($settlements as $s) {
                $db->insert('sales_settlements', ['receipt_id' => $id] + $s);
            }
            if (Input::flag($d['issue'] ?? null)) {
                return self::issue($db, $id);
            }
            return self::get($db, $id);
        });
    }

    /** Moeda alternativa (informativa) de um documento de venda: o documento é sempre em CVE (manual da e-Fatura). */
    private static function fxFields(array $d, string $type): array
    {
        $cur = strtoupper(trim((string) ($d['fx_currency'] ?? '')));
        if ($cur === '' || $cur === 'CVE' || in_array($type, ['RC', 'DC', 'GE', 'GT'], true)) {
            return ['fx_currency' => null, 'fx_rate' => null];
        }
        if (!preg_match('/^[A-Z]{3}$/', $cur)) {
            throw new UserError('Moeda inválida: use o código ISO de 3 letras (ex.: EUR, USD).');
        }
        $rate = str_replace([' ', ','], ['', '.'], (string) ($d['fx_rate'] ?? ''));
        if (!is_numeric($rate) || (float) $rate <= 0) {
            throw new UserError("Indique o câmbio do {$cur} (CVE por 1 {$cur}, segundo o BCV).");
        }
        return ['fx_currency' => $cur, 'fx_rate' => rtrim(rtrim(number_format((float) $rate, 6, '.', ''), '0'), '.')];
    }

    /** Valor ainda por deduzir de uma fatura de adiantamento (base e IVA), sem contar o documento $exclude. */
    public static function advanceRemaining(Db $db, int $advanceId, ?int $exclude = null): array
    {
        $a = $db->one('SELECT net_cents, vat_cents FROM sales_docs WHERE id = ?', [$advanceId]);
        $used = $db->one("SELECT COALESCE(SUM(l.net_cents),0) AS net, COALESCE(SUM(l.vat_cents),0) AS vat FROM sales_doc_lines l JOIN sales_docs d ON d.id = l.doc_id
            WHERE l.advance_doc_id = ? AND l.line_type = 'D' AND d.status <> 'anulado' AND d.id IS NOT ?", [$advanceId, $exclude]);
        return ['net' => (int) $a['net_cents'] - (int) $used['net'], 'vat' => (int) $a['vat_cents'] - (int) $used['vat']];
    }

    /** Faturas de adiantamento emitidas de um cliente com valor ainda por deduzir. */
    public static function openAdvances(Db $db, int $party, ?int $exclude = null): array
    {
        $out = [];
        foreach ($db->all("SELECT id, doc_no, date, total_cents FROM sales_docs WHERE third_party = ? AND is_advance = 1 AND status = 'emitido' ORDER BY date, id", [$party]) as $a) {
            $r = self::advanceRemaining($db, (int) $a['id'], $exclude);
            if ($r['net'] > 0) {
                $a['remaining_net'] = $r['net'];
                $a['remaining_vat'] = $r['vat'];
                $a['lines'] = $db->all('SELECT description, vat_code, vat_rate_bp, exemption, net_cents FROM sales_doc_lines WHERE doc_id = ? ORDER BY line_no', [(int) $a['id']]);
                $out[] = $a;
            }
        }
        return $out;
    }

    private static function normalizeLines(Db $db, array $in, bool $fiscal, ?int $party = null, string $type = '', bool $isAdvance = false, ?int $docId = null, ?string $date = null): array
    {
        $out = [];
        $t = ['net' => 0, 'discount' => 0, 'vat' => 0, 'total' => 0, 'withholding' => 0];
        $deducted = [];
        foreach ($in as $l) {
            $desc = trim((string) ($l['description'] ?? ''));
            $itemId = !empty($l['item_id']) ? (int) $l['item_id'] : null;
            $item = $itemId ? $db->one('SELECT * FROM items WHERE id = ?', [$itemId]) : null;
            if ($itemId && !$item) {
                throw new UserError('Artigo não encontrado.');
            }
            $priceText = (string) ($l['price'] ?? '');
            if ($desc === '' && !$item && trim($priceText) === '' && empty($l['price_cents'])) {
                continue; // linha vazia
            }
            $desc = $desc !== '' ? $desc : (string) ($item['name'] ?? '');
            if ($desc === '') {
                throw new UserError('Há uma linha sem descrição.');
            }
            $qty = isset($l['qty_milli']) ? (int) $l['qty_milli'] : self::toMilli((string) ($l['qty'] ?? '1'));
            if ($qty <= 0) {
                throw new UserError("A quantidade da linha \"{$desc}\" tem de ser maior do que zero.");
            }
            $price = isset($l['price_cents']) ? (int) $l['price_cents'] : ($priceText !== '' ? Money::toCents($priceText) : (int) ($item['price_cents'] ?? 0));
            if ($price < 0) {
                throw new UserError("O preço da linha \"{$desc}\" não pode ser negativo.");
            }
            $discText = str_replace([',', '%', ' '], ['.', '', ''], (string) ($l['discount'] ?? '0'));
            $disc = isset($l['discount_bp']) ? (int) $l['discount_bp'] : (int) round(((float) ($discText ?: 0)) * 100);
            if ($disc < 0 || $disc > 10000) {
                throw new UserError("O desconto da linha \"{$desc}\" tem de estar entre 0 e 100%.");
            }
            // v0.17: sem código indicado, o REMPE propõe "TEU" (sem IVA, motivo 20) em vez da taxa normal
            $vatCode = (string) (($l['vat_code'] ?? '') ?: ($item['vat_code'] ?? '') ?: Regime::defaultSaleCode($db, $date ?? date('Y-m-d')));
            $vat = self::saleVat($db, $vatCode);
            $rate = (int) $vat['rate_bp'];
            $exemption = trim((string) (($l['exemption'] ?? '') ?: ($item['exemption'] ?? '')));
            if ($vatCode === Regime::TEU_CODE && $exemption === '') {
                $exemption = Regime::TEU_EXEMPTION;
            }
            if ($rate === 0 && $fiscal && $exemption === '') {
                throw new UserError("Indique o motivo de isenção do IVA na linha \"{$desc}\".");
            }
            if ($rate === 0 && $exemption !== '') {
                $exemption = $fiscal ? self::exemptionOrFail($exemption, "linha \"{$desc}\"") : (Efatura::exemptionCode($exemption) ?? $exemption);
            }
            $unitIn = trim((string) (($l['unit'] ?? '') ?: ($item['unit'] ?? '')));
            $unit = Efatura::unitCode($unitIn);
            if ($unit === '') {
                if ($fiscal) {
                    throw new UserError("A unidade \"{$unitIn}\" da linha \"{$desc}\" não está na lista oficial de unidades de medida.");
                }
                $unit = $unitIn;
            }
            $lineType = ($l['line_type'] ?? 'N') === 'D' ? 'D' : 'N';
            $advId = null;
            if ($lineType === 'D') {
                // dedução de uma fatura de adiantamento: debita 218 e anula o IVA já liquidado no adiantamento
                $advId = (int) ($l['advance_doc_id'] ?? 0);
                $adv = $advId ? $db->one('SELECT * FROM sales_docs WHERE id = ?', [$advId]) : null;
                if (!in_array($type, ['FT', 'FR', 'TV'], true) || $isAdvance) {
                    throw new UserError('Os adiantamentos deduzem-se na fatura final (fatura, fatura-recibo ou talão).');
                }
                if (!$adv || !(int) $adv['is_advance'] || $adv['status'] !== 'emitido' || (int) $adv['third_party'] !== (int) $party) {
                    throw new UserError('A dedução tem de indicar uma fatura de adiantamento emitida para este cliente.');
                }
                $account = '218';
            } elseif ($isAdvance) {
                $account = '218'; // adiantamentos de clientes (a fatura final transfere para rendimentos)
            } else {
                $account = preg_replace('/\D/', '', (string) (($l['account'] ?? '') ?: ($item['account'] ?? ''))) ?: (($item['kind'] ?? 'P') === 'S' ? '721' : '711');
                self::requireRevenueAccount($db, $account);
            }
            if (in_array($account, ['218'], true) && !Ledger::isMovementAccount($db, $account)) {
                throw new UserError('A conta 218 (adiantamentos de clientes) tem de existir e ser de movimento.');
            }
            $wText = str_replace([',', '%', ' '], ['.', '', ''], (string) ($l['withholding'] ?? ''));
            $wbp = isset($l['withholding_bp']) && $l['withholding_bp'] !== '' ? (int) $l['withholding_bp'] : (int) round(((float) ($wText ?: 0)) * 100);
            if ($wbp < 0 || $wbp > 10000) {
                throw new UserError("A taxa de retenção da linha \"{$desc}\" tem de estar entre 0 e 100%.");
            }
            if ($lineType === 'D') {
                $wbp = 0;
            }
            [$net, $discount, $vatAmount] = self::lineAmounts($qty, $price, $disc, $rate);
            if ($lineType === 'D') {
                $deducted[$advId] = ($deducted[$advId] ?? 0) + $net;
                $rem = self::advanceRemaining($db, $advId, $docId);
                if ($deducted[$advId] > $rem['net']) {
                    throw new UserError("A dedução do adiantamento {$adv['doc_no']} (" . Money::format($deducted[$advId]) . ') é maior do que o valor ainda por deduzir (' . Money::format($rem['net']) . ' sem IVA).');
                }
            }
            $out[] = [
                'item_id' => $itemId, 'code' => ($l['code'] ?? '') !== '' ? (string) $l['code'] : ($item['code'] ?? null),
                'description' => $desc, 'qty_milli' => $qty,
                'unit' => $unit,
                'price_cents' => $price, 'discount_bp' => $disc, 'vat_code' => $vatCode, 'vat_rate_bp' => $rate,
                'exemption' => $rate === 0 ? ($exemption ?: null) : null, 'account' => $account,
                'net_cents' => $net, 'vat_cents' => $vatAmount,
                'withholding_bp' => $wbp, 'line_type' => $lineType, 'advance_doc_id' => $advId,
            ];
            $sign = $lineType === 'D' ? -1 : 1;
            $t['net'] += $sign * $net;
            $t['discount'] += $lineType === 'D' ? 0 : $discount;
            $t['vat'] += $sign * $vatAmount;
            $t['withholding'] += intdiv($net * $wbp + 5000, 10000);
        }
        $t['total'] = $t['net'] + $t['vat'];
        return [$out, $t];
    }

    /** "1,5" / "2" / "0.250" -> milésimas */
    public static function toMilli(string $s): int
    {
        $s = str_replace([' ', ','], ['', '.'], trim($s));
        if ($s === '' || !is_numeric($s)) {
            throw new UserError("Quantidade inválida: {$s}");
        }
        if (abs((float) $s) >= 1e9) {
            throw new UserError("Quantidade demasiado grande: {$s}");
        }
        return (int) round(((float) $s) * 1000);
    }

    private static function validDate(string $d): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    /** Documentos emitidos neste pedido (para o envio automático à e-Fatura depois de gravados, Api::handle). */
    private static array $issued = [];

    /** Documentos emitidos desde a última chamada (e esquece-os): a API envia-os logo à e-Fatura. */
    public static function takeIssued(): array
    {
        [$ids, self::$issued] = [self::$issued, []];
        return $ids;
    }

    /** Emite um rascunho: número seguinte da série, cadeia de hash e lançamento contabilístico. */
    public static function issue(Db $db, int $id): array
    {
        return $db->transaction(static function () use ($db, $id) {
            $d = self::get($db, $id);
            if ($d['status'] !== 'rascunho') {
                throw new UserError('Este documento já foi emitido.');
            }
            $info = self::TYPES[$d['type']];
            if ($d['type'] !== 'NC') {
                Vat::assertValid($db, array_column($d['lines'], 'vat_code'), $d['date']);
            }
            Regime::assertSale($db, $d); // v0.17: no REMPE, sem IVA e com o motivo 20 (art. 28.º da Lei 70/VIII/2014)
            if ($info['efatura'] !== null && $d['date'] > date('Y-m-d')) {
                throw new UserError('Um documento fiscal não pode ter data futura.');
            }
            self::checkBeforeIssue($db, $d);
            if ($d['type'] === 'NC') {
                $credit = self::creditInfo($db, (int) $d['origin_id'], $id);
                if ((int) $d['total_cents'] > $credit['remaining']) {
                    throw new UserError('O total da nota de crédito (' . Money::format((int) $d['total_cents']) . ') é maior do que o valor ainda por creditar da fatura ('
                        . Money::format($credit['remaining']) . '; já creditado ' . Money::format($credit['credited']) . ' de ' . Money::format($credit['origin_total']) . ').');
                }
            }
            if (in_array($d['type'], self::PAID_ON_ISSUE, true) || in_array($d['type'], ['RC', 'DC'], true)) {
                self::cashAccount($db, $d['payment_method'], $d['cash_account'] ?: null); // conta de caixa/banco válida antes de numerar
            }
            $series = substr($d['date'], 0, 4);
            $counter = self::counterType($db, $d['type'], $series);
            $s = $db->one('SELECT * FROM doc_series WHERE type = ? AND series = ?', [$counter, $series]);
            if ($s && $s['last_date'] && $d['date'] < $s['last_date']) {
                throw new UserError("Já foi emitido um documento \"" . ($counter !== $d['type'] ? 'Guia' : $info['name']) . "\" com data " . self::dmy($s['last_date'])
                    . '. A numeração tem de seguir a ordem das datas: use essa data ou uma posterior.');
            }
            $number = (int) ($s['last_number'] ?? 0) + 1;
            $docNo = "{$d['type']} {$series}/{$number}";
            $issuedAt = date('Y-m-d H:i:s');
            $prev = (string) ($s['last_hash'] ?? '');
            $hash = self::docHash($d['date'], $issuedAt, $docNo, (int) $d['total_cents'], (string) ($d['customer_nif'] ?? $d['party_nif'] ?? ''), $prev, self::HASH_VERSION, self::linesDigest($d['lines'], $d['settlements']));
            if ($s) {
                $db->run('UPDATE doc_series SET last_number = ?, last_date = ?, last_hash = ? WHERE type = ? AND series = ?', [$number, $d['date'], $hash, $counter, $series]);
            } else {
                $db->insert('doc_series', ['type' => $counter, 'series' => $series, 'last_number' => $number, 'last_date' => $d['date'], 'last_hash' => $hash]);
            }
            $db->run(
                "UPDATE sales_docs SET status = 'emitido', series = ?, number = ?, doc_no = ?, issued_at = ?, hash = ?, prev_hash = ?, hash_v = " . self::HASH_VERSION . ", efatura_status = ?,
                        customer_name = COALESCE(?, customer_name), customer_nif = COALESCE(?, customer_nif), customer_address = ?
                 WHERE id = ?",
                [$series, $number, $docNo, $issuedAt, $hash, $prev ?: null, $info['efatura'] ? self::initialEfaturaStatus($db, $d['date']) : null,
                 $d['party_name'], $d['party_nif'], trim(implode(', ', array_filter([$d['party_address'], $d['party_city']]))) ?: null, $id]
            );
            if ($info['accounting']) {
                $entry = self::post($db, self::get($db, $id));
                $db->run('UPDATE sales_docs SET entry_id = ? WHERE id = ?', [$entry['id'], $id]);
            }
            if ($info['efatura'] && Efatura::enabled($db)) {
                Efatura::assignIud($db, $id);
            }
            if ($d['type'] === 'NC' && (int) $d['vat_cents'] > 0 && trim((string) ($d['party_nif'] ?? $d['customer_nif'] ?? '')) !== '') {
                // DL 79/2020, art. 8.º, n.º 2 (CIVA, art. 65.º, n.º 5): a regularização do IVA a favor da empresa depende da manifestação do cliente
                $db->run("UPDATE sales_docs SET credit_manifest = 'pendente' WHERE id = ?", [$id]);
            }
            $db->audit('venda.emitida', ['id' => $id, 'doc' => $docNo, 'total' => $d['total_cents']]);
            self::$issued[] = $id;
            return self::get($db, $id);
        });
    }

    /**
     * Regista um documento já emitido noutro programa (importação): mantém o número, a data e os valores de origem.
     * Não gasta numeração nem entra na cadeia de hash das séries desta aplicação, e fica fora da fila da e-Fatura
     * ('excluido'), porque já foi comunicado pelo programa que o emitiu. O lançamento é igual ao dos documentos daqui.
     *
     * $row: colunas de sales_docs (type, date, doc_no, issued_at, net_cents, vat_cents, total_cents…); $lines: linhas já
     * calculadas; $settlements: [{invoice_id, amount_cents}]; $cancelled: entra anulado e sem lançamento.
     */
    public static function importIssued(Db $db, array $row, array $lines, array $settlements = [], bool $cancelled = false): int
    {
        return $db->transaction(static function () use ($db, $row, $lines, $settlements, $cancelled) {
            $info = self::typeInfo((string) $row['type']);
            if (!self::validDate((string) $row['date'])) {
                throw new UserError('Data inválida.');
            }
            $final = ['doc_no' => $row['doc_no'], 'issued_at' => $row['issued_at'] ?? null];
            $id = $db->insert('sales_docs', ['efatura_status' => $info['efatura'] ? 'excluido' : null,
                'efatura_message' => $info['efatura'] ? 'Emitido e comunicado noutro programa' : null] + array_diff_key($row, $final));
            foreach ($lines as $i => $l) {
                $db->insert('sales_doc_lines', ['doc_id' => $id, 'line_no' => $i + 1] + $l);
            }
            foreach ($settlements as $s) {
                $db->insert('sales_settlements', ['receipt_id' => $id, 'invoice_id' => $s['invoice_id'], 'amount_cents' => $s['amount_cents']]);
            }
            $db->run('UPDATE sales_docs SET status = ?, doc_no = ?, issued_at = ?, cancel_reason = ? WHERE id = ?',
                [$cancelled ? 'anulado' : 'emitido', $final['doc_no'], $final['issued_at'], $cancelled ? 'Anulado no programa de origem' : null, $id]);
            if (!$cancelled && $info['accounting'] && (int) $row['total_cents'] !== 0) {
                $entry = self::post($db, self::get($db, $id));
                $db->run('UPDATE sales_docs SET entry_id = ? WHERE id = ?', [$entry['id'], $id]);
            }
            return $id;
        });
    }

    /** Anula aqui um documento importado que foi anulado no programa de origem (estorna o lançamento). */
    public static function cancelImported(Db $db, int $id): void
    {
        $db->transaction(static function () use ($db, $id) {
            $d = self::get($db, $id);
            if ($d['status'] !== 'emitido') {
                return;
            }
            if ($block = self::cancelBlock($db, ['external' => null] + $d)) {
                throw new UserError($block);
            }
            if ($d['entry_id']) {
                Ledger::reverseEntry($db, (int) $d['entry_id'], $d['date']);
            }
            $db->run("UPDATE sales_docs SET status = 'anulado', cancel_reason = 'Anulado no programa de origem' WHERE id = ?", [$id]);
            $db->audit('venda.anulada', ['id' => $id, 'doc' => $d['doc_no'], 'motivo' => 'Anulado no programa de origem']);
        });
    }

    public const MANIFEST = ['pendente' => 'Aguarda a manifestação do cliente', 'aceite' => 'Aceite pelo cliente', 'recusada' => 'Recusada pelo cliente'];

    /**
     * Regista a manifestação do cliente sobre uma nota de crédito com IVA (DL 79/2020, art. 8.º, n.º 2; CIVA, art. 65.º, n.º 5).
     * Recusada: o IVA regularizado na nota não pode ser deduzido; o programa avisa no apuramento (o acerto é do contabilista).
     */
    public static function recordManifest(Db $db, int $id, string $status, string $date): array
    {
        $d = $db->one('SELECT id, type, status, date, doc_no, credit_manifest FROM sales_docs WHERE id = ?', [$id]);
        if (!$d || $d['type'] !== 'NC' || $d['status'] !== 'emitido' || $d['credit_manifest'] === null) {
            throw new UserError('Só as notas de crédito emitidas com IVA a clientes com NIF aguardam a manifestação do cliente.');
        }
        if (!isset(self::MANIFEST[$status])) {
            throw new UserError('Estado da manifestação inválido.');
        }
        if ($status !== 'pendente') {
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date < $d['date'] || $date > date('Y-m-d')) {
                throw new UserError('Indique a data da manifestação do cliente (entre a data da nota e hoje).');
            }
        }
        $db->run('UPDATE sales_docs SET credit_manifest = ?, credit_manifest_at = ? WHERE id = ?', [$status, $status === 'pendente' ? null : $date, $id]);
        $db->audit('venda.manifestacao', ['id' => $id, 'doc' => $d['doc_no'], 'estado' => $status, 'data' => $status === 'pendente' ? null : $date]);
        return self::get($db, $id);
    }

    /** Regras da e-Fatura verificadas antes de emitir (identificação do adquirente, motivo e origem das notas). */
    private static function checkBeforeIssue(Db $db, array $d): void
    {
        $nif = (string) ($d['party_nif'] ?? '') ?: (string) ($d['customer_nif'] ?? '');
        if ($d['type'] === 'FR' && $nif === '') {
            throw new UserError('A fatura-recibo exige o NIF do cliente. Para vendas a consumidor final sem NIF use um talão de venda.');
        }
        if ($d['type'] === 'TV' && (int) $d['total_cents'] >= self::TV_ID_LIMIT && ($nif === '' || trim((string) ($d['party_name'] ?? $d['customer_name'] ?? '')) === '')) {
            throw new UserError('Num talão de venda de ' . Money::format(self::TV_ID_LIMIT) . ' ECV ou mais é obrigatório identificar o cliente (nome e NIF).');
        }
        if (in_array($d['type'], ['NC', 'ND'], true) && empty($d['issue_reason'])) {
            throw new UserError('Escolha o motivo de emissão da ' . mb_strtolower(self::TYPES[$d['type']]['name']) . ' (artigo 65.º do CIVA).');
        }
        if ($d['type'] === 'ND' && empty($d['origin_id'])) {
            throw new UserError('A nota de débito tem de indicar a fatura a que se refere.');
        }
    }

    /** Contador usado por um tipo: as guias de transporte usam o das guias de entrega (salvo séries antigas já separadas). */
    private static function counterType(Db $db, string $type, string $series): string
    {
        $shared = self::SHARED_COUNTER[$type] ?? null;
        if ($shared && !$db->value('SELECT 1 FROM doc_series WHERE type = ? AND series = ?', [$type, $series])) {
            return $shared;
        }
        return $type;
    }

    /** Estado inicial na e-Fatura: documentos anteriores à data de adesão não são comunicados. */
    private static function initialEfaturaStatus(Db $db, string $date): string
    {
        $since = (string) $db->meta('efatura_since');
        return Efatura::enabled($db) && $since !== '' && $date < $since ? 'excluido' : 'pendente';
    }

    private static function dmy(string $iso): string
    {
        return substr($iso, 8, 2) . '/' . substr($iso, 5, 2) . '/' . substr($iso, 0, 4);
    }

    /** Contas de tesouraria (classe 1) de movimento e ativas, para escolher a conta de caixa/banco. */
    public static function treasuryAccounts(Db $db): array
    {
        return $db->all("SELECT a.code, a.name FROM accounts a WHERE a.code LIKE '1%' AND a.active = 1
            AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parent = a.code) ORDER BY a.code");
    }

    /** Contas de caixa e de banco por omissão (Empresa e cópias). */
    public static function cashDefaults(Db $db): array
    {
        return ['cash' => $db->meta('sales_cash_account') ?: '111', 'bank' => $db->meta('sales_bank_account') ?: '121'];
    }

    /**
     * Conta de caixa ou banco de um recebimento/pagamento: a escolhida no documento ou, sem escolha, a conta por omissão
     * do meio de pagamento (numerário → caixa; restantes → banco). Tem de ser uma conta de tesouraria (classe 1) de movimento.
     */
    public static function cashAccount(Db $db, ?string $method, ?string $chosen = null): string
    {
        $def = self::cashDefaults($db);
        $acc = $chosen ?: ($method === 'NU' || $method === null ? $def['cash'] : $def['bank']);
        if ($acc[0] !== '1' || !Ledger::isMovementAccount($db, $acc)) {
            throw new UserError($chosen
                ? "A conta {$acc} não é uma conta de caixa ou banco de movimento (classe 1, sem subcontas)."
                : "A conta {$acc}, usada por omissão para " . ($method === 'NU' || $method === null ? 'numerário' : 'transferências, cartões e cheques')
                    . ', não é de movimento (tem subcontas ou está inativa). Escolha a conta de caixa/banco no documento ou altere a conta por omissão em Empresa e cópias.');
        }
        return $acc;
    }

    /** Lançamento contabilístico de um documento emitido. */
    private static function post(Db $db, array $d): array
    {
        $party = $d['third_party'] ? (int) $d['third_party'] : null;
        $clientAcc = $party ? ($db->value('SELECT account FROM third_parties WHERE id = ?', [$party]) ?: '211') : '211';
        $who = $d['customer_name'] ?: 'Consumidor final';
        $lines = [];
        if ($d['type'] === 'RC') {
            $withheld = (int) $d['withholding_cents'];
            $cash = $d['cash_cents'] !== null ? (int) $d['cash_cents'] : (int) $d['total_cents'] - $withheld;
            $lines[] = ['account' => self::cashAccount($db, $d['payment_method'], $d['cash_account'] ?: null), 'debit_cents' => $cash, 'credit_cents' => 0, 'third_party' => $party];
            if ($withheld) {
                $lines[] = ['account' => FiscalParams::account($db, 'acc_withholding_suffered'), 'debit_cents' => $withheld, 'credit_cents' => 0, 'third_party' => $party, 'description' => 'Retenção na fonte feita pelo cliente'];
            }
            $diff = $cash + $withheld - (int) $d['total_cents']; // > 0: recebeu-se mais CVE do que o registado (ganho de câmbio)
            if ($diff > 0) {
                $lines[] = ['account' => FiscalParams::account($db, 'acc_fx_gain'), 'debit_cents' => 0, 'credit_cents' => $diff, 'description' => 'Diferença de câmbio favorável'];
            } elseif ($diff < 0) {
                $lines[] = ['account' => FiscalParams::account($db, 'acc_fx_loss'), 'debit_cents' => -$diff, 'credit_cents' => 0, 'description' => 'Diferença de câmbio desfavorável'];
            }
            $lines[] = ['account' => $clientAcc, 'debit_cents' => 0, 'credit_cents' => $d['total_cents'], 'third_party' => $party];
            $journal = $d['payment_method'] === 'NU' ? 'CXA' : 'BCO';
        } elseif ($d['type'] === 'DC') {
            $lines[] = ['account' => $clientAcc, 'debit_cents' => $d['total_cents'], 'credit_cents' => 0, 'third_party' => $party];
            $lines[] = ['account' => self::cashAccount($db, $d['payment_method'], $d['cash_account'] ?: null), 'debit_cents' => 0, 'credit_cents' => $d['total_cents'], 'third_party' => $party];
            $journal = $d['payment_method'] === 'NU' ? 'CXA' : 'BCO';
        } else {
            $credit = $d['type'] === 'NC'; // nota de crédito: movimentos ao contrário
            $side = static fn(int $v, bool $isDebit) => ($isDebit xor $credit) ? ['debit_cents' => $v, 'credit_cents' => 0] : ['debit_cents' => 0, 'credit_cents' => $v];
            $paidNow = in_array($d['type'], self::PAID_ON_ISSUE, true);
            $withheld = (int) $d['withholding_cents'];
            $debitAcc = $paidNow ? self::cashAccount($db, $d['payment_method'], $d['cash_account'] ?: null) : $clientAcc;
            if ($paidNow && $withheld) {
                // fatura-recibo/talão com retenção: recebe-se o total menos a retenção; a retenção fica a recuperar no IRPC
                $lines[] = ['account' => $debitAcc, 'third_party' => $party] + $side((int) $d['total_cents'] - $withheld, true);
                $lines[] = ['account' => FiscalParams::account($db, 'acc_withholding_suffered'), 'third_party' => $party, 'description' => 'Retenção na fonte feita pelo cliente'] + $side($withheld, true);
            } else {
                $lines[] = ['account' => $debitAcc, 'third_party' => $party] + $side((int) $d['total_cents'], true);
            }
            // rendimentos por conta (e por código de IVA nas linhas isentas, para o mapa do IVA); as deduções de adiantamentos
            // (linhas D) debitam a 218
            $rev = [];
            foreach ($d['lines'] as $l) {
                $k = $l['account'] . '|' . ((int) $l['vat_rate_bp'] === 0 ? $l['vat_code'] : '');
                $rev[$k] = ($rev[$k] ?? 0) + (($l['line_type'] ?? 'N') === 'D' ? -1 : 1) * (int) $l['net_cents'];
            }
            foreach ($rev as $k => $v) {
                [$acc, $vc] = explode('|', $k);
                if ($v === 0) {
                    continue;
                }
                $amt = abs($v);
                $base = $vc ? ($credit ? -$v : $v) : null;
                $lines[] = ['account' => $acc, 'third_party' => $party, 'vat_code' => $vc ?: null, 'vat_base_cents' => $base] + ($v > 0 ? $side($amt, false) : $side($amt, true));
            }
            foreach ($d['vat_summary'] as $vs) {
                if ((int) $vs['vat'] === 0) {
                    continue;
                }
                $acc = $db->value('SELECT account FROM vat_codes WHERE code = ?', [$vs['vat_code']]) ?: '2433';
                $amt = (int) $vs['vat'];
                $lines[] = ['account' => $acc, 'third_party' => $party, 'vat_code' => $vs['vat_code'], 'vat_base_cents' => $credit ? -(int) $vs['base'] : (int) $vs['base']]
                    + ($amt > 0 ? $side($amt, false) : $side(-$amt, true));
            }
            $journal = 'VEN';
        }
        return Ledger::saveEntry($db, [
            'date' => $d['date'],
            'journal' => $journal,
            'description' => self::TYPES[$d['type']]['name'] . ' ' . $d['doc_no'] . ' — ' . $who,
            'document' => $d['doc_no'],
            'source' => 'vendas',
            'lines' => $lines,
            'validate' => true,
        ]);
    }

    /** Anula um documento emitido (com motivo). Faturas com recibos ou notas de crédito ativas não podem ser anuladas. */
    public static function cancel(Db $db, int $id, string $reason): array
    {
        return $db->transaction(static function () use ($db, $id, $reason) {
            $reason = trim($reason);
            if ($reason === '') {
                throw new UserError('Indique o motivo da anulação.');
            }
            $d = self::get($db, $id);
            if ($d['status'] !== 'emitido') {
                throw new UserError($d['status'] === 'rascunho' ? 'Um rascunho apaga-se, não se anula.' : 'O documento já está anulado.');
            }
            if ($block = self::cancelBlock($db, $d)) {
                throw new UserError($block);
            }
            if ($d['entry_id']) {
                Ledger::reverseEntry($db, (int) $d['entry_id']);
            }
            $db->run("UPDATE sales_docs SET status = 'anulado', cancel_reason = ? WHERE id = ?", [$reason, $id]);
            $db->audit('venda.anulada', ['id' => $id, 'doc' => $d['doc_no'], 'motivo' => $reason]);
            return self::get($db, $id);
        });
    }

    /**
     * Motivo pelo qual um documento emitido já não pode ser anulado (null = pode).
     * Um documento fiscal comunicado à DNRE, ou cujo IVA já foi apurado ou cujo período está bloqueado, não se anula:
     * corrige-se com nota de crédito. A anulação serve só para erros detetados logo a seguir à emissão.
     */
    public static function cancelBlock(Db $db, array $d): ?string
    {
        if ($d['status'] !== 'emitido') {
            return null;
        }
        if (!empty($d['external'])) {
            return 'Este documento foi importado do Vendus: anule-o lá e volte a importar, para os dois programas ficarem iguais.';
        }
        $fix = in_array($d['type'], ['FT', 'FR', 'TV', 'ND'], true) ? ' Para corrigir ou cancelar o documento, emita uma nota de crédito.' : '';
        if (self::TYPES[$d['type']]['efatura'] && in_array($d['efatura_status'], ['autorizado', 'enviado'], true)) {
            return 'Este documento já foi comunicado à DNRE (e-Fatura) e não pode ser anulado.' . ($fix ?: ' Um documento comunicado não se anula.');
        }
        if ((int) ($d['is_advance'] ?? 0) && ($used = $db->value("SELECT d.doc_no FROM sales_doc_lines l JOIN sales_docs d ON d.id = l.doc_id WHERE l.advance_doc_id = ? AND d.status = 'emitido' LIMIT 1", [(int) $d['id']]))) {
            return "Este adiantamento já foi deduzido na fatura {$used}. Anule-a primeiro.";
        }
        $active = array_filter([...$d['receipts'], ...array_filter($d['derived'], static fn($x) => in_array($x['type'], ['NC', 'ND'], true))], static fn($x) => $x['status'] === 'emitido');
        if ($active) {
            return 'Este documento tem recibos, notas de crédito ou notas de débito emitidos (' . implode(', ', array_column($active, 'doc_no')) . '). Anule-os primeiro.';
        }
        if ($d['entry_id']) {
            $e = $db->one('SELECT fiscal_year, date FROM entries WHERE id = ?', [(int) $d['entry_id']]);
            $fy = $e ? $db->one('SELECT status, locked_until FROM fiscal_years WHERE year = ?', [(int) $e['fiscal_year']]) : null;
            if ($fy && ($fy['status'] !== 'aberto' || ($fy['locked_until'] && $e['date'] <= $fy['locked_until']))) {
                return 'O período do documento (' . self::dmy($e['date']) . ') está ' . ($fy['status'] !== 'aberto' ? 'fechado' : 'bloqueado') . ': o documento já não pode ser anulado.' . $fix;
            }
            if ((int) $d['vat_cents'] !== 0 && $e) {
                $month = (int) substr($e['date'], 5, 2);
                foreach (Vat::postedPeriods($db, (int) $e['fiscal_year']) as [$f, $t]) {
                    if ($month >= $f && $month <= $t) {
                        return sprintf('O IVA de %02d/%s já foi apurado: anular o documento alteraria um período já declarado.', $month, substr($e['date'], 0, 4)) . $fix;
                    }
                }
            }
        }
        return null;
    }

    /** Nota de crédito: total da fatura de origem, já creditado (NC emitidas, sem a própria) e ainda por creditar. */
    public static function creditInfo(Db $db, int $origin, ?int $exclude = null): array
    {
        $total = (int) $db->value('SELECT total_cents FROM sales_docs WHERE id = ?', [$origin]);
        $credited = (int) $db->value("SELECT COALESCE(SUM(total_cents),0) FROM sales_docs WHERE origin_id = ? AND type = 'NC' AND status = 'emitido' AND id IS NOT ?", [$origin, $exclude]);
        return ['origin_total' => $total, 'credited' => $credited, 'remaining' => max(0, $total - $credited)];
    }

    public static function deleteDraft(Db $db, int $id): void
    {
        $st = $db->value('SELECT status FROM sales_docs WHERE id = ?', [$id]);
        if ($st !== 'rascunho') {
            throw new UserError('Só é possível apagar rascunhos. Um documento emitido anula-se.');
        }
        $db->run('UPDATE sales_docs SET origin_id = NULL WHERE origin_id = ? AND status = \'rascunho\'', [$id]);
        $db->run('DELETE FROM sales_doc_links WHERE a_id = ? OR b_id = ?', [$id, $id]);
        $db->run('DELETE FROM sales_docs WHERE id = ?', [$id]);
    }

    /** Novo rascunho a partir de outro documento: conversão (orçamento → fatura), nota de crédito ou cópia. */
    public static function derive(Db $db, int $id, string $type, string $mode = 'convert', bool $link = false): array
    {
        $src = self::get($db, $id);
        self::typeInfo($type);
        if ($mode === 'convert' && !in_array($type, self::CONVERT[$src['type']] ?? [], true)) {
            throw new UserError("Não é possível converter {$src['type_name']} em " . self::TYPES[$type]['name'] . '.');
        }
        if (in_array($type, ['NC', 'ND'], true) && (!in_array($src['type'], ['FT', 'FR', 'TV', 'ND'], true) || $src['status'] !== 'emitido')) {
            throw new UserError('As notas de crédito fazem-se a partir de uma fatura emitida.');
        }
        if ($src['type'] === 'RC' || $type === 'RC') {
            throw new UserError('Os recibos emitem-se com "Emitir recibo" na fatura ou no botão Recibo da lista de vendas.');
        }
        $lines = array_map(static fn($l) => [
            'item_id' => $l['item_id'], 'code' => $l['code'], 'description' => $l['description'], 'qty_milli' => (int) $l['qty_milli'],
            'unit' => $l['unit'], 'price_cents' => (int) $l['price_cents'], 'discount_bp' => (int) $l['discount_bp'],
            'vat_code' => $l['vat_code'], 'exemption' => $l['exemption'], 'account' => $l['account'],
        ], $src['lines']);
        if ($type === 'NC' && $mode !== 'copy') {
            $lines = self::linesStillToCredit($db, $id, $lines);
            if (!$lines || self::creditInfo($db, $id)['remaining'] <= 0) {
                throw new UserError("A {$src['type_name']} {$src['doc_no']} já está totalmente creditada.");
            }
        }
        if ($mode === 'copy' && !in_array($type, ['FT', 'TV', 'FR', 'OR', 'PF', 'GE', 'GT'], true)) {
            throw new UserError('Uma cópia pode ser fatura, talão, fatura-recibo, orçamento, pró-forma ou guia.');
        }
        $doc = self::save($db, [
            'type' => $type,
            'date' => date('Y-m-d'),
            'third_party' => $src['third_party'],
            'customer_name' => $src['third_party'] ? null : $src['customer_name'],
            'customer_nif' => $src['third_party'] ? null : $src['customer_nif'],
            'reference' => $src['reference'],
            'notes' => $mode === 'copy' ? $src['notes'] : null,
            'origin_id' => $mode === 'copy' ? null : $id,
            'payment_method' => $src['payment_method'],
            'lines' => $lines,
        ]);
        if ($mode === 'copy' && $link) {
            $doc = self::link($db, (int) $doc['id'], $id);
        }
        return $doc;
    }

    /**
     * Linhas da fatura ainda por creditar: a cada linha retira-se a quantidade já creditada em NC emitidas com a mesma
     * descrição, preço, desconto e IVA. Linhas totalmente creditadas desaparecem.
     */
    private static function linesStillToCredit(Db $db, int $origin, array $lines): array
    {
        $credited = [];
        foreach ($db->all("SELECT l.* FROM sales_doc_lines l JOIN sales_docs n ON n.id = l.doc_id WHERE n.origin_id = ? AND n.type = 'NC' AND n.status = 'emitido'", [$origin]) as $l) {
            $k = implode('|', [$l['description'], $l['price_cents'], $l['discount_bp'], $l['vat_code']]);
            $credited[$k] = ($credited[$k] ?? 0) + (int) $l['qty_milli'];
        }
        $out = [];
        foreach ($lines as $l) {
            $k = implode('|', [$l['description'], $l['price_cents'], $l['discount_bp'], $l['vat_code']]);
            $take = min($credited[$k] ?? 0, (int) $l['qty_milli']);
            $credited[$k] = ($credited[$k] ?? 0) - $take;
            if ((int) $l['qty_milli'] - $take > 0) {
                $out[] = ['qty_milli' => (int) $l['qty_milli'] - $take] + $l;
            }
        }
        return $out;
    }

    /** Associa dois documentos de venda (sem efeito nos valores): ex. um orçamento à fatura emitida à parte. */
    public static function link(Db $db, int $id, int $other): array
    {
        if ($id === $other) {
            throw new UserError('Escolha outro documento.');
        }
        $a = self::get($db, $id);
        $b = self::get($db, $other);
        if ($a['third_party'] && $b['third_party'] && (int) $a['third_party'] !== (int) $b['third_party']) {
            throw new UserError('Só se associam documentos do mesmo cliente.');
        }
        if ((int) $a['origin_id'] === $other || (int) $b['origin_id'] === $id) {
            throw new UserError('Estes documentos já estão ligados (um nasceu do outro).');
        }
        $db->run('INSERT OR IGNORE INTO sales_doc_links (a_id, b_id) VALUES (?, ?)', [min($id, $other), max($id, $other)]);
        $db->audit('venda.associada', ['id' => $id, 'com' => $other, 'documentos' => [$a['doc_no'] ?: 'rascunho', $b['doc_no'] ?: 'rascunho']]);
        return self::get($db, $id);
    }

    public static function unlink(Db $db, int $id, int $other): array
    {
        $db->run('DELETE FROM sales_doc_links WHERE a_id = ? AND b_id = ?', [min($id, $other), max($id, $other)]);
        $db->audit('venda.desassociada', ['id' => $id, 'com' => $other]);
        return self::get($db, $id);
    }

    /** Regista o pagamento de uma fatura / nota de débito: emite um recibo. */
    public static function pay(Db $db, int $invoiceId, array $d): array
    {
        $inv = self::get($db, $invoiceId);
        if (!in_array($inv['type'], ['FT', 'ND'], true) || $inv['status'] !== 'emitido') {
            throw new UserError('Só se registam pagamentos de faturas ou notas de débito emitidas.');
        }
        $amount = isset($d['amount_cents']) ? (int) $d['amount_cents'] : (($d['amount'] ?? '') !== '' ? Money::toCents((string) $d['amount']) : (int) $inv['open_cents']);
        if ($amount <= 0) {
            throw new UserError('Indique o valor recebido.');
        }
        return self::save($db, [
            'type' => 'RC',
            'date' => (string) ($d['date'] ?? date('Y-m-d')),
            'third_party' => $inv['third_party'],
            'payment_method' => (string) ($d['payment_method'] ?? 'NU'),
            'cash_account' => (string) ($d['cash_account'] ?? ''),
            'withholding' => (string) ($d['withholding'] ?? ''), 'cash_received' => (string) ($d['cash_received'] ?? ''),
            'notes' => trim((string) ($d['notes'] ?? '')) ?: null,
            'origin_id' => $invoiceId,
            'settlements' => [['invoice_id' => $invoiceId, 'amount_cents' => $amount]],
            'issue' => true,
        ]);
    }

    /** Devolve ao cliente um saldo a seu favor numa fatura (ex.: nota de crédito sobre fatura já paga): documento DC. */
    public static function refund(Db $db, int $invoiceId, array $d): array
    {
        $inv = self::get($db, $invoiceId);
        $credit = -(int) ($inv['open_cents'] ?? 0);
        if ($credit <= 0) {
            throw new UserError('Esta fatura não tem saldo a favor do cliente.');
        }
        $amount = ($d['amount'] ?? '') !== '' ? Money::toCents((string) $d['amount']) : $credit;
        return self::save($db, [
            'type' => 'DC', 'date' => (string) (($d['date'] ?? '') ?: date('Y-m-d')), 'third_party' => $inv['third_party'],
            'payment_method' => (string) ($d['payment_method'] ?? 'TB'), 'cash_account' => (string) ($d['cash_account'] ?? ''),
            'notes' => trim((string) ($d['notes'] ?? '')) ?: null, 'origin_id' => $invoiceId,
            'settlements' => [['invoice_id' => $invoiceId, 'amount_cents' => $amount]], 'issue' => true,
        ]);
    }

    // ================================================================== dívidas de clientes

    /** Faturas e notas de débito em dívida (emitidas, com valor por receber), com dias de atraso à data $asOf. */
    public static function openDocs(Db $db, ?int $party = null, ?string $asOf = null): array
    {
        $asOf = $asOf ?: date('Y-m-d');
        $open = self::openSql();
        $rows = $db->all(
            "SELECT * FROM (SELECT d.id, d.type, d.doc_no, d.date, d.due_date, d.total_cents, d.third_party,
                    COALESCE(t.name, d.customer_name) AS customer, COALESCE(t.nif, d.customer_nif) AS nif, ($open) AS open_cents
             FROM sales_docs d LEFT JOIN third_parties t ON t.id = d.third_party
             WHERE d.status = 'emitido' AND d.type IN ('FT','ND')" . ($party ? ' AND d.third_party = ?' : '') . ") x
             WHERE open_cents > 0 ORDER BY COALESCE(due_date, date), id",
            $party ? [$party] : []
        );
        foreach ($rows as &$r) {
            $due = $r['due_date'] ?: $r['date'];
            $r['days_overdue'] = max(0, (int) ((strtotime($asOf) - strtotime($due)) / 86400));
            $r['bucket'] = self::bucket($due, $asOf);
        }
        return $rows;
    }

    /** Escalão de antiguidade: a_vencer, d30, d60, d90, mais90 (dias depois do vencimento). */
    private static function bucket(string $due, string $asOf): string
    {
        $days = (int) ((strtotime($asOf) - strtotime($due)) / 86400);
        return match (true) {
            $days <= 0 => 'a_vencer',
            $days <= 30 => 'd30',
            $days <= 60 => 'd60',
            $days <= 90 => 'd90',
            default => 'mais90',
        };
    }

    /** Dívida por cliente com antiguidade. f: q (nome/NIF), overdue (só com valores vencidos), as_of. */
    public static function debtors(Db $db, array $f = []): array
    {
        $asOf = ($f['as_of'] ?? '') ?: date('Y-m-d');
        $by = [];
        $totals = ['open' => 0, 'a_vencer' => 0, 'd30' => 0, 'd60' => 0, 'd90' => 0, 'mais90' => 0, 'overdue' => 0];
        foreach (self::openDocs($db, null, $asOf) as $d) {
            $k = $d['third_party'] ?: 'cf';
            $by[$k] ??= ['third_party' => $d['third_party'], 'customer' => $d['customer'] ?: 'Consumidor final', 'nif' => $d['nif'], 'docs' => 0,
                'open' => 0, 'a_vencer' => 0, 'd30' => 0, 'd60' => 0, 'd90' => 0, 'mais90' => 0, 'overdue' => 0, 'oldest_due' => null, 'max_days' => 0];
            $r = $by[$k];
            $v = (int) $d['open_cents'];
            $r['docs']++;
            $r['open'] += $v;
            $r[$d['bucket']] += $v;
            if ($d['bucket'] !== 'a_vencer') {
                $r['overdue'] += $v;
            }
            $r['max_days'] = max($r['max_days'], $d['days_overdue']);
            $due = $d['due_date'] ?: $d['date'];
            $r['oldest_due'] = $r['oldest_due'] === null || $due < $r['oldest_due'] ? $due : $r['oldest_due'];
            $by[$k] = $r;
        }
        $q = mb_strtolower(trim((string) ($f['q'] ?? '')));
        $rows = array_values(array_filter($by, static fn($r) => ($q === '' || str_contains(mb_strtolower($r['customer']), $q) || str_contains((string) $r['nif'], $q))
            && (empty($f['overdue']) || $r['overdue'] > 0)));
        usort($rows, static fn($a, $b) => $b['overdue'] <=> $a['overdue'] ?: $b['open'] <=> $a['open']);
        foreach ($rows as $r) {
            foreach ($totals as $k => $_) {
                $totals[$k] += $r[$k];
            }
        }
        return ['as_of' => $asOf, 'rows' => $rows, 'totals' => $totals];
    }

    /** Extrato de conta corrente de um cliente (documentos de venda emitidos): saldo inicial, movimentos e saldo acumulado. */
    public static function statement(Db $db, int $party, string $from, string $to): array
    {
        if (!self::validDate($from) || !self::validDate($to) || $from > $to) {
            throw new UserError('Período inválido.');
        }
        $sign = "CASE WHEN type IN ('FT','ND','DC') THEN total_cents WHEN type IN ('NC','RC') THEN -total_cents ELSE 0 END";
        $base = "FROM sales_docs WHERE third_party = ? AND status = 'emitido' AND type IN ('FT','ND','NC','RC','DC')";
        $opening = (int) $db->value("SELECT COALESCE(SUM($sign),0) $base AND date < ?", [$party, $from]);
        $rows = $db->all("SELECT id, type, doc_no, date, due_date, total_cents, ($sign) AS amount $base AND date BETWEEN ? AND ? ORDER BY date, issued_at, id", [$party, $from, $to]);
        $bal = $opening;
        foreach ($rows as &$r) {
            $r['debit'] = max(0, (int) $r['amount']);
            $r['credit'] = max(0, -(int) $r['amount']);
            $bal += (int) $r['amount'];
            $r['balance'] = $bal;
            $r['type_name'] = self::TYPES[$r['type']]['name'];
        }
        unset($r);
        return ['from' => $from, 'to' => $to, 'opening' => $opening, 'closing' => $bal, 'rows' => $rows,
            'debit' => array_sum(array_column($rows, 'debit')), 'credit' => array_sum(array_column($rows, 'credit'))];
    }

    /** Ficha do cliente: dados, totais e faturas em dívida. */
    public static function customer(Db $db, int $party, int $year): array
    {
        $c = $db->one('SELECT * FROM third_parties WHERE id = ?', [$party]);
        if (!$c) {
            throw new UserError('Cliente não encontrado.');
        }
        $open = self::openDocs($db, $party);
        return [
            'customer' => $c,
            'invoiced' => (int) $db->value("SELECT COALESCE(SUM(CASE WHEN type = 'NC' THEN -total_cents ELSE total_cents END),0) FROM sales_docs WHERE third_party = ? AND status = 'emitido' AND type IN ('FT','FR','TV','ND','NC') AND substr(date,1,4) = ?", [$party, (string) $year]),
            'received' => (int) $db->value("SELECT COALESCE(SUM(total_cents),0) FROM sales_docs WHERE third_party = ? AND status = 'emitido' AND type IN ('RC','FR','TV') AND substr(date,1,4) = ?", [$party, (string) $year]),
            'open' => array_sum(array_column($open, 'open_cents')),
            'overdue' => array_sum(array_map(static fn($d) => $d['bucket'] === 'a_vencer' ? 0 : (int) $d['open_cents'], $open)),
            'open_docs' => $open,
            'last_docs' => $db->all("SELECT id, type, doc_no, status, date, total_cents FROM sales_docs WHERE third_party = ? ORDER BY date DESC, id DESC LIMIT 10", [$party]),
        ];
    }

    /** Numeração por tipo e série (para a página da empresa). */
    public static function series(Db $db): array
    {
        $rows = $db->all('SELECT * FROM doc_series ORDER BY series DESC, type');
        foreach ($rows as &$r) {
            $r['name'] = self::TYPES[$r['type']]['name'] ?? $r['type'];
            if (isset(array_flip(self::SHARED_COUNTER)[$r['type']]) && !$db->value('SELECT 1 FROM doc_series WHERE type = ? AND series = ?', [array_flip(self::SHARED_COUNTER)[$r['type']], $r['series']])) {
                $r['name'] = 'Guias de entrega e de transporte';
            }
        }
        return $rows;
    }

    /** Verifica a cadeia de hash de todas as séries. */
    public static function verifyChain(Db $db): array
    {
        $errors = [];
        $failures = [];
        $count = 0;
        $accepted = array_flip(Integrity::accepted($db));
        $acceptedCount = 0;
        $add = static function (string $key, string $record, string $message, array $extra = []) use (&$errors, &$failures, &$acceptedCount, $accepted): void {
            if (isset($accepted[$key])) {
                $acceptedCount++;
                return;
            }
            $errors[] = $message;
            $failures[] = ['key' => $key, 'record' => $record, 'message' => $message] + $extra;
        };
        foreach ($db->all('SELECT type, series FROM doc_series') as $s) {
            $prev = '';
            $expected = 1;
            $types = [$s['type']];
            foreach (self::SHARED_COUNTER as $t => $shared) {
                if ($shared === $s['type'] && !$db->value('SELECT 1 FROM doc_series WHERE type = ? AND series = ?', [$t, $s['series']])) {
                    $types[] = $t;
                }
            }
            $in = implode(',', array_fill(0, count($types), '?'));
            foreach ($db->all("SELECT * FROM sales_docs WHERE type IN ($in) AND series = ? AND number IS NOT NULL ORDER BY number", [...$types, $s['series']]) as $d) {
                $count++;
                if ((int) $d['number'] !== $expected++) {
                    $add("S:N:{$s['type']}:{$s['series']}:" . ($expected - 1) . ':' . $d['number'], 'doc_series#' . $s['type'] . '/' . $s['series'],
                        "Falta o número " . ($expected - 1) . " na série {$s['type']} {$s['series']}.");
                    $expected = (int) $d['number'] + 1;
                }
                $v = (int) ($d['hash_v'] ?? 1);
                $digest = $v >= 2 ? self::linesDigest($db->all('SELECT * FROM sales_doc_lines WHERE doc_id = ? ORDER BY line_no', [(int) $d['id']]), $db->all('SELECT invoice_id, amount_cents FROM sales_settlements WHERE receipt_id = ? ORDER BY invoice_id', [(int) $d['id']])) : '';
                $h = self::docHash($d['date'], $d['issued_at'], $d['doc_no'], (int) $d['total_cents'], (string) ($d['customer_nif'] ?? ''), $prev, $v, $digest);
                if ($h !== $d['hash']) {
                    $add('S:H:' . $d['id'] . ':' . substr(hash('sha256', $d['hash'] . '|' . $h), 0, 16), 'sales_docs#' . $d['id'],
                        "O documento {$d['doc_no']} foi alterado depois de emitido.", ['stored' => $d['hash'], 'computed' => $h]);
                }
                $prev = (string) $d['hash'];
            }
        }
        return ['ok' => !$errors, 'documents' => $count, 'errors' => $errors, 'failures' => $failures, 'accepted' => $acceptedCount];
    }

    /** Versão do hash dos documentos emitidos a partir de agora (2 = inclui as linhas e as liquidações). */
    public const HASH_VERSION = 2;

    /** Hash de um documento: versão 1 (antigos) sem as linhas; versão 2 com o resumo das linhas e das liquidações. */
    private static function docHash(string $date, string $issuedAt, string $docNo, int $total, string $nif, string $prev, int $version, string $linesDigest): string
    {
        $parts = [$date, $issuedAt, $docNo, (string) $total, $nif, $prev];
        if ($version >= 2) {
            $parts[] = 'v2:' . $linesDigest;
        }
        return hash('sha256', implode(';', $parts));
    }

    /** Resumo (SHA-256) das linhas de um documento: descrição, quantidades, preços, descontos, IVA, isenção, conta e valores. */
    private static function linesDigest(array $lines, ?array $settlements = null): string
    {
        $p = [];
        foreach ($lines as $l) {
            $p[] = implode(':', [$l['line_no'] ?? '', $l['description'], (int) $l['qty_milli'], (int) $l['price_cents'], (int) $l['discount_bp'], $l['vat_code'],
                (int) $l['vat_rate_bp'], (string) ($l['exemption'] ?? ''), $l['account'], (int) $l['net_cents'], (int) $l['vat_cents']])
                . ((int) ($l['withholding_bp'] ?? 0) ? ':w' . (int) $l['withholding_bp'] : '')
                . (($l['line_type'] ?? 'N') === 'D' ? ':D' . (int) $l['advance_doc_id'] : '');
        }
        $settlements ??= [];
        usort($settlements, static fn($a, $b) => (int) $a['invoice_id'] <=> (int) $b['invoice_id']);
        foreach ($settlements as $st) {
            $p[] = 'rc:' . (int) $st['invoice_id'] . ':' . (int) $st['amount_cents'];
        }
        return hash('sha256', implode('|', $p));
    }

    /** Resumo para o painel de vendas. */
    public static function summary(Db $db, int $year): array
    {
        $open = self::openSql();
        return [
            'invoiced' => (int) $db->value("SELECT COALESCE(SUM(CASE WHEN type = 'NC' THEN -total_cents ELSE total_cents END),0) FROM sales_docs WHERE status = 'emitido' AND type IN ('FT','FR','TV','ND','NC') AND substr(date,1,4) = ?", [(string) $year]),
            // só documentos com valor em dívida (um documento pago a mais não abate a dívida dos outros clientes; igual à lista de dívidas)
            'open' => (int) $db->value("SELECT COALESCE(SUM(MAX(o, 0)),0) FROM (SELECT ($open) AS o FROM sales_docs d WHERE d.status = 'emitido' AND d.type IN ('FT','ND'))"),
            'overdue' => (int) $db->value("SELECT COALESCE(SUM(MAX(o, 0)),0) FROM (SELECT ($open) AS o FROM sales_docs d WHERE d.status = 'emitido' AND d.type IN ('FT','ND') AND d.due_date < date('now','localtime'))"),
            'drafts' => (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'rascunho'"),
            'quotes_open' => (int) $db->value("SELECT COUNT(*) FROM sales_docs d WHERE d.type = 'OR' AND d.status = 'emitido' AND (d.due_date IS NULL OR d.due_date >= date('now','localtime')) AND NOT EXISTS (SELECT 1 FROM sales_docs x WHERE x.origin_id = d.id AND x.status <> 'anulado')
                AND NOT EXISTS (SELECT 1 FROM sales_doc_links l JOIN sales_docs x ON x.id = CASE WHEN l.a_id = d.id THEN l.b_id ELSE l.a_id END WHERE d.id IN (l.a_id, l.b_id) AND x.type IN ('FT','FR','TV') AND x.status = 'emitido')"),
        ];
    }
}
