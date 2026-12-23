<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Aplicação de resultados (v0.19, fase 2 do Código das Sociedades Comerciais, DL 2/2019).
 *
 * Depois de fechar o exercício N e abrir N+1 (o resultado passa para 56), a assembleia delibera a aplicação:
 *  1. o lucro cobre primeiro os prejuízos transitados (art. 41.º, n.º 1);
 *  2. reforço da reserva legal: 1/20 do lucro até a reserva atingir 1/5 do capital social, nunca menos de 2.500.000$ (SA,
 *     art. 254.º, n.º 2) ou 200.000$ (Lda, art. 184.º); enquanto não estiver preenchida não se distribuem lucros
 *     (art. 254.º, n.º 3). Deliberação que viole a reserva legal é nula (art. 75.º, n.º 3);
 *  3. a situação líquida não pode ficar abaixo do capital + reservas obrigatórias (art. 40.º);
 *  4. dividendo mínimo: metade do lucro distribuível, salvo cláusula do contrato ou deliberação por 3/4 (arts. 183.º,
 *     n.º 1, e 252.º, n.º 1);
 *  5. lançamento a débito de 56 e a crédito de 551 (reserva legal), 552 (outras reservas) e 264 (dividendos, por sócio).
 * O dividendo vence-se 30 dias depois da deliberação (arts. 183.º, n.º 2, e 252.º, n.º 2): vai para o Calendário.
 * Os limites são regras com data (pacote cv-sociedades-2019), na versão em vigor no fim do exercício N.
 * Não verifica as despesas de constituição por amortizar (art. 41.º, n.º 2) nem calcula a retenção de IRPS sobre os
 * lucros (fica para a análise fiscal).
 */
