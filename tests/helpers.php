<?php
use Ideia\Companies;
use Ideia\Ledger;
use Ideia\Db;
use Ideia\Closing;
use Ideia\Company;
use Ideia\FiscalParams;

/** Cria uma empresa de teste com alguns lançamentos típicos. */
function demoCompany(string $name = 'Teste Lda'): Db
{
    $c = Companies::create(['name' => $name . ' ' . uniqid(), 'nif' => '200000001', 'year' => 2025]);
    $db = Companies::open($c['id']);
    $cli = Ledger::saveThirdParty($db, ['name' => 'Cliente Praia', 'nif' => '123456789', 'kind' => 'C']);
    // capital inicial
    Ledger::saveEntry($db, ['date' => '2025-01-02', 'journal' => 'BCO', 'description' => 'Realização de capital', 'validate' => true, 'lines' => [
        ['account' => '121', 'debit' => '1.000.000,00'],
        ['account' => '51', 'credit' => '1.000.000,00'],
    ]]);
    // venda com IVA 15%
    Ledger::saveEntry($db, ['date' => '2025-02-10', 'journal' => 'VEN', 'description' => 'Fatura FTE 1', 'document' => 'FTE 2025/1', 'validate' => true, 'lines' => [
        ['account' => '211', 'debit' => '115000', 'third_party' => $cli['id']],
        ['account' => '721', 'credit' => '100000'],
        ['account' => '2433', 'credit' => '15000', 'vat_code' => 'NOR', 'vat_base' => '100000'],
    ]]);
    // compra de serviços com IVA
    Ledger::saveEntry($db, ['date' => '2025-02-15', 'journal' => 'COM', 'description' => 'Fatura fornecedor energia', 'validate' => true, 'lines' => [
        ['account' => '624', 'debit' => '20000'],
        ['account' => '2432', 'debit' => '3000', 'vat_code' => 'DED', 'vat_base' => '20000'],
        ['account' => '221', 'credit' => '23000'],
    ]]);
    // recebimento
    Ledger::saveEntry($db, ['date' => '2025-03-01', 'journal' => 'BCO', 'description' => 'Recebimento cliente', 'validate' => true, 'lines' => [
        ['account' => '121', 'debit' => '115000'],
        ['account' => '211', 'credit' => '115000', 'third_party' => $cli['id']],
    ]]);
    return $db;
}

/** Empresa de teste com um cliente, um produto (IVA 15%) e um serviço isento. */
function salesSetup(): array
{
    $db = demoCompany();
    $cli = (int) $db->value("SELECT id FROM third_parties WHERE name = 'Cliente Praia'");
    $prod = \Ideia\Sales::saveItem($db, ['name' => 'Cimento 50 kg', 'kind' => 'P', 'price' => '850,00', 'vat_code' => 'NOR']);
    $serv = \Ideia\Sales::saveItem($db, ['name' => 'Transporte', 'kind' => 'S', 'price' => '2 000,00', 'vat_code' => 'ISE', 'exemption' => '3']);
    return [$db, $cli, $prod, $serv];
}

/** Empresa com dados de emitente completos e e-Fatura ativa (repositório de teste). */
function efaturaSetup(): array
{
    [$db, $cli, $prod, $serv] = salesSetup();
    $db->setMeta('company_address', 'Avenida Cidade de Lisboa');
    $db->setMeta('company_city', 'Praia');
    $db->setMeta('company_email', 'geral@teste.cv');
    $db->setMeta('company_phone', '+238 260 00 00');
    $db->run("UPDATE third_parties SET address = 'Achada Santo António', city = 'Praia', email = 'compras@cliente.cv' WHERE id = ?", [$cli]);
    \Ideia\Efatura::saveSettings($db, ['enabled' => '1', 'since' => '2025-01-01', 'repo' => '3', 'led' => '7', 'software_code' => 'IDEIA01', 'mw_url' => 'https://localhost:3443', 'mw_key' => str_repeat('a', 64)]);
    return [$db, $cli, $prod, $serv];
}

function assertValid(\Ideia\Db $db, int $id, string $label): string
{
    $xml = \Ideia\Efatura::buildXml($db, $id);
    $errors = \Ideia\Efatura::validate($xml);
    check(!$errors, "$label não cumpre o XSD: " . implode(' | ', $errors));
    return $xml;
}

/** PHP para processos filhos: o mesmo php.ini e pasta de extensões (no Windows o PHP portátil não as encontra sozinho). */
function childPhp(): array
{
    $php = [PHP_BINARY];
    if ($ini = php_ini_loaded_file()) {
        array_push($php, '-c', $ini);
    }
    if (ini_get('extension_dir')) {
        array_push($php, '-d', 'extension_dir=' . ini_get('extension_dir'));
    }
    return $php;
}

/**
 * Par de chaves EC P-256 de teste em PEM: [privada, pública]. O PHP portátil (static-php-cli) não traz openssl.cnf e
 * sem ele openssl_pkey_new/openssl_pkey_export falham; nesse caso usa-se o mínimo em tests/fixtures/openssl.cnf.
 */
