<?php
declare(strict_types=1);

// só pela linha de comandos: num servidor web (ex.: XAMPP) este ficheiro não pode ser chamado pelo browser
if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

/**
 * Gera a documentação técnica da versão atual (DL 79/2020, art. 9.º, n.os 3 e 5) em docs/tecnica/.
 * Correr antes de publicar cada versão; as cópias das versões anteriores ficam como estão.
 * Uso: php tools/doc-tecnica.php
 */

require __DIR__ . '/../src/bootstrap.php';

$file = \Ideia\TechDoc::archivePath();
@mkdir(dirname($file), 0775, true);
file_put_contents($file, \Ideia\TechDoc::markdown());
echo "Documentação técnica gravada em {$file}\n";
