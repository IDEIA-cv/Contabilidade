<?php
declare(strict_types=1);

namespace Ideia;

use PDO;

/**
 * Notificações: um só sítio para o que precisa de atenção (sino no topo, painel lateral e vista "Notificações").
 *
 * - Sistema: versões novas, avisos fiscais, segurança, cópias. Ficam na instalação (<dados>/notificacoes.sqlite), porque
 *   valem para todas as empresas. Não se apagam: arquivam-se e continuam no histórico.
 * - Empresa: eventos (ex.: fatura emitida por outro utilizador) e avisos de estado (ex.: faturas vencidas). Ficam no
 *   ficheiro .ideia (tabelas notifications e notification_states), porque viajam com a empresa. O utilizador apaga-as
 *   quando quiser e as lidas são apagadas sozinhas 3 meses depois de lidas.
 *
 * O estado (lida, apagada/arquivada) é guardado por utilizador. Os avisos de estado fecham-se sozinhos (resolved_at)
 * quando deixam de ser verdade e uma chave impede que o mesmo aviso se repita.
 */
final class Notifications
{
    /** Dias depois de lida até a notificação de empresa ser apagada. */
    public const KEEP_READ_DAYS = 90;
    /** Intervalo mínimo entre duas verificações dos avisos de estado de uma empresa. */
    public const REFRESH_SECONDS = 3600;
    public const SEVERITIES = ['info' => 0, 'atencao' => 1, 'urgente' => 2];

    private static ?PDO $system = null;
    private static ?string $systemPath = null;

    // ------------------------------------------------------------------ armazenamento

    /** Base das notificações de sistema (criada na primeira utilização). */
    public static function systemPdo(): PDO
    {
        $path = Companies::dataDir() . '/notificacoes.sqlite';
        if (self::$system === null || self::$systemPath !== $path) {
            $pdo = new PDO('sqlite:' . $path, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
            $pdo->exec('PRAGMA busy_timeout = 5000');
            $pdo->exec('PRAGMA foreign_keys = ON');
            $pdo->exec("CREATE TABLE IF NOT EXISTS notifications (
                id INTEGER PRIMARY KEY AUTOINCREMENT, key TEXT, kind TEXT NOT NULL, type TEXT NOT NULL, severity TEXT NOT NULL DEFAULT 'info',
                title TEXT NOT NULL, body TEXT, link TEXT, roles TEXT, actor TEXT, pinned INTEGER NOT NULL DEFAULT 0, data TEXT,
                created_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), updated_at TEXT NOT NULL DEFAULT (datetime('now','localtime')), resolved_at TEXT)");
            $pdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS ux_notifications_key ON notifications(key) WHERE key IS NOT NULL AND resolved_at IS NULL');
            $pdo->exec('CREATE TABLE IF NOT EXISTS notification_states (
                notification_id INTEGER NOT NULL REFERENCES notifications(id) ON DELETE CASCADE, user TEXT NOT NULL, read_at TEXT, deleted_at TEXT,
                PRIMARY KEY (notification_id, user))');
            self::$system = $pdo;
            self::$systemPath = $path;
        }
        return self::$system;
    }

    /** Só para testes: fecha a ligação (a pasta de dados mudou). */
    public static function resetSystem(): void
    {
        self::$system = null;
        self::$systemPath = null;
    }

    private static function now(): string
    {
        return date('Y-m-d H:i:s');
    }

    private static function user(): string
    {
        return (string) (Auth::author() ?? '');
    }

    // ------------------------------------------------------------------ criar e fechar

    /**
     * Evento (acontecimento único). Com $key, não se repete enquanto o anterior com a mesma chave estiver ativo.
     * O autor ($actor, por omissão quem está ligado) não é notificado das suas próprias ações.
     */
    public static function event(PDO $pdo, string $type, string $title, ?string $body = null, ?string $link = null, string $severity = 'info',
        ?string $key = null, ?array $roles = null, ?string $actor = null, array $extra = []): ?int
    {
        if ($key !== null && $pdo->query('SELECT 1 FROM notifications WHERE key = ' . $pdo->quote($key) . ' AND resolved_at IS NULL')->fetchColumn()) {
            return null;
        }
        return self::insert($pdo, ['key' => $key, 'kind' => 'evento', 'type' => $type, 'severity' => $severity, 'title' => $title, 'body' => $body,
            'link' => $link, 'roles' => $roles ? implode(',', $roles) : null, 'actor' => $actor] + $extra);
    }

