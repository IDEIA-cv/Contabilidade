<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Atualizações: aviso de versão nova (manifesto assinado publicado no repositório) e atualizador dentro da aplicação.
 *
 * Princípios (docs/22-atualizacoes-e-notificacoes.md):
 * - A verificação nunca bloqueia: no máximo uma vez por dia, 3 segundos de limite, sem dados das empresas.
 * - O manifesto só é aceite com assinatura válida (chave pública em resources/atualizacoes/chaves/).
 * - A atualização só troca a pasta do programa e nunca escreve na pasta de dados, salvo as cópias de segurança feitas
 *   antes (dados/backups/antes-de-<versão>_<data>/) e a migração do esquema de cada empresa (com cópia própria antes).
 * - Do início ao fim a instalação fica bloqueada para escrita (dados/.atualizacao.lock): a API recusa todas as
 *   gravações e a interface mostra um ecrã de espera.
 * - Depois de atualizar corre um autoteste (diagnóstico e cadeias de integridade); se falhar, propõe voltar atrás.
 */
final class Updates
{
    /** Até quando as regras fiscais desta versão foram revistas. Depois desta data a aplicação pede para confirmar se há versão nova. */
    public const RULES_REVIEWED_UNTIL = '2026-12-31';

    /** Endereços dos manifestos por canal (anexos das releases do repositório público). */
    public const MANIFEST_URLS = [
        'estavel' => 'https://github.com/IDEIA-cv/contabilidade/releases/latest/download/manifesto.json',
        'develop' => 'https://github.com/IDEIA-cv/contabilidade/releases/download/portatil-develop/manifesto.json',
    ];

    public const CHECK_EVERY = 86400;
    public const TIMEOUT = 3;
    public const LEVELS = ['normal', 'seguranca', 'fiscal'];

    /** Ações bloqueadas com confirmação quando esta versão já não conhece uma regra fiscal em vigor: ação => temas. */
    public const FISCAL_ACTIONS = [
        'sales.issue' => ['iva', 'efatura', 'irps'],
        'recurring.issue' => ['iva', 'efatura'],
        'purchases.register' => ['iva', 'irps'],
        'payroll.create' => ['irps', 'inps'],
        'payroll.post' => ['irps', 'inps'],
        'vat.post' => ['iva'],
        'saft.export' => ['saft', 'iva'],
        'efatura.send' => ['efatura'],
    ];

    /** Ações aceites enquanto a atualização decorre (as restantes gravações são recusadas). */
    private const LOCK_ALLOWED = ['auth.login', 'auth.logout', 'updates.rollback', 'updates.resume', 'updates.check', 'bugs.report', 'bugs.flush'];

    // ------------------------------------------------------------------ caminhos e estado em disco

    public static function dir(): string
    {
        $d = Companies::dataDir() . '/atualizacao';
        if (!is_dir($d) && !@mkdir($d, 0775, true) && !is_dir($d)) {
            throw new UserError("Não foi possível criar a pasta {$d}.");
        }
        return $d;
    }

    /**
     * Pasta do programa que a atualização troca. Nos testes (linha de comandos) pode ser uma pasta descartável
     * (IDEIA_UPDATE_ROOT), para exercitar a troca, a cópia por cima e o voltar atrás sem tocar no programa verdadeiro.
     */
    private static function root(): string
    {
        $test = PHP_SAPI === 'cli' ? Config::env('IDEIA_UPDATE_ROOT') : null;
        return $test !== null && $test !== '' ? rtrim($test, '/\\') : IDEIA_ROOT;
    }

    private static function lockFile(): string
    {
        return Companies::dataDir() . '/.atualizacao.lock';
    }

    private static function cacheFile(): string
    {
        return Companies::dataDir() . '/atualizacao.json';
    }

    private static function readJson(string $file): ?array
    {
        if (!is_file($file)) {
            return null;
        }
        $d = json_decode((string) file_get_contents($file), true);
        return is_array($d) ? $d : null;
    }

    private static function writeJson(string $file, array $data): void
    {
        $tmp = $file . '.tmp';
        if (@file_put_contents($tmp, json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX) === false || !@rename($tmp, $file)) {
            @unlink($tmp);
            throw new UserError('Não foi possível gravar ' . basename($file) . ' na pasta de dados.');
        }
    }

    public static function locked(): bool
    {
        try {
            return is_file(self::lockFile());
        } catch (\Throwable) {
            return false;
        }
    }

    public static function lock(): ?array
    {
        return self::readJson(self::lockFile());
    }

    private static function setLock(array $data): void
    {
        $cur = self::lock() ?? [];
        self::writeJson(self::lockFile(), array_merge($cur, $data, ['updated_at' => date('Y-m-d H:i:s')]));
    }

    private static function unlock(): void
    {
        @unlink(self::lockFile());
        @unlink(self::dir() . '/pendente.json');
    }

    /**
     * Guarda da API: durante a atualização recusa todas as gravações (POST) que não sejam as do próprio atualizador.
     */
    public static function guard(string $action, string $method): void
    {
        if ($method !== 'POST' || !self::locked() || in_array($action, self::LOCK_ALLOWED, true)) {
            return;
        }
        throw new UpdatingError('Atualização em curso: as alterações estão bloqueadas até terminar. Aguarde um momento.');
    }

    // ------------------------------------------------------------------ configuração

    /** Canal deste pacote (app/canal.json escrito pelo build): develop (versões de teste) ou estavel. */
    public static function channel(): string
    {
        $c = Config::env('IDEIA_UPDATE_CHANNEL') ?? (string) Config::get('update_channel', '');
        if ($c === '') {
            $f = self::readJson(IDEIA_ROOT . '/canal.json');
            $c = (string) ($f['canal'] ?? 'estavel');
        }
        return in_array($c, ['estavel', 'develop'], true) ? $c : 'estavel';
    }

    public static function manifestUrl(): string
    {
        return Config::env('IDEIA_UPDATE_URL') ?? (string) (Config::get('update_manifest_url') ?: self::MANIFEST_URLS[self::channel()]);
    }

    public static function enabled(): bool
    {
        $env = Config::env('IDEIA_UPDATE_CHECK');
        if ($env !== null) {
            return in_array(strtolower($env), ['1', 'true', 'on', 'sim'], true);
        }
        $file = self::readJson(Companies::dataDir() . '/atualizacao-opcoes.json');
        if (isset($file['check'])) {
            return (bool) $file['check'];
        }
        return (bool) Config::get('update_check', true);
    }

    public static function setEnabled(bool $on): array
    {
        self::writeJson(Companies::dataDir() . '/atualizacao-opcoes.json', ['check' => $on, 'by' => Auth::author(), 'at' => date('Y-m-d H:i:s')]);
        return self::status();
    }

