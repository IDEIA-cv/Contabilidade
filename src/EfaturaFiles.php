<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Arquivo dos XML da e-Fatura (DL 79/2020, art. 10.º e 11.º): as faturas emitidas e recebidas conservam-se sem alterações,
 * em formato eletrónico. Cada ficheiro é gravado tal como foi enviado ou recebido, com o SHA-256; a tabela só aceita
 * linhas novas (os gatilhos do esquema recusam alterar ou apagar) e a verificação de integridade confere os SHA-256.
 *
 * Emitidos: na autorização grava-se o XML enviado e a resposta; depois pede-se ao Middleware o XML assinado e autorizado
 * (GET /v1/dfe/xml/{IUD}, manual técnico 10.3). Se não estiver disponível, pode obter-se mais tarde ou carregar o
 * ficheiro descarregado da Plataforma Eletrónica. Recebidos: grava-se o XML original de cada DFE importado.
 */
final class EfaturaFiles
{
    public const KINDS = ['enviado' => 'XML enviado', 'assinado' => 'XML assinado e autorizado', 'recebido' => 'XML recebido'];

    /** Grava um ficheiro (sem repetir um igual do mesmo documento). Devolve o id. */
    public static function store(Db $db, array $f): int
    {
        $xml = (string) $f['xml'];
        $sha = hash('sha256', $xml);
        $dup = $db->value('SELECT id FROM efatura_files WHERE sha256 = ? AND kind = ? AND COALESCE(sales_doc_id, 0) = ? AND COALESCE(purchase_doc_id, 0) = ?',
            [$sha, $f['kind'], (int) ($f['sales_doc_id'] ?? 0), (int) ($f['purchase_doc_id'] ?? 0)]);
        if ($dup) {
            return (int) $dup;
        }
        $st = $db->pdo->prepare('INSERT INTO efatura_files (direction, kind, sales_doc_id, purchase_doc_id, iud, file_name, xml, sha256, response, source, created_at, created_by)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
        $st->bindValue(1, $f['direction']);
        $st->bindValue(2, $f['kind']);
        $st->bindValue(3, $f['sales_doc_id'] ?? null);
        $st->bindValue(4, $f['purchase_doc_id'] ?? null);
        $st->bindValue(5, $f['iud'] ?? null);
        $st->bindValue(6, $f['file_name'] ?? null);
        $st->bindValue(7, $xml, \PDO::PARAM_LOB);
        $st->bindValue(8, $sha);
        $st->bindValue(9, isset($f['response']) ? mb_substr((string) $f['response'], 0, 20000) : null);
        $st->bindValue(10, $f['source']);
        $st->bindValue(11, date('Y-m-d H:i:s'));
        $st->bindValue(12, Auth::author());
        $st->execute();
        return (int) $db->pdo->lastInsertId();
    }

    /** Ficheiros guardados de um documento de venda ou de compra (sem o conteúdo). */
    public static function forDoc(Db $db, ?int $salesId, ?int $purchaseId = null): array
    {
        $col = $salesId ? 'sales_doc_id' : 'purchase_doc_id';
        return $db->all("SELECT id, direction, kind, iud, file_name, sha256, source, created_at, created_by, length(xml) AS size FROM efatura_files WHERE $col = ? ORDER BY id",
            [(int) ($salesId ?: $purchaseId)]);
    }

    /** O XML a servir de um documento emitido: o assinado, se existir; senão o enviado. Null se ainda não foi enviado. */
    public static function issuedXml(Db $db, int $salesId): ?array
    {
        return $db->one("SELECT id, kind, iud, xml, sha256, created_at FROM efatura_files WHERE sales_doc_id = ? AND direction = 'emitido'
            ORDER BY CASE kind WHEN 'assinado' THEN 0 ELSE 1 END, id DESC LIMIT 1", [$salesId]) ?: null;
    }

    /** XML original de um documento recebido (pela compra ou pelo IUD). */
    public static function receivedXml(Db $db, int $purchaseId): ?array
    {
        $iud = $db->value('SELECT iud FROM purchase_docs WHERE id = ?', [$purchaseId]);
        return $db->one("SELECT id, kind, iud, xml, sha256, file_name, created_at FROM efatura_files WHERE direction = 'recebido'
            AND (purchase_doc_id = ? OR (iud IS NOT NULL AND iud = ?)) ORDER BY id LIMIT 1", [$purchaseId, $iud]) ?: null;
    }

    /** Ficheiro por id (para descarregar), confirmando que o SHA-256 ainda confere. */
    public static function get(Db $db, int $id): array
    {
        $f = $db->one('SELECT * FROM efatura_files WHERE id = ?', [$id]);
        if (!$f) {
            throw new UserError('Ficheiro não encontrado.');
        }
        if (hash('sha256', (string) $f['xml']) !== $f['sha256']) {
            throw new UserError('Este ficheiro foi alterado fora do programa (o SHA-256 não confere). Veja a integridade em Empresa e cópias.');
        }
        return $f;
    }

    /** Confere o SHA-256 de todos os ficheiros. Devolve as falhas (chave estável, descrição). */
    public static function verify(Db $db): array
    {
        $errors = [];
        $count = 0;
        $st = $db->pdo->query('SELECT id, kind, iud, sha256, xml FROM efatura_files ORDER BY id');
        while (($r = $st->fetch(\PDO::FETCH_ASSOC)) !== false) {
            $count++;
            $h = hash('sha256', (string) $r['xml']);
            if ($h !== $r['sha256']) {
                $errors[] = ['key' => 'X:' . $r['id'] . ':' . substr(hash('sha256', $r['sha256'] . '|' . $h), 0, 16), 'record' => 'efatura_files#' . $r['id'],
                    'message' => 'O ficheiro XML ' . (self::KINDS[$r['kind']] ?? $r['kind']) . ($r['iud'] ? ' do IUD ' . $r['iud'] : '') . ' foi alterado (SHA-256 não confere).',
                    'stored' => $r['sha256'], 'computed' => $h];
            }
        }
        $st->closeCursor();
        return ['count' => $count, 'errors' => $errors];
    }

    /** O conteúdo é o DFE com este IUD? (raiz Dfe com Id igual ao IUD) Devolve também se traz assinatura. */
    public static function inspect(string $xml, string $iud): array
    {
        $prev = libxml_use_internal_errors(true);
        $dom = new \DOMDocument();
        $ok = $xml !== '' && $dom->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if (!$ok || !$dom->documentElement || $dom->documentElement->localName !== 'Dfe') {
            return ['ok' => false, 'signed' => false, 'message' => 'O ficheiro não é um DFE da e-Fatura (XML com a raiz Dfe).'];
        }
        if ($dom->documentElement->getAttribute('Id') !== $iud) {
            return ['ok' => false, 'signed' => false, 'message' => 'O ficheiro é de outro documento (IUD ' . $dom->documentElement->getAttribute('Id') . ').'];
        }
        $signed = $dom->getElementsByTagNameNS('http://www.w3.org/2000/09/xmldsig#', 'Signature')->length > 0;
        return ['ok' => true, 'signed' => $signed, 'message' => ''];
    }

    /**
     * Pede ao Middleware o XML assinado e autorizado de um documento já autorizado e grava-o.
     * $fetch: function (string $url, array $headers, bool $verify): [int $code, string $body] (para testes).
     */
    public static function fetchSigned(Db $db, int $salesId, ?callable $fetch = null): array
    {
        $d = $db->one('SELECT id, iud, efatura_status FROM sales_docs WHERE id = ?', [$salesId]);
        if (!$d || !$d['iud']) {
            throw new UserError('Documento sem IUD.');
        }
        if ($d['efatura_status'] !== 'autorizado') {
            throw new UserError('Só se obtém o XML assinado de documentos autorizados pela e-Fatura.');
        }
        if ($db->value("SELECT 1 FROM efatura_files WHERE sales_doc_id = ? AND kind = 'assinado'", [$salesId])) {
            return ['ok' => true, 'message' => 'O XML assinado já está guardado.'];
        }
        $url = rtrim((string) $db->meta('efatura_mw_url'), '/');
        $key = (string) $db->meta('efatura_mw_key');
        if ($url === '' || $key === '') {
            throw new UserError('Indique o endereço e a chave de transmissor do Middleware.');
        }
        $fetch ??= [self::class, 'httpGet'];
        try {
            [$code, $body] = $fetch($url . '/v1/dfe/xml/' . $d['iud'], ['cv-ef-mw-core-transmitter-key: ' . $key, 'cv-ef-repository-code: ' . substr($d['iud'], 2, 1)],
                $db->meta('efatura_mw_verify') === '1');
        } catch (\RuntimeException $e) {
            return ['ok' => false, 'message' => 'Sem ligação ao Middleware: o XML assinado fica por obter. Tente mais tarde ou carregue o ficheiro descarregado da Plataforma Eletrónica.'];
        }
        if ($code < 200 || $code >= 300) {
            return ['ok' => false, 'message' => "O Middleware não devolveu o XML assinado (HTTP {$code}). Tente mais tarde ou carregue o ficheiro descarregado da Plataforma Eletrónica."];
        }
        $i = self::inspect($body, $d['iud']);
        if (!$i['ok'] || !$i['signed']) {
            return ['ok' => false, 'message' => 'A resposta do Middleware não é o XML assinado deste documento. ' . $i['message']];
        }
        self::store($db, ['direction' => 'emitido', 'kind' => 'assinado', 'sales_doc_id' => $salesId, 'iud' => $d['iud'], 'file_name' => $d['iud'] . '.xml', 'xml' => $body, 'source' => 'middleware']);
        $db->audit('efatura.xml_assinado', ['id' => $salesId, 'iud' => $d['iud'], 'origem' => 'middleware']);
        return ['ok' => true, 'message' => 'XML assinado e autorizado guardado.'];
    }

    /** Guarda o XML assinado descarregado da Plataforma Eletrónica (tem de ser o DFE deste documento, com assinatura). */
    public static function attachSigned(Db $db, int $salesId, string $name, string $content): array
    {
        $d = $db->one('SELECT id, iud, efatura_status FROM sales_docs WHERE id = ?', [$salesId]);
        if (!$d || !$d['iud']) {
            throw new UserError('Documento sem IUD.');
        }
        $i = self::inspect($content, $d['iud']);
        if (!$i['ok']) {
            throw new UserError($i['message']);
        }
        if (!$i['signed']) {
            throw new UserError('O ficheiro não tem assinatura digital. Descarregue da Plataforma Eletrónica o XML do documento autorizado.');
        }
        self::store($db, ['direction' => 'emitido', 'kind' => 'assinado', 'sales_doc_id' => $salesId, 'iud' => $d['iud'], 'file_name' => basename($name) ?: $d['iud'] . '.xml',
            'xml' => $content, 'source' => 'plataforma']);
        $db->audit('efatura.xml_assinado', ['id' => $salesId, 'iud' => $d['iud'], 'origem' => 'plataforma']);
        return ['ok' => true, 'message' => 'XML assinado guardado.'];
    }

    /** GET ao Middleware. Lança RuntimeException se não houver ligação. */
    public static function httpGet(string $url, array $headers, bool $verify): array
    {
        if (!function_exists('curl_init')) {
            throw new \RuntimeException('curl', Efatura::OFFLINE);
        }
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true, CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_TIMEOUT => 30,
            CURLOPT_HTTPHEADER => array_merge($headers, ['Accept: application/xml']),
            CURLOPT_SSL_VERIFYPEER => $verify, CURLOPT_SSL_VERIFYHOST => $verify ? 2 : 0,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        curl_close($ch);
        if ($body === false) {
            throw new \RuntimeException('Sem ligação ao Middleware.', Efatura::OFFLINE);
        }
        return [$code, (string) $body];
    }

    /** Resumo para a página e-Fatura: documentos autorizados sem XML assinado guardado. */
    public static function summary(Db $db): array
    {
        return [
            'files' => (int) $db->value('SELECT COUNT(*) FROM efatura_files'),
            'authorized_without_signed' => (int) $db->value("SELECT COUNT(*) FROM sales_docs d WHERE d.efatura_status = 'autorizado'
                AND NOT EXISTS (SELECT 1 FROM efatura_files f WHERE f.sales_doc_id = d.id AND f.kind = 'assinado')"),
            'received' => (int) $db->value("SELECT COUNT(*) FROM efatura_files WHERE direction = 'recebido'"),
        ];
    }
}
