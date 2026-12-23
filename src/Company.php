<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Dados legais da empresa e menções obrigatórias em todos os documentos que saem para fora (v0.16).
 *
 * - Sociedades: firma, capital social e realizado, sede, n.º de matrícula, conservatória, NIF e, se for o caso,
 *   "em liquidação" em contratos, correspondência, publicações e toda a atividade externa (art. 169.º do Código das
 *   Sociedades Comerciais, DL 2/2019; coima de 50.000$ a 300.000$, art. 448.º, n.º 2).
 * - Empresário em nome individual: firma, nome do estabelecimento, domicílio profissional e n.º de matrícula em toda a
 *   correspondência (art. 15.º do Código Comercial, DL 1/2019).
 *
 * Os dados ficam em meta (company_*). O bloco de identificação é o mesmo nas faturas, extratos, cartas de cobrança,
 * recibos de vencimento, relatórios impressos e emails: ver identityText() / identityHtml().
 * Também aqui: avisos da firma face à forma jurídica, metade do capital perdida (art. 43.º) e revisão legal de contas
 * (art. 222.º), e o registo da aprovação e do depósito das contas anuais (arts. 71.º e 76.º).
 */
final class Company
{
    /** Formas jurídicas (código => nome). As três primeiras são sociedades comerciais. */
    public const LEGAL_FORMS = [
        'lda' => 'Sociedade por quotas (Lda)',
        'unipessoal' => 'Sociedade unipessoal por quotas',
        'sa' => 'Sociedade anónima (S.A.)',
        'ei' => 'Empresário em nome individual',
        'ace' => 'Agrupamento complementar de empresas (A.C.E.)',
        'outra' => 'Outra pessoa coletiva',
    ];

    /** Campos em meta: chave da API => chave em meta. */
    private const FIELDS = [
        'legal_form' => 'company_legal_form',
        'capital' => 'company_capital_cents',
        'capital_paid' => 'company_capital_paid_cents',
        'registry_no' => 'company_registry_no',
        'registry_office' => 'company_registry_office',
        'establishment' => 'company_establishment',
        'liquidation' => 'company_liquidation',
        'supervision' => 'company_supervision',
    ];