    /**
     * Evento causado por quem está ligado: só faz sentido com vários utilizadores (sem utilizadores, quem o vê é quem o fez).
     */
    public static function userEvent(PDO $pdo, string $type, string $title, ?string $body = null, ?string $link = null): ?int
    {
        if (!Auth::enabled()) {
            return null;
        }
        return self::event($pdo, $type, $title, $body, $link, 'info', null, null, self::user());
    }

    /**
     * Aviso de estado: cria-o, ou atualiza o texto do que já existe com a mesma chave. Se a gravidade subir (ou o
     * texto mudar de forma relevante, $renotify), volta a aparecer como não lido.
     */
    public static function state(PDO $pdo, string $key, string $type, string $title, ?string $body = null, ?string $link = null, string $severity = 'atencao',
        ?array $roles = null, bool $renotify = false, array $extra = []): int
    {
        $st = $pdo->prepare('SELECT * FROM notifications WHERE key = ? AND resolved_at IS NULL');
        $st->execute([$key]);
        $cur = $st->fetch();
        $rolesTxt = $roles ? implode(',', $roles) : null;
        if (!$cur) {
            return self::insert($pdo, ['key' => $key, 'kind' => 'estado', 'type' => $type, 'severity' => $severity, 'title' => $title, 'body' => $body,
                'link' => $link, 'roles' => $rolesTxt] + $extra);
        }
        $up = (self::SEVERITIES[$severity] ?? 0) > (self::SEVERITIES[$cur['severity']] ?? 0);
        $changed = $cur['title'] !== $title || (string) $cur['body'] !== (string) $body || $cur['severity'] !== $severity || (string) $cur['link'] !== (string) $link
            || (string) $cur['roles'] !== (string) $rolesTxt;
        if (isset($extra['pinned']) && (int) ($cur['pinned'] ?? 0) !== (int) $extra['pinned']) {
            $changed = true;
        }
        if ($changed) {
            $set = ['title' => $title, 'body' => $body, 'severity' => $severity, 'link' => $link, 'roles' => $rolesTxt, 'updated_at' => self::now()] + $extra;
            $sql = 'UPDATE notifications SET ' . implode(', ', array_map(static fn($k) => "$k = ?", array_keys($set))) . ' WHERE id = ?';
            $pdo->prepare($sql)->execute([...array_values($set), (int) $cur['id']]);
            if ($up || $renotify) {
                $pdo->prepare('UPDATE notification_states SET read_at = NULL, deleted_at = NULL WHERE notification_id = ?')->execute([(int) $cur['id']]);
            }
        }
        return (int) $cur['id'];
    }

    /** Fecha um aviso de estado (deixou de ser verdade): sai das não lidas e fica no histórico. */
    public static function resolve(PDO $pdo, string $key): void
    {
        $pdo->prepare('UPDATE notifications SET resolved_at = ? WHERE key = ? AND resolved_at IS NULL')->execute([self::now(), $key]);
    }

