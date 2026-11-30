<?php
// Vários utilizadores a gravar ao mesmo tempo no mesmo ficheiro (processos PHP separados, como pedidos em paralelo).

return [
    'vários processos a emitir faturas ao mesmo tempo: nenhuma falha e numeração sem saltos nem repetições' => function () {
        $db = demoCompany();
        $file = $db->path;
        unset($db);
        $script = __DIR__ . '/../support/concurrent-writer.php';
        // o mesmo php.ini e pasta de extensões do processo de testes (no Windows o PHP portátil não as encontra sozinho)
        $php = [PHP_BINARY];
        if ($ini = php_ini_loaded_file()) {
            array_push($php, '-c', $ini);
        }
        if (ini_get('extension_dir')) {
            array_push($php, '-d', 'extension_dir=' . ini_get('extension_dir'));
        }
        $procs = [];
        foreach (['A', 'B', 'C', 'D'] as $tag) {
            $procs[$tag] = proc_open([...$php, $script, $file, '25', $tag], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes[$tag]);
        }
        $total = 0;
        foreach ($procs as $tag => $p) {
            $out = stream_get_contents($pipes[$tag][1]);
            $err = stream_get_contents($pipes[$tag][2]);
            proc_close($p);
            $r = json_decode($out, true);
            check(is_array($r), "processo $tag: $out $err");
            same([], $r['errors'], "processo $tag sem erros");
            $total += $r['ok'];
        }
        same(100, $total);
        $db = new Ideia\Db($file);
        same(100, (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE type = 'FT' AND status = 'emitido'"));
        same(0, (int) $db->value('SELECT COUNT(*) FROM (SELECT doc_no FROM sales_docs WHERE doc_no IS NOT NULL GROUP BY doc_no HAVING COUNT(*) > 1)'));
        same(100, (int) $db->value("SELECT MAX(number) FROM sales_docs WHERE type = 'FT'"), 'numeração seguida de 1 a 100');
        same(true, \Ideia\Sales::verifyChain($db)['ok'] ?? null, 'cadeia de integridade válida');
    },
];
