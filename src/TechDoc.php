<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Documentação técnica do programa para a Administração Fiscal (DL 79/2020, art. 9.º, n.os 3 e 5): funcionalidades,
 * ciclos de operação, controlos e auditoria, mecanismos de integridade, conservação dos documentos e dicionário de dados.
 * O texto é gerado a partir do código (o dicionário de dados lê o database/schema.sql) e guarda-se uma cópia por versão
 * publicada em docs/tecnica/ (tools/doc-tecnica.php). Um teste confirma que a cópia da versão atual está atualizada.
 */
final class TechDoc
{
    public static function archivePath(string $version = IDEIA_VERSION): string
    {
        return IDEIA_ROOT . '/docs/tecnica/documentacao-tecnica-v' . $version . '.md';
    }

    /** Dicionário de dados: tabelas e colunas do esquema, com o tipo e o comentário de cada coluna. */
    public static function dictionary(): array
    {
        $sql = (string) file_get_contents(IDEIA_ROOT . '/database/schema.sql');
        $tables = [];
        $comment = [];
        foreach (preg_split('/\R/', $sql) as $line) {
            if (preg_match('/^--\s?(.*)$/', $line, $m)) {
                $comment[] = trim($m[1]);
                continue;
            }
            if (preg_match('/^CREATE TABLE IF NOT EXISTS (\w+)/', $line, $m)) {
                $cur = $m[1];
                $tables[$cur] = ['name' => $cur, 'note' => trim(implode(' ', $comment)), 'columns' => []];
                $comment = [];
                continue;
            }
            if (trim($line) === '' || str_starts_with($line, 'CREATE')) {
                $comment = [];
            }
            if (isset($cur) && preg_match('/^\s+(\w+)\s+([A-Z]+)([^-]*?)(?:--\s*(.*))?$/', $line, $m) && !in_array(strtoupper($m[1]), ['UNIQUE', 'PRIMARY', 'FOREIGN', 'CHECK', 'CONSTRAINT'], true)) {
                $extra = [];
                if (str_contains($m[3], 'NOT NULL') || str_contains($m[3], 'PRIMARY KEY')) {
                    $extra[] = 'obrigatório';
                }
                if (preg_match('/REFERENCES (\w+)/', $m[3], $r)) {
                    $extra[] = '→ ' . $r[1];
                }
                if (preg_match("/CHECK \\((\\w+) IN \\(([^)]*)\\)/", $m[3], $c)) {
                    $extra[] = 'valores: ' . str_replace("'", '', $c[2]);
                }
                $tables[$cur]['columns'][] = ['name' => $m[1], 'type' => $m[2], 'notes' => trim(implode('; ', array_filter([implode(', ', $extra), trim((string) ($m[4] ?? ''))])))];
            }
            if (str_starts_with($line, ');')) {
                unset($cur);
            }
        }
        return array_values($tables);
    }