    /** Chaves públicas aceites (PEM): as da IDEIA e, só nos testes, a indicada em IDEIA_TEST_UPDATE_KEY. */
    public static function publicKeys(): array
    {
        $keys = [];
        foreach (glob(IDEIA_ROOT . '/resources/atualizacoes/chaves/*.pem') ?: [] as $f) {
            $keys[basename($f, '.pem')] = (string) file_get_contents($f);
        }
        $test = Config::env('IDEIA_TEST_UPDATE_KEY');
        if ($test !== null && is_file($test)) {
            $keys['teste'] = (string) file_get_contents($test);
        }
        return $keys;
    }

    // ------------------------------------------------------------------ manifesto

    /** Verifica a assinatura e devolve os dados do manifesto, ou lança UserError. */
    public static function parseManifest(string $raw): array
    {
        $m = json_decode($raw, true);
        if (!is_array($m) || !is_string($m['dados'] ?? null) || !is_string($m['assinatura'] ?? null)) {
            throw new UserError('Manifesto de versões em formato inválido.');
        }
        $sig = base64_decode($m['assinatura'], true);
        $ok = false;
        foreach (self::publicKeys() as $pem) {
            $key = openssl_pkey_get_public($pem);
            if ($key && $sig !== false && openssl_verify($m['dados'], $sig, $key, OPENSSL_ALGO_SHA256) === 1) {
                $ok = true;
                break;
            }
        }
        if (!$ok) {
            throw new UserError('Manifesto de versões com assinatura inválida: foi ignorado.');
        }
        $d = json_decode($m['dados'], true);
        if (!is_array($d) || !is_string($d['versao'] ?? null) || !preg_match('/^\d+\.\d+\.\d+([.-][\w.]+)?$/', $d['versao'])) {
            throw new UserError('Manifesto de versões sem versão válida.');
        }
        $d['nivel'] = in_array($d['nivel'] ?? 'normal', self::LEVELS, true) ? $d['nivel'] : 'normal';
        foreach (['vigencia', 'publicada', 'regras_revistas_ate', 'disponivel_para_todos_em'] as $k) {
            if (isset($d[$k]) && !preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $d[$k])) {
                unset($d[$k]);
            }
        }
        $d['afeta'] = array_values(array_filter(array_map('strval', (array) ($d['afeta'] ?? []))));
        $d['novidades'] = array_values(array_filter(array_map('strval', (array) ($d['novidades'] ?? []))));
        $d['minima_correta'] = array_filter((array) ($d['minima_correta'] ?? []), 'is_string');
        return $d;
    }

    /** Assina os dados de um manifesto (usado pelo CI: tools/atualizacoes/manifesto.php). */
    public static function sign(array $data, string $privatePem, string $keyId = 'ideia'): string
    {
        $dados = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $key = openssl_pkey_get_private($privatePem);
        if (!$key || !openssl_sign($dados, $sig, $key, OPENSSL_ALGO_SHA256)) {
            throw new \RuntimeException('Chave privada inválida.');
        }
        return json_encode(['formato' => 1, 'chave' => $keyId, 'dados' => $dados, 'assinatura' => base64_encode($sig)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    private static function fetch(string $url, int $timeout, ?string $toFile = null, int $maxBytes = 2_000_000): string
    {
        if (!preg_match('#^https?://#', $url) && !is_file($url)) {
            throw new UserError('Endereço de atualizações inválido.');
        }
        if (is_file($url)) { // testes e instalações sem internet: um ficheiro local
            if ($toFile !== null) {
                if (!@copy($url, $toFile)) {
                    throw new UserError('Não foi possível copiar o ficheiro da atualização.');
                }
                return '';
            }
            return (string) file_get_contents($url);
        }
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            $fh = $toFile !== null ? fopen($toFile, 'wb') : null;
            $buf = '';
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_CONNECTTIMEOUT => min($timeout, 10), CURLOPT_TIMEOUT => $timeout,
                CURLOPT_USERAGENT => 'IDEIA-Contabilidade/' . IDEIA_VERSION, CURLOPT_FAILONERROR => true,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
                CURLOPT_WRITEFUNCTION => static function ($ch, string $chunk) use (&$buf, $fh, $maxBytes): int {
                    static $total = 0;
                    $total += strlen($chunk);
                    if ($total > $maxBytes) {
                        return 0; // interrompe: maior do que o esperado
                    }
                    if ($fh) {
                        return (int) fwrite($fh, $chunk);
                    }
                    $buf .= $chunk;
                    return strlen($chunk);
                },
            ]);
            $ok = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
            if ($fh) {
                fclose($fh);
            }
            if ($ok === false) {
                throw new UserError('Sem ligação ao servidor de atualizações' . ($err ? " ({$err})" : '') . '.');
            }
            return $buf;
        }
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'follow_location' => 1, 'max_redirects' => 5, 'user_agent' => 'IDEIA-Contabilidade/' . IDEIA_VERSION, 'ignore_errors' => false]]);
        $in = @fopen($url, 'rb', false, $ctx);
        if (!$in) {
            throw new UserError('Sem ligação ao servidor de atualizações.');
        }
        $out = $toFile !== null ? fopen($toFile, 'wb') : null;
        $buf = '';
        $total = 0;
        while (!feof($in)) {
            $chunk = (string) fread($in, 65536);
            $total += strlen($chunk);
            if ($total > $maxBytes) {
                fclose($in);
                throw new UserError('O ficheiro da atualização é maior do que o esperado.');
            }
            $out ? fwrite($out, $chunk) : $buf .= $chunk;
        }
        fclose($in);
        if ($out) {
            fclose($out);
        }
        return $buf;
    }

    /**
     * Consulta o manifesto (no máximo uma vez por dia, salvo $force). Nunca lança erro: sem rede, fica o último
     * resultado conhecido e a data da última verificação.
     */
    public static function check(bool $force = false): array
    {
        $cache = self::readJson(self::cacheFile()) ?? [];
        if (!self::enabled()) {
            self::syncNotifications();
            return self::status();
        }
        $last = isset($cache['tried_at']) ? strtotime((string) $cache['tried_at']) : 0;
        if ($force || !$last || $last < time() - self::CHECK_EVERY) {
            $cache['tried_at'] = date('Y-m-d H:i:s');
            try {
                $cache['manifest'] = self::parseManifest(self::fetch(self::manifestUrl(), self::TIMEOUT));
                $cache['checked_at'] = $cache['tried_at'];
                $cache['error'] = null;
            } catch (\Throwable $e) {
                $cache['error'] = $e instanceof UserError ? $e->getMessage() : 'Sem ligação ao servidor de atualizações.';
            }
            try {
                self::writeJson(self::cacheFile(), $cache);
            } catch (UserError) {
                // sem escrita na pasta de dados: o diagnóstico já o mostra
            }
        }
        self::syncNotifications();
        return self::status();
    }

    // ------------------------------------------------------------------ estado

    private static function today(): string
    {
        return Config::env('IDEIA_TODAY') ?? date('Y-m-d');
    }

    /** Estratégia de instalação: pasta (pacote portátil, troca feita pelo lançador), no-local (copia por cima) ou impossível. */
    public static function strategy(): array
    {
        $forced = Config::env('IDEIA_UPDATE_STRATEGY');
        $norm = static function (string $p): string {
            $p = rtrim(str_replace('\\', '/', realpath($p) ?: $p), '/') . '/';
            return PHP_OS_FAMILY === 'Windows' ? strtolower($p) : $p;
        };
        if (is_dir(self::root() . '/.git') && $forced === null) {
            return ['id' => 'git', 'ok' => false, 'reason' => 'Esta instalação é uma cópia do repositório (git): atualize com git pull.'];
        }
        if (str_starts_with($norm(Companies::dataDir()), $norm(self::root()))) {
            return ['id' => 'dados-dentro', 'ok' => false, 'reason' => 'A pasta de dados está dentro da pasta do programa: a atualização automática podia apagá-la. Mova os dados para fora (IDEIA_DATA_DIR) ou atualize à mão.'];
        }
        if ($forced === 'pasta' || ($forced === null && basename(self::root()) === 'app' && Config::env('IDEIA_LAUNCHER') === '1')) {
            return ['id' => 'pasta', 'ok' => true, 'reason' => null];
        }
        return ['id' => 'no-local', 'ok' => true, 'reason' => null];
    }

    /** Temas fiscais em que esta versão já não calcula bem (data de vigência passada e versão mínima acima desta). */
    public static function outdatedTopics(?array $m = null): array
    {
        $m ??= (self::readJson(self::cacheFile())['manifest'] ?? null);
        if (!$m || version_compare(IDEIA_VERSION, $m['versao'], '>=')) {
            return [];
        }
        $out = [];
        $vencida = $m['nivel'] === 'fiscal' && isset($m['vigencia']) && $m['vigencia'] <= self::today();
        foreach ($m['minima_correta'] ?? [] as $topic => $min) {
            if (version_compare(IDEIA_VERSION, $min, '<') && ($vencida || !isset($m['vigencia']))) {
                $out[] = (string) $topic;
            }
        }
        if ($vencida && !$out) {
            $out = $m['afeta'];
        }
        return array_values(array_unique($out));
    }

    public static function status(): array
    {
        $cache = self::readJson(self::cacheFile()) ?? [];
        $m = $cache['manifest'] ?? null;
        $today = self::today();
        $available = false;
        $waiting = false;
        if ($m && version_compare($m['versao'], IDEIA_VERSION, '>')) {
            $available = true;
            // lançamento por etapas: no canal estável, uma versão normal só aparece a todos na data indicada
            if (self::channel() === 'estavel' && ($m['nivel'] ?? 'normal') === 'normal' && !empty($m['disponivel_para_todos_em']) && $m['disponivel_para_todos_em'] > $today) {
                $available = false;
                $waiting = true;
            }
        }
        $level = $available ? $m['nivel'] : null;
        $expired = $available && $level === 'fiscal' && isset($m['vigencia']) && $m['vigencia'] <= $today;
        $strategy = self::strategy();
        $pending = self::readJson(self::dir() . '/pendente.json');
        $lock = self::lock();
        return [
            'current' => IDEIA_VERSION,
            'channel' => self::channel(),
            'enabled' => self::enabled(),
            'checked_at' => $cache['checked_at'] ?? null,
            'tried_at' => $cache['tried_at'] ?? null,
            'error' => $cache['error'] ?? null,
            'days_since_check' => isset($cache['checked_at']) ? (int) floor((time() - strtotime((string) $cache['checked_at'])) / 86400) : null,
            'available' => $available,
            'waiting_rollout' => $waiting,
            'latest' => $m,
            'level' => $expired ? 'fiscal-vencido' : $level,
            'expired' => $expired,
            'outdated_topics' => $available ? self::outdatedTopics($m) : [],
            'rules_reviewed_until' => self::RULES_REVIEWED_UNTIL,
            'rules_expired' => self::RULES_REVIEWED_UNTIL < $today && !$available,
            'strategy' => $strategy['id'],
            'can_update' => $available && $strategy['ok'] && Auth::role() === 'admin',
            'cannot_update_reason' => $available ? ($strategy['reason'] ?? (Auth::role() !== 'admin' ? 'Só o administrador (contabilista) pode atualizar.' : null)) : null,
            'can_defer' => $strategy['id'] === 'pasta' && !$expired,
            'pending' => $pending,
            'locked' => $lock !== null,
            'lock' => $lock,
            'interrupted' => $lock !== null && self::interrupted($lock),
            'previous' => self::previousInstall(),
            'history' => array_slice(array_reverse(self::readJson(self::dir() . '/historico.json')['items'] ?? []), 0, 10),
        ];
    }

    /** Bloqueio que ficou de uma atualização que não terminou (o processo morreu a meio). */
    private static function interrupted(array $lock): bool
    {
        $etapa = (string) ($lock['etapa'] ?? '');
        if ($etapa === 'autoteste-falhou') {
            return true;
        }
        if ($etapa === 'a-reiniciar' && ($lock['para'] ?? '') !== IDEIA_VERSION) {
            return false; // à espera de que o lançador troque a pasta
        }
        $age = time() - (int) strtotime((string) ($lock['updated_at'] ?? $lock['at'] ?? 'now'));
        return $age > 600 || (($lock['para'] ?? '') === IDEIA_VERSION && $etapa !== 'aplicada' && $etapa !== 'a-reiniciar' && $age > 120);
    }

    /** Versão anterior guardada (para voltar atrás). */
    public static function previousInstall(): ?array
    {
        $h = self::readJson(self::dir() . '/historico.json')['items'] ?? [];
        $last = end($h) ?: null;
        if (!$last || ($last['para'] ?? '') !== IDEIA_VERSION || empty($last['backup'])) {
            return null;
        }
        return ['version' => $last['de'], 'at' => $last['at'] ?? null, 'backup' => basename((string) $last['backup'])];
    }

    // ------------------------------------------------------------------ notificações de sistema

    /** Mantém as notificações de sistema de acordo com o estado (versão nova, aviso fiscal, regras por rever, sem verificação). */
    public static function syncNotifications(): void
    {
        try {
            $pdo = Notifications::systemPdo();
            $s = self::status();
            $m = $s['latest'];
            if ($s['available']) {
                $v = $m['versao'];
                $resumo = trim((string) ($m['resumo'] ?? ''));
                [$sev, $title, $pinned] = match ($s['level']) {
                    'fiscal-vencido' => ['urgente', "Versão desatualizada: regras fiscais em vigor desde " . self::dmy($m['vigencia']) . " (atualize para {$v})", 1],
                    'fiscal' => ['urgente', "Atualização fiscal {$v}" . (isset($m['vigencia']) ? ': instale antes de ' . self::dmy($m['vigencia']) : ''), 1],
                    'seguranca' => ['atencao', "Correção de segurança: versão {$v}", 0],
                    default => ['info', "Nova versão {$v} disponível", 0],
                };
                // uma versão nova (ou subida de nível) volta a aparecer como não lida
                $prev = $pdo->query("SELECT data FROM notifications WHERE key = 'sistema:atualizacao' AND resolved_at IS NULL")->fetchColumn();
                $prevV = $prev ? (json_decode((string) $prev, true)['versao'] ?? null) : null;
                Notifications::state($pdo, 'sistema:atualizacao', 'atualizacao.' . ($s['level'] ?? 'normal'), $title, $resumo ?: null, 'atualizacoes', $sev, ['admin', 'colaborador', 'leitura'],
                    $prevV !== $v, ['pinned' => $pinned, 'data' => json_encode(['versao' => $v, 'nivel' => $s['level']])]);
            } else {
                Notifications::resolve($pdo, 'sistema:atualizacao');
            }
            if ($s['rules_expired']) {
                Notifications::state($pdo, 'sistema:regras-revistas', 'atualizacao.regras', 'Confirme se há uma versão com as regras fiscais deste ano',
                    'As regras desta versão foram revistas até ' . self::dmy(self::RULES_REVIEWED_UNTIL) . '. Verifique se há uma versão nova.', 'atualizacoes', 'atencao');
            } else {
                Notifications::resolve($pdo, 'sistema:regras-revistas');
            }
            if ($s['enabled'] && ($s['checked_at'] === null ? ($s['tried_at'] !== null) : $s['days_since_check'] > 30)) {
                Notifications::state($pdo, 'sistema:sem-verificacao', 'atualizacao.sem_verificacao', 'Há mais de 30 dias que não é possível verificar se há versões novas',
                    'Ligue o computador à internet de vez em quando, ou confirme as versões em github.com/IDEIA-cv/contabilidade.', 'atualizacoes', 'info');
            } else {
                Notifications::resolve($pdo, 'sistema:sem-verificacao');
            }
        } catch (\Throwable $e) {
            BugCatcher::notify($e, 'warning', false);
        }
    }

    private static function dmy(?string $iso): string
    {
        return $iso ? substr($iso, 8, 2) . '/' . substr($iso, 5, 2) . '/' . substr($iso, 0, 4) : '';
    }

    /**
     * Versão sem uma regra fiscal em vigor: estas ações só avançam depois de o utilizador confirmar (fica na auditoria).
     */
    public static function requireFiscalConfirm(string $action, ?Db $db, array $in): void
    {
        if (!isset(self::FISCAL_ACTIONS[$action])) {
            return;
        }
        $s = self::status();
        if (!$s['expired']) {
            return;
        }
        $topics = array_values(array_intersect(self::FISCAL_ACTIONS[$action], $s['outdated_topics'] ?: (array) ($s['latest']['afeta'] ?? [])));
        if (!$topics) {
            return;
        }
        if (!empty($in['confirmar_desatualizado'])) {
            $db?->audit('versao.desatualizada_confirmada', ['acao' => $action, 'temas' => $topics, 'versao' => IDEIA_VERSION, 'nova' => $s['latest']['versao']]);
            return;
        }
        throw new OutdatedError('Esta versão (' . IDEIA_VERSION . ') não conhece as regras de ' . strtoupper(implode(', ', $topics)) . ' em vigor desde '
            . self::dmy($s['latest']['vigencia'] ?? null) . '. Os valores podem estar errados. Atualize para a versão ' . $s['latest']['versao'] . ' antes de continuar.');
    }

    // ------------------------------------------------------------------ verificações antes de atualizar

    /** Lista de impedimentos (vazia = pode atualizar). */
    public static function preflight(array $m): array
    {
        $problems = [];
        $strategy = self::strategy();
        if (!$strategy['ok']) {
            $problems[] = $strategy['reason'];
        }
        if (self::locked()) {
            $problems[] = 'Já há uma atualização em curso.';
        }
        $data = Companies::dataDir();
        if (!is_writable($data)) {
            $problems[] = 'A pasta de dados não tem permissão de escrita.';
        }
        if ($strategy['id'] === 'pasta' && !is_writable(dirname(self::root()))) {
            $problems[] = 'A pasta do programa não tem permissão de escrita (copie-a para Documentos, por exemplo).';
        }
        if ($strategy['id'] === 'no-local' && !is_writable(self::root())) {
            $problems[] = 'A pasta do programa não tem permissão de escrita para o PHP.';
        }
        $need = 2 * (self::dirSize(self::root()) + self::dirSize($data, ['backups', 'atualizacao'])) + (int) ($m['download']['tamanho'] ?? 0);
        $free = @disk_free_space($data);
        if ($free !== false && $free < $need) {
            $problems[] = sprintf('Espaço livre insuficiente: são precisos %.0f MB e há %.0f MB.', $need / 1048576, $free / 1048576);
        }
        foreach (Companies::list() as $c) {
            if (!empty($c['error'])) {
                $problems[] = "A empresa {$c['id']} não abre ({$c['error']}). Resolva antes de atualizar.";
                continue;
            }
            $db = Companies::open($c['id']);
            if (Efatura::enabled($db) && ($n = Notifications::efaturaPending($db)) > 0) {
                $problems[] = "{$c['name']}: {$n} documento(s) por comunicar à e-Fatura (pendentes ou em contingência). Envie-os primeiro em Fatura eletrónica → Estado e envio.";
            }
        }
        if (empty($m['download']['url']) || !preg_match('/^[a-f0-9]{64}$/', (string) ($m['download']['sha256'] ?? ''))) {
            $problems[] = 'O manifesto não indica o ficheiro da atualização.';
        }
        return $problems;
    }

    private static function dirSize(string $dir, array $skip = []): int
    {
        $total = 0;
        if (!is_dir($dir)) {
            return 0;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS),
            static fn(\SplFileInfo $f) => !($f->isDir() && in_array($f->getFilename(), $skip, true))
        )) as $f) {
            $total += $f->isFile() ? $f->getSize() : 0;
        }
        return $total;
    }

    // ------------------------------------------------------------------ cópias antes de atualizar

    /**
     * Cópia verificada de tudo o que está na pasta de dados (empresas, utilizadores, termos, notificações, config.php),
     * com a lista dos SHA-256. Espera pelas gravações em curso em cada empresa (transação exclusiva, até 30 s) e repete
     * a cópia se o ficheiro mudar durante ela. Devolve a pasta da cópia.
     */
    public static function backupAll(string $toVersion): string
    {
        $base = (string) Config::get('backup_dir', Companies::dataDir() . '/backups');
        $dir = $base . '/antes-de-' . preg_replace('/[^\w.-]/', '', $toVersion) . '_' . date('Ymd_His');
        for ($n = 2; is_dir($dir); $n++) {
            $dir = preg_replace('/(-\d+)?$/', '-' . $n, $dir, 1);
        }
        if (!@mkdir($dir, 0775, true)) {
            throw new UserError("Não foi possível criar a pasta da cópia antes de atualizar ({$dir}).");
        }
        $sums = [];
        foreach (glob(Companies::dataDir() . '/*.ideia') ?: [] as $file) {
            $id = basename($file, '.ideia');
            if (!Companies::validId($id)) {
                continue;
            }
            $target = $dir . '/' . $id . '.ideia';
            self::consistentCopy($file, $target);
            $sums[basename($target)] = hash_file('sha256', $target);
        }
        $sys = Companies::dataDir() . '/notificacoes.sqlite';
        if (is_file($sys)) {
            self::consistentCopy($sys, $dir . '/notificacoes.sqlite');
            $sums['notificacoes.sqlite'] = hash_file('sha256', $dir . '/notificacoes.sqlite');
        }
        foreach ([Companies::dataDir() . '/acesso.json', Companies::dataDir() . '/termos.json', self::root() . '/config.php'] as $f) {
            if (is_file($f)) {
                if (!@copy($f, $dir . '/' . basename($f))) {
                    throw new UserError('Não foi possível copiar ' . basename($f) . ' antes de atualizar.');
                }
                $sums[basename($f)] = hash_file('sha256', $dir . '/' . basename($f));
            }
        }
        $list = '';
        foreach ($sums as $name => $h) {
            $list .= "{$h}  {$name}\n";
        }
        file_put_contents($dir . '/lista.sha256', $list);
        // confirmação: cada ficheiro volta a ser lido e comparado com a lista
        foreach ($sums as $name => $h) {
            if (hash_file('sha256', $dir . '/' . $name) !== $h) {
                throw new UserError("A cópia de {$name} não confere com a lista de verificação.");
            }
        }
        return $dir;
    }

    /** Copia um ficheiro SQLite em uso sem apanhar uma gravação a meio. */
    private static function consistentCopy(string $file, string $target): void
    {
        $pdo = new \PDO('sqlite:' . $file, null, null, [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION]);
        $pdo->exec('PRAGMA busy_timeout = 30000');
        try {
            // espera que terminem as gravações em curso (as novas já são recusadas pelo bloqueio)
            $pdo->exec('BEGIN EXCLUSIVE');
            $pdo->exec('COMMIT');
        } catch (\PDOException $e) {
            if (str_contains($e->getMessage(), 'not a database') || str_contains($e->getMessage(), 'malformed')) {
                throw new UserError(basename($file) . ' não é uma base de dados válida (ficheiro estragado). Retire-o da pasta de dados ou reponha uma cópia antes de atualizar.');
            }
            throw new UserError('Há uma gravação demorada em ' . basename($file) . ' que não terminou em 30 segundos. Tente de novo daqui a pouco.');
        }
        for ($try = 0; $try < 3; $try++) {
            $before = (int) $pdo->query('PRAGMA data_version')->fetchColumn();
            @unlink($target);
            Db::vacuumInto($pdo, $target);
            if ((int) $pdo->query('PRAGMA data_version')->fetchColumn() === $before) {
                return;
            }
        }
        throw new UserError('O ficheiro ' . basename($file) . ' mudou durante a cópia. Tente de novo.');
    }

    // ------------------------------------------------------------------ descarregar e verificar

    /** Descarrega o zip da atualização, confere o SHA-256 e extrai para atualizacao/novo-<versão>/. Devolve a pasta da nova app. */
    public static function download(array $m): string
    {
        $v = preg_replace('/[^\w.-]/', '', $m['versao']);
        $dir = self::dir();
        $zip = $dir . '/IDEIA-Contabilidade-' . $v . '-atualizacao.zip';
        $part = $zip . '.part';
        @unlink($part);
        self::fetch((string) $m['download']['url'], 600, $part, 300_000_000);
        if (!is_file($part) || hash_file('sha256', $part) !== strtolower((string) $m['download']['sha256'])) {
            @unlink($part);
            throw new UserError('O ficheiro da atualização descarregado não confere (SHA-256 diferente). Nada foi alterado. Tente de novo.');
        }
        @unlink($zip);
        rename($part, $zip);
        $target = $dir . '/novo-' . $v;
        self::removeTree($target);
        self::extract($zip, $target);
        $app = $target . '/app';
        $boot = @file_get_contents($app . '/src/bootstrap.php');
        if (!$boot || !preg_match("/IDEIA_VERSION', '([^']+)'/", $boot, $mm) || $mm[1] !== $m['versao']) {
            self::removeTree($target);
            throw new UserError('O pacote descarregado não corresponde à versão ' . $m['versao'] . '. Nada foi alterado.');
        }
        return $app;
    }

    /**
     * Extrai o zip recusando caminhos perigosos e qualquer pasta de dados: só pode conter app/ e, dentro dela, nenhum
     * ficheiro de empresa.
     */
    public static function extract(string $zipFile, string $target): void
    {
        $z = new \ZipArchive();
        if ($z->open($zipFile) !== true) {
            throw new UserError('O ficheiro da atualização não é um zip válido.');
        }
        try {
            for ($i = 0; $i < $z->numFiles; $i++) {
                $name = (string) $z->getNameIndex($i);
                $clean = str_replace('\\', '/', $name);
                if ($clean === '' || str_starts_with($clean, '/') || preg_match('#(^|/)\.\.(/|$)#', $clean) || preg_match('#^[a-z]:#i', $clean)) {
                    throw new UserError('O pacote da atualização tem caminhos inválidos e foi recusado.');
                }
                if (!str_starts_with($clean, 'app/')) {
                    throw new UserError("O pacote da atualização tem ficheiros fora da pasta app/ ({$clean}) e foi recusado.");
                }
                if (preg_match('#^app/(data|dados)/.+#i', $clean) && !preg_match('#^app/data/(\.gitkeep|\.htaccess|README[^/]*)$#i', $clean)
                    || preg_match('#\.ideia$#i', $clean) || preg_match('#^app/config\.php$#i', $clean)) {
                    throw new UserError("O pacote da atualização traz dados ou configuração ({$clean}) e foi recusado.");
                }
            }
            if (!@mkdir($target, 0775, true) && !is_dir($target)) {
                throw new UserError('Não foi possível criar a pasta para extrair a atualização.');
            }
            if (!$z->extractTo($target)) {
                throw new UserError('Não foi possível extrair a atualização.');
            }
        } finally {
            $z->close();
        }
    }

    // ------------------------------------------------------------------ aplicar

    /**
     * Atualizar agora (administrador): bloqueia, copia, descarrega e aplica. No pacote portátil a troca de pasta é feita
     * pelo lançador (pede-lhe que reinicie); nas outras instalações os ficheiros novos são copiados por cima.
     */
    public static function start(string $when = 'agora'): array
    {
        if (Auth::role() !== 'admin') {
            throw new UserError('Só o administrador (contabilista) pode atualizar.', 403);
        }
        $s = self::status();
        if (!$s['available']) {
            throw new UserError('Não há nenhuma versão nova para instalar.');
        }
        $m = $s['latest'];
        if ($problems = self::preflight($m)) {
            throw new UserError("Não é possível atualizar agora:\n- " . implode("\n- ", $problems));
        }
        $strategy = self::strategy()['id'];
        if ($when === 'ao_fechar') {
            if ($strategy !== 'pasta' || $s['expired']) {
                throw new UserError('Esta atualização tem de ser feita agora.');
            }
            $app = self::download($m);
            self::writeJson(self::dir() . '/pendente.json', ['versao' => $m['versao'], 'de' => IDEIA_VERSION, 'app' => $app, 'quando' => 'ao_fechar',
                'by' => Auth::author(), 'at' => date('Y-m-d H:i:s'), 'manifest' => $m]);
            return ['scheduled' => true] + self::status();
        }
        self::setLock(['etapa' => 'copias', 'de' => IDEIA_VERSION, 'para' => $m['versao'], 'by' => Auth::author(), 'at' => date('Y-m-d H:i:s'), 'strategy' => $strategy]);
        try {
            $backup = self::backupAll($m['versao']);
            self::setLock(['etapa' => 'download', 'backup' => $backup]);
            $app = self::download($m);
        } catch (\Throwable $e) {
            self::unlock();
            throw $e;
        }
        $pending = ['versao' => $m['versao'], 'de' => IDEIA_VERSION, 'app' => $app, 'backup' => $backup, 'quando' => 'agora', 'by' => Auth::author(),
            'at' => date('Y-m-d H:i:s'), 'manifest' => $m];
        self::writeJson(self::dir() . '/pendente.json', $pending);
        if ($strategy === 'pasta') {
            self::setLock(['etapa' => 'a-reiniciar']);
            touch(self::dir() . '/reiniciar');
            return ['restart' => true, 'to' => $m['versao']];
        }
        self::applyInPlace($pending);
        return ['reload' => true, 'to' => $m['versao']];
    }

    /** Copia a aplicação nova por cima (instalações sem lançador). A atual fica em atualizacao/anterior-<versão>/. */
    private static function applyInPlace(array $p): void
    {
        self::setLock(['etapa' => 'aplicar']);
        $old = self::dir() . '/anterior-' . preg_replace('/[^\w.-]/', '', $p['de']);
        self::removeTree($old);
        self::copyTree(self::root(), $old, ['config.php', 'data', '.git']);
        self::copyTree($p['app'], self::root(), ['config.php', 'data']);
        self::setLock(['etapa' => 'aplicada', 'anterior' => $old]);
    }

    /**
     * Muda o nome de uma pasta. No Windows o antivírus ou o indexador podem segurar um ficheiro durante um instante:
     * tenta de novo durante até 5 segundos antes de desistir.
     */
    private static function renameDir(string $from, string $to): bool
    {
        for ($i = 0; $i < 20; $i++) {
            if (@rename($from, $to)) {
                return true;
            }
            if (PHP_OS_FAMILY !== 'Windows') {
                return false;
            }
            usleep(250000);
        }
        return false;
    }

    /**
     * Chamado pelo lançador do pacote portátil, antes de arrancar (ou reiniciar) o servidor: aplica uma atualização
     * pendente trocando a pasta app/. Devolve uma mensagem para a janela do lançador, ou null se não havia nada.
     */
    public static function launcherApply(): ?string
    {
        $dir = self::dir();
        $revert = is_file($dir . '/reverter');
        if ($revert) {
            @unlink($dir . '/reverter');
            return self::launcherRevert();
        }
        $p = self::readJson($dir . '/pendente.json');
        if (!$p || empty($p['app']) || !is_dir($p['app'])) {
            return null;
        }
        if (version_compare((string) ($p['versao'] ?? '0'), IDEIA_VERSION, '<=')) {
            @unlink($dir . '/pendente.json'); // já instalada (ou mais antiga): nada a fazer
            return null;
        }
        // classes usadas depois da troca: carregadas já, da versão atual (a pasta muda de conteúdo a seguir)
        foreach ([Companies::class, Db::class, Config::class, UserError::class, Notifications::class, Auth::class, BugCatcher::class] as $c) {
            class_exists($c);
        }
        try {
            if (($p['quando'] ?? '') === 'ao_fechar') {
                self::setLock(['etapa' => 'copias', 'de' => IDEIA_VERSION, 'para' => $p['versao'], 'by' => $p['by'] ?? null, 'at' => date('Y-m-d H:i:s'), 'strategy' => 'pasta']);
                $p['backup'] = self::backupAll($p['versao']);
                self::writeJson($dir . '/pendente.json', $p);
            }
            self::setLock(['etapa' => 'trocar', 'backup' => $p['backup'] ?? null]);
            $root = self::root();
            $old = dirname($root) . '/app.anterior-' . preg_replace('/[^\w.-]/', '', (string) $p['de']);
            self::removeTree($old);
            if (!self::renameDir($root, $old)) {
                throw new UserError('Não foi possível mudar o nome da pasta app (está aberta noutro programa?).');
            }
            if (!self::renameDir($p['app'], $root)) {
                @rename($old, $root);
                throw new UserError('Não foi possível colocar a nova versão no lugar da anterior.');
            }
            self::setLock(['etapa' => 'aplicada', 'anterior' => $old]);
            return 'Atualização para a versão ' . $p['versao'] . ' aplicada. A terminar no primeiro arranque…';
        } catch (\Throwable $e) {
            self::history($p['de'] ?? IDEIA_VERSION, $p['versao'] ?? '?', 'falhou', $e->getMessage(), $p['backup'] ?? null);
            self::unlock();
            self::systemEvent('atualizacao.falhou', 'A atualização para ' . ($p['versao'] ?? '?') . ' não foi aplicada', $e->getMessage() . ' O programa continua na versão ' . IDEIA_VERSION . '.', 'urgente');
            return 'A atualização não foi aplicada: ' . $e->getMessage();
        }
    }

    /**
     * Primeiro pedido com a versão nova: migra cada empresa (com cópia antes), corre o autoteste e liberta o bloqueio.
     * Se o autoteste falhar, o bloqueio fica e o administrador escolhe entre voltar atrás e continuar.
     */
    public static function finishIfNeeded(): void
    {
        $lock = self::lock();
        if (!$lock || ($lock['para'] ?? '') !== IDEIA_VERSION || !in_array($lock['etapa'] ?? '', ['aplicada', 'a-reiniciar'], true)) {
            return;
        }
        $h = @fopen(self::dir() . '/terminar.lock', 'c');
        if (!$h || !flock($h, LOCK_EX | LOCK_NB)) {
            return; // outro pedido já está a terminar
        }
        try {
            $lock = self::lock();
            if (!$lock || ($lock['etapa'] ?? '') === 'autoteste-falhou' || ($lock['para'] ?? '') !== IDEIA_VERSION) {
                return;
            }
            self::setLock(['etapa' => 'autoteste']);
            $problems = self::selfTest();
            if ($problems) {
                self::setLock(['etapa' => 'autoteste-falhou', 'problems' => $problems]);
                self::systemEvent('atualizacao.autoteste', 'O autoteste depois de atualizar para ' . IDEIA_VERSION . ' encontrou problemas',
                    implode(' ', $problems) . ' Escolha em Atualizações: voltar à versão anterior ou continuar.', 'urgente');
                return;
            }
            self::complete($lock);
        } finally {
            flock($h, LOCK_UN);
            fclose($h);
        }
    }

    private static function complete(array $lock): void
    {
        $p = self::readJson(self::dir() . '/pendente.json') ?? [];
        self::history((string) ($lock['de'] ?? '?'), IDEIA_VERSION, 'ok', null, $lock['backup'] ?? ($p['backup'] ?? null), $lock['anterior'] ?? null);
        self::unlock();
        // a pasta extraída já foi usada (portátil: movida para app/; no local: copiada)
        if (!empty($p['app'])) {
            self::removeTree(dirname((string) $p['app']));
        }
        foreach (glob(self::dir() . '/*.zip') ?: [] as $z) {
            @unlink($z);
        }
        $m = $p['manifest'] ?? (self::readJson(self::cacheFile())['manifest'] ?? []);
        $nov = array_slice((array) ($m['novidades'] ?? []), 0, 12);
        self::systemEvent('atualizacao.concluida', 'Atualizado para a versão ' . IDEIA_VERSION,
            ($m['resumo'] ?? '') . ($nov ? "\n• " . implode("\n• ", $nov) : ''), 'info', ['admin', 'colaborador', 'leitura']);
        try {
            Notifications::resolve(Notifications::systemPdo(), 'sistema:atualizacao');
        } catch (\Throwable) {
        }
        self::syncNotifications();
        self::cleanOldInstalls();
    }

    /** Autoteste: diagnóstico da instalação, cada empresa abre (e migra) e as cadeias de integridade conferem. */
    public static function selfTest(): array
    {
        $problems = [];
        $check = System::check();
        foreach ($check['checks'] as $c) {
            if (!$c['ok'] && empty($c['warn'])) {
                $problems[] = 'Diagnóstico: ' . $c['label'] . '.';
            }
        }
        foreach (glob(Companies::dataDir() . '/*.ideia') ?: [] as $file) {
            $id = basename($file, '.ideia');
            if (!Companies::validId($id)) {
                continue;
            }
            try {
                $db = Companies::open($id);
                if ($db->value('PRAGMA integrity_check') !== 'ok') {
                    $problems[] = "{$id}: o ficheiro não passou a verificação de integridade.";
                }
                if (!Ledger::verifyChain($db)['ok']) {
                    $problems[] = "{$id}: a cadeia de integridade dos lançamentos não confere.";
                }
                if (!Sales::verifyChain($db)['ok']) {
                    $problems[] = "{$id}: a cadeia de integridade dos documentos de venda não confere.";
                }
            } catch (\Throwable $e) {
                $problems[] = "{$id}: " . $e->getMessage();
            }
        }
        return $problems;
    }

    /** Continuar apesar do autoteste (administrador), ou retomar uma atualização interrompida. */
    public static function resume(): array
    {
        if (Auth::role() !== 'admin') {
            throw new UserError('Só o administrador pode decidir.', 403);
        }
        $lock = self::lock();
        if (!$lock) {
            return self::status();
        }
        if (($lock['para'] ?? '') === IDEIA_VERSION) {
            // a versão nova está instalada: termina (com o autoteste a falhar, por decisão do administrador)
            Auth::log('atualizacao.continuar', ['versao' => IDEIA_VERSION, 'problemas' => $lock['problems'] ?? []]);
            self::complete($lock);
            return self::status();
        }
        // a versão antiga continua instalada: a atualização parou antes da troca; liberta e pode tentar-se de novo
        if (($lock['etapa'] ?? '') === 'aplicar' && !empty($lock['anterior'])) {
            self::restoreInPlace((string) $lock['anterior']); // cópia por cima a meio: volta a pôr os ficheiros antigos
        }
        self::history((string) ($lock['de'] ?? IDEIA_VERSION), (string) ($lock['para'] ?? '?'), 'interrompida', 'Atualização interrompida e cancelada.', $lock['backup'] ?? null);
        self::unlock();
        return self::status();
    }

    // ------------------------------------------------------------------ voltar atrás

    /**
     * Volta à versão anterior: repõe a aplicação anterior e os dados da cópia feita antes de atualizar. Os dados
     * atuais ficam guardados em backups/depois-de-<versão>_<data>/ (o que foi registado depois da atualização perde-se
     * na versão anterior, mas não é apagado).
     */
    public static function rollback(): array
    {
        if (Auth::role() !== 'admin') {
            throw new UserError('Só o administrador pode voltar à versão anterior.', 403);
        }
        $h = self::readJson(self::dir() . '/historico.json')['items'] ?? [];
        $last = end($h) ?: null;
        $lock = self::lock();
        $target = $lock && ($lock['para'] ?? '') === IDEIA_VERSION ? $lock : ($last && ($last['para'] ?? '') === IDEIA_VERSION ? $last : null);
        if (!$target || empty($target['backup']) || !is_dir((string) $target['backup'])) {
            throw new UserError('Não há uma versão anterior guardada para voltar atrás.');
        }
        self::setLock(['etapa' => 'reverter', 'de' => IDEIA_VERSION, 'para' => $target['de'], 'backup' => $target['backup'], 'anterior' => $target['anterior'] ?? null,
            'by' => Auth::author(), 'at' => date('Y-m-d H:i:s')]);
        $strategy = self::strategy()['id'];
        if ($strategy === 'pasta') {
            touch(self::dir() . '/reverter');
            touch(self::dir() . '/reiniciar');
            return ['restart' => true, 'to' => $target['de']];
        }
        $prev = (string) ($target['anterior'] ?? (self::dir() . '/anterior-' . $target['de']));
        if (!is_dir($prev)) {
            self::unlock();
            throw new UserError('A cópia da versão anterior do programa já não existe.');
        }
        self::restoreData((string) $target['backup'], IDEIA_VERSION);
        self::restoreInPlace($prev);
        self::history(IDEIA_VERSION, (string) $target['de'], 'revertida', null, null);
        self::unlock();
        return ['reload' => true, 'to' => $target['de']];
    }

    /** Lançador: troca app/ pela versão anterior e repõe os dados. */
    private static function launcherRevert(): string
    {
        $lock = self::lock() ?? [];
        foreach ([Companies::class, Db::class, Config::class, UserError::class, Notifications::class] as $c) {
            class_exists($c);
        }
        $prev = (string) ($lock['anterior'] ?? '');
        if ($prev === '' || !is_dir($prev)) {
            self::unlock();
            return 'Não foi possível voltar atrás: a versão anterior já não existe.';
        }
        try {
            self::restoreData((string) $lock['backup'], (string) ($lock['de'] ?? IDEIA_VERSION));
            $root = self::root();
            $failed = dirname($root) . '/app.revertida-' . preg_replace('/[^\w.-]/', '', (string) ($lock['de'] ?? IDEIA_VERSION));
            self::removeTree($failed);
            if (!self::renameDir($root, $failed) || !self::renameDir($prev, $root)) {
                if (!is_dir($root) && is_dir($failed)) {
                    @rename($failed, $root);
                }
                throw new UserError('Não foi possível trocar a pasta app.');
            }
            self::history((string) ($lock['de'] ?? '?'), (string) ($lock['para'] ?? '?'), 'revertida', null, null);
            self::unlock();
            return 'Voltou à versão ' . ($lock['para'] ?? 'anterior') . '.';
        } catch (\Throwable $e) {
            self::setLock(['etapa' => 'autoteste-falhou', 'problems' => ['Voltar atrás falhou: ' . $e->getMessage()]]);
            return 'Voltar atrás falhou: ' . $e->getMessage();
        }
    }

    /** Repõe os dados da cópia de antes de atualizar; o estado atual (da versão $from) fica em backups/depois-de-<from>_… */
    private static function restoreData(string $backup, string $from): void
    {
        if (!is_dir($backup)) {
            throw new UserError('A cópia de antes da atualização já não existe.');
        }
        $data = Companies::dataDir();
        $keep = (string) Config::get('backup_dir', $data . '/backups') . '/depois-de-' . preg_replace('/[^\w.-]/', '', $from) . '_' . date('Ymd_His');
        @mkdir($keep, 0775, true);
        // as empresas atuais (incluindo as criadas depois de atualizar) ficam guardadas
        foreach (array_merge(glob($data . '/*.ideia') ?: [], [$data . '/acesso.json', $data . '/termos.json', $data . '/notificacoes.sqlite']) as $f) {
            if (is_file($f) && !@copy($f, $keep . '/' . basename($f))) {
                throw new UserError('Não foi possível guardar ' . basename($f) . ' antes de voltar atrás.');
            }
        }
        Notifications::resetSystem();
        foreach (glob($data . '/*.ideia') ?: [] as $f) {
            if (!is_file($backup . '/' . basename($f))) {
                @unlink($f); // criada depois de atualizar: a versão anterior não a abriria (fica em depois-de)
            }
        }
        foreach (array_merge(glob($backup . '/*.ideia') ?: [], [$backup . '/acesso.json', $backup . '/termos.json', $backup . '/notificacoes.sqlite']) as $f) {
            if (is_file($f) && !@copy($f, $data . '/' . basename($f))) {
                throw new UserError('Não foi possível repor ' . basename($f) . '.');
            }
        }
    }

    private static function restoreInPlace(string $prev): void
    {
        if (is_dir($prev)) {
            self::copyTree($prev, self::root(), ['config.php', 'data']);
        }
    }

    /** Remove versões antigas guardadas, mantendo só a da última atualização. */
    private static function cleanOldInstalls(): void
    {
        $h = self::readJson(self::dir() . '/historico.json')['items'] ?? [];
        $keep = array_filter(array_map(static fn($x) => $x['anterior'] ?? null, array_slice($h, -1)));
        foreach (array_merge(glob(dirname(self::root()) . '/app.anterior-*', GLOB_ONLYDIR) ?: [], glob(dirname(self::root()) . '/app.revertida-*', GLOB_ONLYDIR) ?: [],
            glob(self::dir() . '/anterior-*', GLOB_ONLYDIR) ?: []) as $d) {
            if (!in_array($d, $keep, true)) {
                self::removeTree($d);
            }
        }
        // cópias "antes-de" de atualizações anteriores à última
        $base = (string) Config::get('backup_dir', Companies::dataDir() . '/backups');
        $keepBackups = array_filter(array_map(static fn($x) => $x['backup'] ?? null, array_slice($h, -1)));
        foreach (glob($base . '/antes-de-*', GLOB_ONLYDIR) ?: [] as $d) {
            if (!in_array($d, $keepBackups, true)) {
                self::removeTree($d);
            }
        }
    }

    // ------------------------------------------------------------------ utilitários

    private static function history(string $from, string $to, string $result, ?string $message, ?string $backup, ?string $previous = null): void
    {
        $f = self::dir() . '/historico.json';
        $h = self::readJson($f) ?? ['items' => []];
        $h['items'][] = ['de' => $from, 'para' => $to, 'resultado' => $result, 'mensagem' => $message, 'backup' => $backup, 'anterior' => $previous,
            'by' => PHP_SAPI === 'cli' ? null : Auth::author(), 'at' => date('Y-m-d H:i:s')];
        $h['items'] = array_slice($h['items'], -50);
        self::writeJson($f, $h);
    }

    private static function systemEvent(string $type, string $title, ?string $body, string $severity, array $roles = ['admin']): void
    {
        try {
            Notifications::event(Notifications::systemPdo(), $type, $title, $body, 'atualizacoes', $severity, null, $roles);
        } catch (\Throwable) {
        }
    }

    public static function removeTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST) as $f) {
            $f->isDir() && !$f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
        }
        @rmdir($dir);
    }

    /** Copia uma árvore de pastas (cada ficheiro escrito à parte e trocado por rename, para nunca ficar meio escrito). */
    public static function copyTree(string $from, string $to, array $skipTop = []): void
    {
        $from = rtrim($from, '/\\');
        if (!is_dir($to) && !@mkdir($to, 0775, true) && !is_dir($to)) {
            throw new UserError("Não foi possível criar {$to}.");
        }
        $it = new \RecursiveIteratorIterator(new \RecursiveCallbackFilterIterator(
            new \RecursiveDirectoryIterator($from, \FilesystemIterator::SKIP_DOTS),
            static function (\SplFileInfo $f, string $key, \RecursiveDirectoryIterator $it) use ($from, $skipTop): bool {
                $rel = ltrim(str_replace('\\', '/', substr($f->getPathname(), strlen($from))), '/');
                return !in_array(explode('/', $rel)[0], $skipTop, true);
            }
        ), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($it as $f) {
            $rel = substr($f->getPathname(), strlen($from) + 1);
            $dest = $to . DIRECTORY_SEPARATOR . $rel;
            if ($f->isDir()) {
                if (!is_dir($dest) && !@mkdir($dest, 0775, true) && !is_dir($dest)) {
                    throw new UserError("Não foi possível criar {$dest}.");
                }
                continue;
            }
            $tmp = $dest . '.ideia-tmp';
            if (!@copy($f->getPathname(), $tmp) || !@rename($tmp, $dest)) {
                @unlink($tmp);
                throw new UserError("Não foi possível copiar {$rel}.");
            }
        }
    }
}