final class Profits
{
    /** Aplicação em vigor de um exercício (a que não foi anulada), ou null. */
    public static function active(Db $db, int $year): ?array
    {
        return $db->one('SELECT pa.*, e.journal, e.number FROM profit_allocations pa LEFT JOIN entries e ON e.id = pa.entry_id
            WHERE pa.year = ? AND (pa.entry_id IS NULL OR e.reversed_by IS NULL) ORDER BY pa.id DESC LIMIT 1', [$year]);
    }

    /** Aplicações em vigor, mais recentes primeiro. */
    public static function list(Db $db): array
    {
        return $db->all('SELECT pa.*, e.journal, e.number FROM profit_allocations pa LEFT JOIN entries e ON e.id = pa.entry_id
            WHERE pa.entry_id IS NULL OR e.reversed_by IS NULL ORDER BY pa.year DESC');
    }

    /**
     * Cálculo da aplicação do resultado de $year: lucro, prejuízos a cobrir, reserva legal mínima, lucro distribuível,
     * limite do art. 40.º, dividendo mínimo e proposta. Erros claros quando ainda não é possível aplicar.
     */
    public static function preview(Db $db, int $year): array
    {
        $form = Company::legal($db)['legal_form'];
        if (!Company::isSociety($form)) {
            throw new UserError('A aplicação de resultados é para sociedades comerciais. Indique a forma jurídica em Empresa e cópias → Dados legais.');
        }
        $fy = $db->one('SELECT * FROM fiscal_years WHERE year = ?', [$year]);
        if (!$fy || $fy['status'] !== 'fechado') {
            throw new UserError("Feche primeiro o exercício {$year} (Exercícios e fecho).");
        }
        $next = $year + 1;
        if (!$db->value("SELECT 1 FROM entries e JOIN journals j ON j.code = e.journal WHERE e.fiscal_year = ? AND j.kind = 'abertura'", [$next])) {
            throw new UserError("Abra primeiro o exercício {$next} (Exercícios e fecho → Abrir {$next}): o resultado de {$year} passa para 56 — Resultados transitados.");
        }
        $leaf = Reports::leafBalances($db, $year, 1, 12, true);
        $profit = -(int) ($leaf['818'] ?? 0);
        $prior = -(int) ($leaf['56'] ?? 0); // resultados transitados antes do resultado de $year (negativo = prejuízos)
        $losses = max(0, -$prior);
        $covered = min($losses, max(0, $profit));
        $base = $profit - $covered;
        $end = "{$year}-12-31";
        $capital = Company::legal($db)['capital'];
        if ($capital === null) {
            $capital = 0;
            foreach ($leaf as $acc => $bal) {
                if (str_starts_with((string) $acc, '51')) {
                    $capital -= (int) $bal;
                }
            }
        }
        $reserve = -(int) ($leaf['551'] ?? 0);
        $out = ['year' => $year, 'form' => $form, 'profit' => $profit, 'prior' => $prior, 'losses' => $losses, 'covered' => $covered, 'base' => max(0, $base),
            'capital' => $capital, 'reserve' => $reserve, 'posted' => self::active($db, $year), 'partners' => Partners::current($db, date('Y-m-d'))];
        if ($base <= 0) {
            return $out + ['nothing' => true, 'message' => $profit <= 0
                ? "O exercício {$year} não teve lucro: o resultado fica em resultados transitados (56) e não há nada a distribuir."
                : "O lucro de {$year} só cobre prejuízos transitados (art. 41.º, n.º 1): não há lucro distribuível."];
        }
        $sa = $form === 'sa';
        $capBp = FiscalParams::rate($db, 'legal_reserve_capital_bp', $end);
        $profitBp = FiscalParams::rate($db, 'legal_reserve_profit_bp', $end);
        $min = FiscalParams::rate($db, $sa ? 'legal_reserve_min_sa_cents' : 'legal_reserve_min_lda_cents', $end);
        $divBp = FiscalParams::rate($db, 'dividend_min_bp', $end);
        $target = max(self::ceilDiv($capital * $capBp, 10000), $min);
        $need = max(0, $target - $reserve);
        $reserveMin = min($need, self::ceilDiv($profit * $profitBp, 10000), $base);
        $full = $reserve + $reserveMin >= $target;
        $distributable = $base - $reserveMin;
        $equity = (int) Reports::balanceSheet($db, $year, 12, true)['total_capital_proprio'];
        $art40 = $equity - $capital - ($reserve + $reserveMin);
        $maxDiv = $full ? max(0, min($distributable, $art40)) : 0;
        $minDiv = min($maxDiv, self::ceilDiv($distributable * $divBp, 10000));
        return $out + ['nothing' => false, 'target' => $target, 'need' => $need, 'reserve_min' => $reserveMin, 'reserve_full' => $full,
            'distributable' => $distributable, 'equity' => $equity, 'art40_limit' => $art40, 'max_dividends' => $maxDiv, 'min_dividends' => $minDiv,
            'rules' => ['capital_bp' => $capBp, 'profit_bp' => $profitBp, 'min' => $min, 'dividend_bp' => $divBp],
            'proposal' => ['legal_reserve' => $reserveMin, 'other_reserves' => 0, 'dividends' => $minDiv, 'retained' => $base - $reserveMin - $minDiv]];
    }

    /** Regista a deliberação e faz o lançamento (56 → 551 / 552 / 264 por sócio). */
    public static function post(Db $db, int $year, array $in): array
    {
        return $db->transaction(static function () use ($db, $year, $in) {
            $p = self::preview($db, $year);
            if ($p['posted']) {
                throw new UserError("A aplicação do resultado de {$year} já está registada. Para a refazer, anule-a primeiro.");
            }
            if ($p['nothing']) {
                throw new UserError($p['message']);
            }
            $date = trim((string) ($in['date'] ?? ''));
            if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) || $date <= "{$year}-12-31") {
                throw new UserError("Indique a data da deliberação (depois de 31/12/{$year}).");
            }
            $minutes = mb_substr(trim((string) ($in['minutes'] ?? '')), 0, 120);
            if ($minutes === '') {
                throw new UserError('Indique a ata da assembleia que aprovou a aplicação (n.º ou referência).');
            }
            $amt = static function (string $k, string $label) use ($in): int {
                $raw = trim((string) ($in[$k] ?? ''));
                $c = $raw === '' ? 0 : Money::toCents($raw);
                if ($c < 0) {
                    throw new UserError("O valor de \"{$label}\" não pode ser negativo.");
                }
                return $c;
            };
            $res = $amt('legal_reserve', 'Reserva legal');
            $other = $amt('other_reserves', 'Outras reservas');
            $div = $amt('dividends', 'Dividendos');
            if ($res < $p['reserve_min']) {
                throw new UserError('A reserva legal tem de receber pelo menos ' . Money::format($p['reserve_min']) . ' (1/20 do lucro até atingir ' . Money::format($p['target'])
                    . ', art. ' . ($p['form'] === 'sa' ? '254.º' : '184.º e 254.º') . '). Uma deliberação que viole a reserva legal é nula (art. 75.º, n.º 3).');
            }
            if ($res + $other + $div > $p['base']) {
                throw new UserError('A soma da reserva legal, outras reservas e dividendos (' . Money::format($res + $other + $div) . ') é maior do que o lucro a aplicar (' . Money::format($p['base']) . ').');
            }
            if ($div > 0 && $p['reserve'] + $res < $p['target']) {
                throw new UserError('Não se podem distribuir lucros enquanto a reserva legal não atingir ' . Money::format($p['target']) . ' (art. 254.º, n.º 3).');
            }
            $art40 = $p['equity'] - $p['capital'] - ($p['reserve'] + $res);
            if ($div > max(0, $art40)) {
                throw new UserError('Com estes dividendos a situação líquida ficaria abaixo do capital mais a reserva legal (art. 40.º). Máximo: ' . Money::format(max(0, $art40)) . '.');
            }
            $reason = mb_substr(trim((string) ($in['below_min_reason'] ?? '')), 0, 200);
            $minDiv = min($p['min_dividends'], max(0, min($art40, $p['base'] - $res)));
            if ($div < $minDiv && $reason === '') {
                throw new UserError('Os dividendos ficam abaixo de metade do lucro distribuível (' . Money::format($minDiv) . '). Indique a cláusula do contrato de sociedade ou a deliberação tomada por 3/4 dos votos que o permite (art. ' . ($p['form'] === 'sa' ? '252.º' : '183.º') . ', n.º 1).');
            }
            $retained = $p['base'] - $res - $other - $div;
            $lines = [];
            if ($res > 0) {
                $lines[] = ['account' => '551', 'debit_cents' => 0, 'credit_cents' => $res, 'description' => 'Reforço da reserva legal'];
            }
            if ($other > 0) {
                $lines[] = ['account' => '552', 'debit_cents' => 0, 'credit_cents' => $other, 'description' => 'Outras reservas'];
            }
            if ($div > 0) {
                array_push($lines, ...self::dividendLines($db, $div, $date, $year));
            }
            $entryId = null;
            if ($lines) {
                foreach (array_unique(array_column($lines, 'account')) as $acc) {
                    if (!Ledger::isMovementAccount($db, $acc)) {
                        throw new UserError("A conta {$acc} tem de existir e ser de movimento.");
                    }
                }
                array_unshift($lines, ['account' => '56', 'debit_cents' => $res + $other + $div, 'credit_cents' => 0, 'description' => "Aplicação do resultado de {$year}"]);
                $e = Ledger::saveEntry($db, ['date' => $date, 'journal' => 'DIV', 'description' => "Aplicação do resultado de {$year}", 'document' => 'Ata ' . $minutes,
                    'source' => 'resultados', 'validate' => true, 'lines' => $lines]);
                $entryId = (int) $e['id'];
            }
            $id = $db->insert('profit_allocations', ['year' => $year, 'date' => $date, 'minutes' => $minutes, 'profit_cents' => $p['profit'], 'losses_cents' => $p['covered'],
                'legal_reserve_cents' => $res, 'other_reserves_cents' => $other, 'dividends_cents' => $div, 'retained_cents' => $retained,
                'below_min_reason' => $div < $minDiv ? $reason : null, 'entry_id' => $entryId]);
            $db->audit('resultados.aplicados', ['ano' => $year, 'reserva_legal' => $res, 'outras_reservas' => $other, 'dividendos' => $div, 'transitados' => $retained, 'lancamento' => $entryId]);
            return ['id' => $id, 'entry' => $entryId, 'allocation' => self::active($db, $year)];
        });
    }