    /** O documento completo, em Markdown (sem datas: a cópia de cada versão não muda enquanto a versão não muda). */
    public static function markdown(): string
    {
        $v = IDEIA_VERSION;
        $s = Db::SCHEMA_VERSION;
        $types = implode(', ', array_map(static fn($k, $t) => "{$k} ({$t[2]})", array_keys(Efatura::DOC_TYPES), Efatura::DOC_TYPES));
        $md = <<<MD
# Documentação técnica do IDEIA Contabilidade, versão {$v}

Documentação para a Administração Fiscal prevista no regime jurídico da fatura eletrónica (Decreto-Lei n.º 79/2020, de 12 de novembro, art. 9.º, n.os 3 e 5). Uma cópia de cada versão publicada fica em `docs/tecnica/` no pacote do programa e está disponível no próprio programa (Fatura eletrónica → Documentação oficial → Documentação técnica).

| Item | Valor |
|---|---|
| Programa | IDEIA Contabilidade |
| Produtor | IDEIA |
| Versão | {$v} |
| Versão do esquema de dados | {$s} |
| Licença | Código aberto (ver LICENSE) |
| Tecnologia | PHP 8 com SQLite (um ficheiro `.ideia` por empresa), interface no browser, sem nuvem |

## 1. Funcionalidades

- Contabilidade (SNCRF): plano de contas, diários, lançamentos com numeração sequencial por diário e exercício, balancete, extratos, balanço, demonstração dos resultados, fecho e abertura de exercícios.
- Faturação: orçamentos, pró-formas, guias, faturas, faturas-recibo, talões de venda, notas de débito e de crédito e recibos, com numeração sem saltos por tipo e série.
- Fatura eletrónica (e-Fatura da DNRE): XML de cada documento fiscal segundo o XSD oficial, IUD, envio pelo Middleware para autorização logo ao emitir, contingência, importação dos documentos recebidos e conferência do IVA. Tipos comunicados: {$types}.
- Compras, fornecedores e pagamentos; IVA (apuramento e mapas); TEU no REMPE; imobilizado e inventário; salários (Pessoal); reconciliação bancária; estatísticas.
- Exportação do SAF-T (CV), validado com o XSD oficial, e de cópias exatas dos documentos (ZIP); cópias de segurança verificadas, automáticas e externas.

## 2. Ciclos de operação

1. **Venda**: rascunho (alterável) → emissão (número seguinte da série, hash encadeado, lançamento contabilístico, IUD) → envio automático à e-Fatura → autorizado (XML enviado e, quando disponível, o XML assinado ficam guardados) ou pendente/contingência (sem ligação; enviado depois) ou rejeitado (corrigir os dados e reenviar). Depois de emitido o documento não se altera: corrige-se com nota de crédito ou de débito, ou anula-se antes de comunicado e de apurado o IVA.
2. **Nota de crédito com IVA a cliente com NIF**: fica "a aguardar a manifestação do cliente" (art. 8.º, n.º 2); o apuramento do IVA avisa enquanto não houver manifestação.
3. **Compra**: importação dos DFE recebidos (XML original guardado) ou registo manual → registo contabilístico → pagamento. Notas de crédito recebidas pedem a manifestação da empresa na Plataforma Eletrónica.
4. **Contabilidade**: lançamento em rascunho → validação (numeração e hash) → estorno (nunca se apaga um lançamento validado) → apuramentos → fecho do exercício.

## 3. Controlos de acesso e auditoria

- Utilizadores com perfis (administrador, colaborador, só leitura) e permissões por área (ex.: acesso ao Pessoal); palavras-passe com hash; operações fiscais irreversíveis só para o administrador.
- Registo de auditoria (`audit_log`) de todas as operações relevantes, com data, hora e utilizador: emissão, anulação, envio à e-Fatura, validação, estornos, alterações de configuração, cópias e restauros, bloqueios e desbloqueios de integridade.
- Proteção contra edição simultânea (versão do registo) e transações com reserva de escrita.

## 4. Mecanismos de integridade

- **Lançamentos validados**: SHA-256 encadeado (`entries.hash`, `entries.prev_hash`) sobre o lançamento anterior, o número, a data, a descrição, o documento e cada linha (conta, débito, crédito, terceiro, código e base de IVA, descrição).
- **Documentos de venda emitidos**: SHA-256 encadeado por série (`sales_docs.hash`) sobre a data, a hora de emissão, o número, o total, o NIF do cliente, o hash anterior e o resumo das linhas e das liquidações; verificação de saltos na numeração.
- **XML da e-Fatura guardados**: SHA-256 de cada ficheiro (`efatura_files.sha256`); a tabela só aceita linhas novas (gatilhos recusam alterar ou apagar).
- **Falha de integridade** (art. 9.º, n.º 2, c)): a verificação corre antes das escritas (no máximo de hora a hora), ao restaurar uma cópia, ao atualizar o programa e a pedido. Com uma falha, a empresa passa a só leitura (emissão, validação e envio à e-Fatura bloqueados) e abre-se um incidente (`integrity_incidents`). O administrador descarrega o relatório técnico (falhas, hashes guardados e calculados, versão, SHA-256 do ficheiro, auditoria recente) e envia-o ao produtor. O desbloqueio exige o relato técnico do produtor (referência, conclusões e ficheiro opcional); as falhas analisadas ficam aceites e a cadeia continua a ser verificada a partir delas. Uma falha nova volta a bloquear.

## 5. Conservação dos documentos (art. 10.º e 11.º)

- Documentos emitidos: o XML enviado e a resposta da e-Fatura são guardados na autorização; o XML assinado e autorizado é pedido ao Middleware (`GET /v1/dfe/xml/{IUD}`) ou carregado a partir da Plataforma Eletrónica. O botão "Descarregar XML" serve sempre a cópia guardada.
- Documentos recebidos: o XML de cada DFE importado é guardado tal como veio, ligado à compra criada.
- Os dados de cada empresa ficam num só ficheiro SQLite no computador do contribuinte, com cópias de segurança verificadas (manuais, automáticas e num segundo destino) e exportação SAF-T.

## 6. Comunicação à AT (art. 13.º)

A página da configuração da e-Fatura mostra os dados a comunicar na Plataforma Eletrónica (NIF, estabelecimento, LED, programa, produtor, código e versão do software) e avisa quando mudam depois da última comunicação confirmada.

## 7. Dicionário de dados

Valores monetários em centavos de escudo (INTEGER); datas em texto ISO (AAAA-MM-DD, AAAA-MM-DD HH:MM:SS).

MD;
        foreach (self::dictionary() as $t) {
            $md .= "\n### {$t['name']}\n\n" . ($t['note'] !== '' ? $t['note'] . "\n\n" : '') . "| Coluna | Tipo | Notas |\n|---|---|---|\n";
            foreach ($t['columns'] as $c) {
                $md .= '| ' . $c['name'] . ' | ' . $c['type'] . ' | ' . str_replace('|', '/', $c['notes']) . " |\n";
            }
        }
        return str_replace("\r\n", "\n", $md); // o heredoc traz CRLF quando o código foi obtido no Windows
    }

    /** Markdown simples → HTML (títulos, listas, tabelas, negrito e código), para ver no browser. */
    public static function html(string $md): string
    {
        $inline = static fn(string $s) => preg_replace(['/\*\*(.+?)\*\*/', '/`([^`]+)`/'], ['<b>$1</b>', '<code>$1</code>'], htmlspecialchars($s, ENT_QUOTES, 'UTF-8'));
        $out = [];
        $list = null;
        $table = false;
        foreach (preg_split('/\R/', $md) as $line) {
            if ($list && !preg_match('/^(-|\d+\.) /', $line)) {
                $out[] = "</$list>";
                $list = null;
            }
            if ($table && !str_starts_with($line, '|')) {
                $out[] = '</tbody></table>';
                $table = false;
            }
            if (preg_match('/^(#{1,3}) (.*)$/', $line, $m)) {
                $n = strlen($m[1]);
                $out[] = "<h$n>" . $inline($m[2]) . "</h$n>";
            } elseif (preg_match('/^(-|\d+\.) (.*)$/', $line, $m)) {
                $tag = $m[1] === '-' ? 'ul' : 'ol';
                if (!$list) {
                    $out[] = "<$tag>";
                    $list = $tag;
                }
                $out[] = '<li>' . $inline($m[2]) . '</li>';
            } elseif (str_starts_with($line, '|')) {
                $cells = array_map('trim', explode('|', trim($line, '|')));
                if (preg_match('/^\|[-|]+\|$/', $line)) {
                    continue;
                }
                if (!$table) {
                    $out[] = '<table><thead><tr>' . implode('', array_map(static fn($c) => '<th>' . $inline($c) . '</th>', $cells)) . '</tr></thead><tbody>';
                    $table = true;
                } else {
                    $out[] = '<tr>' . implode('', array_map(static fn($c) => '<td>' . $inline($c) . '</td>', $cells)) . '</tr>';
                }
            } elseif (trim($line) !== '') {
                $out[] = '<p>' . $inline($line) . '</p>';
            }
        }
        if ($list) {
            $out[] = "</$list>";
        }
        if ($table) {
            $out[] = '</tbody></table>';
        }
        return '<!DOCTYPE html><html lang="pt"><head><meta charset="utf-8"><title>Documentação técnica IDEIA Contabilidade ' . IDEIA_VERSION . '</title>'
            . '<style>body{font:14px/1.5 system-ui,sans-serif;max-width:960px;margin:24px auto;padding:0 16px;color:#1b1b1b}table{border-collapse:collapse;width:100%;margin:8px 0 16px}'
            . 'th,td{border:1px solid #ccc;padding:4px 8px;text-align:left;vertical-align:top}th{background:#f2f2f2}code{background:#f2f2f2;padding:0 3px}h3{margin-top:28px}</style></head><body>'
            . implode("\n", $out) . '</body></html>';
    }

    /** Para o browser: a cópia arquivada da versão atual, se existir; senão a gerada agora. */
    public static function document(?Db $db = null): Download
    {
        $file = self::archivePath();
        $md = is_file($file) ? (string) file_get_contents($file) : self::markdown();
        return new Download(self::html($md), 'documentacao-tecnica-v' . IDEIA_VERSION . '.html', 'text/html; charset=utf-8', true);
    }
}
