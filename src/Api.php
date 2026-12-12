<?php
declare(strict_types=1);

namespace Ideia;

use Ideia\Import\Csv;
use Ideia\Saft\Exporter;
use Ideia\Saft\Importer;

/**
 * Encaminhamento das ações da API. Cada ação recebe ($db|null, $in) e devolve dados serializáveis em JSON.
 */
final class Api
{
    /** Ações que não precisam de empresa aberta. */
    private const GLOBAL = ['ping', 'bugs.report', 'bugs.flush', 'bugs.status', 'bugs.save', 'bugs.test', 'auth.status', 'auth.login', 'auth.logout', 'auth.setup', 'auth.users', 'auth.user_save', 'auth.user_delete', 'auth.disable', 'auth.password', 'auth.profile', 'auth.log', 'system.check', 'companies.list', 'companies.create', 'companies.restore', 'portfolio',
        'terms.status', 'terms.accept', 'notifications.list', 'notifications.count', 'notifications.read', 'notifications.delete',
        'updates.status', 'updates.check', 'updates.start', 'updates.rollback', 'updates.resume', 'updates.settings',
        'backup.external_status', 'backup.external_save', 'backup.external_now', 'system.techdoc'];

    /** Ações disponíveis sem sessão iniciada (quando há palavra-passe). */
    private const PUBLIC = ['ping', 'auth.status', 'auth.login', 'bugs.report', 'bugs.flush'];

    /** No servidor (internet) o envio de erros não fica aberto a visitantes anónimos (encheria a fila). */
    private static function public(): array
    {
        return Server::isServer() ? ['ping', 'auth.status', 'auth.login'] : self::PUBLIC;
    }

    /** Ações só para o perfil administrador (contabilista), quando há utilizadores. */
    private const ADMIN = ['bugs.save', 'bugs.test', 'auth.users', 'auth.user_save', 'auth.user_delete', 'auth.disable', 'company.update', 'company.logo', 'regime.change', 'regime.undo', 'teu.ficha', 'teu.post', 'teu.declare', 'accounts.save',
        'years.create', 'years.lock', 'years.close', 'years.open_next', 'years.accounts', 'partners.save', 'partners.delete', 'capital.operation', 'capital.sync', 'profits.post', 'profits.undo', 'contas.save', 'company.managers', 'vat.post', 'vat.code_save', 'vat.change_rate', 'fiscal.save', 'fiscal.rule_decide', 'fiscal.rule_delete', 'irpc.post', 'efatura.save', 'saft.import', 'csv.import', 'companies.create', 'companies.restore',
        'assets.post', 'assets.unpost', 'assets.dispose', 'inventory.post', 'inventory.unpost', 'payroll.item_save', 'payroll.import_preview', 'payroll.import',
        // operações fiscais irreversíveis (relatório de testes, N10)
        'sales.cancel', 'entries.reverse', 'efatura.exclude', 'auth.log',
        // atualizações e cópias externas (v0.13)
        'updates.start', 'updates.rollback', 'updates.resume', 'updates.settings', 'backup.external_save',
        // feriados e calendário de trabalho da empresa (v0.20)
        'calendar.holiday_save', 'calendar.holiday_remove', 'calendar.holidays_fill', 'calendar.workweek_save', 'calendar.holiday_work',
        // integridade e comunicação à AT (v0.24, DL 79/2020)
        'integrity.report', 'integrity.resolve', 'efatura.communicated'];

    /** Ações permitidas ao perfil só leitura além das de leitura (GET). */
    private const READONLY_EXTRA = ['integrity.check', 'auth.logout', 'auth.password', 'auth.profile', 'auth.login', 'backup.encrypted', 'notifications.read', 'notifications.delete'];

    /** Ações de leitura (GET). As restantes exigem POST. */
    private const READ = [
        'ping', 'auth.status', 'auth.users', 'auth.log', 'system.check', 'bugs.status', 'companies.list', 'portfolio', 'company.info', 'accounts.list', 'thirdparties.list', 'entries.list', 'entries.get',
        'reports.trial', 'reports.ledger', 'reports.journal', 'reports.balance', 'reports.income', 'vat.settlement',
        'stats.dashboard', 'stats.ratios', 'stats.costs', 'stats.top', 'stats.open', 'stats.forecast', 'stats.budget', 'stats.custom', 'stats.sales', 'stats.purchases', 'stats.terms', 'stats.debts',
        'chain.verify', 'audit.list', 'activity.list', 'imports.list', 'backup.download', 'saft.export', 'saft.validate', 'import.template', 'attachments.list', 'attachments.download',
        'bank.accounts', 'bank.template', 'bank.statements', 'bank.pending', 'bank.matches', 'bank.report',
        'items.list', 'items.families', 'sales.debtors', 'sales.customer', 'sales.statement', 'party.statement', 'party.statement_print', 'sales.meta', 'sales.list', 'sales.export_zip', 'sales.get', 'sales.print', 'sales.series', 'sales.summary', 'sales.verify',
        'purchases.meta', 'purchases.list', 'purchases.export_zip', 'purchases.get', 'purchases.creditors', 'purchases.schedule', 'purchases.supplier', 'purchases.summary', 'purchases.last_account',
        'assets.meta', 'assets.list', 'assets.get', 'assets.preview', 'inventory.status', 'inventory.preview',
        'efatura.overview', 'efatura.documents', 'efatura.xml', 'efatura.check', 'efatura.doc', 'efatura.codes', 'efatura.conference',
        'efatura.files', 'efatura.file', 'efatura.received_xml', 'efatura.communication', 'integrity.status', 'integrity.file', 'system.techdoc', 'efatura.manifests',
        'vat.codes', 'fiscal.params', 'fiscal.rules', 'sales.advances', 'irpc.preview', 'payroll.employees', 'payroll.runs', 'payroll.get', 'payroll.payslip',
        'payroll.items', 'payroll.obligations', 'fiscal.published', 'payroll.payslips', 'payroll.transfers', 'payroll.transfers_csv',
        'payroll.simulate', 'payroll.setup', 'calendar.upcoming', 'calendar.holidays', 'payroll.attendance', 'payroll.leave', 'payroll.annual', 'payroll.declaration', 'month.close', 'month.close_year', 'teu.year', 'partners.list', 'partners.related', 'profits.preview', 'contas.get', 'contas.print', 'contas.minutes',
        'recurring.list', 'recurring.get', 'recurring.summary', 'reminders.preview', 'reminders.print', 'reminders.summary',
        'terms.status', 'notifications.list', 'notifications.count', 'updates.status', 'updates.check', 'backup.external_status',
    ];

