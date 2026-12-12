<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Integridade dos dados (DL 79/2020, art. 9.º, n.º 2, c)): quando a cadeia de hash dos lançamentos ou dos documentos de
 * venda, ou o SHA-256 dos XML guardados da e-Fatura, deixam de conferir, a empresa passa a só leitura: não se emite,
 * não se valida, não se envia à e-Fatura. O administrador descarrega o relatório técnico e envia-o ao produtor (IDEIA);
 * com o relato técnico do produtor (referência, conclusões e, se houver, o ficheiro) desbloqueia. As falhas analisadas
 * ficam aceites (a cadeia continua a partir delas) e tudo fica registado no incidente e na auditoria.
 */
final class Integrity
{
    /** Verificação completa, no máximo de hora a hora, antes de uma escrita. */
    public const CHECK_SECONDS = 3600;

    /** Escritas permitidas com a empresa bloqueada (além das ações globais, que não abrem a empresa). */
    public const ALLOWED = ['integrity.check', 'integrity.report', 'integrity.resolve', 'backup.encrypted', 'backup.external_now', 'auth.logout', 'auth.login', 'auth.password', 'auth.profile'];

    /** Chaves das falhas já analisadas num relato técnico do produtor. */
    public static function accepted(Db $db): array
    {
        $a = json_decode((string) $db->meta('integrity_accepted'), true);
        return is_array($a) ? array_values(array_filter($a, 'is_string')) : [];
    }

    /** Verifica tudo; com falhas novas abre (ou completa) o incidente e a empresa fica bloqueada. */
    public static function check(Db $db): array
    {
        $ledger = Ledger::verifyChain($db);
        $sales = Sales::verifyChain($db);
        $files = EfaturaFiles::verify($db);
        $accepted = array_flip(self::accepted($db));
        $files['errors'] = array_values(array_filter($files['errors'], static fn($e) => !isset($accepted[$e['key']])));
        $failures = array_merge(!$ledger['ok'] && isset($ledger['failure']) ? [$ledger['failure']] : [], $sales['failures'], $files['errors']);
        $db->setMeta('integrity_check', json_encode(['at' => date('Y-m-d H:i:s'), 'ok' => !$failures]));
        if ($failures) {
            self::open($db, $failures);
        }
        return [
            'ok' => !$failures, 'failures' => $failures,
            'ledger' => ['ok' => $ledger['ok'], 'count' => $ledger['count'], 'broken_at' => $ledger['broken_at'] ?? null],
            'sales' => ['ok' => $sales['ok'], 'documents' => $sales['documents'], 'errors' => $sales['errors'], 'accepted' => $sales['accepted']],
            'files' => ['ok' => !$files['errors'], 'count' => $files['count']],
            'accepted' => count(self::accepted($db)),
            'incident' => self::incident($db), 'history' => self::history($db),
        ];
    }

    /** Incidente aberto (empresa bloqueada), sem o ficheiro do relato. */
    public static function incident(Db $db): ?array
    {
        $r = $db->one('SELECT id, detected_at, details, report_at FROM integrity_incidents WHERE resolved_at IS NULL ORDER BY id DESC LIMIT 1');
        if (!$r) {
            return null;
        }
        $r['failures'] = json_decode((string) $r['details'], true) ?: [];
        unset($r['details']);
        return $r;
    }

    public static function locked(Db $db): bool
    {
        return (bool) $db->value('SELECT 1 FROM integrity_incidents WHERE resolved_at IS NULL LIMIT 1');
    }