    /** Fecha todos os avisos ativos cuja chave começa por $prefix, exceto os indicados. */
    public static function resolvePrefix(PDO $pdo, string $prefix, array $keep = []): void
    {
        $st = $pdo->prepare('SELECT key FROM notifications WHERE key LIKE ? AND resolved_at IS NULL');
        $st->execute([str_replace(['%', '_'], ['\%', '\_'], $prefix) . '%']);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $k) {
            if (!in_array($k, $keep, true) && str_starts_with((string) $k, $prefix)) {
                self::resolve($pdo, (string) $k);
            }
        }
    }

    private static function insert(PDO $pdo, array $row): int
    {
        $row = array_filter($row, static fn($v) => $v !== null);
        $cols = array_keys($row);
        $pdo->prepare('INSERT INTO notifications (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')
            ->execute(array_values($row));
        return (int) $pdo->lastInsertId();
    }

    // ------------------------------------------------------------------ ler e marcar

    /** Condição SQL: notificações que o utilizador atual pode ver (perfil) e que não causou. */
    private static function visible(PDO $pdo, string $alias = 'n'): string
    {
        $role = Auth::role();
        $user = self::user();
        $w = "($alias.roles IS NULL OR ',' || $alias.roles || ',' LIKE " . $pdo->quote('%,' . $role . ',%')
            . (Auth::canPayroll() ? " OR ',' || $alias.roles || ',' LIKE '%,pessoal,%'" : '') . ')';
        if ($user !== '') {
            $w .= " AND ($alias.actor IS NULL OR $alias.actor <> " . $pdo->quote($user) . ')';
        }
        return $w;
    }

    /**
     * Lista de um âmbito ('empresa' ou 'sistema'). $f: unread (só não lidas), history (inclui fechadas, arquivadas e
     * apagadas do sistema), type, from, to, limit, offset.
     */
    public static function list(PDO $pdo, string $scope, array $f = []): array
    {
        $user = self::user();
        $where = [self::visible($pdo)];
        $history = !empty($f['history']);
        if (!$history) {
            $where[] = 's.deleted_at IS NULL';
            // avisos de estado fechados saem da lista principal (ficam no histórico); os eventos ficam até serem apagados
            $where[] = "(n.kind = 'evento' OR n.resolved_at IS NULL)";
        } elseif ($scope === 'empresa') {
            $where[] = 's.deleted_at IS NULL'; // apagadas da empresa não voltam (o histórico é do sistema)
        }
        if (!empty($f['unread'])) {
            $where[] = 's.read_at IS NULL';
            $where[] = 'n.resolved_at IS NULL OR n.kind = \'evento\'';
        }
        $params = [$user];
        if (!empty($f['type'])) {
            $where[] = 'n.type LIKE ?';
            $params[] = str_replace(['%', '_'], ['\%', '\_'], (string) $f['type']) . '%';
        }
        if (!empty($f['from']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['from'])) {
            $where[] = 'n.created_at >= ?';
            $params[] = $f['from'];
        }
        if (!empty($f['to']) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $f['to'])) {
            $where[] = 'n.created_at < ?';
            $params[] = date('Y-m-d', strtotime($f['to'] . ' +1 day'));
        }
        $limit = max(1, min(500, (int) ($f['limit'] ?? 50)));
        $offset = max(0, (int) ($f['offset'] ?? 0));
        $base = 'FROM notifications n LEFT JOIN notification_states s ON s.notification_id = n.id AND s.user = ? WHERE ' . implode(' AND ', array_map(static fn($w) => "($w)", $where));
        $st = $pdo->prepare('SELECT COUNT(*) ' . $base);
        $st->execute($params);
        $total = (int) $st->fetchColumn();
        $pinned = self::hasColumn($pdo, 'pinned') ? 'n.pinned' : 'NULL';
        $st = $pdo->prepare("SELECT n.*, $pinned AS pinned, s.read_at, s.deleted_at $base ORDER BY $pinned DESC, (n.resolved_at IS NULL) DESC, n.created_at DESC, n.id DESC LIMIT $limit OFFSET $offset");
        $st->execute($params);
        $rows = array_map(static fn($r) => [
            'id' => (int) $r['id'], 'scope' => $scope, 'kind' => $r['kind'], 'type' => $r['type'], 'severity' => $r['severity'],
            'title' => $r['title'], 'body' => $r['body'], 'link' => $r['link'], 'created_at' => $r['created_at'], 'updated_at' => $r['updated_at'],
            'read' => $r['read_at'] !== null, 'read_at' => $r['read_at'], 'archived' => $r['deleted_at'] !== null,
            'resolved' => $r['resolved_at'] !== null, 'resolved_at' => $r['resolved_at'], 'pinned' => (bool) $r['pinned'] && $r['resolved_at'] === null,
            'data' => isset($r['data']) && $r['data'] ? json_decode((string) $r['data'], true) : null,
        ], $st->fetchAll());
        return ['rows' => $rows, 'total' => $total, 'limit' => $limit, 'offset' => $offset];
    }

    private static array $cols = [];

    private static function hasColumn(PDO $pdo, string $col): bool
    {
        $k = spl_object_id($pdo) . ':' . $col;
        if (!isset(self::$cols[$k])) {
            self::$cols[$k] = in_array($col, array_column($pdo->query('PRAGMA table_info(notifications)')->fetchAll(), 'name'), true);
        }
        return self::$cols[$k];
    }

    /** Contagem para o sino: não lidas e quantas são urgentes. */
    public static function count(PDO $pdo): array
    {
        $st = $pdo->prepare("SELECT COUNT(*) AS unread, SUM(n.severity = 'urgente') AS urgent FROM notifications n
            LEFT JOIN notification_states s ON s.notification_id = n.id AND s.user = ?
            WHERE s.read_at IS NULL AND s.deleted_at IS NULL AND (n.kind = 'evento' OR n.resolved_at IS NULL) AND " . self::visible($pdo));
        $st->execute([self::user()]);
        $r = $st->fetch() ?: [];
        return ['unread' => (int) ($r['unread'] ?? 0), 'urgent' => (int) ($r['urgent'] ?? 0)];
    }

    /** Marca como lidas (ids) ou todas as visíveis ($all). */
    public static function markRead(PDO $pdo, array $ids, bool $all = false): int
    {
        return self::setState($pdo, $ids, $all, 'read_at');
    }

    /** Apaga (empresa) ou arquiva (sistema) para o utilizador atual. Um aviso fixado (atualização fiscal) não sai. */
    public static function delete(PDO $pdo, array $ids, bool $all = false): int
    {
        if (self::hasColumn($pdo, 'pinned')) {
            $ids = array_values(array_filter($ids, static function ($id) use ($pdo) {
                $st = $pdo->prepare('SELECT pinned, resolved_at FROM notifications WHERE id = ?');
                $st->execute([(int) $id]);
                $r = $st->fetch();
                if ($r && (int) $r['pinned'] && $r['resolved_at'] === null) {
                    throw new UserError('Este aviso fica até a aplicação ser atualizada. Pode marcá-lo como lido.');
                }
                return true;
            }));
        }
        return self::setState($pdo, $ids, $all, 'deleted_at', true);
    }

    private static function setState(PDO $pdo, array $ids, bool $all, string $col, bool $alsoRead = false): int
    {
        $user = self::user();
        $now = self::now();
        if ($all) {
            $pinned = $col === 'deleted_at' && self::hasColumn($pdo, 'pinned') ? ' AND NOT (n.pinned = 1 AND n.resolved_at IS NULL)' : '';
            $st = $pdo->prepare('SELECT n.id FROM notifications n LEFT JOIN notification_states s ON s.notification_id = n.id AND s.user = ?
                WHERE s.deleted_at IS NULL AND ' . self::visible($pdo) . $pinned);
            $st->execute([$user]);
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
        }
        $n = 0;
        $ins = $pdo->prepare('INSERT INTO notification_states (notification_id, user, read_at, deleted_at) VALUES (?, ?, ?, ?)
            ON CONFLICT(notification_id, user) DO UPDATE SET ' . $col . ' = COALESCE(notification_states.' . $col . ', excluded.' . $col . ')'
            . ($alsoRead ? ', read_at = COALESCE(notification_states.read_at, excluded.read_at)' : ''));
        foreach (array_unique(array_map('intval', $ids)) as $id) {
            if ($id <= 0) {
                continue;
            }
            $ins->execute([$id, $user, $col === 'read_at' || $alsoRead ? $now : null, $col === 'deleted_at' ? $now : null]);
            $n++;
        }
        return $n;
    }

    /**
     * Limpeza: as notificações de empresa lidas há mais de 3 meses são apagadas (para quem as leu); eventos e avisos
     * fechados com mais de um ano saem do ficheiro.
     */
    public static function cleanup(PDO $pdo, bool $company = true): void
    {
        if ($company) {
            $limit = date('Y-m-d H:i:s', strtotime('-' . self::KEEP_READ_DAYS . ' days'));
            $pdo->prepare('UPDATE notification_states SET deleted_at = ? WHERE deleted_at IS NULL AND read_at IS NOT NULL AND read_at < ?')->execute([self::now(), $limit]);
            $year = date('Y-m-d H:i:s', strtotime('-365 days'));
            $pdo->prepare("DELETE FROM notifications WHERE (kind = 'evento' AND created_at < ?) OR (resolved_at IS NOT NULL AND resolved_at < ?)")->execute([$year, $year]);
        }
    }

    // ------------------------------------------------------------------ avisos de estado da empresa

    /**
     * Revê os avisos de estado de uma empresa (no máximo de hora a hora, salvo $force): faturas vencidas, e-Fatura,
     * avenças, lembretes de cobrança, obrigações do dia 15, cadeia de integridade e rascunhos antigos.
     */
    public static function refreshCompany(Db $db, bool $force = false): void
    {
        if (Updates::locked()) {
            return; // durante a atualização nada se escreve
        }
        $last = (string) $db->meta('notif_refresh_at');
        if (!$force && $last !== '' && strtotime($last) > time() - self::REFRESH_SECONDS) {
            return;
        }
        $db->setMeta('notif_refresh_at', self::now());
        $pdo = $db->pdo;
        $checks = [
            'estado:faturas-vencidas' => static function () use ($db) {
                $overdue = 0;
                $n = 0;
                foreach (Sales::openDocs($db) as $r) {
                    if ($r['days_overdue'] > 0) {
                        $overdue += (int) $r['open_cents'];
                        $n++;
                    }
                }
                return $overdue > 0 ? ['vendas.vencidas', "{$n} fatura(s) vencida(s) por receber", 'Total em atraso: ' . Money::format($overdue) . ' CVE.', 'dividas', 'atencao'] : null;
            },
            'estado:lembretes' => static function () use ($db) {
                $s = Reminders::summary($db);
                return $s['due'] > 0 ? ['vendas.lembretes', "{$s['due']} cliente(s) em atraso sem lembrete há mais de {$s['after_days']} dias", 'Envie um lembrete de cobrança a partir das Dívidas de clientes.', 'dividas', 'info'] : null;
            },
            'estado:avencas' => static function () use ($db) {
                $s = Recurring::summary($db);
                return $s['due'] > 0 ? ['vendas.avencas', "{$s['due']} avença(s) por faturar", 'Há períodos de avenças por emitir.', 'avencas', 'atencao'] : null;
            },
            'estado:efatura-pendentes' => static function () use ($db) {
                if (!Efatura::enabled($db)) {
                    return null;
                }
                $n = self::efaturaPending($db);
                return $n > 0 ? ['efatura.pendentes', "{$n} documento(s) por comunicar à e-Fatura", 'Envie-os em Fatura eletrónica → Estado e envio.', 'efatura', 'atencao'] : null;
            },
            'estado:efatura-rejeitados' => static function () use ($db) {
                $n = (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'emitido' AND efatura_status = 'rejeitado'");
                return $n > 0 ? ['efatura.rejeitados', "{$n} documento(s) rejeitado(s) pela e-Fatura", 'Veja o motivo e corrija em Fatura eletrónica → Estado e envio.', 'efatura', 'urgente'] : null;
            },
            'estado:obrigacoes-pessoal' => static function () use ($db) {
                $soon = date('Y-m-d', strtotime('+7 days'));
                $late = 0;
                $due = 0;
                $total = 0;
                // a mesma fonte do Painel e do Calendário (Calendar::upcoming), só a parte do Pessoal
                foreach (Calendar::upcoming($db, 7, null, true)['items'] as $o) {
                    if ($o['group'] !== 'pessoal') {
                        continue;
                    }
                    if ($o['status'] === 'atraso') {
                        $late++;
                        $total += (int) ($o['amount'] ?? 0);
                    } elseif ($o['due'] !== null && $o['due'] <= $soon) {
                        $due++;
                        $total += (int) ($o['amount'] ?? 0);
                    }
                }
                if (!$late && !$due) {
                    return null;
                }
                return ['pessoal.obrigacoes', $late ? "{$late} prazo(s) do Pessoal em atraso" : "{$due} prazo(s) do Pessoal nos próximos 7 dias",
                    'Processamento e pagamento dos salários (até ao último dia útil do mês), INPS e IRPS (até ao dia 15). Veja o Calendário no Painel.', 'calendario', $late ? 'urgente' : 'atencao', ['admin', 'pessoal']];
            },
            // v0.16: Código Comercial e Código das Sociedades Comerciais (Company, Calendar)
            'estado:dados-legais' => static function () use ($db) {
                $m = Company::missing($db);
                return $m ? ['contabilidade.dados_legais', 'Faltam dados legais nos documentos da empresa', 'Em falta: ' . implode(', ', $m)
                    . '. Faturas, cartas, recibos e emails têm de os indicar (art. 169.º do Código das Sociedades Comerciais; art. 15.º do Código Comercial). Preencha em Empresa e cópias → Dados da empresa.', 'empresa', 'atencao', ['admin']] : null;
            },
            'estado:metade-capital' => static function () use ($db) {
                $h = Company::halfCapitalLoss($db);
                return $h ? ['contabilidade.metade_capital', "Capital próprio abaixo de metade do capital social ({$h['year']})",
                    'Capital próprio ' . Money::format($h['equity']) . ' CVE; capital social ' . Money::format($h['capital']) . ' CVE. A gerência tem de propor aos sócios a dissolução, a redução do capital ou novas entradas, na assembleia que aprova as contas ou nos 60 dias seguintes (art. 43.º do Código das Sociedades Comerciais).',
                    'relatorios/balanco', 'urgente', ['admin']] : null;
            },
            'estado:revisao-legal' => static function () use ($db) {
                $a = Company::auditRequired($db);
                if ($a === null) {
                    return null;
                }
                if ($a['kind'] === 'sa') {
                    return ['contabilidade.revisao_legal', 'A sociedade anónima tem de ter conselho fiscal ou fiscal único',
                        'Arts. 239.º e 222.º do Código das Sociedades Comerciais. Se já tem, marque "Tem conselho fiscal, fiscal único ou auditor certificado" nos dados da empresa.', 'empresa', 'atencao', ['admin']];
                }
                $why = [];
                if ($a['turnover_limit'] !== null && $a['turnover'] > $a['turnover_limit']) {
                    $why[] = 'volume de negócios de ' . Money::format($a['turnover']) . ' CVE (limite ' . Money::format($a['turnover_limit']) . ')';
                }
                if ($a['employees_limit'] !== null && $a['employees'] > $a['employees_limit']) {
                    $why[] = "{$a['employees']} trabalhadores (limite {$a['employees_limit']})";
                }
                return ['contabilidade.revisao_legal', "Revisão legal de contas obrigatória ({$a['year']})",
                    'Em ' . $a['year'] . ': ' . implode(' e ', $why) . '. Sem conselho fiscal ou fiscal único, a sociedade por quotas tem de designar um auditor certificado (art. 222.º, n.º 2, do Código das Sociedades Comerciais). Se já designou, marque-o nos dados da empresa.',
                    'empresa', 'atencao', ['admin']];
            },
            'estado:contas-anuais' => static function () use ($db) {
                // a mesma fonte do Painel e do Calendário, só a parte das contas anuais
                $items = array_values(array_filter(Calendar::upcoming($db, 30, null, false)['items'], static fn($o) => $o['kind'] === 'contas' && $o['due'] !== null));
                if (!$items) {
                    return null;
                }
                $late = array_filter($items, static fn($o) => $o['status'] === 'atraso');
                $o = $items[0];
                return ['contabilidade.contas_anuais', $o['label'], 'Relatório de gestão, balanço, demonstração dos resultados e anexo, assinados por todos os gerentes ou administradores (arts. 56.º a 58.º do Código Comercial; arts. 71.º e 448.º do Código das Sociedades Comerciais). Registe a aprovação em Exercícios e fecho.',
                    'exercicios', $late ? 'urgente' : 'atencao', ['admin']];
            },
            'estado:dividendos' => static function () use ($db) {
                // v0.19: dividendos deliberados e por pagar com o prazo de 30 dias perto ou ultrapassado
                $items = array_values(array_filter(Calendar::upcoming($db, 7, null, false)['items'], static fn($o) => $o['kind'] === 'dividendos' && $o['due'] !== null));
                if (!$items) {
                    return null;
                }
                $o = $items[0];
                return ['contabilidade.dividendos', $o['label'] . ' até ' . date('d/m/Y', strtotime($o['due'])), 'O crédito do sócio aos lucros vence-se 30 dias depois da deliberação (arts. 183.º, n.º 2, e 252.º, n.º 2, do Código das Sociedades Comerciais). Registe o pagamento a débito da conta 264.',
                    'socios', $o['status'] === 'atraso' ? 'urgente' : 'atencao', ['admin']];
            },
            'estado:cadeia' => static function () use ($db) {
                // v0.24: com a integridade quebrada a empresa fica bloqueada até ao relato técnico do produtor (DL 79/2020, art. 9.º)
                $c = Ledger::chainStatus($db);
                if (!$c['ok'] && !Integrity::locked($db)) {
                    Integrity::check($db);
                }
                return !Integrity::locked($db) ? null : ['contabilidade.cadeia', 'Empresa bloqueada: integridade dos dados quebrada', 'Os dados foram alterados fora do programa. A empresa fica só de leitura até ao relato técnico do produtor. Veja em Empresa e cópias → Integridade.', 'empresa', 'urgente', ['admin']];
            },
            'estado:manifestacoes' => static function () use ($db) {
                // v0.24: notas de crédito à espera de manifestação (DL 79/2020, art. 8.º, n.º 2), com mais de 15 dias
                $m = Vat::pendingManifests($db, '0000-01-01', date('Y-m-d', strtotime('-15 days')));
                $n = count($m['sales']) + count($m['purchases']);
                return $n ? ['efatura.manifestacao', "{$n} nota(s) de crédito à espera de manifestação", (count($m['sales']) ? count($m['sales']) . ' emitida(s): o IVA só se regulariza com a manifestação do cliente. ' : '')
                    . (count($m['purchases']) ? count($m['purchases']) . ' recebida(s): manifeste-se na Plataforma Eletrónica e registe a data na compra.' : ''), 'efatura', 'atencao'] : null;
            },
            'estado:comunicacao-at' => static function () use ($db) {
                // v0.24: estabelecimento e programa comunicados à AT antes de emitir (DL 79/2020, art. 13.º)
                $c = Efatura::communication($db);
                return $c['needed'] ? ['efatura.comunicacao', $c['communicated'] ? 'Dados de emissão mudaram: atualize-os na Plataforma Eletrónica' : 'Confirme a comunicação do estabelecimento e do programa à DNRE',
                    'Comunique na Plataforma Eletrónica onde emite e que programa usa, antes de emitir (DL 79/2020, art. 13.º). Depois confirme na página Fatura eletrónica → Configuração.', 'efatura/configurar', 'atencao', ['admin']] : null;
            },
            'estado:regras-novas' => static function () use ($db) {
                $p = FiscalParams::pendingRules($db);
                if (!$p) {
                    return null;
                }
                $first = min(array_column($p, 'valid_from'));
                return ['parametros.regras', count($p) . ' regra(s) fiscal(is) nova(s) por confirmar', 'A IDEIA publicou valores legais a partir de '
                    . date('d/m/Y', strtotime($first)) . '. Confirme-os (ou ignore-os) em Empresa e cópias → Parâmetros fiscais.', 'empresa',
                    $first <= date('Y-m-d', strtotime('+30 days')) ? 'atencao' : 'info', ['admin']];
            },
            'estado:rascunhos-antigos' => static function () use ($db) {
                $n = (int) $db->value("SELECT COUNT(*) FROM entries WHERE status = 'rascunho' AND date < ?", [date('Y-m-d', strtotime('-7 days'))]);
                return $n > 0 ? ['contabilidade.rascunhos', "{$n} lançamento(s) em rascunho há mais de 7 dias", 'Valide-os ou apague-os.', 'lancamentos?status=rascunho', 'info'] : null;
            },
        ];
        foreach ($checks as $key => $fn) {
            try {
                $r = $fn();
            } catch (\Throwable $e) {
                BugCatcher::notify($e, 'warning', false);
                continue;
            }
            if ($r === null) {
                self::resolve($pdo, $key);
            } else {
                self::state($pdo, $key, $r[0], $r[1], $r[2], $r[3], $r[4], $r[5] ?? null);
            }
        }
        self::cleanup($pdo);
    }

    /** Documentos fiscais por comunicar à e-Fatura (pendentes ou com erro de envio), desde a data de adesão. */
    public static function efaturaPending(Db $db): int
    {
        $types = array_keys(array_filter(Sales::TYPES, static fn($t) => $t['efatura'] !== null));
        $in = implode(',', array_map(static fn($t) => $db->pdo->quote($t), $types));
        $since = (string) $db->meta('efatura_since');
        return (int) $db->value("SELECT COUNT(*) FROM sales_docs WHERE status = 'emitido' AND type IN ($in) AND COALESCE(efatura_status, 'pendente') IN ('pendente','erro')"
            . ($since !== '' ? ' AND date >= ?' : ''), $since !== '' ? [$since] : []);
    }

    // ------------------------------------------------------------------ eventos a partir das ações da API

    /** Chamado pela API depois de uma ação bem sucedida: cria os eventos que interessam aos outros utilizadores. */
    public static function afterAction(string $action, ?Db $db, array $in, mixed $result): void
    {
        if ($db === null || Updates::locked()) {
            return;
        }
        try {
            $id = (int) ($in['id'] ?? 0);
            $who = Auth::user()['name'] ?? self::user();
            switch ($action) {
                case 'sales.issue':
                    $d = $db->one('SELECT doc_no, customer_name, total_cents FROM sales_docs WHERE id = ?', [$id]);
                    if ($d) {
                        self::userEvent($db->pdo, 'venda.emitida', "{$d['doc_no']} emitido por {$who}",
                            trim(($d['customer_name'] ?? '') . ' · ' . Money::format((int) $d['total_cents']) . ' CVE', ' ·'), "vendas/{$id}");
                    }
                    break;
                case 'purchases.register':
                    $d = $db->one('SELECT p.supplier_doc, t.name, p.total_cents FROM purchase_docs p LEFT JOIN third_parties t ON t.id = p.third_party WHERE p.id = ?', [$id]);
                    if ($d) {
                        self::userEvent($db->pdo, 'compra.registada', "Fatura de fornecedor registada por {$who}",
                            trim(($d['name'] ?? '') . ' ' . ($d['supplier_doc'] ?? '') . ' · ' . Money::format((int) $d['total_cents']) . ' CVE'), "compras/{$id}");
                    }
                    break;
                case 'payroll.post':
                    $r = $db->one('SELECT year, month FROM payroll_runs WHERE id = ?', [$id]);
                    if ($r) {
                        self::userEvent($db->pdo, 'pessoal.lancado', sprintf('Salários de %02d/%d lançados por %s', $r['month'], $r['year'], $who), null, "pessoal/processamento/{$id}");
                    }
                    break;
                case 'efatura.received_import':
                    $n = is_array($result) ? (int) ($result['created'] ?? 0) : 0;
                    if ($n > 0) {
                        self::userEvent($db->pdo, 'efatura.recebidos', "{$n} documento(s) recebido(s) no e-Fatura importados por {$who}", null, 'efatura/recebidos');
                    }
                    break;
                case 'recurring.issue':
                    $n = is_array($result) ? count((array) ($result['issued'] ?? [])) : 0;
                    if ($n > 0) {
                        self::userEvent($db->pdo, 'vendas.avencas_emitidas', "{$n} fatura(s) de avenças emitida(s) por {$who}", null, 'vendas');
                    }
                    break;
            }
        } catch (\Throwable $e) {
            BugCatcher::notify($e, 'warning', false); // uma notificação nunca faz falhar a ação
        }
    }

    /** Evento para todos (sem autor), ex.: cópia automática que falhou. Nunca lança exceções. */
    public static function companyAlert(Db $db, string $type, string $title, ?string $body, ?string $link, string $severity, ?string $key = null): void
    {
        try {
            self::event($db->pdo, $type, $title, $body, $link, $severity, $key, ['admin']);
        } catch (\Throwable) {
            // sem notificação: o erro original já foi registado
        }
    }
}
