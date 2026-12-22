<?php
declare(strict_types=1);

namespace Ideia\Import;

use Ideia\Money;
use Ideia\UserError;

/**
 * Leitura da API do Vendus (https://www.vendus.cv/ws/v1.1/). SÓ LEITURA: esta classe apenas sabe fazer pedidos GET,
 * para nunca criar, alterar ou anular nada no programa de faturação em uso.
 *
 * A chave da API vive só neste objeto, durante o pedido (guardá-la neste computador é opção do utilizador, em VendusKey): não é gravada na empresa, no registo de atividade nem nos erros.
 */
final class VendusClient
{
    public const BASE = 'https://www.vendus.cv/ws/v1.1';
    private const PER_PAGE = 200;
    private const MAX_PAGES = 500;

    /** @var \Closure(string):array{0:int,1:array<string,string>,2:string} */
    private \Closure $transport;
    /** Pedidos ainda permitidos no período atual (null = o Vendus não indicou limite). */
    public ?int $remaining = null;
    /** Segundos até o limite de pedidos ser reposto. */
    public int $reset = 0;

    /** @param ?callable $transport nos testes: function (string $url): [código HTTP, cabeçalhos em minúsculas, corpo] */
    public function __construct(#[\SensitiveParameter] string $key, ?callable $transport = null)
    {
        $key = trim($key);
        if ($key === '') {
            throw new UserError('Cole a chave da API do Vendus.');
        }
        if (!preg_match('/^[A-Za-z0-9_\-]{8,200}$/', $key)) {
            throw new UserError('A chave da API não parece válida: tem só letras e algarismos, sem espaços.');
        }
        $this->transport = $transport !== null ? \Closure::fromCallable($transport)
            : static fn(string $url): array => self::httpGet($url, $key);
    }

    /** Endereço da API (só os testes o mudam, pela variável de ambiente do servidor). */
    public static function base(): string
    {
        return rtrim((string) (getenv('IDEIA_VENDUS_URL') ?: self::BASE), '/');
    }

    /** Um recurso (ex.: account, documents/123). */
    public function get(string $path, array $query = []): array
    {
        [$code, , $body] = $this->request($path, $query);
        if ($code === 404) {
            throw new UserError('O Vendus não encontrou o que foi pedido (' . $path . ').');
        }
        return self::decode($body);
    }

    /** Todas as páginas de uma lista. O Vendus responde 404 a uma lista sem resultados. @return list<array> */
    public function all(string $path, array $query = []): array
    {
        $out = [];
        for ($page = 1; $page <= self::MAX_PAGES; $page++) {
            [$code, $headers, $body] = $this->request($path, $query + ['per_page' => self::PER_PAGE, 'page' => $page]);
            if ($code === 404) {
                return $out;
            }
            $rows = self::decode($body);
            if ($rows !== [] && array_keys($rows) !== range(0, count($rows) - 1)) {
                throw new UserError('O Vendus respondeu num formato inesperado (' . $path . ').');
            }
            array_push($out, ...array_values(array_filter($rows, 'is_array')));
            $pages = isset($headers['x-paginator-pages']) ? (int) $headers['x-paginator-pages'] : null;
            if ($rows === [] || ($pages !== null ? $page >= $pages : count($rows) < self::PER_PAGE)) {
                return $out;
            }
        }
        throw new UserError('A lista do Vendus é demasiado grande: escolha um período mais curto.');
    }

    /** @return array{0:int,1:array<string,string>,2:string} */
    private function request(string $path, array $query): array
    {
        $url = self::base() . '/' . $path . '/' . ($query ? '?' . http_build_query($query) : '');
        [$code, $headers, $body] = ($this->transport)($url);
        $this->remaining = isset($headers['rate-limit-remaining']) ? (int) $headers['rate-limit-remaining'] : null;
        $this->reset = max(0, min(3600, (int) ($headers['rate-limit-reset'] ?? 0)));
        if ($code === 429) {
            throw new VendusBusy($this->reset ?: 20);
        }
        if ($code === 401 || $code === 403) {
            throw new UserError($code === 401 ? 'O Vendus não aceitou a chave da API. Confirme que a copiou inteira; se estava guardada, use "Esquecer a chave" e cole a nova.'
                : 'O utilizador desta chave não tem permissão no Vendus para ver estes dados.');
        }
        if ($code >= 500) {
            throw new UserError("O Vendus está com um problema (HTTP {$code}). Tente daqui a pouco.");
        }
        if ($code !== 200 && $code !== 404) {
            throw new UserError("O Vendus recusou o pedido (HTTP {$code}).");
        }
        return [$code, $headers, $body];
    }

    private static function decode(string $body): array
    {
        $j = json_decode($body, true);
        if (!is_array($j)) {
            throw new UserError('O Vendus respondeu num formato inesperado.');
        }
        return $j;
    }

    /** @return array{0:int,1:array<string,string>,2:string} */
    private static function httpGet(string $url, #[\SensitiveParameter] string $key): array
    {
        if (!function_exists('curl_init')) {
            throw new UserError('A extensão curl do PHP não está ativa (necessária para ligar ao Vendus).');
        }
        $headers = [];
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_HTTPGET => true, // nunca POST, PATCH, PUT ou DELETE
            CURLOPT_HTTPHEADER => ['Accept: application/json', 'Authorization: Bearer ' . $key],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false, // a chave não segue para outro endereço
            CURLOPT_PROTOCOLS => getenv('IDEIA_VENDUS_URL') ? CURLPROTO_HTTPS | CURLPROTO_HTTP : CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
            CURLOPT_USERAGENT => 'IDEIA-Contabilidade/' . IDEIA_VERSION,
            CURLOPT_HEADERFUNCTION => static function ($ch, string $line) use (&$headers): int {
                $p = explode(':', $line, 2);
                if (count($p) === 2) {
                    $headers[strtolower(trim($p[0]))] = trim($p[1]);
                }
                return strlen($line);
            },
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            throw new UserError('Sem ligação ao Vendus' . ($err !== '' ? " ({$err})" : '') . '.');
        }
        return [$code, $headers, (string) $body];
    }

    /** Valor do Vendus ("1234.50", ponto decimal, sem separador de milhares) em centavos; null se não vier. */
    public static function cents(mixed $v): ?int
    {
        if ($v === null || $v === '' || is_array($v) || is_bool($v)) {
            return null;
        }
        // "1.500" do Vendus é 1,5 (na aplicação seria mil e quinhentos): os números dele não passam por Money::toCents
        return is_numeric($v) ? (int) round((float) $v * 100) : Money::toCents((string) $v);
    }
}