function testEcKeyPair(): array
{
    $opts = ['private_key_type' => OPENSSL_KEYTYPE_EC, 'curve_name' => 'prime256v1'];
    foreach ([[], ['config' => __DIR__ . '/fixtures/openssl.cnf']] as $cfg) {
        $k = @openssl_pkey_new($opts + $cfg);
        if ($k && @openssl_pkey_export($k, $priv, null, $cfg)) {
            return [$priv, openssl_pkey_get_details($k)['key']];
        }
    }
    throw new RuntimeException('O OpenSSL do PHP não gerou a chave de teste: ' . openssl_error_string());
}

// ---- Código Comercial e das Sociedades (v0.16 a v0.21): usados em SociedadesTest, SociosTest e PrestacaoContasTest

/** Dados legais completos de uma Lda (capital 1.000.000, metade realizada). */
function legalLda(Db $db): void
{
    $db->setMeta('company_name', 'Construções Atlântico, Lda');
    $db->setMeta('company_address', 'Avenida Cidade de Lisboa');
    $db->setMeta('company_city', 'Praia');
    Company::saveLegal($db, ['legal_form' => 'lda', 'capital' => '1 000 000', 'capital_paid' => '500 000,00', 'registry_no' => '1234/2019', 'registry_office' => 'Praia']);
}

/** Confirma as regras do pacote cv-sociedades-2019 (limites do CSC) nesta empresa. */
function confirmSociedadesPack(Db $db): void
{
    foreach (FiscalParams::pendingRules($db) as $r) {
        if ($r['pack'] === 'cv-sociedades-2019') {
            FiscalParams::decideRule($db, $r['id'], true);
        }
    }
}

/** demoCompany (lucro de 80.000 em 2025) com a Lda, as regras confirmadas, 2025 fechado e 2026 aberto. */
function closedLda(bool $reserveFull = false): Db
{
    $db = demoCompany();
    legalLda($db);
    Company::saveLegal($db, ['capital_paid' => '']);
    confirmSociedadesPack($db);
    if ($reserveFull) {
        // reserva legal já constituída (200.000 = 1/5 do capital e o mínimo da Lda)
        Ledger::saveEntry($db, ['date' => '2025-01-03', 'journal' => 'DIV', 'description' => 'Reserva legal inicial', 'validate' => true, 'lines' => [
            ['account' => '121', 'debit' => '200000'], ['account' => '551', 'credit' => '200000']]]);
    }
    Closing::closeYear($db, 2025);
    Closing::openNextYear($db, 2025);
    return $db;
}

/**
 * Alteração feita fora do programa (ex.: um editor de SQLite): tira as proteções da base de dados (v24), altera e volta a
 * pô-las. Usado nos testes que confirmam que a cadeia de integridade apanha dados mexidos à mão.
 */
function outsideEdit(\Ideia\Db|\PDO $db, string $sql, array $params = []): void
{
    $pdo = $db instanceof \PDO ? $db : $db->pdo;
    $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
    $guards = $pdo->query("SELECT name, sql FROM sqlite_master WHERE type = 'trigger' AND name NOT LIKE 'efatura_files_%'")->fetchAll(\PDO::FETCH_KEY_PAIR);
    foreach (array_keys($guards) as $name) {
        $pdo->exec("DROP TRIGGER \"$name\"");
    }
    try {
        $pdo->prepare($sql)->execute($params);
    } finally {
        foreach ($guards as $create) {
            $pdo->exec($create);
        }
    }
}

// ------------------------------------------------------------------ atualizações (UpdatesTest e UpdatesFluxoTest)

/** Par de chaves de teste (a pública é aceite só através de IDEIA_TEST_UPDATE_KEY). */
function updTestKeys(): array
{
    static $k = null;
    if ($k === null) {
        $dir = sys_get_temp_dir() . '/ideia-upd-keys-' . getmypid();
        @mkdir($dir, 0700, true);
        [$priv, $public] = testEcKeyPair();
        file_put_contents($dir . '/pub.pem', $public);
        $k = [$priv, $dir . '/pub.pem'];
    }
    return $k;
}

/** Escreve um manifesto assinado num ficheiro e aponta a aplicação para ele. */
function updManifest(array $data, ?string $priv = null): string
{
    [$p, $pub] = updTestKeys();
    putenv('IDEIA_TEST_UPDATE_KEY=' . $pub);
    $file = sys_get_temp_dir() . '/ideia-manifesto-' . getmypid() . '.json';
    file_put_contents($file, \Ideia\Updates::sign($data + ['nivel' => 'normal'], $priv ?? $p));
    putenv('IDEIA_UPDATE_URL=' . $file);
    @unlink(\Ideia\Companies::dataDir() . '/atualizacao.json');
    return $file;
}

function updReset(): void
{
    foreach (['IDEIA_TEST_UPDATE_KEY', 'IDEIA_UPDATE_URL', 'IDEIA_TODAY', 'IDEIA_UPDATE_CHANNEL', 'IDEIA_UPDATE_STRATEGY', 'IDEIA_UPDATE_CHECK', 'IDEIA_UPDATE_ROOT'] as $k) {
        putenv($k);
    }
    $d = \Ideia\Companies::dataDir();
    @unlink($d . '/atualizacao.json');
    @unlink($d . '/.atualizacao.lock');
    @unlink($d . '/atualizacao-opcoes.json');
    \Ideia\Updates::removeTree($d . '/atualizacao');
    \Ideia\Auth::actAs(null);
}
