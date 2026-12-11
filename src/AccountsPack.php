<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Prestação de contas anual (v0.21, fase 3 do Código Comercial e do Código das Sociedades Comerciais).
 *
 * - Gerência / administração (meta company_managers): nome, qualidade, datas e, opcionalmente, o trabalhador do Pessoal
 *   que é membro do órgão (para a remuneração dos órgãos sociais no relatório de gestão, art. 72.º, n.º 3, g)).
 * - Pacote de contas para imprimir: capa com as menções do art. 169.º, Balanço e Demonstração dos resultados com o ano
 *   anterior (art. 57.º do CC), Anexo (notas preenchidas pelo programa e notas de texto), Relatório de gestão com as
 *   alíneas do art. 72.º do CSC e a proposta fundamentada de aplicação de resultados, e no fim o local, a data e uma linha
 *   de assinatura por gerente ou administrador com a sua qualidade (art. 58.º do CC; arts. 71.º, n.º 3, e 220.º do CSC),
 *   com o motivo quando alguém não assina.
 * - Ata de aprovação de contas e aplicação de resultados com o conteúdo mínimo do art. 63.º, n.º 2 (ou a decisão do
 *   sócio único, art. 230.º, n.º 1), para imprimir, assinar e transcrever no livro de atas.
 * Os textos ficam por exercício em meta contas_textos. O modelo das notas do Anexo é para validar com o contabilista.
 */
final class AccountsPack
{
    public const ROLES = [
        'gerente' => 'Gerente',
        'administrador' => 'Administrador',
        'administrador_unico' => 'Administrador único',
        'presidente' => 'Presidente do conselho de administração',
        'empresario' => 'Empresário',
        'liquidatario' => 'Liquidatário',
    ];

    /** Textos por exercício: chave => [secção, título, texto proposto]. */
    public const TEXTS = [
        'an_referencial' => ['anexo', 'Referencial contabilístico', 'As demonstrações financeiras foram preparadas de acordo com o Sistema de Normalização Contabilística e de Relato Financeiro (SNCRF), no pressuposto da continuidade das operações, a partir dos registos contabilísticos da entidade.'],
        'an_politicas' => ['anexo', 'Principais políticas contabilísticas', 'Os ativos fixos tangíveis e intangíveis estão registados ao custo de aquisição, deduzido das depreciações acumuladas, calculadas pelo método das quotas constantes. Os inventários estão valorizados ao custo de aquisição. As dívidas de e a terceiros estão registadas pelo valor nominal.'],
        'an_eventos' => ['anexo', 'Acontecimentos após a data do balanço', ''],
        'an_outras' => ['anexo', 'Outras informações', ''],
        'rel_evolucao' => ['relatorio', 'Evolução dos negócios, do desempenho e da posição da sociedade (art. 72.º, n.os 1 e 2, e n.º 3, a))', ''],
        'rel_riscos' => ['relatorio', 'Principais riscos e incertezas (art. 72.º, n.º 1)', ''],
        'rel_factos' => ['relatorio', 'Factos relevantes ocorridos após o termo do exercício (art. 72.º, n.º 3, b))', ''],
        'rel_previsao' => ['relatorio', 'Evolução previsível da sociedade (art. 72.º, n.º 3, c))', ''],
        'rel_fora_balanco' => ['relatorio', 'Operações não incluídas no balanço (art. 72.º, n.º 3, e))', 'A sociedade não realizou operações relevantes não incluídas no balanço.'],
        'rel_riscos_fin' => ['relatorio', 'Gestão dos riscos financeiros (art. 72.º, n.º 3, i))', ''],
        'rel_auditor' => ['relatorio', 'Honorários do auditor certificado (art. 72.º, n.º 3, h))', ''],
        'rel_fundamento' => ['relatorio', 'Fundamentação da proposta de aplicação de resultados (art. 72.º, n.º 3, j))', ''],
        'place' => ['assinaturas', 'Local', ''],
        'date' => ['assinaturas', 'Data', ''],
        'ata_numero' => ['ata', 'N.º da ata', ''],
        'ata_data' => ['ata', 'Data da reunião', ''],
        'ata_hora' => ['ata', 'Hora', ''],
        'ata_local' => ['ata', 'Lugar da reunião', ''],
        'ata_presidente' => ['ata', 'Presidente da mesa', ''],
        'ata_secretario' => ['ata', 'Secretário', ''],
        'ata_votacao' => ['ata', 'Resultado das votações', 'As propostas foram aprovadas por unanimidade dos votos dos sócios presentes.'],
        'ata_outros' => ['ata', 'Declarações e outros assuntos', ''],
    ];

    /** Secções de texto que o relatório de gestão precisa (aviso quando ficam em branco). */
    private const REQUIRED = ['rel_evolucao', 'rel_riscos', 'rel_factos', 'rel_previsao', 'place', 'date'];

    // ------------------------------------------------------------------ gerência / administração

    public static function managers(Db $db): array
    {
        $m = json_decode((string) $db->meta('company_managers'), true);
        return is_array($m) ? array_values($m) : [];
    }

    /** Membros do órgão de administração em funções numa data. */
    public static function currentManagers(Db $db, string $date): array
    {
        return array_values(array_filter(self::managers($db), static fn($m) => (($m['since'] ?? '') === '' || $m['since'] <= $date) && (($m['until'] ?? '') === '' || $m['until'] >= $date)));
    }

