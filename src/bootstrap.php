<?php
declare(strict_types=1);

/**
 * Arranque comum: autoload PSR-4 simples (namespace Ideia\ => src/) e configuração.
 * Sem dependências externas: basta PHP 8.0+ com pdo_sqlite.
 */

define('IDEIA_ROOT', dirname(__DIR__));
define('IDEIA_VERSION', '0.14.0');

spl_autoload_register(static function (string $class): void {
    $prefix = 'Ideia\\';
    if (strncmp($class, $prefix, strlen($prefix)) !== 0) {
        return;
    }
    $file = __DIR__ . '/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($file)) {
        require $file;
    }
});

mb_internal_encoding('UTF-8');
date_default_timezone_set('Atlantic/Cape_Verde');

// Erros não apanhados (PHP) ficam numa fila local e seguem para o IdeiaBugCatcher quando houver internet.
// Os testes ligam-no à parte (tests/unit/BugCatcherTest.php) para não misturarem erros de teste com os reais.
if (!defined('IDEIA_TESTS')) {
    Ideia\BugCatcher::register();
}
