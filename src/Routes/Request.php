<?php
declare(strict_types=1);

namespace Ideia\Routes;

use Ideia\Auth;
use Ideia\Companies;
use Ideia\Db;
use Ideia\ExternalBackup;
use Ideia\Notifications;
use Ideia\Revision;
use Ideia\Updates;
use Ideia\UserError;

/**
 * Pedido à API já validado (origem, sessão, perfil, empresa): a ação, o exercício e os meses pedidos, e os ajudantes
 * que as ações usam para ler parâmetros.
 */
final class Request
{
    /** Mês inicial e final (1..12) dos parâmetros from/to; valores que não são meses ficam 1 e 12. */
    public int $from;
    public int $to;

    public function __construct(public string $action, private ?Db $db, private array $in)
    {
        $this->from = self::month($in, 'from', 1);
        $this->to = self::month($in, 'to', 12);
        if ($this->from > $this->to) {
            throw new UserError('O mês inicial não pode ser depois do mês final.');
        }
    }

    /** Exercício pedido (?year=), ou o último da empresa. */
    public function year(): int
    {
        $y = self::int($this->in, 'year', (int) ($this->db?->value('SELECT MAX(year) FROM fiscal_years') ?? date('Y')));
        if ($y < 1900 || $y > 2999) {
            throw new UserError('Ano inválido.');
        }
        return $y;
    }

    /** Resultado de uma alteração do calendário: os registos afetados (nomes de trabalhadores) só para quem tem acesso ao Pessoal. */
    public static function calendarResult(array $r): array
    {
        if (!Auth::canPayroll()) {
            $r['affected'] = [];
        }
        return $r;
    }

    /** Empresa indicada em ?c= (opcional nas ações globais): a sua ligação, ou null. */
    public static function companyPdo(array $in): ?\PDO
    {
        $id = (string) ($in['c'] ?? '');
        if ($id === '' || !Companies::validId($id) || !is_file(Companies::path($id))) {
            return null;
        }
        return Companies::open($id)->pdo;
    }

    /** Contagem do sino (empresa aberta + sistema) e o resumo da atualização para a faixa de aviso. */
    public static function notificationCount(array $in, bool $refresh = true): array
    {
        $id = (string) ($in['c'] ?? '');
        $company = ['unread' => 0, 'urgent' => 0];
        if ($id !== '' && Companies::validId($id) && is_file(Companies::path($id))) {
            $db = Companies::open($id);
            if ($refresh) {
                Notifications::refreshCompany($db);
            }
            $company = Notifications::count($db->pdo);
        }
        if ($refresh) {
            ExternalBackup::syncNotification();
        }
        $system = Notifications::count(Notifications::systemPdo());
        $u = Updates::status();
        return [
            'unread' => $company['unread'] + $system['unread'], 'urgent' => $company['urgent'] + $system['urgent'],
            'empresa' => $company, 'sistema' => $system,
            'update' => ['available' => $u['available'], 'level' => $u['level'], 'version' => $u['latest']['versao'] ?? null, 'vigencia' => $u['latest']['vigencia'] ?? null,
                'resumo' => $u['latest']['resumo'] ?? null, 'expired' => $u['expired'], 'rules_expired' => $u['rules_expired'], 'locked' => $u['locked'],
                'etapa' => $u['lock']['etapa'] ?? null, 'interrupted' => $u['interrupted'], 'can_update' => $u['can_update'], 'current' => IDEIA_VERSION,
                'tried_at' => $u['tried_at'], 'enabled' => $u['enabled']],
        ];
    }

    /** Junta a revisão (aviso de conflito de edição) ao registo aberto num editor. */
    public static function withRev(Db $db, string $table, array $row): array
    {
        $row['rev'] = Revision::of($db, $table, (int) $row['id']);
        return $row;
    }

    public static function int(array $in, string $k, int $default): int
    {
        return isset($in[$k]) && $in[$k] !== '' ? (int) $in[$k] : $default;
    }

    /** Mês 1..12 nos parâmetros from/to. Valores que não são meses (ex.: datas noutras ações) ficam com o valor por omissão. */
    public static function month(array $in, string $k, int $default): int
    {
        $v = isset($in[$k]) && is_scalar($in[$k]) && preg_match('/^\d{1,2}$/', (string) $in[$k]) ? (int) $in[$k] : $default;
        return $v >= 1 && $v <= 12 ? $v : $default;
    }

    public static function upload(string $field = 'file'): array
    {
        $f = $_FILES[$field] ?? null;
        if (!$f || ($f['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
            $code = $f['error'] ?? UPLOAD_ERR_NO_FILE;
            throw new UserError($code === UPLOAD_ERR_INI_SIZE ? 'O ficheiro excede o tamanho máximo permitido pelo PHP (upload_max_filesize).' : 'Escolha um ficheiro.');
        }
        return [$f['tmp_name'], (string) $f['name'], (string) file_get_contents($f['tmp_name'])];
    }
}