    /** Grava a lista (substitui a anterior). Cada linha: name, role, since?, until?, employee_id?. */
    public static function saveManagers(Db $db, array $list): array
    {
        $out = [];
        foreach ($list as $m) {
            $name = trim(preg_replace('/\s+/', ' ', (string) ($m['name'] ?? '')) ?? '');
            if ($name === '') {
                continue;
            }
            $role = (string) ($m['role'] ?? 'gerente');
            if (!isset(self::ROLES[$role])) {
                throw new UserError('Qualidade desconhecida para ' . $name . '.');
            }
            $row = ['name' => mb_substr($name, 0, 120), 'role' => $role];
            foreach (['since', 'until'] as $k) {
                $v = trim((string) ($m[$k] ?? ''));
                if ($v !== '') {
                    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                        throw new UserError("Data inválida para {$name}.");
                    }
                    $row[$k] = $v;
                }
            }
            if (isset($row['since'], $row['until']) && $row['until'] < $row['since']) {
                throw new UserError("A data de saída de {$name} é anterior à de entrada.");
            }
            $emp = (int) ($m['employee_id'] ?? 0);
            if ($emp) {
                if (!$db->value('SELECT 1 FROM employees WHERE id = ?', [$emp])) {
                    throw new UserError("Trabalhador ligado a {$name} não encontrado.");
                }
                $row['employee_id'] = $emp;
            }
            $out[] = $row;
        }
        $db->setMeta('company_managers', $out ? json_encode($out, JSON_UNESCAPED_UNICODE) : null);
        $db->audit('empresa.gerencia', ['membros' => count($out)]);
        return $out;
    }

    // ------------------------------------------------------------------ textos

    /** Textos do exercício (os propostos onde nada foi escrito), o motivo de falta de assinatura e o que falta. */
    public static function texts(Db $db, int $year): array
    {
        $all = json_decode((string) $db->meta('contas_textos'), true);
        $saved = is_array($all) ? ($all[(string) $year] ?? []) : [];
        $out = [];
        foreach (self::TEXTS as $k => [, , $def]) {
            $out[$k] = array_key_exists($k, $saved) ? (string) $saved[$k] : $def;
        }
        $out['absent'] = is_array($saved['absent'] ?? null) ? $saved['absent'] : [];
        return $out;
    }

    public static function saveTexts(Db $db, int $year, array $in): array
    {
        if (!$db->value('SELECT 1 FROM fiscal_years WHERE year = ?', [$year])) {
            throw new UserError('Exercício inexistente.');
        }
        $all = json_decode((string) $db->meta('contas_textos'), true);
        $all = is_array($all) ? $all : [];
        $row = $all[(string) $year] ?? [];
        foreach (self::TEXTS as $k => $_) {
            if (array_key_exists($k, $in)) {
                $v = trim(str_replace("\r\n", "\n", (string) $in[$k]));
                if (mb_strlen($v) > 8000) {
                    throw new UserError('Texto demasiado longo em "' . self::TEXTS[$k][1] . '" (máximo 8000 caracteres).');
                }
                if (in_array($k, ['date', 'ata_data'], true) && $v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                    throw new UserError('Data inválida em "' . self::TEXTS[$k][1] . '".');
                }
                $row[$k] = $v;
            }
        }
        if (isset($in['absent'])) {
            $abs = is_array($in['absent']) ? $in['absent'] : (json_decode((string) $in['absent'], true) ?: []);
            $row['absent'] = array_filter(array_map(static fn($v) => mb_substr(trim((string) $v), 0, 200), $abs), static fn($v) => $v !== '');
        }
        if (($row['date'] ?? '') !== '' && $row['date'] <= "{$year}-12-31") {
            throw new UserError("A data das contas é posterior ao fim do exercício de {$year}.");
        }
        $all[(string) $year] = $row;
        ksort($all);
        $db->setMeta('contas_textos', json_encode($all, JSON_UNESCAPED_UNICODE));
        $db->audit('contas.textos', ['year' => $year]);
        return self::texts($db, $year);
    }

    /** Estado da preparação: o que falta para o pacote de contas e a ata ficarem completos. */
    public static function status(Db $db, int $year): array
    {
        $t = self::texts($db, $year);
        $fy = $db->one('SELECT status FROM fiscal_years WHERE year = ?', [$year]);
        $society = Company::isSociety(Company::legal($db)['legal_form']);
        $missing = [];
        if (!$fy || $fy['status'] !== 'fechado') {
            $missing[] = "Fechar o exercício {$year} (Exercícios e fecho).";
        }
        if (!self::currentManagers($db, $t['date'] !== '' ? $t['date'] : date('Y-m-d'))) {
            $missing[] = $society ? 'Indicar os gerentes ou administradores (assinam as contas, art. 71.º, n.º 3).' : 'Indicar quem assina as contas (o empresário).';
        }
        foreach (self::REQUIRED as $k) {
            if (trim($t[$k]) === '' && ($society || !str_starts_with($k, 'rel_'))) {
                $missing[] = 'Escrever: ' . self::TEXTS[$k][1] . '.';
            }
        }
        if ($society && !Profits::active($db, $year)) {
            $missing[] = 'Registar a aplicação de resultados (Sócios, capital e lucros); até lá, o relatório e a ata mostram a proposta calculada.';
        }
        if (Company::missing($db)) {
            $missing[] = 'Completar os dados legais da empresa: ' . implode(', ', Company::missing($db)) . '.';
        }
        return ['year' => $year, 'closed' => $fy && $fy['status'] === 'fechado', 'society' => $society, 'missing' => $missing];
    }

    // ------------------------------------------------------------------ dados calculados

    /** Movimentos por conta (3 dígitos) de um prefixo: saldo inicial (abertura), débitos, créditos, saldo final. */
    private static function movements(Db $db, int $year, array $prefixes): array
    {
        $where = implode(' OR ', array_fill(0, count($prefixes), 'm.account LIKE ?'));
        $rows = $db->all("SELECT substr(m.account, 1, 3) AS acc,
                SUM(CASE WHEN m.journal_kind = 'abertura' THEN m.debit_cents - m.credit_cents ELSE 0 END) AS opening,
                SUM(CASE WHEN m.journal_kind NOT IN ('abertura', 'apuramento') THEN m.debit_cents ELSE 0 END) AS debit,
                SUM(CASE WHEN m.journal_kind NOT IN ('abertura', 'apuramento') THEN m.credit_cents ELSE 0 END) AS credit
            FROM v_movements m WHERE m.fiscal_year = ? AND ($where) GROUP BY acc ORDER BY acc", [$year, ...array_map(static fn($p) => $p . '%', $prefixes)]);
        foreach ($rows as &$r) {
            $r['name'] = (string) ($db->value('SELECT name FROM accounts WHERE code = ?', [$r['acc']]) ?? $r['acc']);
            $r['closing'] = (int) $r['opening'] + (int) $r['debit'] - (int) $r['credit'];
        }
        unset($r);
        return array_values(array_filter($rows, static fn($r) => (int) $r['opening'] !== 0 || (int) $r['debit'] !== 0 || (int) $r['credit'] !== 0));
    }

    /** Número médio de trabalhadores no ano (média dos 12 meses, pelas datas de admissão e saída). */
    private static function averageEmployees(Db $db, int $year): float
    {
        $total = 0;
        for ($m = 1; $m <= 12; $m++) {
            $first = sprintf('%04d-%02d-01', $year, $m);
            $last = date('Y-m-t', strtotime($first));
            $total += (int) $db->value('SELECT COUNT(*) FROM employees WHERE (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date >= ?)', [$last, $first]);
        }
        return round($total / 12, 1);
    }

    /** Remuneração ilíquida paga no ano aos gerentes/administradores ligados a um trabalhador (art. 72.º, n.º 3, g)). */
    private static function boardPay(Db $db, int $year): array
    {
        $out = [];
        foreach (self::managers($db) as $m) {
            if (empty($m['employee_id'])) {
                continue;
            }
            $g = (int) $db->value("SELECT COALESCE(SUM(l.gross_cents), 0) FROM payroll_lines l JOIN payroll_runs r ON r.id = l.run_id
                WHERE r.year = ? AND r.status = 'lancado' AND l.employee_id = ?", [$year, (int) $m['employee_id']]);
            $out[] = ['name' => $m['name'], 'role' => self::ROLES[$m['role']] ?? $m['role'], 'gross' => $g];
        }
        return $out;
    }

    /** Aplicação de resultados registada ou, sem ela, a proposta calculada (null para empresas que não são sociedades). */
    private static function allocation(Db $db, int $year): ?array
    {
        if (!Company::isSociety(Company::legal($db)['legal_form'])) {
            return null;
        }
        if ($a = Profits::active($db, $year)) {
            return ['posted' => true, 'profit' => (int) $a['profit_cents'], 'losses' => (int) $a['losses_cents'], 'legal_reserve' => (int) $a['legal_reserve_cents'],
                'other_reserves' => (int) $a['other_reserves_cents'], 'dividends' => (int) $a['dividends_cents'], 'retained' => (int) $a['retained_cents'],
                'date' => $a['date'], 'minutes' => $a['minutes'], 'below_min_reason' => $a['below_min_reason']];
        }
        try {
            $p = Profits::preview($db, $year);
        } catch (UserError $e) {
            return ['posted' => false, 'error' => $e->getMessage()];
        }
        if ($p['nothing']) {
            return ['posted' => false, 'nothing' => true, 'profit' => $p['profit'], 'message' => $p['message']];
        }
        return ['posted' => false, 'profit' => $p['profit'], 'losses' => $p['covered'], 'legal_reserve' => $p['proposal']['legal_reserve'], 'other_reserves' => 0,
            'dividends' => $p['proposal']['dividends'], 'retained' => $p['proposal']['retained'], 'reserve_target' => $p['target']];
    }

    // ------------------------------------------------------------------ pacote de contas

    public static function packHtml(Db $db, int $year, bool $autoprint = false): string
    {
        if (!$db->value('SELECT 1 FROM fiscal_years WHERE year = ?', [$year])) {
            throw new UserError('Exercício inexistente.');
        }
        $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $m = static fn(?int $c) => $c === null ? '' : Money::format($c);
        $t = self::texts($db, $year);
        $st = self::status($db, $year);
        $legal = Company::legal($db);
        $society = $st['society'];
        $hasPrev = (bool) $db->value('SELECT 1 FROM fiscal_years WHERE year = ?', [$year - 1]);
        $bs = Reports::balanceSheet($db, $year);
        $bp = $hasPrev ? Reports::balanceSheet($db, $year - 1) : null;
        $is = Reports::incomeStatement($db, $year);
        $ip = $hasPrev ? Reports::incomeStatement($db, $year - 1) : null;
        $para = static fn(string $txt) => implode('', array_map(static fn($p) => '<p>' . nl2br($e($p)) . '</p>', array_filter(preg_split("/\n{2,}/", $txt) ?: [], static fn($p) => trim($p) !== '')));
        $todo = static fn(string $what) => '<p class="todo">[' . $e($what) . ' — por escrever]</p>';
        $text = static fn(string $k) => trim($t[$k]) !== '' ? $para($t[$k]) : $todo(self::TEXTS[$k][1]);
        $cols = static fn(string $label, $cur, $prev, string $cls = '') => "<tr class=\"{$cls}\"><td>{$label}</td><td class=num>{$m($cur)}</td>" . ($hasPrev ? "<td class=num>{$m($prev)}</td>" : '') . '</tr>';
        $th = '<thead><tr><th></th><th class=num>' . $year . '</th>' . ($hasPrev ? '<th class=num>' . ($year - 1) . '</th>' : '') . '</tr></thead>';

        // Balanço
        $ps = $bp ? array_column($bp['sections'], null, 'key') : [];
        $bal = '';
        foreach ([['Ativo', ['anc', 'ac'], 'total_ativo'], ['Capital próprio e passivo', ['cp', 'pnc', 'pc'], null]] as [$title, $keys, $totKey]) {
            $bal .= "<tr class=sec><td colspan=3>{$e($title)}</td></tr>";
            foreach ($bs['sections'] as $sec) {
                if (!in_array($sec['key'], $keys, true)) {
                    continue;
                }
                $bal .= "<tr class=sub><td colspan=3>{$e($sec['title'])}</td></tr>";
                foreach ($sec['lines'] as $i => $l) {
                    $pv = $ps[$sec['key']]['lines'][$i]['value'] ?? 0;
                    if ($l['value'] !== 0 || $pv !== 0) {
                        $bal .= $cols('&nbsp;&nbsp;' . $e($l['label']), $l['value'], $bp ? $pv : null);
                    }
                }
                $bal .= $cols('Total ' . $e(mb_strtolower($sec['title'])), $sec['total'], $bp ? ($ps[$sec['key']]['total'] ?? 0) : null, 'tot');
            }
            $bal .= $totKey ? $cols('TOTAL DO ATIVO', $bs['total_ativo'], $bp['total_ativo'] ?? null, 'grand')
                : $cols('TOTAL DO CAPITAL PRÓPRIO E PASSIVO', $bs['total_capital_proprio'] + $bs['total_passivo'], $bp ? $bp['total_capital_proprio'] + $bp['total_passivo'] : null, 'grand');
        }
        // Demonstração dos resultados
        $dr = '';
        foreach ($is['lines'] as $i => $l) {
            if ($l['value'] !== 0 || ($ip['lines'][$i]['value'] ?? 0) !== 0) {
                $dr .= $cols($e($l['label']), $l['value'], $ip ? $ip['lines'][$i]['value'] : null);
            }
        }
        foreach ([['Resultado antes de depreciações, gastos de financiamento e impostos', 'ebitda', 'tot'], ['Gastos de depreciação e de amortização', 'depreciacoes', ''],
            ['Resultado operacional', 'ebit', 'tot'], ['Juros e rendimentos similares obtidos', 'juros_obtidos', ''], ['Juros e gastos similares suportados', 'juros_suportados', ''],
            ['Resultado antes de impostos', 'resultado_antes_impostos', 'tot'], ['Imposto sobre o rendimento do período', 'imposto', ''], ['Resultado líquido do período', 'resultado_liquido', 'grand']] as [$lab, $k, $cls]) {
            $dr .= $cols($e($lab), $is[$k], $ip[$k] ?? null, $cls);
        }

        // Anexo
        $n = 0;
        $note = static function (string $title, string $body) use (&$n, $e): string {
            $n++;
            return "<h3>{$n}. {$e($title)}</h3>{$body}";
        };
        $movTable = static function (array $rows) use ($e, $m): string {
            if (!$rows) {
                return '<p>Sem saldos nem movimentos no exercício.</p>';
            }
            $h = '<table><thead><tr><th>Conta</th><th class=num>Saldo inicial</th><th class=num>Débitos</th><th class=num>Créditos</th><th class=num>Saldo final</th></tr></thead><tbody>';
            foreach ($rows as $r) {
                $h .= "<tr><td>{$e($r['acc'])} {$e($r['name'])}</td><td class=num>{$m((int) $r['opening'])}</td><td class=num>{$m((int) $r['debit'])}</td><td class=num>{$m((int) $r['credit'])}</td><td class=num>{$m((int) $r['closing'])}</td></tr>";
            }
            return $h . '</tbody></table>';
        };
        $anexo = $note('Identificação da entidade', '<p>' . $e(Company::identityText($db)) . ($legal['legal_form'] !== '' ? '. Forma jurídica: ' . $e(Company::LEGAL_FORMS[$legal['legal_form']] ?? $legal['legal_form']) . '.' : '') . '</p>');
        $anexo .= $note('Referencial contabilístico', $text('an_referencial'));
        $anexo .= $note('Principais políticas contabilísticas', $text('an_politicas'));
        $anexo .= $note('Ativos fixos tangíveis e intangíveis (custo e depreciações acumuladas)', $movTable(self::movements($db, $year, ['41', '42', '43', '44', '45'])));
        $anexo .= $note('Inventários', $movTable(self::movements($db, $year, ['32', '33', '34', '35', '36', '37'])));
        $anexo .= $note('Estado e outros entes públicos', $movTable(self::movements($db, $year, ['24'])));
        $cp = array_column($bs['sections'], null, 'key')['cp'];
        $cpHtml = '<table>' . $th . '<tbody>';
        foreach ($cp['lines'] as $i => $l) {
            $pv = $ps['cp']['lines'][$i]['value'] ?? 0;
            if ($l['value'] !== 0 || $pv !== 0) {
                $cpHtml .= $cols($e($l['label']), $l['value'], $bp ? $pv : null);
            }
        }
        $cpHtml .= $cols('Total do capital próprio', $cp['total'], $bp ? ($ps['cp']['total'] ?? 0) : null, 'tot') . '</tbody></table>';
        $partners = Partners::current($db, "{$year}-12-31");
        if ($partners) {
            $cpHtml .= '<p>Sócios em 31/12/' . $year . ':</p><table><thead><tr><th>Sócio</th><th class=num>' . ($legal['legal_form'] === 'sa' ? 'Ações' : 'Quota') . '</th><th class=num>Realizado</th></tr></thead><tbody>';
            foreach ($partners as $p) {
                $cpHtml .= "<tr><td>{$e($p['name'])}</td><td class=num>" . ($p['shares'] ? $e($p['shares']) . ' · ' : '') . "{$m((int) $p['nominal_cents'])}</td><td class=num>{$m((int) $p['paid_cents'])}</td></tr>";
            }
            $cpHtml .= '</tbody></table>';
        }
        if ($prevAlloc = Profits::active($db, $year - 1)) {
            $cpHtml .= '<p>Aplicação do resultado de ' . ($year - 1) . ' (deliberação de ' . self::dmy($prevAlloc['date']) . '): reserva legal ' . $m((int) $prevAlloc['legal_reserve_cents'])
                . ', outras reservas ' . $m((int) $prevAlloc['other_reserves_cents']) . ', dividendos ' . $m((int) $prevAlloc['dividends_cents']) . ', resultados transitados ' . $m((int) $prevAlloc['retained_cents']) . '.</p>';
        }
        $anexo .= $note('Capital próprio', $cpHtml);
        $staff = '<p>Número médio de trabalhadores: ' . number_format(self::averageEmployees($db, $year), 1, ',', ' ') . ($hasPrev ? ' (' . ($year - 1) . ': ' . number_format(self::averageEmployees($db, $year - 1), 1, ',', ' ') . ')' : '') . '. '
            . 'Gastos com o pessoal: ' . $m(-$is['lines'][6]['value']) . ($ip ? ' (' . ($year - 1) . ': ' . $m(-$ip['lines'][6]['value']) . ')' : '') . '.</p>';
        $anexo .= $note('Pessoal', $staff);
        $rel = Partners::relatedMovements($db, $year);
        $relHtml = self::relatedSummary($rel, $e, $m);
        $anexo .= $note('Partes relacionadas', $relHtml);
        $anexo .= $note('Acontecimentos após a data do balanço', trim($t['an_eventos']) !== '' ? $para($t['an_eventos']) : '<p>Não há a registar.</p>');
        if (trim($t['an_outras']) !== '') {
            $anexo .= $note('Outras informações', $para($t['an_outras']));
        }

        // Relatório de gestão (art. 72.º do CSC; para o empresário em nome individual, relatório da atividade)
        $pct = static fn(int $a, int $b) => $b !== 0 ? ' (' . ($a >= $b ? '+' : '') . number_format(($a - $b) / abs($b) * 100, 1, ',', '') . '%)' : '';
        $vn = $is['lines'][0]['value'];
        $kpi = '<table>' . $th . '<tbody>' . $cols('Volume de negócios', $vn, $ip ? $ip['lines'][0]['value'] : null) . $cols('Resultado líquido', $is['resultado_liquido'], $ip['resultado_liquido'] ?? null)
            . $cols('Total do ativo', $bs['total_ativo'], $bp['total_ativo'] ?? null) . $cols('Capital próprio', $bs['total_capital_proprio'], $bp['total_capital_proprio'] ?? null) . '</tbody></table>';
        $kpi .= $ip ? '<p>O volume de negócios foi de ' . $m($vn) . ' ECV' . $pct($vn, $ip['lines'][0]['value']) . ' e o resultado líquido de ' . $m($is['resultado_liquido']) . ' ECV.</p>' : '';
        $r = 0;
        $sec = static function (string $title, string $body) use (&$r, $e): string {
            $r++;
            return "<h3>{$r}. {$e($title)}</h3>{$body}";
        };
        $relat = $sec('Evolução dos negócios, do desempenho e da posição', $kpi . $text('rel_evolucao'));
        $relat .= $sec('Principais riscos e incertezas', $text('rel_riscos'));
        if ($society) {
            $relat .= $sec('Factos relevantes ocorridos após o termo do exercício', $text('rel_factos'));
            $relat .= $sec('Evolução previsível', $text('rel_previsao'));
            $own = -$bs['sections'][2]['lines'][1]['value']; // 52: saldo devedor
            $relat .= $sec('Quotas ou ações próprias', $own > 0 ? '<p>No fim do exercício a sociedade detinha quotas ou ações próprias no valor de ' . $m($own) . ' ECV.</p>' : '<p>A sociedade não adquiriu, não alienou e não detém quotas ou ações próprias.</p>');
            $relat .= $sec('Operações não incluídas no balanço', $text('rel_fora_balanco'));
            $relat .= $sec('Operações com partes relacionadas', $relHtml);
            $pay = Auth::canPayroll() ? self::boardPay($db, $year) : null; // salários: só para quem tem acesso ao Pessoal
            $payHtml = $pay === null ? '<p class=todo>[Só aparece a quem tem acesso ao Pessoal]</p>' : ($pay ? '<table><thead><tr><th>Membro</th><th>Qualidade</th><th class=num>Remuneração ilíquida</th></tr></thead><tbody>'
                . implode('', array_map(static fn($x) => "<tr><td>{$e($x['name'])}</td><td>{$e($x['role'])}</td><td class=num>{$m($x['gross'])}</td></tr>", $pay)) . '</tbody></table>'
                : '<p>Não há remunerações dos membros dos órgãos sociais processadas no Pessoal neste exercício.</p>');
            $relat .= $sec('Remuneração dos membros dos órgãos sociais', $payHtml);
            $relat .= $sec('Honorários do auditor certificado', $legal['supervision'] ? $text('rel_auditor') : (trim($t['rel_auditor']) !== '' ? $para($t['rel_auditor']) : '<p>A sociedade não tem auditor certificado.</p>'));
            $relat .= $sec('Gestão dos riscos financeiros', trim($t['rel_riscos_fin']) !== '' ? $para($t['rel_riscos_fin']) : '<p>A sociedade não utiliza instrumentos financeiros derivados nem contabilidade de cobertura; a exposição aos riscos de preço, crédito, liquidez e fluxos de caixa é acompanhada pela gerência.</p>');
            $a = self::allocation($db, $year);
            $relat .= $sec('Proposta de aplicação de resultados', self::allocationHtml($a, $year, $e, $m) . (trim($t['rel_fundamento']) !== '' ? $para($t['rel_fundamento']) : ''));
        }

        // assinaturas
        $date = $t['date'] !== '' ? $t['date'] : null;
        $signers = self::currentManagers($db, $date ?? date('Y-m-d'));
        $sig = '';
        foreach ($signers as $i => $s) {
            $why = trim((string) ($t['absent'][$s['name']] ?? $t['absent'][(string) $i] ?? ''));
            $sig .= '<div class=sig><div class=line>' . ($why !== '' ? 'Não assinado: ' . $e($why) : '') . '</div>' . $e($s['name']) . '<br><span>' . $e(self::ROLES[$s['role']] ?? $s['role']) . '</span></div>';
        }
        if (!$signers) {
            $sig = '<p class=todo>[Indique os gerentes ou administradores em Prestação de contas]</p>';
        }
        $placeDate = ($t['place'] !== '' ? $e($t['place']) : '<span class=todo>[local]</span>') . ', ' . ($date ? self::longDate($date) : '<span class=todo>[data]</span>');

        $firma = $e(Company::firma($db));
        $draft = $st['closed'] ? '' : '<div class=draft>Rascunho: o exercício ainda não está fechado</div>';
        $auto = $autoprint ? '<script>window.addEventListener("load",()=>setTimeout(()=>window.print(),300))</script>' : '';
        $relTitle = $society ? 'Relatório de gestão' : 'Relatório da atividade';
        $idHtml = Company::identityHtml($db);
        $pending = $st['missing'] ? '<div class="bar-note">Falta: ' . $e(implode(' ', $st['missing'])) . '</div>' : '';
        return '<!doctype html><html lang="pt"><head><meta charset="utf-8"><title>Contas de ' . $year . ' — ' . $firma . '</title><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<style>' . self::css() . '</style></head><body>'
            . '<div class="bar"><button onclick="window.close()">Fechar</button><button class="primary" onclick="window.print()">Imprimir / guardar PDF</button></div>' . $pending
            . "<section class=\"page cover\">{$draft}<h1>{$firma}</h1><h2>Prestação de contas do exercício de {$year}</h2>"
            . '<p>Período de 1 de janeiro a 31 de dezembro de ' . $year . '</p><ol><li>Balanço</li><li>Demonstração dos resultados por naturezas</li><li>Anexo</li><li>' . $relTitle . '</li></ol>' . $idHtml . '</section>'
            . "<section class=page><h2>Balanço em 31 de dezembro de {$year}</h2><p class=unit>Valores em escudos cabo-verdianos (ECV)</p><table>{$th}<tbody>{$bal}</tbody></table></section>"
            . "<section class=page><h2>Demonstração dos resultados por naturezas — {$year}</h2><p class=unit>Valores em ECV. Rendimentos positivos, gastos negativos.</p><table>{$th}<tbody>{$dr}</tbody></table></section>"
            . "<section class=page><h2>Anexo às demonstrações financeiras de {$year}</h2>{$anexo}</section>"
            . "<section class=page><h2>{$relTitle} do exercício de {$year}</h2>{$relat}<p class=place>{$placeDate}</p><p>" . ($society ? 'A gerência / o conselho de administração' : 'O empresário') . ":</p><div class=sigs>{$sig}</div></section>"
            . $auto . '</body></html>';
    }

    private static function relatedSummary(array $rel, callable $e, callable $m): string
    {
        if (!$rel['rows']) {
            return '<p>Não houve operações com partes relacionadas registadas no exercício.</p>';
        }
        $by = [];
        foreach ($rel['rows'] as $x) {
            $by[$x['party']] ??= [0, 0, 0];
            $by[$x['party']][0] += (int) $x['debit_cents'];
            $by[$x['party']][1] += (int) $x['credit_cents'];
            $by[$x['party']][2]++;
        }
        $h = '<table><thead><tr><th>Parte relacionada</th><th class=num>Lançamentos</th><th class=num>Débitos</th><th class=num>Créditos</th></tr></thead><tbody>';
        foreach ($by as $name => [$d, $c, $n]) {
            $h .= "<tr><td>{$e($name)}</td><td class=num>{$n}</td><td class=num>{$m($d)}</td><td class=num>{$m($c)}</td></tr>";
        }
        return $h . '</tbody></table>' . ($rel['missing'] ? '<p class=todo>' . $rel['missing'] . ' operação(ões) com o sócio único sem documento escrito anexado (art. 230.º, n.º 2).</p>' : '');
    }

    private static function allocationHtml(?array $a, int $year, callable $e, callable $m): string
    {
        if ($a === null) {
            return '';
        }
        if (isset($a['error'])) {
            return '<p class=todo>[' . $e($a['error']) . ']</p>';
        }
        if (!empty($a['nothing'])) {
            return '<p>' . $e($a['message']) . '</p>';
        }
        $h = '<p>' . ($a['posted'] ? 'Aplicação deliberada em ' . self::dmy($a['date']) . ' (ata ' . $e($a['minutes']) . ')' : 'A gerência propõe a seguinte aplicação') . ' do resultado líquido de ' . $year . ', de ' . $m($a['profit']) . ' ECV:</p><table><tbody>';
        foreach ([['Cobertura de prejuízos transitados', $a['losses']], ['Reserva legal', $a['legal_reserve']], ['Outras reservas', $a['other_reserves']], ['Dividendos', $a['dividends']], ['Resultados transitados', $a['retained']]] as [$l, $v]) {
            if ($v) {
                $h .= "<tr><td>{$l}</td><td class=num>{$m($v)}</td></tr>";
            }
        }
        return $h . '</tbody></table>' . (!empty($a['below_min_reason']) ? '<p>Dividendo abaixo de metade do lucro distribuível: ' . $e($a['below_min_reason']) . '.</p>' : '');
    }

    // ------------------------------------------------------------------ ata

    /** Ata da assembleia que aprova as contas e a aplicação de resultados (ou decisão do sócio único). */
    public static function minutesHtml(Db $db, int $year, bool $autoprint = false): string
    {
        $legal = Company::legal($db);
        if (!Company::isSociety($legal['legal_form'])) {
            throw new UserError('A ata é para sociedades comerciais. Indique a forma jurídica em Empresa e cópias → Dados legais.');
        }
        $e = static fn($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        $m = static fn(?int $c) => $c === null ? '' : Money::format($c);
        $t = self::texts($db, $year);
        $single = $legal['legal_form'] === 'unipessoal';
        $alloc = self::allocation($db, $year);
        $date = $t['ata_data'] !== '' ? $t['ata_data'] : ($alloc['date'] ?? (Company::annualAccounts($db)[(string) $year]['approved'] ?? ''));
        $partners = Partners::current($db, $date !== '' ? $date : date('Y-m-d'));
        $todo = static fn(string $w) => '<span class=todo>[' . $e($w) . ']</span>';
        $f = static fn(string $k, string $w) => $t[$k] !== '' ? $e($t[$k]) : $todo($w);
        $firma = $e(Company::firma($db));
        $sa = $legal['legal_form'] === 'sa';
        $list = '';
        foreach ($partners as $p) {
            $list .= '<li>' . $e($p['name']) . ($p['nif'] ? ', NIF ' . $e($p['nif']) : '') . ', titular de ' . ($sa && $p['shares'] ? $e($p['shares']) . ' ações no valor nominal de ' : 'uma quota no valor nominal de ') . $m((int) $p['nominal_cents']) . ' ECV</li>';
        }
        $list = $list !== '' ? "<ul>{$list}</ul>" : '<p>' . $todo('registe os sócios em Sócios, capital e lucros') . '</p>';
        $when = ($date !== '' ? self::longDate($date) : $todo('data')) . ', pelas ' . $f('ata_hora', 'hora');
        $allocTxt = self::allocationHtml($alloc, $year, $e, $m);
        $title = $single ? 'Decisão do sócio único' : 'Ata n.º ' . $f('ata_numero', 'n.º');
        $intro = $single
            ? "<p>Aos {$when}, em {$f('ata_local', 'lugar')}, o sócio único da sociedade {$firma}, no exercício dos poderes da assembleia geral (art. 230.º, n.º 1, do Código das Sociedades Comerciais):</p>{$list}<p>tomou as decisões seguintes sobre a ordem de trabalhos abaixo.</p>"
            : "<p>Aos {$when}, reuniu em {$f('ata_local', 'lugar')} a assembleia geral da sociedade {$firma}, sob a presidência de {$f('ata_presidente', 'presidente')}" . ($t['ata_secretario'] !== '' ? ', secretariada por ' . $e($t['ata_secretario']) : '') . ", estando presentes ou representados os sócios:</p>{$list}";
        $body = "<h3>Ordem de trabalhos</h3><ol><li>Apreciar e votar o " . ($sa ? 'relatório de gestão e as contas' : 'relatório de gestão e as contas') . " do exercício de {$year};</li><li>Deliberar sobre a proposta de aplicação de resultados.</li></ol>"
            . "<h3>Documentos apresentados</h3><p>Relatório de gestão, balanço, demonstração dos resultados e anexo do exercício de {$year}, assinados pela gerência" . ($legal['supervision'] ? ', e o parecer do órgão de fiscalização' : '') . '.</p>'
            . "<h3>Ponto um</h3><p>" . ($single ? 'O sócio único aprovou' : 'Foram aprovados') . " o relatório de gestão e as contas do exercício de {$year}, que apresentam um resultado líquido de " . $m(Reports::incomeStatement($db, $year)['resultado_liquido']) . ' ECV.</p>'
            . "<h3>Ponto dois</h3>{$allocTxt}<p>" . ($single ? 'O sócio único aprovou esta aplicação.' : 'A proposta foi aprovada.') . ($alloc && ($alloc['dividends'] ?? 0) > 0 ? ' Os dividendos são pagos aos sócios na proporção das suas participações, no prazo de 30 dias.' : '') . '</p>'
            . ($single ? '' : '<h3>Votações</h3><p>' . $f('ata_votacao', 'resultado das votações') . '</p>')
            . (trim($t['ata_outros']) !== '' ? '<h3>Outras declarações</h3><p>' . nl2br($e($t['ata_outros'])) . '</p>' : '')
            . '<p>Nada mais havendo a tratar, foi encerrada a ' . ($single ? 'decisão' : 'reunião') . ', da qual se lavrou a presente ' . ($single ? 'ata, que vai ser assinada pelo sócio único e transcrita no livro de atas' : 'ata, que vai ser assinada' . ($t['ata_presidente'] !== '' ? ' pelo presidente' : '') . ' e por quem a redigiu, e transcrita no livro de atas') . '.</p>';
        $sig = '';
        foreach ($single ? $partners : array_filter([$t['ata_presidente'], $t['ata_secretario']]) as $s) {
            $name = is_array($s) ? $s['name'] : $s;
            $sig .= '<div class=sig><div class=line></div>' . $e($name) . '</div>';
        }
        if ($sig === '') {
            $sig = '<div class=sig><div class=line></div>&nbsp;</div><div class=sig><div class=line></div>&nbsp;</div>';
        }
        $auto = $autoprint ? '<script>window.addEventListener("load",()=>setTimeout(()=>window.print(),300))</script>' : '';
        return '<!doctype html><html lang="pt"><head><meta charset="utf-8"><title>' . strip_tags($title) . ' — ' . $firma . '</title><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<style>' . self::css() . '</style></head><body>'
            . '<div class="bar"><button onclick="window.close()">Fechar</button><button class="primary" onclick="window.print()">Imprimir / guardar PDF</button></div>'
            . "<section class=page><h1>{$firma}</h1><h2>{$title}</h2>{$intro}{$body}<div class=sigs>{$sig}</div>" . Company::identityHtml($db) . '</section>' . $auto . '</body></html>';
    }

    // ------------------------------------------------------------------ auxiliares

    private static function css(): string
    {
        return '@page { size: A4; margin: 18mm; }
  body { font: 12px/1.5 -apple-system, "Segoe UI", Roboto, Arial, sans-serif; color: #1c2430; margin: 0; background: #eef1f5; }
  .page { background: #fff; max-width: 210mm; margin: 16px auto; padding: 18mm; box-shadow: 0 4px 24px rgba(0,0,0,.08); box-sizing: border-box; }
  .cover { min-height: 240mm; display: flex; flex-direction: column; justify-content: center; position: relative; }
  .cover h1 { font-size: 26px; margin: 0 0 8px; } .cover h2 { font-size: 18px; font-weight: 500; margin: 0 0 16px; }
  .bar { max-width: 210mm; margin: 16px auto 0; display: flex; gap: 8px; justify-content: flex-end; }
  .bar button { font: inherit; font-size: 14px; padding: 8px 16px; border-radius: 6px; border: 1px solid #c8d0da; background: #fff; cursor: pointer; }
  .bar button.primary { background: #0f5ea8; color: #fff; border-color: #0f5ea8; }
  .bar-note { max-width: 210mm; margin: 8px auto 0; padding: 8px 12px; background: #fff6e0; border: 1px solid #f0d38a; border-radius: 6px; font-size: 12px; box-sizing: border-box; }
  h1 { font-size: 18px; margin: 0 0 4px; } h2 { font-size: 15px; margin: 0 0 12px; } h3 { font-size: 13px; margin: 18px 0 6px; }
  table { width: 100%; border-collapse: collapse; margin: 6px 0 12px; }
  th { text-align: left; font-size: 10px; text-transform: uppercase; color: #5b6675; border-bottom: 1.5px solid #1c2430; padding: 5px 4px; }
  td { padding: 4px; border-bottom: 1px solid #e3e7ec; }
  tr.sec td { font-weight: 700; font-size: 13px; padding-top: 12px; border-bottom: 1.5px solid #1c2430; }
  tr.sub td { font-weight: 600; color: #3d4756; }
  tr.tot td { font-weight: 600; } tr.grand td { font-weight: 700; border-top: 1.5px solid #1c2430; }
  .num { text-align: right; white-space: nowrap; font-variant-numeric: tabular-nums; }
  .unit { color: #5b6675; font-size: 11px; margin: -6px 0 8px; }
  .todo { color: #a15c00; font-style: italic; }
  .draft { position: absolute; top: 18mm; right: 18mm; color: #a11; border: 1.5px solid #a11; padding: 4px 8px; font-weight: 700; text-transform: uppercase; font-size: 11px; }
  .place { margin-top: 28px; }
  .sigs { display: flex; flex-wrap: wrap; gap: 28px 40px; margin-top: 24px; }
  .sig { width: 70mm; font-size: 12px; } .sig .line { border-bottom: 1px solid #1c2430; height: 42px; font-size: 10px; color: #a15c00; display: flex; align-items: flex-end; } .sig span { color: #5b6675; }
  .legal-id { margin-top: 32px; padding-top: 8px; border-top: 1px solid #e3e7ec; color: #3d4756; font-size: 10px; }
  @media print { body { background: #fff; } .page { box-shadow: none; margin: 0; padding: 0; max-width: none; page-break-after: always; } .page:last-of-type { page-break-after: auto; } .bar, .bar-note { display: none; } .cover { min-height: 250mm; } }';
    }

    private static function dmy(string $iso): string
    {
        return date('d/m/Y', strtotime($iso));
    }

    private static function longDate(string $iso): string
    {
        $months = ['janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];
        $t = strtotime($iso);
        return (int) date('j', $t) . ' de ' . $months[(int) date('n', $t) - 1] . ' de ' . date('Y', $t);
    }
}
