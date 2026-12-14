<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Acessos à aplicação (protegem todas as empresas desta instalação).
 *
 * Sem utilizadores configurados, a aplicação abre diretamente (uso individual). Com utilizadores, cada pessoa entra
 * com o seu nome de utilizador e palavra-passe e tem um perfil:
 *   - admin       Contabilista / administrador: tudo, incluindo utilizadores, dados da empresa, plano de contas, exercícios.
 *   - colaborador Lança, fatura, compra, reconcilia; não anula vendas, não estorna, não exclui da e-Fatura, não gere utilizadores,
 *                 empresa, plano de contas nem fecha exercícios.
 *   - leitura     Só consulta (relatórios, listas, impressões e exportações).
 *
 * Guardado em <pasta de dados>/acesso.json (só hashes de password_hash); a pasta de dados está fechada ao browser (.htaccess).
 * Sessão PHP com cookie HttpOnly/SameSite=Strict, fecho por inatividade e bloqueio por utilizador após tentativas falhadas.
 * O ficheiro antigo (uma só palavra-passe, chave "hash") é convertido no utilizador "admin".
 */
final class Auth
{
    public const MAX_FAILURES = 5;
    public const LOCK_SECONDS = 300;
    public const IDLE_SECONDS = 4 * 3600;
    public const ROLES = [
        'admin' => ['name' => 'Contabilista (administrador)', 'help' => 'Tudo, incluindo utilizadores, dados da empresa, plano de contas, exercícios e importações.'],
        'colaborador' => ['name' => 'Colaborador', 'help' => 'Lançamentos, vendas, compras, bancos e e-Fatura. Não anula documentos de venda, não estorna lançamentos, não exclui documentos da e-Fatura, não gere utilizadores, a empresa nem o plano de contas e não fecha exercícios.'],
        'leitura' => ['name' => 'Só leitura', 'help' => 'Consulta relatórios, listas e documentos, imprime e exporta. Não altera nada.'],
    ];

    /** Utilizador da sessão atual (para o registo de auditoria e as permissões); nos testes pode ser definido à mão. */
    private static ?array $current = null;

    private static function file(): string
    {
        return Companies::dataDir() . '/acesso.json';
    }

    private static int $lockDepth = 0;

    /**
     * Executa uma leitura-alteração-escrita de acesso.json sob um bloqueio exclusivo (acesso.lock), para que dois pedidos
     * em simultâneo (ex.: duas entradas no servidor) não apaguem a alteração um do outro. Reentrante.
     */
    private static function locked(callable $fn): mixed
    {
        if (self::$lockDepth > 0) {
            return $fn();
        }
        $h = @fopen(Companies::dataDir() . '/acesso.lock', 'c');
        if ($h !== false) {
            flock($h, LOCK_EX);
        }
        self::$lockDepth++;
        try {
            return $fn();
        } finally {
            self::$lockDepth--;
            if ($h !== false) {
                flock($h, LOCK_UN);
                fclose($h);
            }
        }
    }

    private static function read(): array
    {
        $f = self::file();
        $data = is_file($f) ? (json_decode((string) file_get_contents($f), true) ?: []) : [];
        if (!empty($data['hash']) && empty($data['users'])) { // formato antigo: uma só palavra-passe
            $data = ['users' => [['username' => 'admin', 'name' => 'Administrador', 'role' => 'admin', 'hash' => $data['hash'], 'active' => true, 'created_at' => $data['changed_at'] ?? date('c')]]];
        }
        $data['users'] ??= [];
        return $data;
    }

