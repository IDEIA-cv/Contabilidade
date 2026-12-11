<?php
declare(strict_types=1);

/**
 * Gera um par de chaves de assinatura das atualizações (ECDSA P-256). Corre-se UMA vez, num computador da IDEIA:
 *
 *   php tools/atualizacoes/gerar-chave.php ideia-2026 ~/Seguro/chaves-ideia
 *
 * - a chave pública vai para resources/atualizacoes/chaves/<nome>.pem (fica no repositório e em todos os pacotes);
 * - a chave privada vai para <pasta>/<nome>-privada.pem (NUNCA no repositório). O conteúdo desse ficheiro é colado
 *   no segredo IDEIA_UPDATE_SIGNING_KEY do ambiente "assinatura" do GitHub; o ficheiro fica guardado offline (pen cifrada).
 *
 * Gere duas chaves (ex.: ideia-2026 e ideia-2026-reserva): a app aceita as duas, por isso se a primeira se perder ou for
 * comprometida, a reserva assina as versões seguintes sem deixar as instalações antigas sem atualizações.
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$name = (string) ($argv[1] ?? '');
$dir = (string) ($argv[2] ?? '');
if (!preg_match('/^[a-z0-9-]+$/', $name) || $dir === '') {
    fwrite(STDERR, "Uso: php tools/atualizacoes/gerar-chave.php <nome, ex. ideia-2026> <pasta segura para a chave privada>\n");
    exit(2);
}
$root = dirname(__DIR__, 2);
$dir = rtrim($dir, '/\\');
if (str_starts_with(realpath($dir) ?: $dir, $root)) {
    fwrite(STDERR, "A chave privada não pode ficar dentro da pasta do repositório.\n");
    exit(2);
}
$pub = "$root/resources/atualizacoes/chaves/$name.pem";
$priv = "$dir/$name-privada.pem";
if (is_file($pub) || is_file($priv)) {
    fwrite(STDERR, "Já existe uma chave com esse nome. Escolha outro nome.\n");
    exit(2);
}
if (!is_dir($dir) && !mkdir($dir, 0700, true)) {
    fwrite(STDERR, "Não foi possível criar $dir.\n");
    exit(2);
}
// o PHP portátil não traz openssl.cnf: sem ele o OpenSSL não gera chaves, por isso tenta-se também com um mínimo temporário
$cnf = tempnam(sys_get_temp_dir(), 'ideia-openssl');
file_put_contents($cnf, "[req]\ndefault_bits = 2048\ndistinguished_name = dn\n[dn]\n");
foreach ([[], ['config' => $cnf]] as $cfg) {
    $key = @openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'] + $cfg);
    if ($key !== false && @openssl_pkey_export($key, $pem, null, $cfg)) {
        break;
    }
    $key = false;
}
@unlink($cnf);
if ($key === false) {
    fwrite(STDERR, "O OpenSSL do PHP não gerou a chave.\n");
    exit(3);
}
@mkdir(dirname($pub), 0775, true);
$public = openssl_pkey_get_details($key)['key'];
// cada gravação é confirmada (no macOS uma pasta protegida pode recusar a escrita sem aviso)
if (file_put_contents($priv, $pem) !== strlen($pem) || !chmod($priv, 0600)) {
    @unlink($priv);
    fwrite(STDERR, "Não foi possível gravar a chave privada em $priv.\n");
    exit(3);
}
if (file_put_contents($pub, $public) !== strlen($public) || (string) file_get_contents($pub) !== $public) {
    @unlink($pub);
    fwrite(STDERR, "Não foi possível gravar a chave pública em $pub. A privada ficou em $priv: apague-a e tente de novo.\n");
    exit(3);
}
// confirmação: assinar e verificar com o par acabado de gravar
$test = 'ideia-' . bin2hex(random_bytes(8));
if (!openssl_sign($test, $sig, (string) file_get_contents($priv), OPENSSL_ALGO_SHA256) || openssl_verify($test, $sig, (string) file_get_contents($pub), OPENSSL_ALGO_SHA256) !== 1) {
    fwrite(STDERR, "As chaves gravadas não correspondem uma à outra. Apague-as e tente de novo.\n");
    exit(3);
}
echo "Chave pública:  $pub  (faça commit deste ficheiro)\n";
echo "Chave privada:  $priv  (cole o conteúdo no segredo IDEIA_UPDATE_SIGNING_KEY e guarde-a offline; não a envie por email nem chat)\n";
