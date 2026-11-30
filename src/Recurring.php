<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Avenças (faturas recorrentes) para serviços mensais, trimestrais, semestrais ou anuais.
 *
 * - Cada avença guarda o cliente, o tipo de documento (fatura ou fatura-recibo), as linhas, a periodicidade e a data da próxima fatura.
 * - As linhas são validadas como numa fatura (ensaio de gravação desfeito no fim) e o total fica guardado para os mapas.
 * - "Gerar" cria um documento por período em atraso (até 12 de cada vez), com a data indicada (hoje por omissão) e a próxima
 *   data avança na mesma transação: dois cliques ou dois utilizadores ao mesmo tempo não duplicam faturas.
 * - Os documentos nascem em rascunho; só são emitidos (numeração, e-Fatura, lançamento) quando o utilizador o pede,
 *   porque a emissão é irreversível. Se a emissão de um falhar, fica em rascunho e o erro é indicado.
 * - Nas descrições e observações {mes}, {ano} e {periodo} são substituídos pelo período faturado.
 */
final class Recurring
{
    public const TYPES = ['FT', 'FR'];
    public const FREQUENCIES = [1 => 'Mensal', 2 => 'Bimestral', 3 => 'Trimestral', 6 => 'Semestral', 12 => 'Anual'];
    public const MONTHS = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
    /** Máximo de períodos em atraso gerados por avença de cada vez. */
    public const MAX_PERIODS = 12;

