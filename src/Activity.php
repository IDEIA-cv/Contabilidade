<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Histórico de atividade: o registo de auditoria da empresa (audit_log) e, se pedido, o registo de acessos da instalação
 * (entradas, saídas, utilizadores), numa só lista do mais recente para o mais antigo, com filtros.
 *
 * - O contabilista (ou quem usa sem utilizadores) vê a atividade de todos e filtra por utilizador.
 * - Colaborador e só leitura veem apenas a sua ("A minha atividade"): o filtro de utilizador é imposto aqui, no servidor.
 * - Filtros: utilizador ('' todos, '-' sem utilizador, ou o nome), período (de/até, datas AAAA-MM-DD), área (prefixo da
 *   operação, ex.: "venda", "lancamento"; "acessos" para o registo de acessos) e texto livre nos pormenores.
 * - Paginado (até 200 por página); `limit=all` devolve até 10 000 linhas para exportar.
 */
final class Activity
{
    private const MAX_EXPORT = 10000;

    public static function list(Db $db, array $f): array
    {
        $admin = Auth::role() === 'admin';
        $me = Auth::author();
        $user = (string) ($f['user'] ?? '');
        if (!$admin || !empty($f['mine'])) {
            $user = $me ?? '-';
        }
        $from = self::date($f['from'] ?? '');
        $to = self::date($f['to'] ?? '');
        $area = (string) ($f['area'] ?? '');
        if ($area !== '' && !preg_match('/^[a-z_]{2,30}$/', $area)) {
            throw new UserError('Área desconhecida.');
        }
        $q = trim((string) ($f['q'] ?? ''));
        $all = ($f['limit'] ?? '') === 'all';
        $limit = $all ? self::MAX_EXPORT : max(10, min(200, (int) ($f['limit'] ?? 50) ?: 50));
        $page = $all ? 1 : max(1, (int) ($f['page'] ?? 1));
        $want = $page * $limit;

        // auditoria da empresa
        $rows = [];
        $total = 0;
        if ($area !== 'acessos') {
            $where = [];
            $params = [];
            if ($user === '-') {
                $where[] = 'user IS NULL';
            } elseif ($user !== '') {
                $where[] = 'user = ?';
                $params[] = $user;
            }
            if ($from) { $where[] = 'ts >= ?'; $params[] = $from . ' 00:00:00'; }
            if ($to) { $where[] = 'ts <= ?'; $params[] = $to . ' 23:59:59'; }
            if ($area !== '') { $where[] = "(action = ? OR action LIKE ? ESCAPE '\\')"; $params[] = $area; $params[] = self::like($area) . '.%'; }
            if ($q !== '') { $where[] = "(details LIKE ? ESCAPE '\\' OR action LIKE ? ESCAPE '\\')"; $like = '%' . self::like($q) . '%'; $params[] = $like; $params[] = $like; }
            $sqlWhere = $where ? ' WHERE ' . implode(' AND ', $where) : '';
            $total += (int) $db->value('SELECT COUNT(*) FROM audit_log' . $sqlWhere, $params);
            foreach ($db->all('SELECT id, ts, user, action, details FROM audit_log' . $sqlWhere . ' ORDER BY ts DESC, id DESC LIMIT ' . $want, $params) as $r) {
                $rows[] = ['ts' => $r['ts'], 'user' => $r['user'], 'source' => 'empresa', 'action' => $r['action'], 'details' => json_decode((string) $r['details'], true) ?: null];
            }
        }

        // registo de acessos (da instalação, não da empresa)
        $withAccess = $area === 'acessos' || ($area === '' && !empty($f['access']));
        if ($withAccess) {
            foreach (Auth::accessEntries() as $e) {
                $u = $e['user'] ?? null;
                if (($user === '-' && $u !== null) || ($user !== '' && $user !== '-' && strcasecmp((string) $u, $user) !== 0)) {
                    continue;
                }
                $day = substr((string) ($e['ts'] ?? ''), 0, 10);
                if (($from && $day < $from) || ($to && $day > $to)) {
                    continue;
                }
                $details = $e['details'] ?? null;
                if ($q !== '' && stripos($e['event'] . ' ' . json_encode($details, JSON_UNESCAPED_UNICODE), $q) === false) {
                    continue;
                }
                $total++;
                $rows[] = ['ts' => (string) $e['ts'], 'user' => $u, 'source' => 'acessos', 'action' => 'acessos.' . $e['event'], 'details' => $details, 'ip' => $admin ? ($e['ip'] ?? null) : null];
            }
        }
        if ($withAccess && $area !== 'acessos') {
            usort($rows, static fn($a, $b) => strcmp($b['ts'], $a['ts']));
        }
        $rows = array_slice($rows, ($page - 1) * $limit, $limit);

        $users = [];
        if ($admin) {
            $users = array_values(array_filter(array_unique(array_merge(
                array_column(Auth::enabled() ? Auth::users() : [], 'username'),
                array_column($db->all('SELECT DISTINCT user FROM audit_log WHERE user IS NOT NULL'), 'user')
            ))));
            sort($users, SORT_NATURAL | SORT_FLAG_CASE);
        }
        $areas = array_column($db->all("SELECT DISTINCT substr(action, 1, CASE WHEN instr(action, '.') > 0 THEN instr(action, '.') - 1 ELSE length(action) END) AS a FROM audit_log" . ($admin ? '' : ' WHERE user IS ?'), $admin ? [] : [$me]), 'a');
        sort($areas);

        return ['rows' => $rows, 'total' => $total, 'page' => $page, 'limit' => $limit, 'admin' => $admin, 'me' => $me, 'user' => $user, 'users' => $users, 'areas' => $areas];
    }

    private static function like(string $s): string
    {
        return addcslashes($s, '%_\\');
    }

    private static function date(mixed $v): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4))) {
            throw new UserError('Data inválida (use o formato AAAA-MM-DD).');
        }
        return $v;
    }
}