    public static function handle(): void
    {
        try {
            self::guard();
            // primeiro pedido depois de trocar a versão: migra as empresas, faz o autoteste e liberta o bloqueio
            Updates::finishIfNeeded();
            $action = (string) ($_GET['action'] ?? '');
            $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
            if ($action === '') {
                throw new UserError('Ação em falta.');
            }
            BugCatcher::setContext($method . ' ' . preg_replace('/[^\w.]/', '', $action));
            if (!in_array($action, self::READ, true) && $method !== 'POST') {
                throw new UserError('Esta ação exige POST.');
            }
            $in = $_GET;
            // o browser nunca manda listas no endereço (?x[]=1): só um pedido feito à mão, que daria avisos do PHP
            foreach ($in as $v) {
                if (is_array($v)) {
                    throw new UserError('Pedido com dados inválidos.');
                }
            }
            if ($method === 'POST') {
                $ct = $_SERVER['CONTENT_TYPE'] ?? '';
                if (str_starts_with($ct, 'application/json')) {
                    $raw = trim((string) file_get_contents('php://input'));
                    $body = $raw === '' ? [] : json_decode($raw, true);
                    if (!is_array($body)) {
                        throw new UserError('Pedido JSON inválido.');
                    }
                    $in = array_merge($in, $body);
                } else {
                    $in = array_merge($in, $_POST);
                    foreach (['options', 'map'] as $k) {
                        if (isset($in[$k]) && is_string($in[$k])) {
                            $in[$k] = json_decode($in[$k], true) ?: [];
                        }
                    }
                }
            }
            // primeiro contabilista (modo servidor, ainda sem utilizadores): a única escrita aceite sem sessão
            $firstSetup = $action === 'auth.setup' && !Auth::enabled();
            if (!in_array($action, self::public(), true) && !$firstSetup && !Auth::loggedIn()) {
                self::json(['ok' => false, 'auth' => true, 'error' => Auth::enabled() ? 'A sessão terminou. Introduza a palavra-passe.' : 'É preciso criar o primeiro utilizador antes de usar o programa.'], 401);
                return;
            }
            self::authorize($action);
            // durante uma atualização só passam leituras (e as ações do próprio atualizador)
            Updates::guard($action, $method);
            $db = null;
            if (!in_array($action, self::GLOBAL, true)) {
                $db = Companies::open((string) ($in['c'] ?? ''));
            }
            // versão que já não conhece uma regra fiscal em vigor: confirmação antes de emitir, processar ou exportar
            Updates::requireFiscalConfirm($action, $db, $in);
            // DL 79/2020, art. 9.º: com a integridade quebrada a empresa fica só de leitura até ao relato técnico do produtor
            Integrity::guard($action, $db, $method);
            Sales::$issued = [];
            $result = self::dispatch($action, $db, $in);
            if ($db && Sales::$issued) {
                // art. 7.º, n.º 1: documento fiscal emitido vai logo à e-Fatura (sem ligação fica pendente, em contingência)
                $auto = Efatura::autoSend($db, Sales::$issued);
                if ($auto && is_array($result)) {
                    $result['efatura_auto'] = $auto;
                }
            }
            Notifications::afterAction($action, $db, $in, $result);
            if ($result instanceof Download) {
                $result->send();
                return;
            }
            self::json(['ok' => true, 'data' => $result]);
        } catch (UpdatingError $e) {
            self::json(['ok' => false, 'error' => $e->getMessage(), 'updating' => true], 503);
        } catch (OutdatedError $e) {
            self::json(['ok' => false, 'error' => $e->getMessage(), 'outdated' => true], 409);
        } catch (UserError $e) {
            if ($e->getCode() === 423) {
                self::json(['ok' => false, 'error' => $e->getMessage(), 'locked' => true], 423);
                return;
            }
            self::json(['ok' => false, 'error' => $e->getMessage()], $e->getCode() === 403 ? 403 : 400);
        } catch (\TypeError $e) {
            // parâmetros com o tipo errado (ex.: lista onde se espera uma data) só chegam de pedidos feitos à mão;
            // fica registado como erro para não esconder uma falha do próprio programa
            error_log('[IDEIA] ' . $e);
            BugCatcher::notify($e, 'warning', false);
            self::json(['ok' => false, 'error' => 'Pedido com dados inválidos.'], 400);
        } catch (\Throwable $e) {
            error_log('[IDEIA] ' . $e);
            BugCatcher::notify($e, 'error', false);
            $msg = $e->getMessage();
            $perm = str_contains($msg, 'readonly database') || str_contains($msg, 'unable to open database');
            if (!Server::exposeDetails()) {
                // no servidor (ou para outro computador) não se mostram caminhos nem mensagens internas do PHP
                $ref = Server::errorRef();
                error_log("[IDEIA] ref {$ref}: {$msg}");
                self::json(['ok' => false, 'error' => ($perm ? 'A pasta de dados do servidor não tem permissão de escrita. ' : 'Erro interno. ')
                    . "Indique ao administrador a referência {$ref} (fica no registo de erros do servidor)."], 500);
                return;
            }
            if ($perm) {
                // causa mais comum no XAMPP: a pasta de dados não pertence ao utilizador do Apache
                $dir = Companies::dataDir();
                self::json(['ok' => false, 'error' => "Sem permissão para escrever na pasta de dados ({$dir}). "
                    . "No Mac, abra o Terminal e corra: sudo chown -R daemon \"{$dir}\" — no Windows, dê permissão de escrita à pasta. Depois recarregue a página."], 500);
                return;
            }
            self::json(['ok' => false, 'error' => 'Erro interno: ' . $msg], 500);
        }
    }

