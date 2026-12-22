<?php
/**
 * Design system (docs/33-design-system.md): cores, tamanhos de letra e cantos só se escrevem como variáveis no topo do app.css,
 * os dois blocos do tema escuro são iguais, o texto tem contraste AA nos dois temas e a galeria só usa classes que existem.
 */

$css = fn(): string => (string) file_get_contents(__DIR__ . '/../../assets/css/app.css');
/** Regras sem comentários, uma por linha do ficheiro (número da linha => texto). */
$lines = function () use ($css): array {
    $s = preg_replace_callback('#/\*.*?\*/#s', fn($m) => str_repeat("\n", substr_count($m[0], "\n")), $css());
    $out = [];
    foreach (explode("\n", (string) $s) as $i => $l) $out[$i + 1] = trim($l);
    return $out;
};
/** Todas as variáveis declaradas nos blocos que começam por $selector. */
$vars = function (string $selector) use ($css): array {
    $s = (string) preg_replace('#/\*.*?\*/#s', '', $css());
    preg_match_all('/(?:^|\s)' . preg_quote($selector, '/') . '\s*\{([^}]*)\}/', $s, $blocks);
    $out = [];
    foreach ($blocks[1] as $b) {
        preg_match_all('/--([a-z0-9-]+):\s*([^;]+);/', $b, $m, PREG_SET_ORDER);
        foreach ($m as $x) $out[$x[1]] = trim($x[2]);
    }
    return $out;
};
$lum = function (string $hex): float {
    $h = ltrim($hex, '#');
    if (strlen($h) === 3) $h = $h[0] . $h[0] . $h[1] . $h[1] . $h[2] . $h[2];
    $c = array_map(function ($x) {
        $v = hexdec($x) / 255;
        return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
    }, str_split($h, 2));
    return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
};

return [
    'Design system: sem cores, tamanhos de letra ou cantos soltos no app.css' => function () use ($lines) {
        // exceções: impressão (preto no branco), listas nativas do menu escuro e avatar (cor calculada pelo nome)
        $allowColor = ['.company-switch option', '.theme-pick select option', 'body { background: #fff; color: #000;', '.help-steps li::before { background: none;', 'background: hsl(var(--avatar-h)'];
        $allowSize = ['.ctx-nav a {', '.help-glossary h2 {'];
        $bad = [];
        foreach ($lines() as $n => $l) {
            $decl = (string) preg_replace('/--[a-z0-9-]+:[^;]+;?/', '', $l);
            $has = fn(array $list) => (bool) array_filter($list, fn($a) => str_contains($l, $a));
            if (preg_match('/:[^;{]*(#[0-9a-fA-F]{3,8}\b|\b(rgb|hsl)a?\()/', (string) preg_replace('/^[^{]*\{|:is\([^)]*\)/', '', $decl)) && !$has($allowColor)) $bad[] = "linha $n (cor): $l";
            if (preg_match('/font-size:\s*[\d.]/', $decl) && !$has($allowSize)) $bad[] = "linha $n (letra): $l";
            if (preg_match('/border-radius:\s*[\d.]+px/', $decl)) $bad[] = "linha $n (canto): $l";
        }
        same([], $bad);
    },
    'Design system: variáveis usadas existem e os dois blocos do tema escuro são iguais' => function () use ($css, $vars) {
        $root = $vars(':root');
        $src = $css();
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__ . '/../../assets/js', FilesystemIterator::SKIP_DOTS)) as $f) $src .= file_get_contents((string) $f);
        $src .= file_get_contents(__DIR__ . '/../../docs/design-system/index.html');
        preg_match_all('/var\(--([a-z0-9-]*[a-z0-9])\s*[,)]/', $src, $m);
        same([], array_values(array_diff(array_unique($m[1]), array_keys($root), ['avatar-h'])));
        $auto = $vars(':root:not([data-theme="light"])');
        check(count($auto) > 20, 'tema escuro automático lido');
        same($auto, $vars(':root[data-theme="dark"]'));
        same([], array_values(array_diff(array_keys($auto), array_keys($root))));
    },
    'Design system: texto com contraste AA (4,5:1) nos dois temas' => function () use ($vars, $lum) {
        $light = $vars(':root');
        $themes = ['claro' => $light, 'escuro' => array_merge($light, $vars(':root[data-theme="dark"]'))];
        $pairs = [['text', 'bg'], ['text', 'surface'], ['text', 'surface-2'], ['text', 'primary-soft'], ['text', 'warn-soft'], ['muted', 'bg'], ['muted', 'surface'], ['muted', 'surface-2'], ['muted', 'primary-soft'],
            ['primary', 'bg'], ['primary', 'surface'], ['primary', 'surface-2'], ['primary', 'primary-soft'], ['primary-ink', 'primary'], ['good', 'surface'], ['good', 'good-soft'], ['warn', 'surface'], ['warn', 'warn-soft'],
            ['bad', 'surface'], ['bad', 'bad-soft'], ['on-status', 'good'], ['on-status', 'bad'], ['sidebar-ink', 'sidebar'], ['sidebar-muted', 'sidebar'], ['sidebar-strong', 'sidebar']];
        $low = [];
        foreach ($themes as $name => $t) {
            foreach ($pairs as [$a, $b]) {
                $x = [$lum($t[$a]), $lum($t[$b])];
                $r = (max($x) + 0.05) / (min($x) + 0.05);
                if ($r < 4.5) $low[] = sprintf('%s: --%s em --%s = %.2f', $name, $a, $b, $r);
            }
        }
        same([], $low);
    },
    'Design system: a galeria só usa classes do app.css' => function () use ($css) {
        $html = (string) file_get_contents(__DIR__ . '/../../docs/design-system/index.html');
        preg_match_all('/<article class="ds" id="([A-Za-z]+)"/', $html, $ids);
        check(count($ids[1]) >= 30, 'componentes na galeria');
        same(count($ids[1]), count(array_unique($ids[1])));
        preg_match_all('/class="([^"]+)"/', substr($html, (int) strpos($html, '<article')), $m);
        $used = array_unique(preg_split('/\s+/', implode(' ', $m[1])) ?: []);
        $missing = array_filter($used, fn($c) => !str_starts_with($c, 'ds') && $c !== 'demo' && !preg_match('/\.' . preg_quote($c, '/') . '(?![\w-])/', $css()));
        same([], array_values($missing));
    },
];
