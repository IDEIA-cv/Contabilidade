<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Aviso de conflito de edição (duas pessoas com o mesmo rascunho aberto, ou o mesmo rascunho em dois separadores).
 *
 * Sem alterar o esquema da base de dados (ficheiros .ideia continuam a abrir em versões anteriores): a "revisão" é uma
 * impressão digital do registo e das suas linhas. O editor recebe-a ao abrir (rev) e devolve-a ao gravar; se entretanto o
 * registo mudou, a gravação é recusada e a pessoa é avisada de quem gravou e quando (registo de auditoria registo.gravado).
 * Um pedido sem rev (versões anteriores da interface, scripts) grava como antes.
 */
final class Revision
{
    /** tabela => [coluna das linhas filhas (tabela.coluna) ou null, nome para a mensagem] */
    private const TABLES = [
        'sales_docs' => ['sales_doc_lines.doc_id', 'Este documento'],
        'purchase_docs' => ['purchase_doc_lines.doc_id', 'Este documento'],
        'entries' => ['entry_lines.entry_id', 'Este lançamento'],
        'sales_recurring' => [null, 'Esta avença'],
    ];

    /** Colunas que mudam por processos automáticos e não pelo editor (não contam como alteração). */
    private const IGNORE = ['iud', 'efatura_status', 'efatura_message', 'efatura_at', 'efatura_mode', 'recurring_id', 'hash', 'prev_hash', 'hash_v'];

    public static function of(Db $db, string $table, int $id): ?string
    {
        [$child] = self::TABLES[$table] ?? throw new \InvalidArgumentException("Tabela sem revisão: $table");
        $row = $db->one("SELECT * FROM $table WHERE id = ?", [$id]);
        if (!$row) {
            return null;
        }
        $row = array_diff_key($row, array_flip(self::IGNORE));
        $lines = [];
        if ($child) {
            [$t, $col] = explode('.', $child);
            $lines = $db->all("SELECT * FROM $t WHERE $col = ? ORDER BY id", [$id]);
        }
        return substr(hash('sha256', json_encode([$row, $lines])), 0, 20);
    }

    /** Recusa a gravação se o registo mudou desde que foi aberto (rev enviado pelo editor). */
    public static function check(Db $db, string $table, int $id, mixed $rev): void
    {
        if ($id <= 0 || !is_string($rev) || $rev === '') {
            return;
        }
        $now = self::of($db, $table, $id);
        if ($now === null || hash_equals($now, $rev)) {
            return; // apagado: a própria gravação dá o erro "não encontrado"
        }
        $last = $db->one("SELECT ts, user FROM audit_log WHERE action = 'registo.gravado' AND details = ? ORDER BY id DESC LIMIT 1",
            [json_encode(['tabela' => $table, 'id' => $id], JSON_UNESCAPED_UNICODE)]);
        $who = $last ? ' por ' . ($last['user'] ?: 'outro utilizador') . ' às ' . substr((string) $last['ts'], 11, 5)
            . (substr((string) $last['ts'], 0, 10) !== date('Y-m-d') ? ' de ' . date('d/m/Y', strtotime((string) $last['ts'])) : '') : '';
        throw new UserError(self::TABLES[$table][1] . " foi alterado{$who}, depois de o ter aberto. As suas alterações não foram gravadas: "
            . 'recarregue a página para ver a versão atual e volte a fazer as alterações.');
    }

    /**
     * Grava com verificação: confirma a revisão, executa a gravação e regista quem gravou, tudo na mesma transação
     * (duas gravações em simultâneo não passam ambas a verificação). Devolve o resultado com a nova revisão (rev).
     */
    public static function save(Db $db, string $table, array $in, callable $save): mixed
    {
        return $db->transaction(static function () use ($db, $table, $in, $save) {
            $id = (int) ($in['id'] ?? 0);
            self::check($db, $table, $id, $in['rev'] ?? null);
            $r = $save();
            $newId = is_array($r) ? (int) ($r['id'] ?? $id) : $id;
            if ($newId > 0) {
                $db->audit('registo.gravado', ['tabela' => $table, 'id' => $newId]);
                if (is_array($r)) {
                    $r['rev'] = self::of($db, $table, $newId);
                }
            }
            return $r;
        });
    }
}
