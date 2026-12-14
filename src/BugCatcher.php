<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Envio de erros para o IdeiaBugCatcher (https://bug.ideia.cv), API de ingestão nativa (POST /api/v1/events).
 *
 * Funciona sem internet: cada erro fica primeiro numa fila local (pasta de dados, "erros/fila.jsonl") e só é enviado
 * quando houver ligação (ação "bugs.flush", chamada em segundo plano pelo browser). O utilizador pode desligar o envio
 * em "Empresa e cópias"; nesse caso nada é guardado nem enviado.
 *
 * Nunca envia dados contabilísticos: só a classe do erro, a mensagem (com números, textos entre aspas, e-mails e
 * caminhos pessoais ocultados), o stack trace (ficheiros da aplicação, sem argumentos), a ação da API e versões.
 * Não vai o nome nem o NIF da empresa, nem o corpo dos pedidos, nem o utilizador (só um identificador aleatório da
 * instalação, para contar quantos computadores têm o mesmo erro).
 *
 * Reportar nunca lança exceções nem atrasa a aplicação.
 */
final class BugCatcher
{
    public const DEFAULT_ENDPOINT = 'https://bug.ideia.cv';
    /** Chave de ingestão do projeto IDEIA Contabilidade. Pública por decisão do Bruno (2026-11-29): só permite enviar
     *  erros para este projeto, não dá acesso a ler nada. Se for abusada, cria-se outra no painel e muda-se aqui. */
    public const DEFAULT_KEY = 'ccd3f18720e2575b6950fec43da8af7b';
    public const MAX_QUEUE = 200;      // eventos guardados no máximo (os mais antigos saem)
    public const BATCH = 50;           // limite da API por pedido
    public const MAX_PER_REQUEST = 10; // eventos novos por pedido PHP (evita inundar a fila num ciclo)
    public const TIMEOUT = 3;          // segundos

    private static bool $registered = false;
    private static int $count = 0;
    /** @var array<string,bool> impressões digitais já guardadas neste pedido */
    private static array $seen = [];
    private static ?string $context = null;
    private static ?string $reserve = null;
    /** @var callable|null transporte HTTP (substituído nos testes): fn(string $url, string $json, array $headers): array{int,string} */
    private static $transport = null;

    // ------------------------------------------------------------------ configuração

    /**
     * Chave do projeto: variável de ambiente, config.php, ficheiro bugcatcher.json ou, por omissão, a chave pública
     * do projeto (DEFAULT_KEY). Em config.php, 'bugcatcher_key' => '' tira a chave (os erros ficam só no computador).
     */
    public static function key(): string
    {
        $env = getenv('IDEIABUGCATCHER_API_KEY');
        if (is_string($env) && $env !== '') {
            return trim($env);
        }
        $cfg = Config::get('bugcatcher_key');
        if ($cfg !== null) {
            return trim((string) $cfg);
        }
        return trim((string) (self::packageConfig()['key'] ?? self::DEFAULT_KEY));
    }

    public static function endpoint(): string
    {
        $env = getenv('IDEIABUGCATCHER_ENDPOINT');
        $url = is_string($env) && $env !== '' ? $env : (string) Config::get('bugcatcher_endpoint', self::packageConfig()['endpoint'] ?? self::DEFAULT_ENDPOINT);
        return rtrim($url, '/');
    }

    public static function stage(): string
    {
        $env = getenv('IDEIABUGCATCHER_RELEASE_STAGE');
        if (is_string($env) && $env !== '') {
            return $env;
        }
        // uma cópia do repositório (com .git) é desenvolvimento: não gera e-mails de "production" à equipa
        return (string) Config::get('bugcatcher_stage', self::packageConfig()['stage'] ?? (is_dir(IDEIA_ROOT . '/.git') ? 'development' : 'production'));
    }

    /** Ficheiro opcional na raiz da aplicação, fora do git (ver .gitignore e o workflow do pacote portátil). */
    private static function packageConfig(): array
    {
        static $cfg = null;
        if ($cfg === null) {
            $file = IDEIA_ROOT . '/bugcatcher.json';
            $cfg = is_file($file) ? (json_decode((string) @file_get_contents($file), true) ?: []) : [];
        }
        return $cfg;
    }

    private static function dir(): string
    {
        return Companies::dataDir() . '/erros';
    }

    private static function settingsFile(): string
    {
        return self::dir() . '/definicoes.json';
    }

    private static function queueFile(): string
    {
        return self::dir() . '/fila.jsonl';
    }

    private static function settings(): array
    {
        $f = self::settingsFile();
        $s = is_file($f) ? (json_decode((string) @file_get_contents($f), true) ?: []) : [];
        return $s + ['enabled' => true, 'installation' => null, 'last_sent' => null, 'last_error' => null];
    }

    private static function saveSettings(array $s): void
    {
        self::ensureDir();
        @file_put_contents(self::settingsFile(), json_encode($s, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), LOCK_EX);
    }

    private static function ensureDir(): void
    {
        $d = self::dir();
        if (!is_dir($d)) {
            @mkdir($d, 0775, true);
            @file_put_contents($d . '/.htaccess', "Require all denied\nDeny from all\n");
        }
    }

    /** Ligado pelo utilizador e não desligado em config.php (bugcatcher_enabled => false desliga sempre). */
    public static function enabled(): bool
    {
        return Config::get('bugcatcher_enabled', true) !== false && (bool) self::settings()['enabled'];
    }

    public static function setEnabled(bool $on): array
    {
        $s = self::settings();
        $s['enabled'] = $on;
        self::saveSettings($s);
        if (!$on) {
            @unlink(self::queueFile()); // desligar também apaga o que ainda não saiu
        }
        return self::status();
    }

    /** Identificador aleatório desta instalação (não identifica a pessoa nem a empresa). */
    private static function installationId(): string
    {
        $s = self::settings();
        if (empty($s['installation'])) {
            $s['installation'] = bin2hex(random_bytes(16));
            self::saveSettings($s);
        }
        return (string) $s['installation'];
    }

    /** Estado para o ecrã de definições (inclui os erros por enviar, para o utilizador ver exatamente o que sai). */
    public static function status(): array
    {
        $s = self::settings();
        $queue = self::readQueue();
        return [
            'enabled' => self::enabled(),
            'forced_off' => Config::get('bugcatcher_enabled', true) === false,
            'configured' => self::key() !== '',
            'endpoint' => self::endpoint(),
            'pending' => count($queue),
            'last_sent' => $s['last_sent'],
            'last_error' => $s['last_error'],
            'recent' => array_map(static fn($e) => [
                'class' => $e['exception']['class'] ?? '',
                'message' => $e['exception']['message'] ?? '',
                'context' => $e['context'] ?? '',
                'severity' => $e['severity'] ?? 'error',
                'occurred_at' => $e['occurred_at'] ?? '',
                'origin' => $e['metadata']['ideia']['origem'] ?? 'php',
            ], array_slice(array_reverse($queue), 0, 10)),
        ];
    }

    // ------------------------------------------------------------------ captura (PHP)

    /** Instala os handlers globais: avisos, exceções não apanhadas e erros fatais. */
    public static function register(): void
    {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        set_error_handler(static function (int $no, string $msg, string $file = '', int $line = 0): bool {
            if (!(error_reporting() & $no)) {
                return false; // suprimido com @
            }
            $class = match ($no) {
                E_WARNING, E_USER_WARNING, E_CORE_WARNING, E_COMPILE_WARNING => 'PHP Warning',
                E_NOTICE, E_USER_NOTICE => 'PHP Notice',
                E_DEPRECATED, E_USER_DEPRECATED => 'PHP Deprecated',
                E_USER_ERROR, E_RECOVERABLE_ERROR => 'PHP Error',
                default => 'PHP Error ' . $no,
            };
            if ($no !== E_DEPRECATED && $no !== E_USER_DEPRECATED) {
                $trace = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
                array_shift($trace);
                self::record($class, $msg, $file, $line, $trace, in_array($no, [E_USER_ERROR, E_RECOVERABLE_ERROR], true) ? 'error' : 'warning', false, 'unhandledError');
            }
            return false; // segue o tratamento normal do PHP (log)
        });
        set_exception_handler(static function (\Throwable $e): void {
            self::notify($e, 'error', false);
            error_log('[IDEIA] ' . $e);
            if (PHP_SAPI !== 'cli' && !headers_sent()) {
                http_response_code(500);
                header('Content-Type: text/plain; charset=utf-8');
                echo 'Ocorreu um erro inesperado. O erro foi registado; recarregue a página.';
            } elseif (PHP_SAPI === 'cli') {
                fwrite(STDERR, (string) $e . PHP_EOL);
            }
        });
        // memória guardada para o registo de um erro fatal por falta de memória (libertada no fim do processo)
        self::$reserve = str_repeat(' ', 65536);
        register_shutdown_function(static function (): void {
            if (self::$reserve !== null) {
                self::$reserve = null;
            }
            $err = error_get_last();
            if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                if (str_starts_with((string) $err['message'], 'Allowed memory size')) {
                    // sem folga o próprio registo falharia (sobretudo no PHP 8.0): dá-lhe uns MB acima do que já está usado
                    @ini_set('memory_limit', (string) (memory_get_usage() + 16 * 1024 * 1024));
                }
                self::record('PHP Fatal error', (string) $err['message'], (string) $err['file'], (int) $err['line'], [], 'error', false, 'unhandledError');
            }
        });
    }

    /** Contexto do pedido (ex.: "POST sales.save"), mostrado no IdeiaBugCatcher. */
    public static function setContext(?string $context): void
    {
        self::$context = $context;
    }

    /**
     * Regista uma exceção. Erros de validação para o utilizador (UserError) não são erros da aplicação e são ignorados.
     * $handled = true quando foi apanhada num catch e a aplicação continuou (chega como "warning" por omissão).
     */
    public static function notify(\Throwable $e, string $severity = 'warning', bool $handled = true, array $meta = []): void
    {
        if ($e instanceof UserError) {
            return;
        }
        try {
            $frames = array_merge([['file' => $e->getFile(), 'line' => $e->getLine()]], $e->getTrace());
            $previous = [];
            $p = $e->getPrevious();
            for ($i = 0; $p && $i < 5; $i++, $p = $p->getPrevious()) {
                $previous[] = ['class' => get_class($p), 'message' => self::scrub($p->getMessage()), 'stacktrace' => self::frames(array_merge([['file' => $p->getFile(), 'line' => $p->getLine()]], $p->getTrace()))];
            }
            self::record(get_class($e), $e->getMessage(), null, 0, $frames, $severity, $handled, $handled ? 'handledException' : 'unhandledException', $meta, $previous);
        } catch (\Throwable) {
            // reportar nunca pode partir a aplicação
        }
    }

    /** Erro do browser (window.onerror / unhandledrejection), recebido por "bugs.report". */
    public static function notifyBrowser(array $in): void
    {
        $class = mb_substr(preg_replace('/[^\w .:$\\\\-]/u', '', (string) ($in['class'] ?? 'Error')) ?: 'Error', 0, 100);
        $message = mb_substr((string) ($in['message'] ?? ''), 0, 2000);
        $frames = [];
        foreach (array_slice(is_array($in['stack'] ?? null) ? $in['stack'] : [], 0, 30) as $f) {
            if (!is_array($f)) {
                continue;
            }
            $file = self::browserPath((string) ($f['file'] ?? ''));
            $frames[] = ['file' => $file, 'line' => (int) ($f['line'] ?? 0), 'columnNumber' => (int) ($f['column'] ?? 0),
                'method' => mb_substr((string) ($f['method'] ?? ''), 0, 200), 'in_project' => str_starts_with($file, 'assets/')];
        }
        $meta = ['browser' => array_filter([
            'agente' => mb_substr((string) ($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 300),
            'ecra' => mb_substr((string) ($in['route'] ?? ''), 0, 200),
        ])];
        self::record($class, $message, null, 0, [], 'error', false, 'unhandledException', $meta + ['ideia' => ['origem' => 'browser']], [], $frames, 'JS ' . self::scrub((string) ($in['route'] ?? '')));
    }

    private static function record(string $class, string $message, ?string $file, int $line, array $trace, string $severity, bool $handled, string $reason,
                                   array $meta = [], array $previous = [], ?array $readyFrames = null, ?string $context = null): void
    {
        try {
            if (!self::enabled() || self::$count >= self::MAX_PER_REQUEST) {
                return;
            }
            if ($file !== null) {
                array_unshift($trace, ['file' => $file, 'line' => $line]);
            }
            $frames = $readyFrames ?? self::frames($trace);
            $message = self::scrub($message);
            $fp = md5($class . '|' . $message . '|' . json_encode(array_slice($frames, 0, 3)));
            if (isset(self::$seen[$fp])) {
                return;
            }
            self::$seen[$fp] = true;
            self::$count++;
            $event = [
                'exception' => array_filter(['class' => $class, 'message' => $message, 'stacktrace' => $frames, 'previous' => $previous ?: null]),
                'severity' => in_array($severity, ['error', 'warning', 'info'], true) ? $severity : 'error',
                'handled' => $handled,
                'severity_reason' => $reason,
                'release_stage' => self::stage(),
                'app_version' => IDEIA_VERSION,
                'context' => $context ?? self::$context ?? (PHP_SAPI === 'cli' ? 'cli' : null),
                'occurred_at' => date('c'),
                'user' => ['id' => self::installationId()],
                'metadata' => array_replace_recursive(['ideia' => [
                    'origem' => 'php',
                    'sistema' => PHP_OS_FAMILY,
                    'servidor' => PHP_SAPI,
                    'portatil' => getenv('IDEIA_DATA_DIR') ? 'sim' : 'não',
                ]], $meta),
                'runtime' => ['versions' => ['php' => PHP_VERSION, 'ideia' => IDEIA_VERSION]],
            ];
            $event = array_filter($event, static fn($v) => $v !== null);
            self::append($event);
        } catch (\Throwable) {
            // nada: o erro original segue o seu caminho
        }
    }

    // ------------------------------------------------------------------ limpeza de dados

    /** Stack trace sem argumentos, com caminhos relativos à aplicação e 3 linhas de código nos ficheiros da aplicação. */
    private static function frames(array $trace): array
    {
        $out = [];
        $root = self::norm(IDEIA_ROOT) . '/';
        foreach (array_slice($trace, 0, 40) as $t) {
            $abs = isset($t['file']) ? self::norm((string) $t['file']) : '';
            $inProject = $abs !== '' && str_starts_with($abs, $root);
            $method = isset($t['function']) ? (isset($t['class']) ? $t['class'] . ($t['type'] ?? '::') . $t['function'] : $t['function']) : null;
            $frame = ['file' => $inProject ? substr($abs, strlen($root)) : self::scrubPath($abs), 'line' => (int) ($t['line'] ?? 0), 'in_project' => $inProject];
            if ($method !== null) {
                $frame['method'] = $method;
            }
            if ($inProject && $frame['line'] > 0 && count($out) < 10 && is_file($abs)) {
                $lines = @file($abs, FILE_IGNORE_NEW_LINES) ?: [];
                $code = [];
                for ($n = max(1, $frame['line'] - 1); $n <= min(count($lines), $frame['line'] + 1); $n++) {
                    $code[(string) $n] = mb_substr($lines[$n - 1], 0, 300);
                }
                $frame['code'] = $code;
            }
            $out[] = $frame;
        }
        return $out;
    }

    private static function norm(string $p): string
    {
        return rtrim(str_replace('\\', '/', $p), '/');
    }

    /** Caminhos fora da aplicação: oculta a pasta de dados e a pasta pessoal (podem ter o nome da pessoa ou da empresa). */
    private static function scrubPath(string $p): string
    {
        if ($p === '') {
            return '';
        }
        $data = self::norm(Companies::dataDir());
        $p = str_replace([$data, self::norm(IDEIA_ROOT)], ['{dados}', '{app}'], $p);
        return (string) preg_replace('#(/Users/|/home/|[A-Za-z]:/Users/|[A-Za-z]:/Documents and Settings/)[^/]+#i', '$1{utilizador}', $p);
    }

    /** Endereço de um script do browser → caminho relativo (assets/js/...). */
    private static function browserPath(string $url): string
    {
        $path = (string) (parse_url($url, PHP_URL_PATH) ?? '');
        $i = strpos($path, '/assets/');
        return $i !== false ? substr($path, $i + 1) : ($path === '' ? '' : basename($path));
    }

    /**
     * Oculta da mensagem o que pode ser dado da empresa: textos entre aspas, e-mails, números com 4+ algarismos
     * (montantes, NIF, IBAN, datas), nomes de ficheiros .ideia e caminhos pessoais.
     */
    public static function scrub(string $msg): string
    {
        $msg = str_replace('\\', '/', $msg);
        $data = self::norm(Companies::dataDir());
        if ($data !== '') {
            $msg = str_replace($data, '{dados}', $msg);
        }
        $msg = str_replace(self::norm(IDEIA_ROOT), '{app}', $msg);
        $msg = (string) preg_replace('#(/Users/|/home/|[A-Za-z]:/Users/)[^/\s]+#i', '$1{utilizador}', $msg);
        $msg = (string) preg_replace('/[\w.+-]+@[\w-]+(\.[\w-]+)+/u', '[email]', $msg);
        $msg = (string) preg_replace('/[^\s\/\'"]+\.ideia\b/u', '[empresa].ideia', $msg);
        $msg = (string) preg_replace("/'[^'\n]*'/u", "'…'", $msg);
        $msg = (string) preg_replace('/"[^"\n]*"/u', '"…"', $msg);
        $msg = (string) preg_replace('/(?<![\w.])\d[\d .,]{3,}\d(?![\w])/u', '[n]', $msg);
        $msg = (string) preg_replace('/\b\d{4,}\b/u', '[n]', $msg);
        return mb_substr($msg, 0, 2000);
    }

    // ------------------------------------------------------------------ fila local e envio

    private static function readQueue(): array
    {
        $f = self::queueFile();
        if (!is_file($f)) {
            return [];
        }
        $out = [];
        foreach (@file($f, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $l) {
            $e = json_decode($l, true);
            if (is_array($e)) {
                $out[] = $e;
            }
        }
        return $out;
    }

    private static function writeQueue(array $events): void
    {
        $f = self::queueFile();
        if (!$events) {
            @unlink($f);
            return;
        }
        self::ensureDir();
        @file_put_contents($f, implode("\n", array_map(static fn($e) => json_encode($e, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR), $events)) . "\n", LOCK_EX);
    }

    private static function append(array $event): void
    {
        self::ensureDir();
        $line = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
        if ($line === false) {
            return;
        }
        $f = self::queueFile();
        @file_put_contents($f, $line . "\n", FILE_APPEND | LOCK_EX);
        if (@filesize($f) > 512 * 1024 || count(@file($f) ?: []) > self::MAX_QUEUE) {
            self::writeQueue(array_slice(self::readQueue(), -self::MAX_QUEUE));
        }
    }

    /** Limpa o estado do pedido atual (testes). */
    public static function reset(): void
    {
        self::$count = 0;
        self::$seen = [];
        self::$context = null;
    }

    /** Substitui o transporte HTTP (testes). */
    public static function useTransport(?callable $fn): void
    {
        self::$transport = $fn;
    }

    /**
     * Envia a fila, em lotes de 50. Sem internet ou sem chave fica tudo guardado para a próxima vez.
     * Devolve um resumo para o ecrã de definições.
     */
    public static function flush(): array
    {
        if (!self::enabled()) {
            return ['sent' => 0, 'pending' => 0, 'message' => 'O envio de erros está desligado.'];
        }
        $key = self::key();
        $queue = self::readQueue();
        if ($key === '') {
            return ['sent' => 0, 'pending' => count($queue), 'message' => 'Esta versão não tem chave do IdeiaBugCatcher: os erros ficam guardados neste computador.'];
        }
        if (!$queue) {
            return ['sent' => 0, 'pending' => 0, 'message' => 'Não há erros por enviar.'];
        }
        $lock = @fopen(self::dir() . '/.envio.lock', 'c');
        if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) {
            return ['sent' => 0, 'pending' => count($queue), 'message' => 'Já há um envio em curso.'];
        }
        $sent = 0;
        $message = '';
        $s = self::settings();
        try {
            while ($queue) {
                $batch = array_slice($queue, 0, self::BATCH);
                $json = json_encode(['events' => $batch], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR);
                [$code, $body] = self::post(self::endpoint() . '/api/v1/events', (string) $json, $key);
                if ($code === 202 || $code === 200 || $code === 400 || $code === 413) {
                    // 400/413: o lote não é aceite e nunca será; descarta-o para não bloquear a fila
                    $queue = array_slice($queue, count($batch));
                    self::writeQueue($queue);
                    if ($code < 300) {
                        $sent += count($batch);
                    }
                    continue;
                }
                $message = match (true) {
                    $code === 0 => 'Sem ligação à internet: os erros ficam guardados e serão enviados mais tarde.',
                    $code === 401 => 'O IdeiaBugCatcher recusou a chave (HTTP 401).',
                    $code === 429 => 'Demasiados envios; tenta de novo mais tarde.',
                    default => 'O IdeiaBugCatcher respondeu HTTP ' . $code . '.',
                };
                break;
            }
            if ($sent > 0) {
                $s['last_sent'] = date('Y-m-d H:i');
            }
            $s['last_error'] = $message !== '' ? $message : null;
            self::saveSettings($s);
        } finally {
            if ($lock) {
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }
        return ['sent' => $sent, 'pending' => count($queue), 'message' => $message ?: ($sent ? "Enviado(s) {$sent} erro(s)." : 'Não há erros por enviar.')];
    }

    /** Erro de teste (botão nas definições), enviado logo. */
    public static function test(): array
    {
        if (!self::enabled()) {
            throw new UserError('Ligue primeiro o envio de erros.');
        }
        self::record('IdeiaTeste', 'Erro de teste enviado a partir das definições do IDEIA Contabilidade.', null, 0, [], 'info', true, 'handledException', [], [], [], 'teste');
        return self::flush();
    }

    /**
     * Problema descrito pelo utilizador na área de Ajuda (v0.28). Vai para a mesma fila dos erros, com as mesmas regras:
     * números com 4+ algarismos, e-mails, textos entre aspas e caminhos são ocultados antes de guardar. Tenta enviar logo;
     * sem internet fica na fila e segue com o próximo envio.
     */
    public static function feedback(string $text, string $route = ''): array
    {
        if (!self::enabled()) {
            throw new UserError('O envio de erros está desligado nesta instalação. O administrador pode ligá-lo em Empresa e cópias → Envio de erros.');
        }
        $text = trim(preg_replace('/[ \t]+/u', ' ', $text) ?? '');
        if (mb_strlen($text) < 10) {
            throw new UserError('Descreva o problema numa frase, pelo menos.');
        }
        self::record('ComunicadoPeloUtilizador', $text, null, 0, [], 'info', true, 'userFeedback',
            ['ideia' => ['origem' => 'ajuda']], [], [], 'Ajuda ' . self::scrub(mb_substr($route, 0, 200)));
        return self::flush();
    }

    /** @return array{int,string} código HTTP (0 = sem ligação) e corpo */
    private static function post(string $url, string $json, string $key): array
    {
        $headers = ['Content-Type: application/json', 'Accept: application/json', 'X-IdeiaBug-Key: ' . $key];
        try {
            if (self::$transport) {
                return (self::$transport)($url, $json, $headers);
            }
            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                curl_setopt_array($ch, [
                    CURLOPT_POST => true, CURLOPT_POSTFIELDS => $json, CURLOPT_HTTPHEADER => $headers,
                    CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => self::TIMEOUT, CURLOPT_TIMEOUT => self::TIMEOUT + 2,
                ]);
                $body = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
                curl_close($ch);
                return [$body === false ? 0 : $code, (string) $body];
            }
            $ctx = stream_context_create(['http' => ['method' => 'POST', 'header' => implode("\r\n", $headers), 'content' => $json, 'timeout' => self::TIMEOUT, 'ignore_errors' => true]]);
            $body = @file_get_contents($url, false, $ctx);
            $code = isset($http_response_header[0]) && preg_match('/\s(\d{3})\s?/', $http_response_header[0], $m) ? (int) $m[1] : 0;
            return [$body === false && $code === 0 ? 0 : $code, (string) $body];
        } catch (\Throwable) {
            return [0, ''];
        }
    }
}