    private static function validDate(string $d): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && checkdate((int) substr($d, 5, 2), (int) substr($d, 8, 2), (int) substr($d, 0, 4));
    }

    /** Soma meses a uma data mantendo o dia escolhido (31 passa a ser o último dia dos meses mais curtos). */
    public static function addMonths(string $date, int $months, int $day): string
    {
        $y = (int) substr($date, 0, 4);
        $m = (int) substr($date, 5, 2) + $months;
        $y += intdiv($m - 1, 12);
        $m = ($m - 1) % 12 + 1;
        $last = (int) date('t', mktime(0, 0, 0, $m, 1, $y));
        return sprintf('%04d-%02d-%02d', $y, $m, min(max(1, $day), $last));
    }

    /** Texto do período faturado: "novembro de 2026" ou "novembro de 2026 a janeiro de 2027". */
    public static function periodText(string $start, int $frequency): string
    {
        $name = static fn(string $d) => self::MONTHS[(int) substr($d, 5, 2) - 1] . ' de ' . substr($d, 0, 4);
        if ($frequency <= 1) {
            return $name($start);
        }
        return $name($start) . ' a ' . $name(self::addMonths(substr($start, 0, 8) . '01', $frequency - 1, 1));
    }

    /** Substitui {mes}, {ano} e {periodo} num texto. */
    public static function fill(string $text, string $start, int $frequency): string
    {
        return strtr($text, [
            '{mes}' => self::MONTHS[(int) substr($start, 5, 2) - 1],
            '{ano}' => substr($start, 0, 4),
            '{periodo}' => self::periodText($start, $frequency),
        ]);
    }

    /** Avenças com o cliente, o total, o n.º de documentos gerados e se estão por faturar em $asOf. */
    public static function list(Db $db, ?string $asOf = null): array
    {
        $asOf = $asOf ?: date('Y-m-d');
        $rows = $db->all(
            "SELECT r.*, t.name AS customer, t.nif, t.email,
                    (SELECT COUNT(*) FROM sales_docs d WHERE d.recurring_id = r.id AND d.status <> 'anulado') AS docs,
                    (SELECT COUNT(*) FROM sales_docs d WHERE d.recurring_id = r.id AND d.status = 'rascunho') AS drafts,
                    ld.doc_no AS last_doc_no, ld.date AS last_doc_date, ld.status AS last_doc_status
             FROM sales_recurring r JOIN third_parties t ON t.id = r.third_party LEFT JOIN sales_docs ld ON ld.id = r.last_doc_id
             ORDER BY r.active DESC, r.next_date, t.name"
        );
        foreach ($rows as &$r) {
            $r['lines'] = json_decode((string) $r['lines'], true) ?: [];
            $r['frequency_name'] = self::FREQUENCIES[(int) $r['frequency']] ?? ((int) $r['frequency'] . ' meses');
            $r['pending'] = self::pendingPeriods($r, $asOf);
            $r['finished'] = $r['end_date'] && $r['next_date'] > $r['end_date'];
        }
        return $rows;
    }

    /** N.º de períodos por faturar até $asOf (0 se inativa ou terminada). */
    private static function pendingPeriods(array $r, string $asOf): int
    {
        if (!(int) $r['active']) {
            return 0;
        }
        $n = 0;
        $d = (string) $r['next_date'];
        while ($d <= $asOf && (!$r['end_date'] || $d <= $r['end_date']) && $n < 999) {
            $n++;
            $d = self::addMonths($d, (int) $r['frequency'], (int) $r['day']);
        }
        return $n;
    }

    public static function get(Db $db, int $id): array
    {
        $r = $db->one('SELECT r.*, t.name AS customer, t.nif, t.email FROM sales_recurring r JOIN third_parties t ON t.id = r.third_party WHERE r.id = ?', [$id]);
        if (!$r) {
            throw new UserError('Avença não encontrada.');
        }
        $r['lines'] = json_decode((string) $r['lines'], true) ?: [];
        $r['frequency_name'] = self::FREQUENCIES[(int) $r['frequency']] ?? '';
        $r['pending'] = self::pendingPeriods($r, date('Y-m-d'));
        $r['history'] = $db->all("SELECT id, type, doc_no, date, status, total_cents, notes FROM sales_docs WHERE recurring_id = ? ORDER BY date DESC, id DESC LIMIT 36", [$id]);
        return $r;
    }

    /** Resumo para o Painel: avenças por faturar hoje, rascunhos gerados por emitir e faturação mensal recorrente. */
    public static function summary(Db $db, ?string $asOf = null): array
    {
        $asOf = $asOf ?: date('Y-m-d');
        $due = 0;
        $periods = 0;
        $monthly = 0;
        foreach ($db->all('SELECT * FROM sales_recurring WHERE active = 1') as $r) {
            $p = self::pendingPeriods($r, $asOf);
            $due += $p > 0 ? 1 : 0;
            $periods += $p;
            if (!$r['end_date'] || $r['end_date'] >= $asOf) {
                $monthly += intdiv((int) $r['total_cents'] + intdiv((int) $r['frequency'], 2), max(1, (int) $r['frequency']));
            }
        }
        return [
            'due' => $due, 'periods' => $periods, 'monthly_cents' => $monthly,
            'drafts' => (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE recurring_id IS NOT NULL AND status = 'rascunho'"),
            'active' => (int) $db->value('SELECT COUNT(*) FROM sales_recurring WHERE active = 1'),
        ];
    }

    /** Dados de um documento de venda para o período que começa em $start. */
    private static function docData(array $r, array $lines, string $docDate, string $start): array
    {
        $f = (int) $r['frequency'];
        $doc = [
            'type' => $r['doc_type'],
            'date' => $docDate,
            'third_party' => (int) $r['third_party'],
            'notes' => trim(self::fill((string) ($r['notes'] ?? ''), $start, $f)),
            'lines' => array_map(static fn($l) => ['description' => self::fill((string) ($l['description'] ?? ''), $start, $f)] + $l, $lines),
        ];
        if ($r['doc_type'] === 'FR') {
            $doc['payment_method'] = $r['payment_method'] ?: 'TB';
        } elseif ($r['payment_method']) {
            $doc['payment_method'] = $r['payment_method'];
        }
        if ($r['doc_type'] === 'FT' && $r['due_days'] !== null && $r['due_days'] !== '') {
            $doc['due_date'] = date('Y-m-d', strtotime($docDate . ' +' . (int) $r['due_days'] . ' days'));
        }
        return $doc;
    }

    /**
     * Grava uma avença. As linhas são validadas por um ensaio de gravação de um rascunho (desfeito no fim),
     * com as mesmas regras de uma fatura (cliente, IVA, motivo de isenção, unidade, conta de rendimentos).
     */
    public static function save(Db $db, array $d): array
    {
        $id = !empty($d['id']) ? (int) $d['id'] : null;
        $name = trim((string) ($d['name'] ?? ''));
        if ($name === '') {
            throw new UserError('Dê um nome à avença (por exemplo, "Avença mensal de contabilidade").');
        }
        $party = (int) ($d['third_party'] ?? 0);
        if (!$party || !$db->value('SELECT 1 FROM third_parties WHERE id = ?', [$party])) {
            throw new UserError('Escolha o cliente da avença.');
        }
        $type = (string) ($d['doc_type'] ?? 'FT');
        if (!in_array($type, self::TYPES, true)) {
            throw new UserError('A avença gera faturas ou faturas-recibo.');
        }
        $freq = (int) ($d['frequency'] ?? 1);
        if (!isset(self::FREQUENCIES[$freq])) {
            throw new UserError('Periodicidade inválida.');
        }
        $next = (string) ($d['next_date'] ?? '');
        if (!self::validDate($next)) {
            throw new UserError('Indique a data da próxima fatura.');
        }
        $end = trim((string) ($d['end_date'] ?? ''));
        if ($end !== '' && (!self::validDate($end) || $end < $next)) {
            throw new UserError('A data de fim tem de ser igual ou posterior à da próxima fatura.');
        }
        $dueDays = trim((string) ($d['due_days'] ?? ''));
        if ($dueDays !== '' && (!ctype_digit($dueDays) || (int) $dueDays > 365)) {
            throw new UserError('O prazo de pagamento é um número de dias entre 0 e 365.');
        }
        $method = (string) ($d['payment_method'] ?? '');
        if ($method !== '' && !isset(Sales::PAYMENT_METHODS[$method])) {
            throw new UserError('Meio de pagamento inválido.');
        }
        $lines = is_string($d['lines'] ?? null) ? (json_decode($d['lines'], true) ?: []) : (array) ($d['lines'] ?? []);
        $clean = [];
        foreach ($lines as $l) {
            $l = array_intersect_key((array) $l, array_flip(['item_id', 'description', 'qty', 'price', 'discount', 'vat_code', 'exemption', 'withholding', 'unit']));
            if (trim((string) ($l['description'] ?? '')) === '' && empty($l['item_id']) && trim((string) ($l['price'] ?? '')) === '') {
                continue;
            }
            $clean[] = array_map(static fn($v) => is_string($v) ? trim($v) : $v, $l);
        }
        if (!$clean) {
            throw new UserError('Acrescente pelo menos uma linha (serviço e preço).');
        }
        $day = (int) ($d['day'] ?? 0) ?: (int) substr($next, 8, 2);
        $row = [
            'name' => $name, 'third_party' => $party, 'doc_type' => $type, 'lines' => json_encode($clean, JSON_UNESCAPED_UNICODE),
            'frequency' => $freq, 'day' => min(31, max(1, $day)), 'next_date' => $next, 'end_date' => $end ?: null,
            'due_days' => $dueDays === '' ? null : (int) $dueDays, 'payment_method' => $method ?: null,
            'notes' => trim((string) ($d['notes'] ?? '')) ?: null,
            'active' => !isset($d['active']) || ($d['active'] && $d['active'] !== 'false' && $d['active'] !== '0') ? 1 : 0,
        ];
        $row['total_cents'] = self::trial($db, $row, $clean);
        return $db->transaction(static function () use ($db, $id, $row) {
            if ($id) {
                if (!$db->value('SELECT 1 FROM sales_recurring WHERE id = ?', [$id])) {
                    throw new UserError('Avença não encontrada.');
                }
                $sets = implode(', ', array_map(static fn($k) => "$k = ?", array_keys($row)));
                $db->run("UPDATE sales_recurring SET $sets WHERE id = ?", [...array_values($row), $id]);
                $db->audit('avenca.alterada', ['id' => $id, 'nome' => $row['name']]);
            } else {
                $id = $db->insert('sales_recurring', $row);
                $db->audit('avenca.criada', ['id' => $id, 'nome' => $row['name']]);
            }
            return self::get($db, $id);
        });
    }

    /** Ensaio: grava um rascunho com as linhas e desfaz tudo; devolve o total (ou lança o erro de validação da fatura). */
    private static function trial(Db $db, array $r, array $lines): int
    {
        $total = 0;
        try {
            $db->transaction(static function () use ($db, $r, $lines, &$total) {
                $doc = Sales::save($db, self::docData($r, $lines, max(date('Y-m-d'), $r['next_date']), $r['next_date']));
                $total = (int) $doc['total_cents'];
                throw new TrialRollback();
            });
        } catch (TrialRollback) {
            // ensaio desfeito
        }
        return $total;
    }

    public static function delete(Db $db, int $id): void
    {
        $db->transaction(static function () use ($db, $id) {
            $r = $db->one('SELECT name FROM sales_recurring WHERE id = ?', [$id]);
            if (!$r) {
                throw new UserError('Avença não encontrada.');
            }
            $db->run('UPDATE sales_docs SET recurring_id = NULL WHERE recurring_id = ?', [$id]);
            $db->run('DELETE FROM sales_recurring WHERE id = ?', [$id]);
            $db->audit('avenca.apagada', ['id' => $id, 'nome' => $r['name']]);
        });
    }

    /**
     * Gera os documentos das avenças por faturar até à data $d['date'] (hoje por omissão), que é também a data dos documentos.
     * $d['ids']: só estas avenças. $d['issue']: emitir logo os documentos gerados (irreversível).
     * Devolve os documentos criados e os erros (por avença; as restantes continuam).
     */
    public static function generate(Db $db, array $d = []): array
    {
        $date = (string) (($d['date'] ?? '') ?: date('Y-m-d'));
        if (!self::validDate($date)) {
            throw new UserError('Data inválida.');
        }
        if ($date > date('Y-m-d')) {
            throw new UserError('As avenças geram-se com a data de hoje ou anterior (um documento fiscal não pode ter data futura).');
        }
        $ids = is_string($d['ids'] ?? null) ? array_filter(array_map('intval', explode(',', $d['ids']))) : array_map('intval', (array) ($d['ids'] ?? []));
        $issue = !empty($d['issue']) && $d['issue'] !== 'false' && $d['issue'] !== '0';
        $where = 'active = 1 AND next_date <= ? AND (end_date IS NULL OR next_date <= end_date)';
        $params = [$date];
        if ($ids) {
            $where .= ' AND id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
            $params = [...$params, ...$ids];
        }
        $created = [];
        $errors = [];
        foreach ($db->all("SELECT id, name FROM sales_recurring WHERE $where ORDER BY next_date, id", $params) as $ref) {
            for ($i = 0; $i < self::MAX_PERIODS; $i++) {
                try {
                    $doc = $db->transaction(static function () use ($db, $ref, $date) {
                        // relê dentro da transação: outro utilizador pode ter gerado este período entretanto
                        $r = $db->one('SELECT * FROM sales_recurring WHERE id = ?', [(int) $ref['id']]);
                        if (!$r || !(int) $r['active'] || $r['next_date'] > $date || ($r['end_date'] && $r['next_date'] > $r['end_date'])) {
                            return null;
                        }
                        $start = (string) $r['next_date'];
                        $doc = Sales::save($db, self::docData($r, json_decode((string) $r['lines'], true) ?: [], $date, $start));
                        $db->run('UPDATE sales_docs SET recurring_id = ? WHERE id = ?', [(int) $r['id'], (int) $doc['id']]);
                        $db->run('UPDATE sales_recurring SET next_date = ?, last_doc_id = ? WHERE id = ?',
                            [self::addMonths($start, (int) $r['frequency'], (int) $r['day']), (int) $doc['id'], (int) $r['id']]);
                        $db->audit('avenca.gerada', ['avenca' => (int) $r['id'], 'documento' => (int) $doc['id'], 'periodo' => self::periodText($start, (int) $r['frequency'])]);
                        return ['period' => self::periodText($start, (int) $r['frequency'])] + $doc;
                    });
                } catch (UserError $e) {
                    $errors[] = ['recurring_id' => (int) $ref['id'], 'name' => $ref['name'], 'message' => $e->getMessage()];
                    break;
                }
                if ($doc === null) {
                    break;
                }
                $item = ['id' => (int) $doc['id'], 'recurring_id' => (int) $ref['id'], 'name' => $ref['name'], 'period' => $doc['period'],
                    'customer' => $doc['party_name'] ?? '', 'type' => $doc['type'], 'total_cents' => (int) $doc['total_cents'], 'status' => 'rascunho', 'doc_no' => null];
                if ($issue) {
                    try {
                        $issued = Sales::issue($db, (int) $doc['id']);
                        $item['status'] = 'emitido';
                        $item['doc_no'] = $issued['doc_no'];
                    } catch (UserError $e) {
                        $errors[] = ['recurring_id' => (int) $ref['id'], 'name' => $ref['name'], 'doc_id' => (int) $doc['id'],
                            'message' => 'Ficou em rascunho: ' . $e->getMessage()];
                    }
                }
                $created[] = $item;
            }
        }
        return ['date' => $date, 'created' => $created, 'errors' => $errors];
    }

    /** Emite os rascunhos gerados pelas avenças (todos ou os indicados). */
    public static function issueDrafts(Db $db, array $docIds = []): array
    {
        $sql = "SELECT d.id, r.name FROM sales_docs d LEFT JOIN sales_recurring r ON r.id = d.recurring_id WHERE d.recurring_id IS NOT NULL AND d.status = 'rascunho'";
        $params = [];
        if ($docIds) {
            $sql .= ' AND d.id IN (' . implode(',', array_fill(0, count($docIds), '?')) . ')';
            $params = array_map('intval', $docIds);
        }
        $issued = [];
        $errors = [];
        foreach ($db->all($sql . ' ORDER BY d.date, d.id', $params) as $r) {
            try {
                $doc = Sales::issue($db, (int) $r['id']);
                $issued[] = ['id' => (int) $r['id'], 'doc_no' => $doc['doc_no'], 'name' => $r['name'], 'total_cents' => (int) $doc['total_cents']];
            } catch (UserError $e) {
                $errors[] = ['doc_id' => (int) $r['id'], 'name' => $r['name'], 'message' => $e->getMessage()];
            }
        }
        return ['issued' => $issued, 'errors' => $errors];
    }
}

/** Sinal interno para desfazer o ensaio de gravação de uma avença. */
final class TrialRollback extends \RuntimeException
{
}