    /** Dados da empresa aberta para o browser (cabeçalho, documentos, dados legais). Faz a cópia automática do dia. */
    public static function info(Db $db): array
    {
        Companies::autoBackup(basename($db->path, '.ideia'));
        if (Regime::isRempe($db) && !Updates::locked()) {
            Regime::ensureCodes($db); // empresas REMPE criadas antes da v0.17 ganham o código TEU
        }
        return [
            'id' => basename($db->path, '.ideia'),
            'name' => $db->meta('company_name'),
            'nif' => $db->meta('company_nif'),
            'address' => $db->meta('company_address'),
            'city' => $db->meta('company_city'),
            'regime' => Regime::at($db),
            'regime_info' => Regime::info($db),
            'integrity_locked' => Integrity::locked($db),
            // caminho do ficheiro só no próprio computador (no servidor não se revelam pastas)
            'path' => Server::exposeDetails() ? $db->path : null,
            'allow_remote' => (bool) Config::get('allow_remote', false),
            'years' => Ledger::fiscalYears($db),
            'journals' => Ledger::journals($db),
            'vat_codes' => Ledger::vatCodes($db),
            'drafts' => (int) $db->value("SELECT COUNT(*) FROM entries WHERE status = 'rascunho'"),
            'phone' => $db->meta('company_phone'),
            'email' => $db->meta('company_email'),
            'bank' => $db->meta('company_bank'),
            'tax_office' => $db->meta('company_tax_office'),
            'tax_offices' => Dpr::TAX_OFFICES,
            'sales_footer' => $db->meta('sales_footer'),
            'cash_defaults' => Sales::cashDefaults($db),
            'cash_accounts' => Sales::treasuryAccounts($db),
            'logo' => $db->meta('company_logo'),
            'sales_drafts' => (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'rascunho'"),
            // v0.16: dados legais e menções obrigatórias (art. 169.º do CSC, art. 15.º do Código Comercial)
            'legal' => self::legal($db),
            'legal_forms' => self::LEGAL_FORMS,
            'identity' => self::identityText($db),
            'legal_missing' => self::missing($db),
            'firma_warnings' => self::firmaWarnings((string) $db->meta('company_name'), (string) ($db->meta('company_legal_form') ?? '')),
            'annual_accounts' => self::annualAccounts($db),
        ];
    }

    /** Grava os dados da empresa e os dados legais numa transação; devolve os avisos da firma e as menções em falta. */
    public static function update(Db $db, array $in): array
    {
        $nif = preg_replace('/\D/', '', (string) ($in['nif'] ?? '')) ?? '';
        if ($nif !== '' && strlen($nif) !== 9) {
            throw new UserError('O NIF deve ter 9 dígitos.');
        }
        if (trim((string) ($in['name'] ?? '')) === '') {
            throw new UserError('Indique o nome da empresa.');
        }
        $warnings = $db->transaction(static function () use ($db, $in, $nif): array {
            foreach (['name' => 'company_name', 'address' => 'company_address', 'city' => 'company_city',
                'phone' => 'company_phone', 'email' => 'company_email', 'bank' => 'company_bank', 'sales_footer' => 'sales_footer'] as $k => $meta) {
                if (isset($in[$k])) {
                    $db->setMeta($meta, trim((string) $in[$k]));
                }
            }
            foreach (['cash_account_default' => ['sales_cash_account', 'numerário'], 'bank_account_default' => ['sales_bank_account', 'transferências, cartões e cheques']] as $k => [$meta, $what]) {
                if (!isset($in[$k])) {
                    continue;
                }
                $acc = preg_replace('/\D/', '', (string) $in[$k]) ?? '';
                if ($acc !== '' && ($acc[0] !== '1' || !Ledger::isMovementAccount($db, $acc))) {
                    throw new UserError("A conta {$acc} (por omissão para {$what}) tem de ser uma conta de caixa ou banco de movimento (classe 1).");
                }
                $db->setMeta($meta, $acc !== '' ? $acc : null);
            }
            $db->setMeta('company_nif', $nif);
            if (array_key_exists('tax_office', $in)) {
                // v25: repartição de finanças (código cd_af da DPR)
                $office = trim((string) $in['tax_office']);
                if ($office !== '' && !isset(Dpr::TAX_OFFICES[$office])) {
                    throw new UserError('Repartição de finanças inválida.');
                }
                $db->setMeta('company_tax_office', $office !== '' ? $office : null);
            }
            $warnings = self::saveLegal($db, $in);
            $db->audit('empresa.alterada', []);
            return $warnings;
        });
        return ['ok' => true, 'warnings' => $warnings, 'missing' => self::missing($db)];
    }

    /** Logótipo (PNG, JPG ou WEBP até 300 KB), guardado no ficheiro da empresa; null tira-o. */
    public static function setLogo(Db $db, ?string $content, string $name): bool
    {
        if ($content === null) {
            $db->setMeta('company_logo', null);
            return true;
        }
        $mime = (new \finfo(FILEINFO_MIME_TYPE))->buffer($content) ?: '';
        if (!in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            throw new UserError('O logótipo tem de ser uma imagem PNG, JPG ou WEBP.');
        }
        if (strlen($content) > 300 * 1024) {
            throw new UserError('O logótipo tem de ter menos de 300 KB.');
        }
        $db->setMeta('company_logo', 'data:' . $mime . ';base64,' . base64_encode($content));
        $db->audit('empresa.logotipo', ['file' => $name]);
        return true;
    }

    public static function isSociety(?string $form): bool
    {
        return in_array($form, ['lda', 'unipessoal', 'sa'], true);
    }

    /** Dados legais guardados (valores em centavos; null quando em branco). */
    public static function legal(Db $db): array
    {
        $int = static fn($v) => $v === null || $v === '' ? null : (int) $v;
        return [
            'legal_form' => (string) ($db->meta('company_legal_form') ?? ''),
            'capital' => $int($db->meta('company_capital_cents')),
            'capital_paid' => $int($db->meta('company_capital_paid_cents')),
            'registry_no' => (string) ($db->meta('company_registry_no') ?? ''),
            'registry_office' => (string) ($db->meta('company_registry_office') ?? ''),
            'establishment' => (string) ($db->meta('company_establishment') ?? ''),
            'liquidation' => (string) ($db->meta('company_liquidation') ?? ''),
            'supervision' => (bool) $db->meta('company_supervision'),
        ];
    }

    /**
     * Grava os dados legais indicados (só as chaves presentes em $in). Capital em escudos ("1 000 000" ou "1000000,00").
     * Devolve os avisos da firma (não bloqueiam).
     */
    public static function saveLegal(Db $db, array $in): array
    {
        if (array_key_exists('legal_form', $in)) {
            $f = trim((string) $in['legal_form']);
            if ($f !== '' && !isset(self::LEGAL_FORMS[$f])) {
                throw new UserError('Forma jurídica desconhecida.');
            }
            $db->setMeta('company_legal_form', $f !== '' ? $f : null);
        }
        $money = static function (string $k, string $label) use ($in): ?int {
            $raw = trim((string) ($in[$k] ?? ''));
            if ($raw === '') {
                return null;
            }
            try {
                $c = Money::toCents($raw);
            } catch (\Throwable) {
                throw new UserError("Valor inválido em \"{$label}\".");
            }
            if ($c <= 0) {
                throw new UserError("Valor inválido em \"{$label}\".");
            }
            return $c;
        };
        $cap = array_key_exists('capital', $in) ? $money('capital', 'Capital social') : self::legal($db)['capital'];
        $paid = array_key_exists('capital_paid', $in) ? $money('capital_paid', 'Capital realizado') : ($cap === null ? null : self::legal($db)['capital_paid']);
        if ($paid !== null && $cap === null) {
            throw new UserError('Indique o capital social antes do capital realizado.');
        }
        if ($paid !== null && $paid > $cap) {
            throw new UserError('O capital realizado não pode ser maior do que o capital social.');
        }
        if (array_key_exists('capital', $in)) {
            $db->setMeta('company_capital_cents', $cap !== null ? (string) $cap : null);
        }
        if (array_key_exists('capital_paid', $in) || $cap === null) {
            $db->setMeta('company_capital_paid_cents', $paid !== null ? (string) $paid : null);
        }
        foreach (['registry_no' => 40, 'registry_office' => 120, 'establishment' => 120] as $k => $max) {
            if (array_key_exists($k, $in)) {
                $v = trim(preg_replace('/\s+/', ' ', (string) $in[$k]) ?? '');
                if (mb_strlen($v) > $max) {
                    throw new UserError('Texto demasiado longo (máximo ' . $max . ' caracteres).');
                }
                $db->setMeta(self::FIELDS[$k], $v !== '' ? $v : null);
            }
        }
        if (array_key_exists('liquidation', $in)) {
            $v = trim((string) $in['liquidation']);
            if ($v !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                throw new UserError('Data de início da liquidação inválida.');
            }
            $db->setMeta('company_liquidation', $v !== '' ? $v : null);
        }
        if (array_key_exists('supervision', $in)) {
            $db->setMeta('company_supervision', in_array($in['supervision'], [true, 1, '1', 'true', 'on'], true) ? '1' : null);
        }
        return self::firmaWarnings((string) $db->meta('company_name'), (string) ($db->meta('company_legal_form') ?? ''));
    }

    /** Firma como deve aparecer nos documentos (com "Em liquidação" quando for o caso, art. 169.º, g)). */
    public static function firma(Db $db): string
    {
        $name = trim((string) $db->meta('company_name'));
        return $db->meta('company_liquidation') ? $name . ' — Em liquidação' : $name;
    }

    /**
     * Partes do bloco de identificação legal, sem a firma: sede, NIF, capital, matrícula e conservatória
     * (sociedades) ou estabelecimento, domicílio profissional, NIF e matrícula (empresário em nome individual).
     */
    public static function identityParts(Db $db): array
    {
        $l = self::legal($db);
        $place = implode(', ', array_filter([trim((string) $db->meta('company_address')), trim((string) $db->meta('company_city'))]));
        $parts = [];
        if ($l['legal_form'] === 'ei' && $l['establishment'] !== '') {
            $parts[] = 'Estabelecimento: ' . $l['establishment'];
        }
        if ($place !== '') {
            $parts[] = ($l['legal_form'] === 'ei' ? 'Domicílio profissional: ' : 'Sede: ') . $place;
        }
        if ($db->meta('company_nif')) {
            $parts[] = 'NIF ' . $db->meta('company_nif');
        }
        if ($l['capital'] !== null) {
            $cap = 'Capital social ' . self::money($l['capital']);
            if ($l['capital_paid'] !== null && $l['capital_paid'] !== $l['capital']) {
                $cap .= ' (realizado ' . self::money($l['capital_paid']) . ')';
            }
            $parts[] = $cap;
        }
        if ($l['registry_no'] !== '') {
            $parts[] = 'Matrícula n.º ' . $l['registry_no'] . ($l['registry_office'] !== '' ? ' na ' . self::office($l['registry_office']) : '');
        } elseif ($l['registry_office'] !== '') {
            $parts[] = 'Matriculada na ' . self::office($l['registry_office']);
        }
        return $parts;
    }

    /** Bloco de identificação numa linha: "Firma · Sede: … · NIF … · Capital social … · Matrícula n.º …". */
    public static function identityText(Db $db): string
    {
        return implode(' · ', array_filter([self::firma($db), ...self::identityParts($db)]));
    }

    /** O mesmo bloco em HTML (escapado), para os documentos impressos. */
    public static function identityHtml(Db $db): string
    {
        return '<div class="legal-id">' . htmlspecialchars(self::identityText($db), ENT_QUOTES, 'UTF-8') . '</div>';
    }

    /** "1 000 000,00 ECV" (sem centavos quando é um valor redondo: "1 000 000 ECV"). */
    private static function money(int $cents): string
    {
        $s = Money::format($cents);
        return (str_ends_with($s, ',00') ? substr($s, 0, -3) : $s) . ' ECV';
    }

    /** "Praia" → "Conservatória do Registo Comercial da Praia"; um nome completo fica como está. */
    private static function office(string $office): string
    {
        return preg_match('/^conservat/i', $office) ? $office : 'Conservatória do Registo Comercial de ' . $office;
    }

    /**
     * Menções obrigatórias em falta (nomes para o aviso). Vazio = completo. Sem forma jurídica indicada, só a forma
     * aparece em falta (não se sabe que menções são exigidas).
     */
    public static function missing(Db $db): array
    {
        $l = self::legal($db);
        $out = [];
        if ($l['legal_form'] === '') {
            $out[] = 'forma jurídica';
        }
        if (trim((string) $db->meta('company_name')) === '') {
            $out[] = 'firma';
        }
        if (!$db->meta('company_nif')) {
            $out[] = 'NIF';
        }
        if (trim((string) $db->meta('company_address')) === '') {
            $out[] = $l['legal_form'] === 'ei' ? 'domicílio profissional' : 'sede';
        }
        if ($l['legal_form'] !== '' && $l['registry_no'] === '') {
            $out[] = 'n.º de matrícula';
        }
        if (self::isSociety($l['legal_form'])) {
            if ($l['capital'] === null) {
                $out[] = 'capital social';
            }
            if ($l['registry_office'] === '') {
                $out[] = 'conservatória do registo comercial';
            }
        }
        return $out;
    }

    /** Avisos (não bloqueiam) quando a firma não tem a terminação exigida para a forma jurídica. */
    public static function firmaWarnings(string $name, string $form): array
    {
        $n = trim($name);
        if ($n === '' || $form === '') {
            return [];
        }
        $endsLda = (bool) preg_match('/\b(limitada|lda\.?)$/iu', $n);
        return match ($form) {
            'lda' => $endsLda ? [] : ['A firma de uma sociedade por quotas termina em "Limitada" ou "Lda" (art. 174.º do Código das Sociedades Comerciais).'],
            'unipessoal' => array_values(array_filter([
                preg_match('/sociedade\s+unipessoal/iu', $n) ? null : 'A firma de uma sociedade unipessoal inclui "Sociedade Unipessoal" antes de "Lda" (art. 229.º do Código das Sociedades Comerciais).',
                $endsLda ? null : 'A firma de uma sociedade unipessoal por quotas termina em "Limitada" ou "Lda" (arts. 174.º e 229.º do Código das Sociedades Comerciais).',
            ])),
            'sa' => preg_match('/((?i:sociedade\s+an[oó]nima)|\bS\.?\s?A\.?)$/u', $n) ? [] : ['A firma de uma sociedade anónima termina em "Sociedade Anónima" ou "S.A." (art. 236.º do Código das Sociedades Comerciais).'],
            'ace' => preg_match('/(agrupamento\s+complementar\s+de\s+empresas|\bA\.?\s?C\.?\s?E\.?)/iu', $n) ? [] : ['A firma de um agrupamento complementar de empresas tem "Agrupamento Complementar de Empresas" ou "A.C.E." (art. 35.º do Código Comercial).'],
            default => [],
        };
    }

    // ------------------------------------------------------------------ avisos legais (Notifications, Calendar)

    /** Último exercício fechado (as "contas de exercício" do art. 43.º), ou null. */
    public static function lastClosedYear(Db $db): ?int
    {
        $y = $db->value("SELECT MAX(year) FROM fiscal_years WHERE status = 'fechado'");
        return $y !== null ? (int) $y : null;
    }

    /**
     * Metade do capital perdida (art. 43.º do CSC): capital próprio do último exercício fechado abaixo de metade do
     * capital social. Só para sociedades com capital social indicado (ou saldo na conta 51).
     *
     * @return array{year:int, equity:int, capital:int}|null
     */
    public static function halfCapitalLoss(Db $db): ?array
    {
        $l = self::legal($db);
        if (!self::isSociety($l['legal_form'])) {
            return null;
        }
        $year = self::lastClosedYear($db);
        if ($year === null) {
            return null;
        }
        $capital = $l['capital'];
        if ($capital === null) {
            $leaf = Reports::leafBalances($db, $year, 1, 12, true);
            $capital = 0;
            foreach ($leaf as $acc => $bal) {
                if (str_starts_with((string) $acc, '51')) {
                    $capital -= (int) $bal; // saldo credor
                }
            }
        }
        if ($capital <= 0) {
            return null;
        }
        $equity = (int) Reports::balanceSheet($db, $year, 12, true)['total_capital_proprio'];
        return $equity * 2 < $capital ? ['year' => $year, 'equity' => $equity, 'capital' => $capital] : null;
    }

    /**
     * Revisão legal de contas (art. 222.º, n.º 2, do CSC): sociedade por quotas sem órgão de fiscalização com volume de
     * negócios ou n.º de trabalhadores acima dos limites (regras com data: audit_turnover_cents, audit_employees) no
     * último exercício completo. Sociedade anónima sem órgão de fiscalização indicado: conselho fiscal ou fiscal único
     * são obrigatórios (art. 239.º).
     *
     * @return array{kind:string, year:?int, turnover:?int, employees:?int, turnover_limit:?int, employees_limit:?int}|null
     */
    public static function auditRequired(Db $db): ?array
    {
        $l = self::legal($db);
        if ($l['supervision'] || !self::isSociety($l['legal_form'])) {
            return null;
        }
        if ($l['legal_form'] === 'sa') {
            return ['kind' => 'sa', 'year' => null, 'turnover' => null, 'employees' => null, 'turnover_limit' => null, 'employees_limit' => null];
        }
        $year = $db->value("SELECT MAX(year) FROM fiscal_years WHERE end_date < ?", [date('Y-m-d')]);
        if ($year === null) {
            return null;
        }
        $year = (int) $year;
        $day = "{$year}-12-31";
        $tLimit = FiscalParams::get($db, 'audit_turnover_cents', $day);
        $eLimit = FiscalParams::get($db, 'audit_employees', $day);
        if ($tLimit === null && $eLimit === null) {
            return null; // limites ainda não confirmados em Parâmetros fiscais
        }
        $turnover = (int) (Reports::incomeStatement($db, $year)['lines'][0]['value'] ?? 0);
        $employees = (int) $db->value('SELECT COUNT(*) FROM employees WHERE (start_date IS NULL OR start_date <= ?) AND (end_date IS NULL OR end_date >= ?)',
            [$day, "{$year}-01-01"]);
        $over = ($tLimit !== null && $turnover > (int) $tLimit) || ($eLimit !== null && $employees > (int) $eLimit);
        return $over ? ['kind' => 'lda', 'year' => $year, 'turnover' => $turnover, 'employees' => $employees,
            'turnover_limit' => $tLimit !== null ? (int) $tLimit : null, 'employees_limit' => $eLimit !== null ? (int) $eLimit : null] : null;
    }

    // ------------------------------------------------------------------ contas anuais: aprovação e depósito

    /** Estado das contas anuais por exercício: [ano => ['approved' => data, 'minutes' => ref, 'deposited' => data]]. */
    public static function annualAccounts(Db $db): array
    {
        $a = json_decode((string) $db->meta('contas_anuais'), true);
        return is_array($a) ? $a : [];
    }

    /** Regista (ou limpa, com data vazia) a aprovação e o depósito das contas de um exercício. */
    public static function saveAnnualAccounts(Db $db, int $year, array $in): array
    {
        if (!$db->value('SELECT 1 FROM fiscal_years WHERE year = ?', [$year])) {
            throw new UserError('Exercício inexistente.');
        }
        $date = static function (string $k, string $label) use ($in): ?string {
            $v = trim((string) ($in[$k] ?? ''));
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
        };
        $approved = $date('approved', 'Aprovadas em');
        $deposited = $date('deposited', 'Depositadas em');
        if ($approved !== null && $approved <= "{$year}-12-31") {
            throw new UserError("As contas de {$year} só podem ser aprovadas depois do fim do exercício.");
        }
        if ($deposited !== null && ($approved === null || $deposited < $approved)) {
            throw new UserError('O depósito na conservatória é feito depois da aprovação das contas.');
        }
        $minutes = mb_substr(trim((string) ($in['minutes'] ?? '')), 0, 120);
        $all = self::annualAccounts($db);
        $row = array_filter(['approved' => $approved, 'minutes' => $minutes !== '' ? $minutes : null, 'deposited' => $deposited], static fn($v) => $v !== null);
        if ($row) {
            $all[(string) $year] = $row;
        } else {
            unset($all[(string) $year]);
        }
        ksort($all);
        $db->setMeta('contas_anuais', $all ? json_encode($all, JSON_UNESCAPED_UNICODE) : null);
        $db->audit('contas.anuais', ['year' => $year] + $row);
        return $all;
    }
}