    /** Incidentes resolvidos (para o histórico no ecrã). */
    public static function history(Db $db): array
    {
        return $db->all('SELECT id, detected_at, report_at, producer_ref, producer_text, producer_file_name, resolved_at, resolved_by FROM integrity_incidents
            WHERE resolved_at IS NOT NULL ORDER BY id DESC LIMIT 20');
    }

    private static function open(Db $db, array $failures): void
    {
        $inc = self::incident($db);
        if ($inc) {
            $known = array_column($inc['failures'], 'key');
            $new = array_values(array_filter($failures, static fn($f) => !in_array($f['key'], $known, true)));
            if ($new) {
                $db->run('UPDATE integrity_incidents SET details = ? WHERE id = ?', [json_encode(array_merge($inc['failures'], $new), JSON_UNESCAPED_UNICODE), $inc['id']]);
            }
            return;
        }
        $db->insert('integrity_incidents', ['detected_at' => date('Y-m-d H:i:s'), 'details' => json_encode($failures, JSON_UNESCAPED_UNICODE)]);
        $db->audit('integridade.bloqueio', ['falhas' => count($failures), 'primeira' => $failures[0]['message'] ?? '']);
        try {
            Notifications::event($db->pdo, 'integridade.bloqueio', 'Empresa bloqueada: a integridade dos dados falhou',
                'Os dados foram alterados fora do programa. A empresa fica só de leitura até ao relato técnico do produtor (DL 79/2020, art. 9.º). Veja em Empresa e cópias → Integridade.',
                'empresa', 'urgente', null, ['admin']);
        } catch (\Throwable $e) {
            BugCatcher::notify($e, 'warning', false);
        }
    }

    /**
     * Antes de uma escrita numa empresa: verifica de hora a hora e recusa tudo o que não seja permitido com a empresa bloqueada.
     */
    public static function guard(string $action, ?Db $db, string $method): void
    {
        if ($db === null || $method !== 'POST') {
            return;
        }
        $c = json_decode((string) $db->meta('integrity_check'), true);
        if (!is_array($c) || strtotime((string) ($c['at'] ?? '')) < time() - self::CHECK_SECONDS) {
            self::check($db);
        }
        if (!in_array($action, self::ALLOWED, true) && self::locked($db)) {
            throw new UserError('Empresa bloqueada: a verificação de integridade encontrou dados alterados fora do programa. Só pode consultar, imprimir e exportar '
                . 'até o administrador registar o relato técnico do produtor (DL 79/2020, art. 9.º, n.º 2, c)). Veja em Dados e configuração → Empresa e cópias → Integridade.', 423);
        }
    }

    /** Relatório técnico para enviar ao produtor: o que falhou, versões, ficheiro e últimos registos de auditoria. */
    public static function report(Db $db): Download
    {
        $check = self::check($db);
        $inc = self::incident($db);
        $pdoInfo = $db->pdo->query('PRAGMA integrity_check')->fetchAll(\PDO::FETCH_COLUMN);
        $report = [
            'relatorio' => 'Relatório técnico de integridade (DL 79/2020, art. 9.º, n.º 2, c))',
            'gerado_em' => date('Y-m-d H:i:s'), 'gerado_por' => Auth::author(),
            'programa' => ['nome' => 'IDEIA Contabilidade', 'produtor' => 'IDEIA', 'versao' => IDEIA_VERSION, 'esquema' => Db::SCHEMA_VERSION, 'php' => PHP_VERSION,
                'sqlite' => (string) $db->pdo->query('SELECT sqlite_version()')->fetchColumn()],
            'empresa' => ['nome' => $db->meta('company_name'), 'nif' => $db->meta('company_nif'), 'ficheiro' => basename($db->path),
                'tamanho' => @filesize($db->path) ?: null, 'sha256' => @hash_file('sha256', $db->path) ?: null],
            'sqlite_integrity_check' => $pdoInfo,
            'incidente' => $inc ? ['id' => (int) $inc['id'], 'detetado_em' => $inc['detected_at']] : null,
            'falhas' => $inc['failures'] ?? $check['failures'],
            'verificacao' => ['lancamentos' => $check['ledger'], 'documentos_venda' => $check['sales'], 'xml_efatura' => $check['files'], 'falhas_ja_aceites' => $check['accepted']],
            'auditoria' => $db->all('SELECT ts, action, details, user FROM audit_log ORDER BY id DESC LIMIT 100'),
        ];
        if ($inc) {
            $db->run('UPDATE integrity_incidents SET report_at = ? WHERE id = ?', [date('Y-m-d H:i:s'), $inc['id']]);
        }
        $db->audit('integridade.relatorio', ['incidente' => $inc['id'] ?? null]);
        $name = 'relatorio-integridade-' . preg_replace('/\D/', '', (string) $db->meta('company_nif')) . '-' . date('Ymd-His') . '.json';
        return new Download(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), $name, 'application/octet-stream'); // não application/json: o browser trataria o ficheiro como resposta da API
    }

    /**
     * Desbloqueia com o relato técnico do produtor (referência e conclusões obrigatórias; ficheiro opcional). As falhas do
     * incidente ficam aceites e verifica-se tudo de novo: uma falha que não estava no incidente volta a bloquear.
     */
    public static function resolve(Db $db, array $in, ?string $fileName = null, ?string $file = null): array
    {
        $inc = self::incident($db);
        if (!$inc) {
            throw new UserError('A empresa não está bloqueada.');
        }
        if (!$inc['report_at']) {
            throw new UserError('Descarregue primeiro o relatório técnico e envie-o ao produtor (IDEIA): o relato técnico responde a esse relatório.');
        }
        $ref = trim((string) ($in['producer_ref'] ?? ''));
        $text = trim((string) ($in['producer_text'] ?? ''));
        if (mb_strlen($ref) < 3) {
            throw new UserError('Indique a referência do relato técnico do produtor (ex.: o número ou a data do relato).');
        }
        if (mb_strlen($text) < 20) {
            throw new UserError('Resuma as conclusões do relato técnico (o que aconteceu e o que foi feito), com pelo menos 20 caracteres.');
        }
        if ($file !== null && strlen($file) > 10 * 1024 * 1024) {
            throw new UserError('O ficheiro do relato tem mais de 10 MB.');
        }
        $keys = array_values(array_unique(array_merge(self::accepted($db), array_column($inc['failures'], 'key'))));
        $db->transaction(static function () use ($db, $inc, $ref, $text, $fileName, $file, $keys) {
            $st = $db->pdo->prepare('UPDATE integrity_incidents SET producer_ref = ?, producer_text = ?, producer_file = ?, producer_file_name = ?, resolved_at = ?, resolved_by = ? WHERE id = ?');
            $st->bindValue(1, $ref);
            $st->bindValue(2, $text);
            $st->bindValue(3, $file, $file === null ? \PDO::PARAM_NULL : \PDO::PARAM_LOB);
            $st->bindValue(4, $file === null ? null : basename((string) $fileName));
            $st->bindValue(5, date('Y-m-d H:i:s'));
            $st->bindValue(6, Auth::author());
            $st->bindValue(7, (int) $inc['id']);
            $st->execute();
            $db->setMeta('integrity_accepted', json_encode($keys));
            $db->audit('integridade.desbloqueio', ['incidente' => (int) $inc['id'], 'relato' => $ref, 'falhas_aceites' => count($inc['failures'])]);
        });
        $check = self::check($db);
        return ['ok' => $check['ok'], 'locked' => self::locked($db), 'check' => $check];
    }

    /** Ficheiro do relato técnico de um incidente resolvido. */
    public static function producerFile(Db $db, int $id): Download
    {
        $r = $db->one('SELECT producer_file, producer_file_name FROM integrity_incidents WHERE id = ? AND producer_file IS NOT NULL', [$id]);
        if (!$r) {
            throw new UserError('Este incidente não tem ficheiro do relato.');
        }
        return new Download((string) $r['producer_file'], (string) $r['producer_file_name'], 'application/octet-stream');
    }
}
