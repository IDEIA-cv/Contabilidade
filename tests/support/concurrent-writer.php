<?php
// Processo de apoio ao ConcurrencyTest: emite N faturas no ficheiro indicado e escreve "ok erros".
// Uso: php concurrent-writer.php <ficheiro .ideia> <n> <etiqueta>
declare(strict_types=1);
require __DIR__ . '/../../src/bootstrap.php';

[, $file, $n, $tag] = $argv;
$db = new Ideia\Db($file);
$cli = (int) $db->value("SELECT id FROM third_parties WHERE nif IS NOT NULL AND kind <> 'F' ORDER BY id LIMIT 1");
$ok = 0;
$errors = [];
for ($i = 0; $i < (int) $n; $i++) {
    try {
        Ideia\Sales::save($db, ['type' => 'FT', 'date' => '2025-06-30', 'third_party' => $cli, 'issue' => true, 'lines' => [['description' => "$tag $i", 'price' => '100']]]);
        $ok++;
    } catch (Throwable $e) {
        $errors[] = $e->getMessage();
    }
}
echo json_encode(['ok' => $ok, 'errors' => array_values(array_unique($errors))]);
