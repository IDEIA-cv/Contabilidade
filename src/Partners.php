<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Sócios e capital (v0.19, fase 2 do Código das Sociedades Comerciais, DL 2/2019).
 *
 * - Registo simples de sócios: nome, NIF, quota ou n.º de ações, valor nominal, realizado, entrada e saída. Base para os
 *   dividendos por sócio e a lista de presenças das atas (art. 63.º, n.º 2, c)). Não substitui o livro de registo de
 *   ações das sociedades anónimas (art. 261.º).
 * - Avisos dos mínimos legais (regras com data do pacote cv-sociedades-2019): quota ≥ 100$ divisível por 1$ (185.º,
 *   n.º 2), ação ≥ 1.000$ (237.º, n.º 2), entradas diferidas (176.º, n.º 2; 238.º, n.º 2), sócio único (228.º).
 * - Capital pela contabilidade: subscrito = saldo credor de 51; por realizar = saldo devedor de 261 + 262 (169.º, b)).
 * - Operações de capital: subscrição (261 / 51), realização (banco / 261) e incorporação de reservas (551, 552 ou 56 /
 *   51, art. 98.º), que atualizam o capital social e o realizado dos dados legais.
 * - Sócios e partes relacionadas: cada sócio fica ligado a um terceiro marcado "parte relacionada"; os movimentos com
 *   esses terceiros listam-se por exercício (72.º, n.º 3, f)) e, numa sociedade unipessoal, os que não têm documento
 *   anexado são assinalados (230.º, n.os 2 e 3: negócios com o sócio único sempre por escrito, sob pena de nulidade).
 */
final class Partners
{
    /** Subcontas de sócios do SNCRF acrescentadas na v19 (os códigos ficam a confirmar com o contabilista). */
    public const ACCOUNTS = [
        '253' => 'Participantes de capital (suprimentos)',
        '262' => 'Quotas não liberadas',
        '263' => 'Adiantamentos por conta de lucros',
        '265' => 'Lucros disponíveis',
    ];

    /**
     * v19: acrescenta as subcontas que faltam ao plano, só quando o código está livre e a conta-mãe (25 ou 26) já é uma
     * conta de grupo (para não transformar uma conta de movimento com saldo numa conta-mãe).
     */
    public static function migrateV19(Db $db): void
    {
        foreach (self::ACCOUNTS as $code => $name) {
            $code = (string) $code;
            $parent = substr($code, 0, 2);
            if ($db->value('SELECT 1 FROM accounts WHERE code = ?', [$code])
                || !$db->value('SELECT 1 FROM accounts WHERE code = ?', [$parent])
                || !$db->value('SELECT 1 FROM accounts WHERE parent = ?', [$parent])) {
                continue;
            }
            $db->insert('accounts', ['code' => $code, 'name' => $name, 'parent' => Ledger::parentOf($db, $code), 'class' => 2, 'level' => strlen($code)]);
        }
    }

    // ------------------------------------------------------------------ sócios