    private static function write(array $data): void
    {
        if (empty($data['users'])) {
            if (is_file(self::file()) && !@unlink(self::file())) {
                @file_put_contents(self::file(), '{}', LOCK_EX);
            }
            return;
        }
        if (@file_put_contents(self::file(), json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE), LOCK_EX) === false) {
            throw new UserError('Não foi possível guardar os acessos: a pasta de dados não tem permissão de escrita.');
        }
        @chmod(self::file(), 0600);
    }

    /** Registo de acessos (entradas, falhas, bloqueios, utilizadores): fica fora das empresas porque os acessos são da instalação. */
    private static function logFile(): string
    {
        return Companies::dataDir() . '/acesso-registo.log';
    }

    public static function log(string $event, array $details = [], ?string $user = null): void
    {
        $f = self::logFile();
        if (is_file($f) && filesize($f) > 1_000_000) { // guarda só a metade mais recente
            $lines = file($f) ?: [];
            @file_put_contents($f, implode('', array_slice($lines, intdiv(count($lines), 2))), LOCK_EX);
        }
        $row = ['ts' => date('Y-m-d H:i:s'), 'event' => $event, 'user' => $user ?? self::author(), 'ip' => PHP_SAPI === 'cli' && !isset($_SERVER['REMOTE_ADDR']) ? null : Server::clientIp()] + ($details ? ['details' => $details] : []);
        @file_put_contents($f, json_encode($row, JSON_UNESCAPED_UNICODE) . "\n", FILE_APPEND | LOCK_EX);
        @chmod($f, 0600);
    }

    /** Últimos registos de acesso, do mais recente para o mais antigo (só administrador). */
    public static function accessLog(int $limit = 300): array
    {
        self::requireAdmin();
        $f = self::logFile();
        $lines = is_file($f) ? (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        return array_values(array_filter(array_map(static fn($l) => json_decode($l, true), array_reverse(array_slice($lines, -$limit)))));
    }

    /**
     * Todos os registos de acesso, do mais recente para o mais antigo, sem verificar o perfil:
     * quem chama filtra (Activity mostra a cada utilizador só os seus). O ficheiro nunca passa de ~1 MB.
     */
    public static function accessEntries(): array
    {
        $f = self::logFile();
        $lines = is_file($f) ? (file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: []) : [];
        return array_values(array_filter(array_map(static fn($l) => json_decode($l, true), array_reverse($lines)), 'is_array'));
    }

    public static function enabled(): bool
    {
        return (bool) array_filter(self::read()['users'], static fn($u) => !empty($u['active']));
    }

    private static function session(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE || PHP_SAPI === 'cli') {
            return;
        }
        // Cada instalação tem as suas sessões: nome do cookie ligado à pasta de dados, cookie só para a pasta da aplicação e
        // ficheiros de sessão dentro da pasta de dados. Assim duas instalações no mesmo servidor (ou duas cópias no XAMPP)
        // não partilham sessões, e um utilizador com o mesmo nome noutra instalação não entra nesta.
        $dir = Companies::dataDir();
        $inst = substr(hash('sha256', realpath($dir) ?: $dir), 0, 10);
        session_name('IDEIASESS_' . $inst);
        $path = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/'))), '/') . '/';
        session_set_cookie_params(['lifetime' => 0, 'path' => $path, 'httponly' => true, 'samesite' => 'Strict', 'secure' => Server::isHttps()]);
        $sess = $dir . '/sessoes';
        if ((is_dir($sess) || @mkdir($sess, 0700)) && is_writable($sess)) {
            session_save_path($sess);
            // nesta pasta própria a limpeza das sessões antigas é feita pelo PHP (o cron do sistema só limpa a pasta padrão)
            ini_set('session.gc_probability', '1');
            ini_set('session.gc_divisor', '100');
            ini_set('session.gc_maxlifetime', (string) self::IDLE_SECONDS);
        }
        ini_set('session.use_strict_mode', '1');
        session_start();
    }

    private static function find(array $data, string $username): ?int
    {
        $username = mb_strtolower(trim($username));
        foreach ($data['users'] as $i => $u) {
            if (mb_strtolower($u['username']) === $username) {
                return $i;
            }
        }
        return null;
    }

    private static function public(array $u): array
    {
        return ['username' => $u['username'], 'name' => $u['name'] ?? $u['username'], 'role' => $u['role'], 'role_name' => self::ROLES[$u['role']]['name'] ?? $u['role'],
            'payroll' => $u['role'] === 'admin' || !empty($u['payroll']),
            'active' => !empty($u['active']), 'last_login' => $u['last_login'] ?? null, 'created_at' => isset($u['created_at']) ? substr((string) $u['created_at'], 0, 10) : null];
    }

    /** Utilizador com sessão ativa (null sem acessos configurados ou sem sessão). */
    public static function user(): ?array
    {
        if (self::$current !== null) {
            return self::$current;
        }
        if (!self::enabled()) {
            return null;
        }
        self::session();
        $t = $_SESSION['ideia_auth'] ?? 0;
        $name = (string) ($_SESSION['ideia_user'] ?? '');
        if (!$t || $name === '' || time() - $t > self::IDLE_SECONDS) {
            unset($_SESSION['ideia_auth'], $_SESSION['ideia_user']);
            return null;
        }
        $data = self::read();
        $i = self::find($data, $name);
        if ($i === null || empty($data['users'][$i]['active'])) {
            unset($_SESSION['ideia_auth'], $_SESSION['ideia_user']);
            return null;
        }
        $_SESSION['ideia_auth'] = time();
        return self::$current = self::public($data['users'][$i]);
    }

    /** Sem utilizadores, entra-se diretamente só no modo local e no próprio computador (Server::requiresLogin). */
    public static function loggedIn(): bool
    {
        if (!self::enabled()) {
            return !Server::requiresLogin();
        }
        return self::user() !== null;
    }

    /** Perfil efetivo: sem acessos configurados, quem usa a aplicação é o administrador. */
    public static function role(): string
    {
        return self::enabled() ? (self::user()['role'] ?? 'leitura') : 'admin';
    }

    /**
     * Acesso ao Pessoal (salários, NIF, IBAN, faltas e recibos dos trabalhadores): o administrador tem sempre; os outros perfis
     * só com a permissão "Acesso ao Pessoal" na ficha do utilizador (arts. 45.º e 47.º do Código Laboral). Sem utilizadores
     * configurados quem usa a aplicação é o administrador.
     */
    public static function canPayroll(): bool
    {
        if (self::$current === null && !self::enabled()) {
            return true;
        }
        $u = self::$current ?? self::user();
        return $u !== null && !empty($u['payroll']);
    }

    /** Nome para o registo de auditoria. */
    public static function author(): ?string
    {
        $u = self::$current ?? (self::enabled() ? self::user() : null);
        return $u ? $u['username'] : null;
    }

    /** Só para testes e scripts: age como este utilizador (null = sem utilizador). */
    public static function actAs(?array $user): void
    {
        self::$current = $user;
    }

    public static function status(): array
    {
        $enabled = self::enabled();
        $user = $enabled ? self::user() : null;
        if (!$enabled && Server::isServer()) {
            try {
                Server::setupCode(); // o código fica pronto na pasta de dados para quem instala o ir buscar
            } catch (UserError) {
                // sem permissão de escrita: o diagnóstico e o próprio auth.setup explicam
            }
        }
        return ['enabled' => $enabled, 'logged' => self::loggedIn(), 'user' => $user, 'role' => self::role(),
            'roles' => array_map(static fn($r) => $r['name'], self::ROLES), 'mode' => Server::mode(),
            // servidor sem utilizadores: falta criar o primeiro contabilista (com o código de instalação)
            'needs_setup' => !$enabled && Server::isServer(),
            // rede local sem utilizadores: quem está noutro computador não pode entrar
            'remote_blocked' => !$enabled && !Server::isServer() && !Server::isLocalRequest()];
    }

    public static function login(string $username, string $password): array
    {
        try {
            return self::locked(static fn() => self::doLogin($username, $password));
        } catch (UserError $e) {
            if ($e->getCode() === 1) {
                usleep(700000); // atrasa tentativas automáticas (fora do bloqueio, para não atrasar as outras pessoas)
            }
            throw $e;
        }
    }

    private static function doLogin(string $username, string $password): array
    {
        $data = self::read();
        if (!$data['users']) {
            return self::status();
        }
        if (trim($username) === '' && count($data['users']) === 1) {
            $username = $data['users'][0]['username']; // instalação antiga com uma só palavra-passe
        }
        $i = self::find($data, $username);
        /** @return never (sem o tipo never, que só existe a partir do PHP 8.1) */
        $fail = static function () use (&$data, $i, $username) {
            self::log('entrada.falhada', [], trim($username));
            if ($i !== null) {
                $data['users'][$i]['failures'] = (int) ($data['users'][$i]['failures'] ?? 0) + 1;
                if ($data['users'][$i]['failures'] >= self::MAX_FAILURES) {
                    $data['users'][$i]['locked_until'] = time() + self::LOCK_SECONDS;
                    $data['users'][$i]['failures'] = 0;
                    self::log('utilizador.bloqueado', ['minutos' => intdiv(self::LOCK_SECONDS, 60)], $data['users'][$i]['username']);
                }
                self::write($data);
            }
            throw new UserError('Utilizador ou palavra-passe errados.', 1);
        };
        if ($i === null) {
            $fail();
        }
        $u = $data['users'][$i];
        $locked = (int) ($u['locked_until'] ?? 0);
        if ($locked > time()) {
            throw new UserError('Demasiadas tentativas falhadas. Aguarde ' . (int) ceil(($locked - time()) / 60) . ' minuto(s) e tente de novo.');
        }
        if (empty($u['active'])) {
            self::log('entrada.recusada', ['motivo' => 'desativado'], $u['username']);
            throw new UserError('Este utilizador está desativado. Fale com o administrador.', 1);
        }
        if (!password_verify($password, $u['hash'])) {
            $fail();
        }
        $data['users'][$i]['failures'] = 0;
        unset($data['users'][$i]['locked_until']);
        $data['users'][$i]['last_login'] = date('Y-m-d H:i');
        if (password_needs_rehash($u['hash'], PASSWORD_DEFAULT)) {
            $data['users'][$i]['hash'] = password_hash($password, PASSWORD_DEFAULT);
        }
        self::write($data);
        self::start($data['users'][$i]);
        self::log('entrada');
        return self::status();
    }

    private static function start(array $u): void
    {
        self::session();
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $_SESSION['ideia_auth'] = time();
        $_SESSION['ideia_user'] = $u['username'];
        self::$current = self::public($u);
    }

    public static function logout(): void
    {
        self::session();
        if (self::$current !== null || !empty($_SESSION['ideia_user'])) {
            self::log('saida', [], self::$current['username'] ?? (string) $_SESSION['ideia_user']);
        }
        $_SESSION = [];
        self::$current = null;
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_ACTIVE) {
            session_destroy();
        }
    }

    // ------------------------------------------------------------------ gestão de utilizadores

    public static function users(): array
    {
        self::requireAdmin();
        return array_map([self::class, 'public'], self::read()['users']);
    }

    /** Primeiro utilizador (administrador): liga os acessos. Só possível quando ainda não há utilizadores. */
    public static function setup(string $username, string $name, string $password, string $code = ''): array
    {
        if (!Server::isServer() && !Server::isLocalRequest()) {
            throw new UserError('Os acessos só podem ser ativados no computador onde o programa está instalado.');
        }
        return self::locked(static function () use ($username, $name, $password, $code): array {
            $data = self::read();
            if ($data['users']) {
                throw new UserError('Os acessos já estão ativos.');
            }
            if (Server::isServer()) {
                Server::checkSetupCode($code);
            }
            $u = self::validUser($data, $username, $name, 'admin', $password, true);
            $data['users'][] = $u;
            self::write($data);
            self::start($u);
            self::log('acessos.ativados');
            if (Server::isServer()) {
                Server::clearSetupCode();
            }
            return self::status();
        });
    }

    /** Cria ou altera um utilizador (só administrador). Palavra-passe vazia ao alterar = mantém a atual. */
    public static function saveUser(array $in): array
    {
        return self::locked(static fn() => self::saveUserLocked($in));
    }

    private static function saveUserLocked(array $in): array
    {
        self::requireAdmin();
        $data = self::read();
        $username = (string) ($in['username'] ?? '');
        $i = self::find($data, $username);
        $isNew = empty($in['existing']);
        if ($isNew && $i !== null) {
            throw new UserError('Já existe um utilizador com esse nome.');
        }
        if (!$isNew && $i === null) {
            throw new UserError('Utilizador não encontrado.');
        }
        $role = (string) ($in['role'] ?? 'colaborador');
        $active = !isset($in['active']) || !in_array($in['active'], [false, 0, '0', 'false', ''], true);
        $u = self::validUser($data, $username, (string) ($in['name'] ?? ''), $role, (string) ($in['password'] ?? ''), $isNew, $isNew ? null : $data['users'][$i]);
        $u['active'] = $active;
        $u['payroll'] = $u['role'] === 'admin' || in_array($in['payroll'] ?? null, [true, 1, '1', 'true', 'on'], true);
        if ($isNew) {
            $data['users'][] = $u;
        } else {
            $data['users'][$i] = $u;
        }
        self::checkAdmins($data);
        self::write($data);
        self::log($isNew ? 'utilizador.criado' : 'utilizador.alterado', array_filter(['utilizador' => $u['username'], 'perfil' => $u['role'], 'ativo' => $u['active'], 'acesso_pessoal' => $u['payroll'],
            'palavra_passe' => !$isNew && (string) ($in['password'] ?? '') !== '' ? 'alterada' : null], static fn($v) => $v !== null));
        if (!$isNew && self::$current && mb_strtolower(self::$current['username']) === mb_strtolower($u['username'])) {
            self::$current = self::public($u);
        }
        return self::public($u);
    }

    public static function deleteUser(string $username): void
    {
        self::locked(static fn() => self::deleteUserLocked($username));
    }

    private static function deleteUserLocked(string $username): void
    {
        self::requireAdmin();
        $data = self::read();
        $i = self::find($data, $username);
        if ($i === null) {
            throw new UserError('Utilizador não encontrado.');
        }
        if (self::$current && mb_strtolower(self::$current['username']) === mb_strtolower($data['users'][$i]['username'])) {
            throw new UserError('Não pode apagar o seu próprio utilizador.');
        }
        $gone = $data['users'][$i]['username'];
        array_splice($data['users'], $i, 1);
        self::checkAdmins($data);
        self::write($data);
        self::log('utilizador.apagado', ['utilizador' => $gone]);
    }

    /** Desliga os acessos (apaga todos os utilizadores): a aplicação volta a abrir sem palavra-passe. */
    public static function disable(string $password): array
    {
        return self::locked(static fn() => self::disableLocked($password));
    }

    private static function disableLocked(string $password): array
    {
        self::requireAdmin();
        if (Server::isServer()) {
            throw new UserError('No modo servidor os acessos não podem ser desligados: a aplicação ficaria aberta a qualquer pessoa na internet.');
        }
        $data = self::read();
        $me = self::$current ? self::find($data, self::$current['username']) : null;
        if ($me === null || !password_verify($password, $data['users'][$me]['hash'])) {
            usleep(700000);
            throw new UserError('A sua palavra-passe está errada.');
        }
        self::log('acessos.desligados');
        self::write(['users' => []]);
        self::$current = null;
        return self::status();
    }

    /** O próprio utilizador muda o seu nome (menu do avatar → A minha conta). Perfil e acessos só o administrador muda. */
    public static function updateProfile(string $name): array
    {
        return self::locked(static function () use ($name): array {
            $data = self::read();
            $me = self::$current ?? self::user();
            $i = $me ? self::find($data, $me['username']) : null;
            if ($i === null) {
                throw new UserError('Inicie sessão primeiro.');
            }
            $name = trim(preg_replace('/\s+/u', ' ', $name));
            if ($name === '' || mb_strlen($name) > 80) {
                throw new UserError('Indique o seu nome (até 80 caracteres).');
            }
            $old = $data['users'][$i]['name'] ?? '';
            $data['users'][$i]['name'] = $name;
            self::write($data);
            if ($old !== $name) {
                self::log('utilizador.alterado', ['utilizador' => $data['users'][$i]['username'], 'nome' => $name]);
            }
            return self::$current = self::public($data['users'][$i]);
        });
    }

    /** O próprio utilizador muda a sua palavra-passe. */
    public static function changePassword(string $current, string $new): void
    {
        self::locked(static fn() => self::changePasswordLocked($current, $new));
    }

    private static function changePasswordLocked(string $current, string $new): void
    {
        $data = self::read();
        $me = self::$current ?? self::user();
        $i = $me ? self::find($data, $me['username']) : null;
        if ($i === null) {
            throw new UserError('Inicie sessão primeiro.');
        }
        if (!password_verify($current, $data['users'][$i]['hash'])) {
            usleep(700000);
            throw new UserError('A palavra-passe atual está errada.');
        }
        self::checkPassword($new, $data['users'][$i]['username']);
        $data['users'][$i]['hash'] = password_hash($new, PASSWORD_DEFAULT);
        $data['users'][$i]['changed_at'] = date('c');
        self::write($data);
        self::log('palavra_passe.alterada');
    }

    private static function validUser(array $data, string $username, string $name, string $role, string $password, bool $isNew, ?array $old = null): array
    {
        $username = trim($username);
        if (!preg_match('/^[\p{L}\p{N}._-]{2,40}$/u', $username)) {
            throw new UserError('Nome de utilizador inválido: 2 a 40 letras, algarismos, ponto, hífen ou sublinhado, sem espaços.');
        }
        if (!isset(self::ROLES[$role])) {
            throw new UserError('Perfil inválido.');
        }
        if ($isNew || $password !== '') {
            self::checkPassword($password, $username);
        }
        return [
            'username' => $old['username'] ?? $username,
            'name' => mb_substr(trim($name) ?: $username, 0, 80),
            'role' => $role,
            'hash' => $password !== '' ? password_hash($password, PASSWORD_DEFAULT) : $old['hash'],
            'active' => $old['active'] ?? true,
            'created_at' => $old['created_at'] ?? date('c'),
            'last_login' => $old['last_login'] ?? null,
        ];
    }

    /** Palavras-passe que se adivinham à primeira (comparadas sem maiúsculas). */
    private const WEAK = ['12345678', '123456789', '1234567890', '87654321', 'password', 'password1', 'palavrapasse', 'qwertyui', 'qwerty123', 'abcdefgh',
        'abc12345', 'abcd1234', 'admin123', 'administrador', 'contabilidade', 'ideia123', 'iloveyou', 'caboverde', 'cabo verde', 'praia123', 'mindelo1', '11111111', '00000000'];

    /** Regras mínimas: 8 caracteres, diferente do nome de utilizador, não pode ser uma sequência ou uma palavra-passe comum. */
    public static function checkPassword(string $p, string $username = ''): void
    {
        if (mb_strlen($p) < 8) {
            throw new UserError('A palavra-passe deve ter pelo menos 8 caracteres.');
        }
        $l = mb_strtolower($p);
        $weak = in_array($l, self::WEAK, true) || count(array_unique(mb_str_split($l))) <= 2
            || ($username !== '' && str_contains($l, mb_strtolower(trim($username))) && mb_strlen(trim($username)) >= 3)
            || str_contains('01234567890123456789', $l) || str_contains('98765432109876543210', $l) || str_contains('abcdefghijklmnopqrstuvwxyz', $l) || str_contains('qwertyuiopasdfghjklzxcvbnm', $l);
        if ($weak) {
            throw new UserError('Essa palavra-passe é demasiado fácil de adivinhar. Use pelo menos 8 caracteres que misturem palavras, números ou símbolos e que não contenham o nome de utilizador.');
        }
    }

    private static function checkAdmins(array $data): void
    {
        if ($data['users'] && !array_filter($data['users'], static fn($u) => $u['role'] === 'admin' && !empty($u['active']))) {
            throw new UserError('Tem de haver pelo menos um administrador ativo.');
        }
    }

    private static function requireAdmin(): void
    {
        if (self::enabled() && self::role() !== 'admin') {
            throw new UserError('Só o administrador pode gerir os utilizadores.');
        }
    }
}
