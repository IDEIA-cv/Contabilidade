<?php
declare(strict_types=1);

/**
 * Gera o manifesto de versões assinado (manifesto.json), publicado pelo CI como anexo da release.
 *
 *   php tools/atualizacoes/manifesto.php --zip=dist/IDEIA-Contabilidade-0.13.0-atualizacao.zip \
 *       --url=https://github.com/IDEIA-cv/contabilidade/releases/download/v0.13.0/IDEIA-Contabilidade-0.13.0-atualizacao.zip \
 *       --canal=estavel --out=dist/manifesto.json
 *
 * A chave privada (PEM) vem da variável de ambiente IDEIA_UPDATE_SIGNING_KEY (segredo do CI) ou de --chave=ficheiro.
 * O nível, a vigência, os temas afetados, o resumo e as novidades vêm de atualizacoes/versao.json (no repositório).
 */

if (PHP_SAPI !== 'cli') {
    exit(1);
}
define('IDEIA_TESTS', true); // sem registo de erros para o IdeiaBugCatcher
require dirname(__DIR__, 2) . '/src/bootstrap.php';

$o = getopt('', ['zip:', 'url:', 'canal:', 'out:', 'chave:', 'id:', 'versao-json:', 'hoje:']);
$zip = (string) ($o['zip'] ?? '');
$url = (string) ($o['url'] ?? '');
if (!is_file($zip) || $url === '') {
    fwrite(STDERR, "Uso: manifesto.php --zip=<zip da atualização> --url=<endereço público do zip> [--canal=estavel|develop] [--out=manifesto.json]\n");
    exit(2);
}
$pem = isset($o['chave']) ? (string) file_get_contents((string) $o['chave']) : (string) getenv('IDEIA_UPDATE_SIGNING_KEY');
if (trim($pem) === '') {
    fwrite(STDERR, "Sem chave privada (IDEIA_UPDATE_SIGNING_KEY): o manifesto não é gerado.\n");
    exit(3);
}
$meta = json_decode((string) file_get_contents($o['versao-json'] ?? dirname(__DIR__, 2) . '/atualizacoes/versao.json'), true);
if (!is_array($meta)) {
    fwrite(STDERR, "atualizacoes/versao.json inválido.\n");
    exit(2);
}
if (($meta['versao'] ?? IDEIA_VERSION) !== IDEIA_VERSION) {
    fwrite(STDERR, "atualizacoes/versao.json é da versão {$meta['versao']} e a aplicação é " . IDEIA_VERSION . ": atualize o ficheiro.\n");
    exit(2);
}
$today = (string) ($o['hoje'] ?? date('Y-m-d'));
$nivel = in_array($meta['nivel'] ?? 'normal', Ideia\Updates::LEVELS, true) ? $meta['nivel'] : 'normal';
$days = (int) ($meta['etapas_dias'] ?? ($nivel === 'normal' ? 3 : 0));
$data = [
    'versao' => IDEIA_VERSION,
    'canal' => (string) ($o['canal'] ?? 'estavel'),
    'publicada' => $today,
    'nivel' => $nivel,
    'vigencia' => $meta['vigencia'] ?? null,
    'afeta' => array_values((array) ($meta['afeta'] ?? [])),
    'resumo' => (string) ($meta['resumo'] ?? ''),
    'novidades' => array_values((array) ($meta['novidades'] ?? [])),
    'minima_correta' => (object) ($meta['minima_correta'] ?? []),
    'regras_revistas_ate' => Ideia\Updates::RULES_REVIEWED_UNTIL,
    'disponivel_para_todos_em' => date('Y-m-d', strtotime($today . " +{$days} days")),
    'download' => ['url' => $url, 'sha256' => hash_file('sha256', $zip), 'tamanho' => filesize($zip)],
];
$data = array_filter($data, static fn($v) => $v !== null);
$out = Ideia\Updates::sign($data, $pem, (string) ($o['id'] ?? 'ideia'));
$target = (string) ($o['out'] ?? 'manifesto.json');
file_put_contents($target, $out);
// confirmação: o manifesto gerado tem de ser aceite pela própria aplicação (chave pública no repositório)
try {
    Ideia\Updates::parseManifest($out);
} catch (Throwable $e) {
    fwrite(STDERR, "O manifesto não é aceite com as chaves públicas do repositório: {$e->getMessage()}\n");
    exit(4);
}
echo "Manifesto {$data['versao']} ({$data['canal']}, {$nivel}) → {$target}\n";