    private static function guard(): void
    {
        if (!Config::get('allow_remote', false) && !Server::isLocalRequest()) {
            throw new UserError('Acesso permitido apenas a partir deste computador. Para usar na rede local, ative allow_remote em config.php (ou IDEIA_ALLOW_REMOTE=1).');
        }
        if (Server::requiresHttps()) {
            throw new UserError('Ligação insegura: este servidor só aceita ligações HTTPS. Abra o endereço começado por https://.', 403);
        }
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST' && ($_SERVER['HTTP_X_REQUESTED_WITH'] ?? '') !== 'IDEIA') {
            throw new UserError('Pedido recusado (cabeçalho em falta).');
        }
    }

    public static function json(array $data, int $status = 200): void
    {
        if (!headers_sent()) { // nos testes (CLI) a saída já começou
            http_response_code($status);
            Server::headers();
            header('Content-Type: application/json; charset=utf-8');
            header('Cache-Control: no-store');
        }
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    /** Resultado de uma alteração do calendário: os registos afetados (nomes de trabalhadores) só para quem tem acesso ao Pessoal. */
    private static function calendarResult(array $r): array
    {
        if (!Auth::canPayroll()) {
            $r['affected'] = [];
        }
        return $r;
    }

    /** Permissões por perfil (só quando há utilizadores configurados). */
    private static function authorize(string $action): void
    {
        if (in_array($action, self::public(), true) || !Auth::enabled()) {
            return;
        }
        $role = Auth::role();
        if ($role === 'leitura' && !in_array($action, self::READ, true) && !in_array($action, self::READONLY_EXTRA, true)) {
            throw new UserError('O seu perfil é "Só leitura": pode consultar, imprimir e exportar, mas não alterar dados.');
        }
        if ($role !== 'admin' && in_array($action, self::ADMIN, true)) {
            throw new UserError('Esta operação é reservada ao contabilista (administrador). O seu perfil é "' . (Auth::ROLES[$role]['name'] ?? $role) . '".');
        }
        if (str_starts_with($action, 'payroll.') && !Auth::canPayroll()) {
            throw new UserError('Não tem acesso ao Pessoal (salários e dados dos trabalhadores). Peça ao administrador para lho dar em Dados e configuração → Empresa e cópias → Utilizadores e acessos.', 403);
        }
    }

    /** Empresa indicada em ?c= (opcional nas ações globais): a sua ligação, ou null. */
    private static function companyPdo(array $in): ?\PDO
    {
        $id = (string) ($in['c'] ?? '');
        if ($id === '' || !Companies::validId($id) || !is_file(Companies::path($id))) {
            return null;
        }
        return Companies::open($id)->pdo;
    }

    /** Contagem do sino (empresa aberta + sistema) e o resumo da atualização para a faixa de aviso. */
    private static function notificationCount(array $in, bool $refresh = true): array
    {
        $id = (string) ($in['c'] ?? '');
        $company = ['unread' => 0, 'urgent' => 0];
        if ($id !== '' && Companies::validId($id) && is_file(Companies::path($id))) {
            $db = Companies::open($id);
            if ($refresh) {
                Notifications::refreshCompany($db);
            }
            $company = Notifications::count($db->pdo);
        }
        if ($refresh) {
            ExternalBackup::syncNotification();
        }
        $system = Notifications::count(Notifications::systemPdo());
        $u = Updates::status();
        return [
            'unread' => $company['unread'] + $system['unread'], 'urgent' => $company['urgent'] + $system['urgent'],
            'empresa' => $company, 'sistema' => $system,
            'update' => ['available' => $u['available'], 'level' => $u['level'], 'version' => $u['latest']['versao'] ?? null, 'vigencia' => $u['latest']['vigencia'] ?? null,
                'resumo' => $u['latest']['resumo'] ?? null, 'expired' => $u['expired'], 'rules_expired' => $u['rules_expired'], 'locked' => $u['locked'],
                'etapa' => $u['lock']['etapa'] ?? null, 'interrupted' => $u['interrupted'], 'can_update' => $u['can_update'], 'current' => IDEIA_VERSION,
                'tried_at' => $u['tried_at'], 'enabled' => $u['enabled']],
        ];
    }

    /** Junta a revisão (aviso de conflito de edição) ao registo aberto num editor. */
    private static function withRev(Db $db, string $table, array $row): array
    {
        $row['rev'] = Revision::of($db, $table, (int) $row['id']);
        return $row;
    }

    private static function int(array $in, string $k, int $default): int
    {
        return isset($in[$k]) && $in[$k] !== '' ? (int) $in[$k] : $default;
    }

    /** Mês 1..12 nos parâmetros from/to. Valores que não são meses (ex.: datas noutras ações) ficam com o valor por omissão. */
    private static function month(array $in, string $k, int $default): int
    {
        $v = isset($in[$k]) && is_scalar($in[$k]) && preg_match('/^\d{1,2}$/', (string) $in[$k]) ? (int) $in[$k] : $default;
        return $v >= 1 && $v <= 12 ? $v : $default;
    }

    private static function upload(string $field = 'file'): array
    {
        $f = $_FILES[$field] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $code = $f['error'] ?? UPLOAD_ERR_NO_FILE;
            throw new UserError($code === UPLOAD_ERR_INI_SIZE ? 'O ficheiro excede o tamanho máximo permitido pelo PHP (upload_max_filesize).' : 'Escolha um ficheiro.');
        }
        return [$f['tmp_name'], (string) $f['name'], (string) file_get_contents($f['tmp_name'])];
    }

    private static function dispatch(string $action, ?Db $db, array $in): mixed
    {
        $year = fn() => self::int($in, 'year', (int) ($db?->value('SELECT MAX(year) FROM fiscal_years') ?? date('Y')));
        $from = self::month($in, 'from', 1);
        $to = self::month($in, 'to', 12);
        if ($from > $to) {
            throw new UserError('O mês inicial não pode ser depois do mês final.');
        }

        switch ($action) {
            case 'ping':
                if (!Server::exposeDetails()) { // no servidor não se revelam versões do PHP nem caminhos de pastas
                    return ['app' => 'IDEIA Contabilidade', 'version' => IDEIA_VERSION, 'mode' => Server::mode()];
                }
                return ['app' => 'IDEIA Contabilidade', 'version' => IDEIA_VERSION, 'mode' => Server::mode(), 'php' => PHP_VERSION, 'sqlite' => (new \PDO('sqlite::memory:'))->query('SELECT sqlite_version()')->fetchColumn(), 'data_dir' => Companies::dataDir()];

            // ---------------------------------------------------------------- envio de erros (IdeiaBugCatcher)
            case 'bugs.report':
                BugCatcher::notifyBrowser($in);
                return true;
            case 'bugs.flush':
                return BugCatcher::flush();
            case 'bugs.status':
                return BugCatcher::status();
            case 'bugs.save':
                return BugCatcher::setEnabled(filter_var($in['enabled'] ?? false, FILTER_VALIDATE_BOOLEAN));
            case 'bugs.test':
                return BugCatcher::test();

            // ---------------------------------------------------------------- acesso e diagnóstico
            case 'auth.status':
                return Auth::status();
            case 'auth.login':
                return Auth::login((string) ($in['username'] ?? ''), (string) ($in['password'] ?? ''));
            case 'auth.logout':
                Auth::logout();
                return true;
            case 'auth.setup':
                return Auth::setup((string) ($in['username'] ?? ''), (string) ($in['name'] ?? ''), (string) ($in['password'] ?? ''), (string) ($in['code'] ?? ''));
            case 'auth.users':
                return ['users' => Auth::users(), 'roles' => Auth::ROLES];
            case 'auth.log':
                return Auth::accessLog();
            case 'auth.user_save':
                return Auth::saveUser($in);
            case 'auth.user_delete':
                Auth::deleteUser((string) ($in['username'] ?? ''));
                return true;
            case 'auth.disable':
                return Auth::disable((string) ($in['password'] ?? ''));
            case 'auth.profile':
                return Auth::updateProfile((string) ($in['name'] ?? ''));
            case 'auth.password':
                Auth::changePassword((string) ($in['current'] ?? ''), (string) ($in['password'] ?? ''));
                return true;
            case 'system.check':
                if (Server::isServer() && Auth::role() !== 'admin') {
                    return ['ok' => true, 'checks' => [], 'data_dir' => null, 'mode' => 'servidor']; // pormenores da instalação só para o contabilista
                }
                return System::check();

            // ---------------------------------------------------------------- empresas
            case 'companies.list':
                return Companies::list();
            case 'companies.create':
                return Companies::create($in);
            case 'companies.restore':
                [$tmp, $name] = self::upload();
                return Companies::restore($tmp, $name, (string) ($in['password'] ?? ''));
            case 'portfolio':
                return Stats::portfolio();
            case 'company.info':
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
                    'path' => $db->path,
                    'allow_remote' => (bool) Config::get('allow_remote', false),
                    'years' => Ledger::fiscalYears($db),
                    'journals' => Ledger::journals($db),
                    'vat_codes' => Ledger::vatCodes($db),
                    'drafts' => (int) $db->value("SELECT COUNT(*) FROM entries WHERE status = 'rascunho'"),
                    'phone' => $db->meta('company_phone'),
                    'email' => $db->meta('company_email'),
                    'bank' => $db->meta('company_bank'),
                    'sales_footer' => $db->meta('sales_footer'),
                    'cash_defaults' => Sales::cashDefaults($db),
                    'cash_accounts' => Sales::treasuryAccounts($db),
                    'logo' => $db->meta('company_logo'),
                    'sales_drafts' => (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'rascunho'"),
                    // v0.16: dados legais e menções obrigatórias (art. 169.º do CSC, art. 15.º do Código Comercial)
                    'legal' => Company::legal($db),
                    'legal_forms' => Company::LEGAL_FORMS,
                    'identity' => Company::identityText($db),
                    'legal_missing' => Company::missing($db),
                    'firma_warnings' => Company::firmaWarnings((string) $db->meta('company_name'), (string) ($db->meta('company_legal_form') ?? '')),
                    'annual_accounts' => Company::annualAccounts($db),
                ];
            case 'company.update':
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
                    $warnings = Company::saveLegal($db, $in);
                    $db->audit('empresa.alterada', []);
                    return $warnings;
                });
                return ['ok' => true, 'warnings' => $warnings, 'missing' => Company::missing($db)];

            case 'regime.change':
                return Regime::change($db, $in);
            case 'regime.undo':
                return Regime::undoLast($db);

            case 'teu.year':
                return Teu::year($db, (int) ($in['year'] ?? date('Y')));
            case 'teu.ficha':
                return Teu::saveFicha($db, $in);
            case 'teu.post':
                return Teu::post($db, (int) ($in['year'] ?? 0), (int) ($in['quarter'] ?? 0));
            case 'teu.pay':
                return Teu::pay($db, (int) ($in['year'] ?? 0), (int) ($in['quarter'] ?? 0), $in);
            case 'teu.declare':
                return Teu::declare($db, (int) ($in['year'] ?? 0), isset($in['date']) ? (string) $in['date'] : null);

            case 'company.logo':
                if (!empty($in['remove']) && $in['remove'] !== 'false') {
                    $db->setMeta('company_logo', null);
                    return true;
                }
                [, $name, $content] = self::upload();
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

            // ---------------------------------------------------------------- vendas
            case 'sales.meta':
                return ['types' => Sales::TYPES, 'convert' => Sales::CONVERT, 'payment_methods' => Sales::PAYMENT_METHODS,
                    'exemptions' => Sales::exemptions(), 'units' => Efatura::codes()['units_common'], 'issue_reasons' => Efatura::ISSUE_REASONS,
                    'tv_id_limit' => Sales::TV_ID_LIMIT, 'efatura' => Efatura::enabled($db),
                    'cash_accounts' => Sales::treasuryAccounts($db), 'cash_defaults' => Sales::cashDefaults($db)];
            case 'items.list':
                return Sales::items($db, $in);
            case 'items.families':
                return Sales::families($db);
            case 'items.family_save':
                return Sales::saveFamily($db, $in);
            case 'items.family_delete':
                Sales::deleteFamily($db, self::int($in, 'id', 0));
                return true;
            case 'items.save':
                return Sales::saveItem($db, $in);
            case 'items.delete':
                return ['result' => Sales::deleteItem($db, self::int($in, 'id', 0))];
            case 'inventory.status':
                return Inventory::status($db, $year(), ($in['date'] ?? '') ?: null);
            case 'inventory.preview':
                return Inventory::preview($db, $year(), $in);
            case 'inventory.post':
                return Inventory::post($db, $year(), $in);
            case 'inventory.unpost':
                return Inventory::unpost($db, $year(), self::int($in, 'entry', 0));
            case 'assets.meta':
                return Assets::meta($db);
            case 'assets.list':
                return Assets::list($db, ['year' => $year()] + $in);
            case 'assets.get':
                return Assets::get($db, self::int($in, 'id', 0));
            case 'assets.save':
                return Assets::save($db, $in);
            case 'assets.delete':
                Assets::delete($db, self::int($in, 'id', 0));
                return true;
            case 'assets.preview':
                return Assets::preview($db, $year());
            case 'assets.post':
                return Assets::post($db, $year());
            case 'assets.unpost':
                return Assets::unpost($db, $year());
            case 'assets.dispose':
                return Assets::dispose($db, self::int($in, 'id', 0), $in);
            case 'sales.list':
                return Sales::list($db, $in);
            case 'sales.export_zip':
                [$zip, $name] = DocExport::sales($db, $in);
                return new Download($zip, $name, 'application/zip');
            case 'purchases.export_zip':
                [$zip, $name] = DocExport::purchases($db, $in);
                return new Download($zip, $name, 'application/zip');
            case 'sales.get':
                return self::withRev($db, 'sales_docs', Sales::get($db, self::int($in, 'id', 0)));
            case 'sales.save':
                return Revision::save($db, 'sales_docs', $in, static fn() => Sales::save($db, $in));
            case 'sales.issue':
                return Sales::issue($db, self::int($in, 'id', 0));
            case 'sales.cancel':
                return Sales::cancel($db, self::int($in, 'id', 0), (string) ($in['reason'] ?? ''));
            case 'sales.delete':
                Sales::deleteDraft($db, self::int($in, 'id', 0));
                return true;
            case 'sales.derive':
                return Sales::derive($db, self::int($in, 'id', 0), (string) ($in['type'] ?? ''), (string) ($in['mode'] ?? 'convert'), !empty($in['link']));
            case 'sales.link':
                return Sales::link($db, self::int($in, 'id', 0), self::int($in, 'other', 0));
            case 'sales.unlink':
                return Sales::unlink($db, self::int($in, 'id', 0), self::int($in, 'other', 0));
            case 'sales.pay':
                return Sales::pay($db, self::int($in, 'id', 0), $in);
            case 'sales.refund':
                return Sales::refund($db, self::int($in, 'id', 0), $in);
            case 'sales.advances':
                return Sales::openAdvances($db, self::int($in, 'party', 0), ($in['exclude'] ?? '') !== '' ? self::int($in, 'exclude', 0) : null);
            case 'sales.series':
                return Sales::series($db);
            case 'sales.summary':
                return Sales::summary($db, $year());
            case 'sales.verify':
                $r = Sales::verifyChain($db);
                if (!$r['ok']) {
                    Integrity::check($db);
                }
                return $r;
            case 'sales.debtors':
                $r = Sales::debtors($db, $in);
                $last = Reminders::lastByParty($db);
                foreach ($r['rows'] as &$row) {
                    $row['reminder'] = $row['third_party'] ? ($last[(int) $row['third_party']] ?? null) : null;
                }
                unset($row);
                return $r;
            case 'recurring.list':
                return ['rows' => Recurring::list($db, ($in['as_of'] ?? '') ?: null), 'summary' => Recurring::summary($db), 'frequencies' => Recurring::FREQUENCIES];
            case 'recurring.get':
                return self::withRev($db, 'sales_recurring', Recurring::get($db, self::int($in, 'id', 0)));
            case 'recurring.summary':
                return Recurring::summary($db);
            case 'recurring.save':
                return Revision::save($db, 'sales_recurring', $in, static fn() => Recurring::save($db, $in));
            case 'recurring.delete':
                Recurring::delete($db, self::int($in, 'id', 0));
                return ['ok' => true];
            case 'recurring.generate':
                return Recurring::generate($db, $in);
            case 'recurring.issue':
                return Recurring::issueDrafts($db, array_map('intval', (array) ($in['ids'] ?? [])));
            case 'reminders.preview':
                return Reminders::preview($db, self::int($in, 'party', 0), ($in['date'] ?? '') ?: null, ($in['level'] ?? '') !== '' ? self::int($in, 'level', 1) : null);
            case 'reminders.record':
                return Reminders::record($db, $in);
            case 'reminders.summary':
                return Reminders::summary($db);
            case 'reminders.print':
                return new Download(Reminders::letterHtml($db, self::int($in, 'party', 0), ($in['date'] ?? '') ?: null, ($in['level'] ?? '') !== '' ? self::int($in, 'level', 1) : null,
                    !empty($in['autoprint']), isset($in['body']) ? (string) $in['body'] : null), 'lembrete.html', 'text/html; charset=utf-8', true);
            case 'sales.customer':
                return Sales::customer($db, self::int($in, 'id', 0), $year());
            case 'sales.statement':
                return Sales::statement($db, self::int($in, 'id', 0), (string) ($in['from'] ?? date('Y-01-01')), (string) ($in['to'] ?? date('Y-m-d')));
            case 'party.statement':
            case 'party.statement_print':
                $y = $year();
                $args = [$db, self::int($in, 'id', 0), $y, (string) (($in['from'] ?? '') ?: "$y-01-01"), (string) (($in['to'] ?? '') ?: "$y-12-31"), (string) ($in['account'] ?? '')];
                return $action === 'party.statement' ? Reports::partyStatement(...$args) : new Download(SalesPrint::statement(...$args), 'extrato.html', 'text/html; charset=utf-8', true);
            case 'sales.print':
                $html = SalesPrint::html($db, self::int($in, 'id', 0));
                return new Download($html, 'documento.html', 'text/html; charset=utf-8', true);

            // ---------------------------------------------------------------- e-Fatura
            case 'efatura.overview':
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
            case 'efatura.codes':
                return ['exemptions' => Efatura::codes()['exemptions'], 'units' => Efatura::codes()['units'], 'units_common' => Efatura::codes()['units_common'],
                    'issue_reasons' => Efatura::ISSUE_REASONS];
            case 'efatura.save':
                return Efatura::saveSettings($db, $in);
            case 'efatura.test':
                return Efatura::test($db);
            case 'efatura.documents':
                return Efatura::documents($db, $in);
            case 'efatura.check':
                $id = self::int($in, 'id', 0);
                try {
                    $errors = Efatura::validate(Efatura::buildXml($db, $id));
                } catch (UserError $e) {
                    return ['ok' => false, 'errors' => array_values(array_filter(array_map(static fn($l) => trim($l, " •\t"), explode("\n", $e->getMessage()))))];
                }
                return ['ok' => !$errors, 'errors' => $errors];
            case 'efatura.xml':
                // v0.24 (DL 79/2020, art. 10.º): o XML guardado tal como foi enviado ou, quando existe, o assinado e autorizado;
                // só um documento ainda não enviado é gerado de novo (pré-visualização)
                $id = self::int($in, 'id', 0);
                $iud = (string) $db->value('SELECT iud FROM sales_docs WHERE id = ?', [$id]);
                if ($f = EfaturaFiles::issuedXml($db, $id)) {
                    $f = EfaturaFiles::get($db, (int) $f['id']);
                    return new Download((string) $f['xml'], $iud . ($f['kind'] === 'assinado' ? '' : '-enviado') . '.xml', 'application/xml');
                }
                return new Download(Efatura::buildXml($db, $id), $iud . '-nao-enviado.xml', 'application/xml');
            case 'efatura.files':
                return ['files' => EfaturaFiles::forDoc($db, ($in['sale'] ?? '') !== '' ? self::int($in, 'sale', 0) : null, ($in['purchase'] ?? '') !== '' ? self::int($in, 'purchase', 0) : null),
                    'kinds' => EfaturaFiles::KINDS];
            case 'efatura.file':
                $f = EfaturaFiles::get($db, self::int($in, 'id', 0));
                return new Download((string) $f['xml'], (string) ($f['file_name'] ?: ($f['iud'] ?: 'dfe') . '.xml'), 'application/xml');
            case 'efatura.received_xml':
                $f = EfaturaFiles::receivedXml($db, self::int($in, 'id', 0));
                if (!$f) {
                    throw new UserError('Esta compra não tem o XML da e-Fatura guardado.');
                }
                $f = EfaturaFiles::get($db, (int) $f['id']);
                return new Download((string) $f['xml'], (string) ($f['file_name'] ?: $f['iud'] . '.xml'), 'application/xml');
            case 'efatura.fetch_signed':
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
                return EfaturaFiles::fetchSigned($db, self::int($in, 'id', 0));
            case 'efatura.attach_signed':
                [, $name, $content] = self::upload();
                return EfaturaFiles::attachSigned($db, self::int($in, 'id', 0), $name, $content);
            case 'efatura.communication':
                return Efatura::communication($db);
            case 'efatura.communicated':
                return Efatura::markCommunicated($db);
            case 'efatura.manifests':
                return Efatura::manifests($db);
            case 'sales.manifest':
                return Sales::recordManifest($db, self::int($in, 'id', 0), (string) ($in['status'] ?? ''), (string) ($in['date'] ?? ''));
            case 'purchases.manifest':
                return Purchases::recordManifest($db, self::int($in, 'id', 0), (string) ($in['date'] ?? ''));

            // ---------------------------------------------------------------- integridade (v0.24)
            case 'integrity.status':
            case 'integrity.check':
                return Integrity::check($db);
            case 'integrity.report':
                return Integrity::report($db);
            case 'integrity.resolve':
                $file = $_FILES['file'] ?? null;
                $has = $file && ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_OK;
                return Integrity::resolve($db, $in, $has ? (string) $file['name'] : null, $has ? (string) file_get_contents($file['tmp_name']) : null);
            case 'integrity.file':
                return Integrity::producerFile($db, self::int($in, 'id', 0));
            case 'system.techdoc':
                return TechDoc::document($db);
            case 'efatura.send':
                $ids = array_map('intval', (array) ($in['ids'] ?? []));
                if (!$ids && !empty($in['pending'])) {
                    $ids = array_column(array_filter(Efatura::documents($db, ['status' => 'pendente'])['rows'], static fn($r) => $r['status'] === 'emitido'), 'id');
                }
                if (!$ids) {
                    throw new UserError('Não há documentos para enviar.');
                }
                return Efatura::send($db, $ids);
            case 'efatura.exclude':
                return ['changed' => Efatura::exclude($db, array_map('intval', (array) ($in['ids'] ?? [])), !isset($in['exclude']) || !in_array($in['exclude'], [false, 0, '0', 'false'], true))];
            case 'efatura.received_preview':
                [, $name, $content] = self::upload();
                return EfaturaReceived::preview($db, $name, $content);
            case 'efatura.received_import':
                [, $name, $content] = self::upload();
                return EfaturaReceived::import($db, $name, $content, $in);
            case 'efatura.conference':
                return Efatura::conference($db, $year());
            case 'efatura.doc':
                $key = (string) ($in['id'] ?? '');
                if (!isset(Efatura::DOCS[$key])) {
                    throw new UserError('Documento não encontrado.');
                }
                [$file, , $mime] = Efatura::DOCS[$key];
                return new Download((string) file_get_contents(IDEIA_ROOT . '/resources/efatura/docs/' . $file), $file, $mime, $mime === 'application/pdf');

            // ---------------------------------------------------------------- compras
            case 'purchases.meta':
                return ['types' => Purchases::TYPES, 'payment_methods' => Sales::PAYMENT_METHODS,
                    'cash_accounts' => Sales::treasuryAccounts($db), 'cash_defaults' => Sales::cashDefaults($db),
                    'vat_codes' => $db->all("SELECT code, name, rate_bp, kind, deductible_bp, reverse_charge FROM vat_codes WHERE kind IN ('dedutivel','isento') AND active = 1 ORDER BY rate_bp DESC, code"),
                    'accounts' => $db->all("SELECT a.code, a.name FROM accounts a WHERE (a.code LIKE '3%' OR a.code LIKE '4%' OR a.code LIKE '6%') AND NOT EXISTS (SELECT 1 FROM accounts c WHERE c.parent = a.code) ORDER BY a.code")];
            case 'purchases.list':
                return Purchases::list($db, $in);
            case 'purchases.get':
                return self::withRev($db, 'purchase_docs', Purchases::get($db, self::int($in, 'id', 0)));
            case 'purchases.save':
                return Revision::save($db, 'purchase_docs', $in, static fn() => Purchases::save($db, $in));
            case 'purchases.register':
                return Purchases::register($db, self::int($in, 'id', 0));
            case 'purchases.cancel':
                return Purchases::cancel($db, self::int($in, 'id', 0), (string) ($in['reason'] ?? ''));
            case 'purchases.delete':
                Purchases::deleteDraft($db, self::int($in, 'id', 0));
                return true;
            case 'purchases.credit':
                return Purchases::creditFrom($db, self::int($in, 'id', 0));
            case 'purchases.pay':
                return Purchases::pay($db, $in);
            case 'purchases.creditors':
                return Purchases::creditors($db, $in);
            case 'purchases.schedule':
                return Purchases::schedule($db, (string) ($in['as_of'] ?? '') ?: null);
            case 'purchases.supplier':
                return Purchases::supplier($db, self::int($in, 'id', 0), $year());
            case 'purchases.summary':
                return Purchases::summary($db, $year());
            case 'purchases.last_account':
                return ['account' => Purchases::lastAccount($db, self::int($in, 'id', 0))];

            // ---------------------------------------------------------------- plano, terceiros, exercícios
            case 'accounts.list':
                return Ledger::accounts($db);
            case 'accounts.save':
                return Ledger::saveAccount($db, $in);
            case 'thirdparties.list':
                return Ledger::thirdParties($db, (string) ($in['q'] ?? ''));
            case 'thirdparties.save':
                return Ledger::saveThirdParty($db, $in);
            case 'years.create':
                return Ledger::createFiscalYear($db, self::int($in, 'year', 0));
            case 'years.lock':
                Ledger::lockPeriod($db, $year(), ($in['until'] ?? '') !== '' ? (string) $in['until'] : null);
                return true;
            case 'years.close':
                return Closing::closeYear($db, $year());
            case 'years.open_next':
                return Closing::openNextYear($db, $year());
            case 'years.accounts':
                return Company::saveAnnualAccounts($db, $year(), $in);

            // ---------------------------------------------------------------- sócios, capital e aplicação de resultados (v0.19)
            case 'partners.list':
                return ['partners' => Partners::list($db), 'warnings' => Partners::warnings($db), 'capital' => Partners::ledgerCapital($db, $year()),
                    'allocations' => Profits::list($db), 'unpaid_dividends' => Profits::unpaidDividends($db)];
            case 'partners.save':
                return Partners::save($db, $in);
            case 'partners.delete':
                Partners::delete($db, self::int($in, 'id', 0));
                return true;
            case 'partners.related':
                return Partners::relatedMovements($db, $year());
            case 'capital.operation':
                return Partners::capitalOperation($db, $in);
            case 'capital.sync':
                // capital social e realizado dos dados legais = os da contabilidade (51; 261 + 262)
                $c = Partners::ledgerCapital($db, $year());
                if ($c['subscribed'] <= 0) {
                    throw new UserError('A conta 51 não tem capital lançado neste exercício.');
                }
                $w = Company::saveLegal($db, ['capital' => Money::format($c['subscribed']), 'capital_paid' => $c['paid'] !== $c['subscribed'] ? Money::format($c['paid']) : '']);
                $db->audit('capital.sincronizado', ['capital' => $c['subscribed'], 'realizado' => $c['paid']]);
                return ['ok' => true, 'warnings' => $w];
            // ---------------------------------------------------------------- prestação de contas (v0.21)
            case 'contas.get':
                return ['texts' => AccountsPack::texts($db, $year()), 'labels' => array_map(static fn($d) => ['section' => $d[0], 'title' => $d[1], 'default' => $d[2]], AccountsPack::TEXTS),
                    'status' => AccountsPack::status($db, $year()), 'managers' => AccountsPack::managers($db), 'roles' => AccountsPack::ROLES,
                    'employees' => $db->all('SELECT id, name, role, end_date FROM employees ORDER BY name')];
            case 'contas.save':
                return AccountsPack::saveTexts($db, $year(), $in);
            case 'company.managers':
                $list = $in['managers'] ?? [];
                return AccountsPack::saveManagers($db, is_array($list) ? $list : (json_decode((string) $list, true) ?: []));
            case 'contas.print':
                return new Download(AccountsPack::packHtml($db, $year(), !empty($in['autoprint'])), 'contas-' . $year() . '.html', 'text/html; charset=utf-8', true);
            case 'contas.minutes':
                return new Download(AccountsPack::minutesHtml($db, $year(), !empty($in['autoprint'])), 'ata-contas-' . $year() . '.html', 'text/html; charset=utf-8', true);
            case 'profits.preview':
                return Profits::preview($db, $year());
            case 'profits.post':
                return Profits::post($db, $year(), $in);
            case 'profits.undo':
                return Profits::undo($db, $year(), ($in['date'] ?? '') !== '' ? (string) $in['date'] : null);

            // ---------------------------------------------------------------- lançamentos
            case 'entries.list':
                return Ledger::listEntries($db, $in);
            case 'entries.get':
                $e = Ledger::getEntry($db, self::int($in, 'id', 0));
                $e['attachments'] = Attachments::list($db, (int) $e['id']);
                return self::withRev($db, 'entries', $e);
            case 'attachments.list':
                return Attachments::list($db, self::int($in, 'entry_id', 0));
            case 'attachments.upload':
                [, $name, $content] = self::upload();
                return Attachments::add($db, self::int($in, 'entry_id', 0), $name, $content);
            case 'attachments.download':
                [$content, $name, $mime] = Attachments::get($db, self::int($in, 'id', 0));
                return new Download($content, $name, $mime, !empty($in['inline']) && (str_starts_with($mime, 'image/') || $mime === 'application/pdf'));
            case 'attachments.delete':
                Attachments::delete($db, self::int($in, 'id', 0));
                return true;
            case 'entries.save':
                return Revision::save($db, 'entries', $in, static fn() => Ledger::saveEntry($db, $in));
            case 'entries.validate':
                return Ledger::validateEntry($db, self::int($in, 'id', 0));
            case 'entries.delete':
                Ledger::deleteDraft($db, self::int($in, 'id', 0));
                return true;
            case 'entries.reverse':
                return Ledger::reverseManual($db, self::int($in, 'id', 0), ($in['date'] ?? '') ?: null);

            // ---------------------------------------------------------------- reconciliação bancária
            case 'bank.accounts':
                return Bank::accounts($db);
            case 'bank.template':
                return new Download(Bank::template(), 'modelo_extrato_bancario.csv', 'text/csv; charset=utf-8');
            case 'bank.preview':
            case 'bank.import':
                [, $name, $content] = self::upload();
                return Bank::import($db, (string) ($in['account'] ?? ''), $content, $action === 'bank.import', $name, isset($in['opening']) ? (string) $in['opening'] : null);
            case 'bank.statements':
                return Bank::statements($db, (string) ($in['account'] ?? ''));
            case 'bank.delete_statement':
                Bank::deleteStatement($db, self::int($in, 'id', 0));
                return true;
            case 'bank.set_start':
                Bank::setStartDate($db, (string) ($in['account'] ?? ''), ($in['date'] ?? '') ?: null);
                return true;
            case 'bank.pending':
                return Bank::pending($db, (string) ($in['account'] ?? ''));
            case 'bank.match':
                return ['match_id' => Bank::match($db, (string) ($in['account'] ?? ''), (array) ($in['bank_ids'] ?? []), (array) ($in['ledger_ids'] ?? []))];
            case 'bank.unmatch':
                Bank::unmatch($db, self::int($in, 'match_id', 0));
                return true;
            case 'bank.matches':
                return Bank::matches($db, (string) ($in['account'] ?? ''));
            case 'bank.auto':
                return Bank::autoMatch($db, (string) ($in['account'] ?? ''));
            case 'bank.create_entry':
                return Bank::createEntry($db, self::int($in, 'bank_line_id', 0), (string) ($in['counterpart'] ?? ''), ($in['description'] ?? '') ?: null, self::int($in, 'third_party', 0) ?: null);
            case 'bank.report':
                $acc = (string) ($in['account'] ?? '');
                $date = (string) (($in['date'] ?? '') ?: ($db->value('SELECT MAX(date) FROM bank_lines WHERE account = ?', [$acc]) ?: date('Y-m-d')));
                return Bank::report($db, $acc, $date);

            // ---------------------------------------------------------------- relatórios
            case 'reports.trial':
                return Reports::trialBalance($db, $year(), $from, $to, isset($in['level']) && $in['level'] !== '' ? (int) $in['level'] : null);
            case 'reports.ledger':
                return Reports::ledger($db, (string) ($in['account'] ?? ''), $year(), $from, $to, self::int($in, 'limit', 0), self::int($in, 'offset', 0));
            case 'reports.journal':
                return Reports::journal($db, $year(), $from, $to, ($in['journal'] ?? '') ?: null, self::int($in, 'limit', 0), self::int($in, 'offset', 0));
            case 'reports.balance':
                // v0.21: coluna do ano anterior (valores comparativos, art. 57.º do Código Comercial), como na DR
                $bs = Reports::balanceSheet($db, $year(), $to);
                $bs['previous'] = $db->value('SELECT 1 FROM fiscal_years WHERE year = ?', [$year() - 1]) ? Reports::balanceSheet($db, $year() - 1, $to) : null;
                return $bs;
            case 'reports.income':
                $cur = Reports::incomeStatement($db, $year(), $from, $to);
                $prevYear = $year() - 1;
                $cur['previous'] = $db->value('SELECT 1 FROM fiscal_years WHERE year = ?', [$prevYear]) ? Reports::incomeStatement($db, $prevYear, $from, $to) : null;
                return $cur;
            case 'irpc.preview':
                return Closing::irpcPreview($db, $year(), $in);
            case 'irpc.post':
                return Closing::irpcPost($db, $year(), $in);
            case 'payroll.employees':
                return Payroll::employees($db);
            case 'payroll.employee_save':
                return Payroll::saveEmployee($db, $in);
            case 'payroll.runs':
                return Payroll::runs($db, ($in['year'] ?? '') !== '' ? self::int($in, 'year', 0) : null);
            case 'payroll.get':
                return Payroll::get($db, self::int($in, 'id', 0));
            case 'payroll.create':
                return Payroll::create($db, self::int($in, 'year', 0), self::int($in, 'month', 0), ($in['date'] ?? '') ?: null);
            case 'payroll.line_save':
                return Payroll::updateLine($db, self::int($in, 'id', 0), $in);
            case 'payroll.post':
                return Payroll::post($db, self::int($in, 'id', 0));
            case 'payroll.pay':
                return Payroll::pay($db, self::int($in, 'id', 0), $in);
            case 'payroll.unpost':
                return Payroll::unpost($db, self::int($in, 'id', 0));
            case 'payroll.delete':
                Payroll::delete($db, self::int($in, 'id', 0));
                return true;
            case 'payroll.items':
                return Payroll::items($db);
            case 'payroll.item_save':
                return Payroll::saveItem($db, $in);
            case 'payroll.refresh':
                return Payroll::refreshRates($db, self::int($in, 'id', 0));
            case 'payroll.obligations':
                return Payroll::obligations($db, ($in['year'] ?? '') !== '' ? self::int($in, 'year', 0) : null);
            case 'payroll.pay_obligation':
                return Payroll::payObligation($db, self::int($in, 'id', 0), (string) ($in['kind'] ?? ''), $in);
            case 'payroll.payslip':
                return new Download(Payroll::payslipHtml($db, self::int($in, 'line', 0), !empty($in['autoprint'])), 'recibo-vencimento.html', 'text/html; charset=utf-8', true);
            case 'payroll.payslips':
                return new Download(Payroll::payslipsHtml($db, self::int($in, 'id', 0), !empty($in['autoprint'])), 'recibos-vencimento.html', 'text/html; charset=utf-8', true);
            case 'payroll.simulate':
                return Payroll::simulate($db, $in);
            case 'payroll.setup':
                return Payroll::setupStatus($db);
            case 'payroll.setup_later':
                $db->setMeta('payroll_setup_later', date('Y-m-d H:i:s'));
                return Payroll::setupStatus($db);
            case 'calendar.holidays':
                return Holidays::overview($db, self::int($in, 'year', (int) date('Y')));
            case 'calendar.holiday_save':
                return self::calendarResult(Holidays::save($db, $in));
            case 'calendar.holiday_remove':
                return self::calendarResult(Holidays::remove($db, self::int($in, 'id', 0), (string) ($in['reason'] ?? '')));
            case 'calendar.holidays_fill':
                return self::calendarResult(Holidays::fill($db, self::int($in, 'year', (int) date('Y'))));
            case 'calendar.workweek_save':
                return self::calendarResult(Holidays::saveWorkweek($db, $in['weekdays'] ?? '', (string) ($in['valid_from'] ?? '')));
            case 'calendar.holiday_work':
                return self::calendarResult(Holidays::setHolidayWork($db, (string) ($in['date'] ?? ''), !empty($in['works']) && !in_array($in['works'], ['0', 'false'], true)));
            case 'month.close':
                return MonthClose::get($db, self::int($in, 'year', (int) date('Y')), self::int($in, 'month', (int) date('n')));
            case 'month.close_year':
                return MonthClose::year($db, self::int($in, 'year', (int) date('Y')));
            case 'month.close_mark':
                return MonthClose::mark($db, self::int($in, 'year', 0), self::int($in, 'month', 0), (string) ($in['item'] ?? ''),
                    !empty($in['done']) && !in_array($in['done'], ['0', 'false'], true), (string) ($in['note'] ?? ''));
            case 'month.close_items':
                return ['items' => MonthClose::saveCustomItems($db, $in['items'] ?? [])];
            case 'payroll.attendance':
                return Attendance::list($db, self::int($in, 'year', (int) date('Y')), ($in['employee_id'] ?? '') !== '' ? self::int($in, 'employee_id', 0) : null);
            case 'payroll.absence_save':
                return Attendance::saveAbsence($db, $in);
            case 'payroll.overtime_save':
                return Attendance::saveOvertime($db, $in);
            case 'payroll.absence_delete':
                return Attendance::delete($db, 'absence', self::int($in, 'id', 0));
            case 'payroll.overtime_delete':
                return Attendance::delete($db, 'overtime', self::int($in, 'id', 0));
            case 'payroll.leave':
                return Leave::overview($db, self::int($in, 'year', (int) date('Y')));
            case 'payroll.leave_adjust':
                return Leave::saveAdjustment($db, $in);
            case 'payroll.leave_adjust_delete':
                Leave::deleteAdjustment($db, self::int($in, 'id', 0));
                return ['ok' => true];
            case 'payroll.absence_swap':
                return Leave::swap($db, self::int($in, 'id', 0), !empty($in['swap']) && !in_array($in['swap'], ['0', 'false'], true));
            case 'payroll.christmas':
                return Leave::proposeChristmas($db, self::int($in, 'id', 0));
            case 'payroll.import_preview':
            case 'payroll.import':
                [, $name, $content] = self::upload();
                $map = $in['map'] ?? null;
                $map = is_string($map) ? (json_decode($map, true) ?: null) : (is_array($map) ? $map : null);
                return PayrollImport::run($db, $content, $name, $map, self::int($in, 'year', (int) date('Y')), $action === 'payroll.import');
            case 'payroll.annual':
                return PayrollAnnual::annual($db, self::int($in, 'year', (int) date('Y')));
            case 'payroll.declaration':
                return new Download(PayrollAnnual::declarationHtml($db, self::int($in, 'employee_id', 0), self::int($in, 'year', (int) date('Y')), !empty($in['autoprint'])),
                    'declaracao-rendimentos.html', 'text/html; charset=utf-8', true);
            case 'payroll.exit_leave':
                return Leave::proposeExit($db, self::int($in, 'id', 0));
            case 'payroll.sync':
                Attendance::syncRun($db, self::int($in, 'id', 0));
                return Payroll::get($db, self::int($in, 'id', 0));
            case 'payroll.recalculate':
                $refs = $in['items'] ?? [];
                return Attendance::recalculate($db, is_array($refs) ? $refs : (json_decode((string) $refs, true) ?? []));
            case 'calendar.upcoming':
                return Calendar::upcoming($db, max(1, min(366, self::int($in, 'days', 45))));
            case 'payroll.transfers':
                return Payroll::transfers($db, self::int($in, 'id', 0));
            case 'payroll.transfers_csv':
                $t = Payroll::transfers($db, self::int($in, 'id', 0));
                return new Download(Payroll::transfersCsv($db, self::int($in, 'id', 0)), sprintf('transferencias-salarios-%d-%02d.csv', $t['year'], $t['month']), 'text/csv; charset=utf-8');
            case 'vat.codes':
                return Vat::codes($db);
            case 'vat.code_save':
                return Vat::saveCode($db, $in);
            case 'fiscal.params':
                return FiscalParams::all($db, ($in['date'] ?? '') !== '' ? (string) $in['date'] : null);
            case 'fiscal.rules':
                return ['rules' => FiscalParams::rules($db), 'pending' => FiscalParams::pendingRules($db)];
            case 'fiscal.rule_decide':
                return FiscalParams::decideRule($db, (string) ($in['id'] ?? ''), !empty($in['accept']) && $in['accept'] !== '0' && $in['accept'] !== 'false');
            case 'fiscal.rule_delete':
                return FiscalParams::deleteRule($db, self::int($in, 'id', 0));
            case 'vat.change_rate':
                return Vat::changeRate($db, $in);
            case 'fiscal.published':
                return FiscalParams::published();
            case 'fiscal.save':
                return FiscalParams::save($db, $in);
            case 'vat.settlement':
                return Vat::settlement($db, $year(), $from, $to);
            case 'vat.post':
                return Vat::postSettlement($db, $year(), $from, $to);

            // ---------------------------------------------------------------- estatísticas
            case 'stats.dashboard':
                return Stats::dashboard($db, $year(), isset($in['to']) ? $to : null);
            case 'stats.ratios':
                return Stats::ratios($db, $year(), isset($in['to']) ? $to : null);
            case 'stats.costs':
                return Stats::costs($db, $year(), $from, $to);
            case 'stats.sales':
                return BusinessStats::sales($db, $year(), $from, $to, ['family' => $in['family'] ?? '', 'party' => $in['party'] ?? '']);
            case 'stats.purchases':
                return BusinessStats::purchases($db, $year(), $from, $to);
            case 'stats.terms':
                return BusinessStats::terms($db, $year(), $from, $to);
            case 'stats.top':
                return Stats::topParties($db, $year(), ($in['kind'] ?? 'C') === 'F' ? 'F' : 'C', self::int($in, 'limit', 10));
            case 'stats.debts':
                return Stats::debts($db, $year());
            case 'stats.open':
                return Stats::openBalances($db, $year(), ($in['kind'] ?? 'C') === 'F' ? 'F' : 'C');
            case 'stats.forecast':
                return Stats::forecast($db, $year());
            case 'stats.budget':
                return Stats::budgetVsActual($db, $year(), isset($in['to']) ? $to : null);
            case 'stats.budget_save':
                Stats::saveBudget($db, $year(), (string) ($in['account'] ?? ''), (array) ($in['months'] ?? []));
                return true;
            case 'stats.custom':
                return Stats::customIndicators($db, $year(), isset($in['to']) ? $to : null);
            case 'stats.custom_save':
                Stats::saveCustomIndicators($db, (array) ($in['items'] ?? []));
                return Stats::customIndicators($db, $year());

            // ---------------------------------------------------------------- integridade, cópias, auditoria
            case 'chain.verify':
                $r = Ledger::verifyChain($db);
                if (!$r['ok']) {
                    Integrity::check($db);
                }
                return $r;
            case 'audit.list': // colaborador e só leitura veem só as suas operações (como em activity.list)
                return Auth::role() === 'admin'
                    ? $db->all('SELECT * FROM audit_log ORDER BY id DESC LIMIT 300')
                    : $db->all('SELECT * FROM audit_log WHERE user IS ? ORDER BY id DESC LIMIT 300', [Auth::author()]);
            case 'activity.list':
                return Activity::list($db, $in);
            case 'imports.list':
                return $db->all('SELECT id, ts, source, filename, summary FROM import_log ORDER BY id DESC');
            case 'backup.create':
                $file = Companies::backup(basename($db->path, '.ideia'));
                return ['file' => $file];
            case 'backup.download':
                $id = basename($db->path, '.ideia');
                $file = Companies::backup($id);
                System::markExternalBackup('descarga');
                return new Download(file_get_contents($file), basename($file), 'application/octet-stream');
            case 'backup.encrypted':
                [$content, $name] = Companies::encryptedBackup(basename($db->path, '.ideia'), (string) ($in['password'] ?? ''));
                System::markExternalBackup('descarga cifrada');
                return new Download($content, $name, 'application/octet-stream');

            // ---------------------------------------------------------------- SAF-T e importação
            case 'saft.export':
                $y = $year();
                $nif = (string) $db->meta('company_nif');
                $t = strtoupper((string) ($in['type'] ?? 'C')) === 'F' ? 'F' : 'C';
                return new Download(Exporter::export($db, $y, $t), "SAFT_CV_{$nif}_{$y}_{$t}.xml", 'application/xml');
            case 'saft.validate':
                $xml = Exporter::export($db, $year(), (string) ($in['type'] ?? 'C'));
                $errors = Exporter::validate($xml);
                return ['ok' => !$errors, 'errors' => $errors, 'bytes' => strlen($xml)];
            case 'saft.preview':
                [, $name, $content] = self::upload();
                return Importer::preview($db, $content) + ['filename' => $name];
            case 'saft.import':
                [, $name, $content] = self::upload();
                return Importer::commit($db, $content, ['create_opening' => !empty($in['create_opening']) && $in['create_opening'] !== 'false', 'map' => (array) ($in['map'] ?? [])], $name);
            case 'import.template':
                $type = (string) ($in['type'] ?? '');
                return new Download(Csv::template($type), "modelo_{$type}.csv", 'text/csv; charset=utf-8');
            case 'csv.preview':
            case 'csv.import':
                [, $name, $content] = self::upload();
                return Csv::import($db, (string) ($in['type'] ?? ''), $content, $action === 'csv.import',
                    ['year' => self::int($in, 'year', 0), 'validate' => ($in['validate'] ?? '1') !== '0'], $name);

            // ---------------------------------------------------------------- termos, notificações e atualizações (v0.13)
            case 'terms.status':
                return Terms::status();
            case 'terms.accept':
                return Terms::accept(self::int($in, 'version', 0));
            case 'notifications.count':
                return self::notificationCount($in);
            case 'notifications.list':
                $scope = ($in['scope'] ?? 'empresa') === 'sistema' ? 'sistema' : 'empresa';
                $pdo = $scope === 'sistema' ? Notifications::systemPdo() : self::companyPdo($in);
                if ($pdo === null) {
                    return ['rows' => [], 'total' => 0, 'limit' => 50, 'offset' => 0];
                }
                return Notifications::list($pdo, $scope, [
                    'unread' => !empty($in['unread']) && $in['unread'] !== '0', 'history' => !empty($in['history']) && $in['history'] !== '0',
                    'type' => $in['type'] ?? null, 'from' => $in['from'] ?? null, 'to' => $in['to'] ?? null,
                    'limit' => self::int($in, 'limit', 50), 'offset' => self::int($in, 'offset', 0),
                ]);
            case 'notifications.read':
            case 'notifications.delete':
                $n = 0;
                $all = !empty($in['all']);
                foreach (['empresa', 'sistema'] as $scope) {
                    $ids = array_map('intval', (array) ($in['ids'][$scope] ?? []));
                    if (!$ids && !($all && in_array($in['scope'] ?? 'ambos', [$scope, 'ambos'], true))) {
                        continue;
                    }
                    $pdo = $scope === 'sistema' ? Notifications::systemPdo() : self::companyPdo($in);
                    if ($pdo !== null) {
                        $n += $action === 'notifications.read' ? Notifications::markRead($pdo, $ids, $all) : Notifications::delete($pdo, $ids, $all);
                    }
                }
                return ['changed' => $n] + self::notificationCount($in, false);
            case 'updates.status':
                $s = Updates::status();
                // vista Atualizações: mostra já o que impede de atualizar (e-Fatura por enviar, espaço, permissões)
                if (!empty($in['preflight']) && $s['available'] && !$s['locked'] && Auth::role() === 'admin') {
                    $s['problems'] = Updates::preflight($s['latest']);
                }
                return $s;
            case 'updates.check':
                return Updates::check(!empty($in['force']) && $in['force'] !== '0');
            case 'updates.start':
                return Updates::start(($in['when'] ?? 'agora') === 'ao_fechar' ? 'ao_fechar' : 'agora');
            case 'updates.rollback':
                return Updates::rollback();
            case 'updates.resume':
                return Updates::resume();
            case 'updates.settings':
                return Updates::setEnabled(filter_var($in['check'] ?? true, FILTER_VALIDATE_BOOLEAN));
            case 'backup.external_status':
                return ExternalBackup::status();
            case 'backup.external_save':
                return ExternalBackup::save((string) ($in['dir'] ?? ''));
            case 'backup.external_now':
                return ExternalBackup::copyAll();
        }
        throw new UserError("Ação desconhecida: {$action}");
    }
}
