<?php
declare(strict_types=1);

/**
 * Cobertura dos testes unitários por ficheiro de src/ (precisa da extensão pcov; só desenvolvimento).
 *   php -d pcov.enabled=1 -d pcov.directory=src tests/quality/coverage.php [mínimo-%]
 */
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}
if (!extension_loaded('pcov')) {
    fwrite(STDERR, "Falta a extensão pcov (ex.: apt install php-pcov).\n");
    exit(2);
}
$min = (float) ($argv[1] ?? 0);
$src = realpath(__DIR__ . '/../../src');
\pcov\start();
register_shutdown_function(static function () use ($src, $min): void {
    \pcov\stop();
    $data = \pcov\collect(\pcov\inclusive, array_values(array_filter(get_included_files(), fn($f) => str_starts_with($f, $src))));
    $rows = [];
    $tot = [0, 0];
    foreach ($data as $file => $lines) {
        if (!str_starts_with($file, $src)) {
            continue;
        }
        $exec = count(array_filter($lines, fn($v) => $v !== -1 || true));
        $hit = count(array_filter($lines, fn($v) => $v > 0));
        $all = count($lines);
        $rows[substr($file, strlen($src) + 1)] = [$hit, $all];
        $tot[0] += $hit;
        $tot[1] += $all;
    }
    uasort($rows, fn($a, $b) => ($a[0] / max(1, $a[1])) <=> ($b[0] / max(1, $b[1])));
    echo "\nCobertura por ficheiro (linhas executadas / executáveis):\n";
    foreach ($rows as $f => [$h, $a]) {
        printf("  %5.1f%%  %5d/%-5d %s\n", 100 * $h / max(1, $a), $h, $a, $f);
    }
    $pct = 100 * $tot[0] / max(1, $tot[1]);
    printf("TOTAL %.1f%% (%d de %d linhas)\n", $pct, $tot[0], $tot[1]);
    if ($pct < $min) {
        echo "Abaixo do mínimo de {$min}%\n";
        exit(1);
    }
});
$argv = [$argv[0]];
require __DIR__ . '/../run.php';
