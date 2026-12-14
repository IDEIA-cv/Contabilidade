<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Assistente de arranque de uma empresa nova (v0.26): dados da empresa, regime e trabalhadores, parâmetros fiscais,
 * ponto de partida (empresa nova, saldos de abertura ou importação) e faturação (séries e primeiro artigo).
 *
 * O estado de cada passo é calculado a partir dos dados (não se guarda "feito"): se o utilizador preencher os dados
 * noutro ecrã, o passo aparece feito. Guardam-se só as escolhas que não ficam noutro lado (meta onboarding_*):
 * se a empresa terá trabalhadores, o ponto de partida, "fazer mais tarde" e a conclusão.
 */
final class Onboarding
{
    public const STEPS = ['empresa', 'regime', 'fiscal', 'inicio', 'faturacao', 'fim'];
    public const STARTS = ['novo' => 'Empresa nova, sem movimentos anteriores', 'saldos' => 'Já tinha atividade: introduzir os saldos de abertura',
        'importar' => 'Já tinha atividade noutro programa: importar (SAF-T ou Excel)'];

    /** Estado de cada passo e o que o browser precisa para os desenhar. */
    public static function status(Db $db): array
    {
        $rempe = Regime::isRempe($db);
        $employees = $db->meta('onboarding_employees');
        $fp = FiscalParams::all($db);
        $fiscal = [];
        foreach (self::fiscalKeys($rempe, $employees === 'sim') as $k => $required) {
            $fiscal[] = ['key' => $k, 'label' => $fp[$k]['label'], 'type' => $fp[$k]['type'], 'value' => $fp[$k]['value'], 'required' => $required];
        }
        $start = $db->meta('onboarding_start');
        $opening = self::openingEntry($db);
        $entries = (int) $db->value("SELECT COUNT(*) FROM entries WHERE source <> 'abertura'");
        $imported = (int) $db->value('SELECT COUNT(*) FROM import_log');
        $items = (int) $db->value('SELECT COUNT(*) FROM items');
        $issued = (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status <> 'rascunho'");
        $missing = Company::missing($db);
        $done = [
            'empresa' => trim((string) $db->meta('company_name')) !== '' && (bool) $db->meta('company_nif') && trim((string) $db->meta('company_address')) !== '',
            'regime' => $employees !== null,
            'fiscal' => !array_filter($fiscal, static fn($f) => $f['required'] && $f['value'] === null),
            'inicio' => $start === 'novo' || ($start === 'saldos' && $opening !== null) || ($start === 'importar' && $imported > 0),
            'faturacao' => $items > 0,
            'fim' => (bool) $db->meta('onboarding_done'),
        ];
        $firstYear = (int) ($db->value('SELECT MIN(year) FROM fiscal_years') ?? date('Y'));
        return [
            'steps' => self::STEPS,
            'done' => $done,
            'finished' => $done['fim'],
            'later' => (bool) $db->meta('onboarding_later'),
            // abre sozinho só numa empresa sem nada registado (as empresas antigas não o veem sem o pedir)
            'auto_open' => !$done['fim'] && !$db->meta('onboarding_later') && $start === null && $entries === 0 && $items === 0 && $issued === 0,
            'company' => ['name' => $db->meta('company_name'), 'nif' => $db->meta('company_nif'), 'address' => $db->meta('company_address'),
                'city' => $db->meta('company_city'), 'phone' => $db->meta('company_phone'), 'email' => $db->meta('company_email'),
                'legal' => Company::legal($db), 'legal_forms' => Company::LEGAL_FORMS, 'missing' => $missing,
                'regime' => Regime::info($db)],
            'rempe' => $rempe,
            'employees' => $employees,
            'fiscal' => $fiscal,
            'start' => $start,
            'starts' => self::STARTS,
            'opening' => $opening,
            'opening_date' => "{$firstYear}-01-01",
            'imported' => $imported,
            'series' => Sales::series($db),
            'items' => $items,
            'issued' => $issued,
        ];
    }

    /** Parâmetros a confirmar no arranque: chave => obrigatório (a taxa de IRPC serve só para a estimativa do imposto). */
    private static function fiscalKeys(bool $rempe, bool $employees): array
    {
        $keys = $rempe ? ['teu_rate_bp' => true, 'teu_micro_exempt_cents' => true] : ['irpc_rate_bp' => false];
        if ($employees) {
            // no REMPE o INPS da entidade está no TEU: a taxa fica à mostra (vale se sair do REMPE) mas não é obrigatória,
            // como em Payroll::setupStatus
            $keys += ['inps_employee_bp' => true, 'inps_employer_bp' => !$rempe, 'irps_table' => true, 'min_wage_cents' => true];
        }
        return $keys;
    }

    /** Grava as escolhas de um passo: employees (sim|nao), start (novo|saldos|importar), later, finish. */
    public static function save(Db $db, array $in): array
    {
        if (array_key_exists('employees', $in)) {
            $v = (string) $in['employees'];
            if (!in_array($v, ['sim', 'nao'], true)) {
                throw new UserError('Indique se a empresa vai ter trabalhadores.');
            }
            $db->setMeta('onboarding_employees', $v);
        }
        if (array_key_exists('start', $in)) {
            $v = (string) $in['start'];
            if (!isset(self::STARTS[$v])) {
                throw new UserError('Escolha o ponto de partida.');
            }
            $db->setMeta('onboarding_start', $v);
        }
        if (Input::flag($in['later'] ?? null)) {
            $db->setMeta('onboarding_later', date('Y-m-d'));
        }
        if (Input::flag($in['finish'] ?? null)) {
            $db->setMeta('onboarding_done', date('Y-m-d'));
            $db->setMeta('onboarding_later', null);
            $db->audit('arranque.concluido', []);
        }
        return self::status($db);
    }

    /** Lançamento de abertura feito pelo assistente (ainda existente), ou null. */
    private static function openingEntry(Db $db): ?array
    {
        $id = (int) ($db->meta('onboarding_opening_entry') ?? 0);
        $e = $id ? $db->one('SELECT id, date, status, total_cents FROM entries WHERE id = ?', [$id]) : null;
        if (!$e) {
            return null;
        }
        $e['lines'] = $db->all('SELECT l.account, a.name, l.debit_cents, l.credit_cents FROM entry_lines l JOIN accounts a ON a.code = l.account WHERE l.entry_id = ? ORDER BY l.line_no', [$id]);
        return $e;
    }

    /**
     * Saldos de abertura: grava um lançamento no diário de abertura (ABE), em rascunho, para o contabilista conferir e
     * validar em Lançamentos. Enquanto estiver em rascunho, gravar de novo substitui-o. Os débitos têm de igualar os créditos.
     */
    public static function opening(Db $db, array $in): array
    {
        $date = (string) ($in['date'] ?? '');
        $lines = [];
        $d = 0;
        $c = 0;
        foreach ((array) ($in['lines'] ?? []) as $l) {
            if (!is_array($l)) {
                throw new UserError('Linha de saldos inválida.');
            }
            $acc = preg_replace('/\D/', '', (string) ($l['account'] ?? '')) ?? '';
            $debit = Money::toCents((string) ($l['debit'] ?? ''));
            $credit = Money::toCents((string) ($l['credit'] ?? ''));
            if ($debit === 0 && $credit === 0) {
                continue; // linha sugerida sem saldo
            }
            if ($acc === '') {
                throw new UserError('Há uma linha com valor mas sem conta.');
            }
            if (!Ledger::isMovementAccount($db, $acc)) {
                throw new UserError("A conta {$acc} não existe ou não é de movimento (escolha uma subconta, ex.: 111 em vez de 11).");
            }
            if (!in_array($acc[0], ['1', '2', '3', '4', '5'], true)) {
                throw new UserError("A conta {$acc} não é de balanço: na abertura só entram as classes 1 a 5.");
            }
            $lines[] = ['account' => $acc, 'debit_cents' => $debit, 'credit_cents' => $credit];
            $d += $debit;
            $c += $credit;
        }
        if (count($lines) < 2) {
            throw new UserError('Indique pelo menos dois saldos (por exemplo, a caixa ou o banco e o capital).');
        }
        if ($d !== $c) {
            throw new UserError('Os saldos não batem certo: os débitos somam ' . Money::format($d) . ' e os créditos ' . Money::format($c)
                . '. A diferença (' . Money::format(abs($d - $c)) . ') costuma ir para 56 Resultados transitados.');
        }
        return $db->transaction(static function () use ($db, $date, $lines): array {
            $cur = self::openingEntry($db);
            if ($cur && $cur['status'] !== 'rascunho') {
                throw new UserError('O lançamento de abertura já foi validado. Para corrigir, faça o estorno em Lançamentos.');
            }
            $year = (int) substr($date, 0, 4);
            if ($db->value("SELECT 1 FROM entries e JOIN journals j ON j.code = e.journal WHERE e.fiscal_year = ? AND j.kind = 'abertura' AND e.id IS NOT ?", [$year, $cur['id'] ?? null])) {
                throw new UserError("O exercício {$year} já tem um lançamento de abertura.");
            }
            $e = Ledger::saveEntry($db, ['id' => $cur['id'] ?? null, 'date' => $date, 'journal' => 'ABE', 'description' => 'Saldos de abertura (assistente de arranque)',
                'source' => 'abertura', 'lines' => $lines]);
            $db->setMeta('onboarding_opening_entry', (string) $e['id']);
            $db->setMeta('onboarding_start', 'saldos');
            return self::status($db);
        });
    }
}
