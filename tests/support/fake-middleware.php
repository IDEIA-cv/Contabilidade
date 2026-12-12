<?php
// Middleware da e-Fatura de teste (tests/e2e/fatura-eletronica.mjs): php -S 127.0.0.1:8799 tests/support/fake-middleware.php
// POST /v1/dfe (ZIP no campo "file"): autoriza e guarda o XML; GET /v1/dfe/xml/{IUD}: devolve-o com um bloco de assinatura.
$dir = sys_get_temp_dir() . '/ideia-fake-mw';
@mkdir($dir, 0777, true);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
header('Content-Type: application/json');
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $path === '/v1/dfe') {
    $z = new ZipArchive();
    if (!isset($_FILES['file']) || $z->open($_FILES['file']['tmp_name']) !== true) {
        http_response_code(400);
        echo '{"succeeded":false,"messages":[{"code":"E1","description":"ZIP em falta"}]}';
        return true;
    }
    $name = basename($z->getNameIndex(0));
    file_put_contents("$dir/$name", $z->getFromIndex(0));
    $z->close();
    echo '{"succeeded":true,"messages":[]}';
    return true;
}
if (preg_match('#^/v1/dfe/xml/(CV\d{43})$#', $path, $m) && is_file("$dir/{$m[1]}.xml")) {
    header('Content-Type: application/xml');
    echo str_replace('</Dfe>', '<Signature xmlns="http://www.w3.org/2000/09/xmldsig#"><SignedInfo/><SignatureValue>QUJD</SignatureValue></Signature></Dfe>', file_get_contents("$dir/{$m[1]}.xml"));
    return true;
}
http_response_code(404);
echo '{"succeeded":false}';
return true;