    /** Anula a aplicação: estorna o lançamento (na data de hoje ou na indicada) e a aplicação deixa de contar. */
    public static function undo(Db $db, int $year, ?string $date = null): array
    {
        return $db->transaction(static function () use ($db, $year, $date) {
            $a = self::active($db, $year);
            if (!$a) {
                throw new UserError("Não há aplicação do resultado de {$year} registada.");
            }
            if ($a['entry_id']) {
                Ledger::reverseEntry($db, (int) $a['entry_id'], $date);
            } else {
                $db->run('DELETE FROM profit_allocations WHERE id = ?', [(int) $a['id']]);
            }
            $db->audit('resultados.anulados', ['ano' => $year, 'lancamento' => $a['entry_id']]);
            return ['ok' => true];
        });
    }

    /**
     * Linhas de 264 por sócio, na proporção das quotas/ações dos sócios à data da deliberação (o resto dos arredondamentos
     * vai para o último). Sem sócios registados: uma só linha.
     */
    private static function dividendLines(Db $db, int $total, string $date, int $year): array
    {
        $partners = Partners::current($db, $date);
        $sum = array_sum(array_map(static fn($p) => (int) $p['nominal_cents'], $partners));
        if (!$partners || $sum <= 0) {
            return [['account' => '264', 'debit_cents' => 0, 'credit_cents' => $total, 'description' => "Dividendos de {$year}"]];
        }
        $lines = [];
        $left = $total;
        foreach ($partners as $i => $p) {
            $v = $i === count($partners) - 1 ? $left : intdiv($total * (int) $p['nominal_cents'], $sum);
            $left -= $v;
            if ($v > 0) {
                $lines[] = ['account' => '264', 'debit_cents' => 0, 'credit_cents' => $v, 'third_party' => $p['third_party'], 'description' => "Dividendos de {$year} — {$p['name']}"];
            }
        }
        return $lines;
    }