    /** Sócios (atuais primeiro), com a percentagem do capital entre os sócios atuais. */
    public static function list(Db $db, ?string $date = null): array
    {
        $date ??= date('Y-m-d');
        $rows = $db->all('SELECT p.*, t.name AS party_name FROM partners p LEFT JOIN third_parties t ON t.id = p.third_party
            ORDER BY (p.until IS NOT NULL AND p.until < ?), p.nominal_cents DESC, p.name', [$date]);
        $total = 0;
        foreach ($rows as &$r) {
            $r['current'] = self::isCurrent($r, $date);
            if ($r['current']) {
                $total += (int) $r['nominal_cents'];
            }
        }
        unset($r);
        foreach ($rows as &$r) {
            $r['share_bp'] = $r['current'] && $total > 0 ? intdiv((int) $r['nominal_cents'] * 10000 + intdiv($total, 2), $total) : null;
        }
        unset($r);
        return $rows;
    }

    private static function isCurrent(array $p, string $date): bool
    {
        return ($p['since'] === null || $p['since'] === '' || $p['since'] <= $date) && ($p['until'] === null || $p['until'] === '' || $p['until'] >= $date);
    }

    /** Sócios a uma data (para os dividendos: os sócios à data da deliberação). */
    public static function current(Db $db, string $date): array
    {
        return array_values(array_filter(self::list($db, $date), static fn($p) => $p['current']));
    }

    /**
     * Grava um sócio. Cada sócio fica ligado a um terceiro marcado como parte relacionada (criado se não houver um com o
     * mesmo NIF), para os dividendos (264) e os suprimentos (253) saírem por sócio.
     */
    public static function save(Db $db, array $in): array
    {
        return $db->transaction(static function () use ($db, $in) {
            $id = (int) ($in['id'] ?? 0);
            if ($id && !$db->value('SELECT 1 FROM partners WHERE id = ?', [$id])) {
                throw new UserError('Sócio não encontrado.');
            }
            $name = trim(preg_replace('/\s+/', ' ', (string) ($in['name'] ?? '')) ?? '');
            if ($name === '') {
                throw new UserError('Indique o nome do sócio.');
            }
            $nif = preg_replace('/\D/', '', (string) ($in['nif'] ?? '')) ?? '';
            if ($nif !== '' && strlen($nif) !== 9) {
                throw new UserError('O NIF deve ter 9 dígitos.');
            }
            $nominal = self::cents($in['nominal'] ?? '', 'Valor nominal');
            if ($nominal !== null && $nominal < 0) {
                throw new UserError('O valor nominal não pode ser negativo.');
            }
            if ($nominal === null || $nominal === 0) {
                throw new UserError('Indique o valor nominal da quota (ou do conjunto das ações).');
            }
            $paid = self::cents($in['paid'] ?? '', 'Realizado') ?? $nominal;
            if ($paid < 0 || $paid > $nominal) {
                throw new UserError('O valor realizado tem de estar entre 0 e o valor nominal.');
            }
            $shares = trim((string) ($in['shares'] ?? ''));
            if ($shares !== '' && (!ctype_digit($shares) || (int) $shares <= 0)) {
                throw new UserError('O n.º de ações é um número inteiro positivo.');
            }
            $since = self::date($in['since'] ?? '', 'Sócio desde');
            $until = self::date($in['until'] ?? '', 'Saiu em');
            if ($since !== null && $until !== null && $until < $since) {
                throw new UserError('A data de saída é anterior à data de entrada.');
            }
            $party = self::partyFor($db, $id, $name, $nif);
            $row = ['name' => $name, 'nif' => $nif !== '' ? $nif : null, 'third_party' => $party, 'shares' => $shares !== '' ? (int) $shares : null,
                'nominal_cents' => $nominal, 'paid_cents' => $paid, 'since' => $since, 'until' => $until,
                'notes' => ($n = mb_substr(trim((string) ($in['notes'] ?? '')), 0, 300)) !== '' ? $n : null];
            if ($id) {
                $sets = implode(',', array_map(static fn($k) => "$k = ?", array_keys($row)));
                $db->run("UPDATE partners SET $sets WHERE id = ?", [...array_values($row), $id]);
            } else {
                $id = $db->insert('partners', $row);
            }
            $db->audit('socio.gravado', ['id' => $id, 'name' => $name, 'nominal' => $nominal, 'paid' => $paid]);
            return ['id' => $id, 'warnings' => self::warnings($db)];
        });
    }

    public static function delete(Db $db, int $id): void
    {
        $p = $db->one('SELECT * FROM partners WHERE id = ?', [$id]);
        if (!$p) {
            throw new UserError('Sócio não encontrado.');
        }
        $db->run('DELETE FROM partners WHERE id = ?', [$id]);
        $db->audit('socio.apagado', ['id' => $id, 'name' => $p['name']]);
    }

    /** Terceiro do sócio: o que já tinha, um com o mesmo NIF, ou um novo (tipo "Outro"). Fica marcado como parte relacionada. */
    private static function partyFor(Db $db, int $id, string $name, string $nif): int
    {
        $tp = $id ? (int) ($db->value('SELECT third_party FROM partners WHERE id = ?', [$id]) ?? 0) : 0;
        if (!$tp && $nif !== '') {
            $tp = (int) ($db->value('SELECT id FROM third_parties WHERE nif = ? ORDER BY id LIMIT 1', [$nif]) ?? 0);
        }
        if (!$tp) {
            $tp = $db->insert('third_parties', ['name' => $name, 'nif' => $nif !== '' ? $nif : null, 'kind' => 'O', 'country' => 'CV', 'related' => 1]);
        } else {
            $db->run('UPDATE third_parties SET related = 1 WHERE id = ?', [$tp]);
        }
        return $tp;
    }

    /** Avisos legais sobre os sócios e o capital (não bloqueiam). */
    public static function warnings(Db $db, ?string $date = null): array
    {
        $date ??= date('Y-m-d');
        $form = Company::legal($db)['legal_form'];
        if (!Company::isSociety($form)) {
            return [];
        }
        $partners = self::current($db, $date);
        if (!$partners) {
            return [];
        }
        $rule = static fn(string $k) => FiscalParams::get($db, $k, $date);
        $out = [];
        $sa = $form === 'sa';
        if ($form === 'unipessoal' && count($partners) !== 1) {
            $out[] = 'Uma sociedade unipessoal por quotas tem um único sócio (art. 228.º do Código das Sociedades Comerciais); há ' . count($partners) . ' sócios registados.';
        }
        $qMin = $rule('quota_min_cents');
        $sMin = $rule('share_min_cents');
        $defMax = $rule($sa ? 'deferral_max_sa_bp' : 'deferral_max_lda_bp');
        $years = $rule('deferral_years_lda');
        $total = 0;
        foreach ($partners as $p) {
            $nom = (int) $p['nominal_cents'];
            $paid = (int) $p['paid_cents'];
            $total += $nom;
            if (!$sa) {
                if ($qMin !== null && $nom < (int) $qMin) {
                    $out[] = "{$p['name']}: a quota de " . Money::format($nom) . ' é inferior ao mínimo de ' . Money::format((int) $qMin) . ' (art. 185.º, n.º 2).';
                }
                if ($nom % 100 !== 0) {
                    $out[] = "{$p['name']}: o valor da quota tem de ser divisível por 1$00 (art. 185.º, n.º 2).";
                }
            } elseif ($p['shares']) {
                $each = intdiv($nom, (int) $p['shares']);
                if ($nom % (int) $p['shares'] !== 0) {
                    $out[] = "{$p['name']}: o valor nominal não se divide por igual pelas {$p['shares']} ações (todas as ações têm o mesmo valor nominal, art. 237.º, n.º 2).";
                } elseif ($sMin !== null && $each < (int) $sMin) {
                    $out[] = "{$p['name']}: cada ação vale " . Money::format($each) . ', abaixo do mínimo de ' . Money::format((int) $sMin) . ' (art. 237.º, n.º 2).';
                }
            }
            if ($defMax !== null && $paid < $nom && ($nom - $paid) * 10000 > $nom * (int) $defMax) {
                $out[] = "{$p['name']}: falta realizar " . Money::format($nom - $paid) . ', mais do que ' . self::pct((int) $defMax) . ' do valor nominal pode ser diferido (art. ' . ($sa ? '238.º' : '176.º') . ', n.º 2).';
            }
            if (!$sa && $years !== null && $paid < $nom && $p['since'] && date('Y-m-d', strtotime($p['since'] . ' +' . (int) $years . ' years')) < $date) {
                $out[] = "{$p['name']}: a entrada está por realizar há mais de {$years} anos (art. 176.º, n.º 2).";
            }
        }
        $cap = Company::legal($db)['capital'];
        if ($cap !== null && $total !== $cap) {
            $out[] = 'A soma das quotas ou ações dos sócios (' . Money::format($total) . ') é diferente do capital social nos dados legais (' . Money::format($cap) . ').';
        }
        return $out;
    }

    // ------------------------------------------------------------------ capital pela contabilidade

    /**
     * Capital subscrito (saldo credor de 51), por realizar (saldo devedor de 261 + 262) e realizado, no exercício
     * indicado (saldos com abertura). Compara com os dados legais.
     */
    public static function ledgerCapital(Db $db, int $year): array
    {
        $leaf = Reports::leafBalances($db, $year, 1, 12, true);
        $sum = static function (string $prefix) use ($leaf): int {
            $t = 0;
            foreach ($leaf as $acc => $bal) {
                if (str_starts_with((string) $acc, $prefix)) {
                    $t += (int) $bal;
                }
            }
            return $t;
        };
        $subscribed = -$sum('51');
        $unpaid = max(0, $sum('261') + $sum('262'));
        $l = Company::legal($db);
        return ['year' => $year, 'subscribed' => $subscribed, 'unpaid' => $unpaid, 'paid' => $subscribed - $unpaid,
            'legal_capital' => $l['capital'], 'legal_paid' => $l['capital_paid'] ?? $l['capital']];
    }

    /**
     * Operação de capital (art. 28 da análise):
     *  - subscricao: 261 a débito, 51 a crédito (capital social aumenta, realizado fica igual);
     *  - realizacao: conta de caixa/banco a débito, 261 a crédito (realizado aumenta);
     *  - incorporacao: 551, 552 ou 56 a débito, 51 a crédito (capital e realizado aumentam; art. 98.º, só com reservas
     *    disponíveis, e a reserva legal só pelo art. 255.º, d)).
     * Opcionalmente, soma o valor à quota do sócio indicado. Atualiza os dados legais.
     */
    public static function capitalOperation(Db $db, array $in): array
    {
        return $db->transaction(static function () use ($db, $in) {
            if (!Company::isSociety(Company::legal($db)['legal_form'])) {
                throw new UserError('As operações de capital são para sociedades (indique a forma jurídica em Empresa e cópias → Dados legais).');
            }
            $kind = (string) ($in['kind'] ?? '');
            $date = self::date($in['date'] ?? '', 'Data') ?? throw new UserError('Indique a data.');
            $amount = self::cents($in['amount'] ?? '', 'Valor');
            if ($amount === null || $amount <= 0) {
                throw new UserError('Indique o valor.');
            }
            $ref = mb_substr(trim((string) ($in['document'] ?? '')), 0, 60);
            $partnerId = (int) ($in['partner_id'] ?? 0);
            $partner = $partnerId ? $db->one('SELECT * FROM partners WHERE id = ?', [$partnerId]) : null;
            if ($partnerId && !$partner) {
                throw new UserError('Sócio não encontrado.');
            }
            $year = (int) substr($date, 0, 4);
            $leaf = $db->value('SELECT 1 FROM fiscal_years WHERE year = ?', [$year]) ? Reports::leafBalances($db, $year, 1, 12, true) : [];
            $tp = $partner['third_party'] ?? null;
            $l = Company::legal($db);
            $cap = $l['capital'] ?? 0;
            $paid = $l['capital_paid'] ?? $cap;
            foreach (['51', '261'] as $acc) {
                if (!Ledger::isMovementAccount($db, $acc)) {
                    throw new UserError("A conta {$acc} tem de existir e ser de movimento.");
                }
            }
            switch ($kind) {
                case 'subscricao':
                    $lines = [['account' => '261', 'debit_cents' => $amount, 'credit_cents' => 0, 'third_party' => $tp, 'description' => 'Capital subscrito'],
                        ['account' => '51', 'debit_cents' => 0, 'credit_cents' => $amount, 'description' => 'Capital subscrito']];
                    $desc = 'Subscrição de capital';
                    $cap += $amount;
                    if ($partner) {
                        $db->run('UPDATE partners SET nominal_cents = nominal_cents + ? WHERE id = ?', [$amount, $partnerId]);
                    }
                    break;
                case 'realizacao':
                    $cash = preg_replace('/\D/', '', (string) ($in['cash_account'] ?? '')) ?? '';
                    if (!preg_match('/^1[12]/', $cash) || !Ledger::isMovementAccount($db, $cash)) {
                        throw new UserError('Escolha a conta bancária (12…) ou de caixa (11…) onde entrou o dinheiro. As entradas em dinheiro são depositadas numa conta em nome da sociedade (art. 177.º, n.º 1).');
                    }
                    $due = (int) ($leaf['261'] ?? 0);
                    if ($amount > $due) {
                        throw new UserError('O valor é maior do que o capital subscrito por realizar na conta 261 (' . Money::format(max(0, $due)) . ').');
                    }
                    if ($partner && $amount > (int) $partner['nominal_cents'] - (int) $partner['paid_cents']) {
                        throw new UserError('O valor é maior do que falta realizar na quota de ' . $partner['name'] . '.');
                    }
                    $lines = [['account' => $cash, 'debit_cents' => $amount, 'credit_cents' => 0, 'description' => 'Realização de capital'],
                        ['account' => '261', 'debit_cents' => 0, 'credit_cents' => $amount, 'third_party' => $tp, 'description' => 'Realização de capital']];
                    $desc = 'Realização de capital';
                    $paid += $amount;
                    if ($partner) {
                        $db->run('UPDATE partners SET paid_cents = paid_cents + ? WHERE id = ?', [$amount, $partnerId]);
                    }
                    break;
                case 'incorporacao':
                    $from = (string) ($in['from_account'] ?? '');
                    if (!in_array($from, ['551', '552', '56'], true) || !Ledger::isMovementAccount($db, $from)) {
                        throw new UserError('Escolha a reserva a incorporar: 551 (reserva legal), 552 (outras reservas) ou 56 (resultados transitados).');
                    }
                    $avail = -(int) ($leaf[$from] ?? 0);
                    if ($amount > $avail) {
                        throw new UserError("A conta {$from} só tem " . Money::format(max(0, $avail)) . ' disponível para incorporar (art. 98.º do Código das Sociedades Comerciais).');
                    }
                    $lines = [['account' => $from, 'debit_cents' => $amount, 'credit_cents' => 0, 'description' => 'Incorporação de reservas'],
                        ['account' => '51', 'debit_cents' => 0, 'credit_cents' => $amount, 'description' => 'Aumento de capital por incorporação de reservas']];
                    $desc = 'Aumento de capital por incorporação de reservas';
                    $cap += $amount;
                    $paid += $amount;
                    if ($partner) {
                        $db->run('UPDATE partners SET nominal_cents = nominal_cents + ?, paid_cents = paid_cents + ? WHERE id = ?', [$amount, $amount, $partnerId]);
                    }
                    break;
                default:
                    throw new UserError('Operação de capital desconhecida.');
            }
            $e = Ledger::saveEntry($db, ['date' => $date, 'journal' => 'DIV', 'description' => $desc . ($partner ? ' — ' . $partner['name'] : ''), 'document' => $ref !== '' ? $ref : null,
                'source' => 'capital', 'validate' => true, 'lines' => $lines]);
            $db->setMeta('company_capital_cents', (string) $cap);
            $db->setMeta('company_capital_paid_cents', $paid !== $cap ? (string) $paid : null);
            $db->audit('capital.' . $kind, ['valor' => $amount, 'lancamento' => $e['id'], 'socio' => $partnerId ?: null]);
            return ['entry' => $e['id'], 'capital' => $cap, 'capital_paid' => $paid, 'warnings' => self::warnings($db)];
        });
    }

    // ------------------------------------------------------------------ sócios e partes relacionadas

    /**
     * Movimentos do exercício com terceiros marcados como sócio / parte relacionada (72.º, n.º 3, f)). Numa sociedade
     * unipessoal, um lançamento com o sócio único sem documento anexado fica assinalado (230.º, n.º 2).
     */
    public static function relatedMovements(Db $db, int $year): array
    {
        $rows = $db->all("SELECT e.id, e.journal, e.number, e.date, e.description, e.document, t.id AS party_id, t.name AS party,
                SUM(l.debit_cents) AS debit_cents, SUM(l.credit_cents) AS credit_cents,
                (SELECT COUNT(*) FROM entry_attachments a WHERE a.entry_id = e.id) AS attachments
            FROM entry_lines l JOIN entries e ON e.id = l.entry_id JOIN third_parties t ON t.id = l.third_party
            WHERE t.related = 1 AND e.fiscal_year = ? AND e.status = 'validado'
            GROUP BY e.id, t.id ORDER BY e.date, e.id", [$year]);
        $single = Company::legal($db)['legal_form'] === 'unipessoal';
        foreach ($rows as &$r) {
            $r['missing_document'] = $single && (int) $r['attachments'] === 0;
        }
        unset($r);
        return ['year' => $year, 'unipessoal' => $single, 'rows' => $rows,
            'missing' => count(array_filter($rows, static fn($r) => $r['missing_document']))];
    }

    // ------------------------------------------------------------------ auxiliares

    private static function cents(mixed $v, string $label): ?int
    {
        $raw = trim((string) $v);
        if ($raw === '') {
            return null;
        }
        try {
            return Money::toCents($raw);
        } catch (\Throwable) {
            throw new UserError("Valor inválido em \"{$label}\".");
        }
    }

    private static function date(mixed $v, string $label): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (preg_match('#^(\d{2})/(\d{2})/(\d{4})$#', $v, $m)) {
            $v = "{$m[3]}-{$m[2]}-{$m[1]}";
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw new UserError("Data inválida em \"{$label}\".");
        }
        return $v;
    }

    private static function pct(int $bp): string
    {
        return rtrim(rtrim(number_format($bp / 100, 2, ',', ''), '0'), ',') . '%';
    }
}