    /**
     * Dividendos por pagar (para o Calendário): aplicações com dividendos cujo saldo credor de 264 ainda não foi pago.
     * O prazo é a data da deliberação + dividend_due_days (regra em vigor nessa data); sem regra, fica sem prazo.
     */
    public static function unpaidDividends(Db $db): array
    {
        $out = [];
        $cur = (int) ($db->value('SELECT MAX(year) FROM fiscal_years') ?? 0);
        if (!$cur) {
            return [];
        }
        $leaf = Reports::leafBalances($db, $cur, 1, 12, true);
        $open = -(int) ($leaf['264'] ?? 0);
        if ($open <= 0) {
            return [];
        }
        foreach (self::list($db) as $a) {
            if ((int) $a['dividends_cents'] <= 0 || $open <= 0) {
                continue;
            }
            $days = FiscalParams::get($db, 'dividend_due_days', $a['date']);
            $out[] = ['year' => (int) $a['year'], 'date' => $a['date'], 'amount' => min($open, (int) $a['dividends_cents']),
                'due' => $days !== null ? date('Y-m-d', strtotime($a['date'] . ' +' . (int) $days . ' days')) : null];
            $open -= (int) $a['dividends_cents'];
        }
        return $out;
    }

    private static function ceilDiv(int $a, int $b): int
    {
        return $a <= 0 ? 0 : intdiv($a + $b - 1, $b);
    }
}
