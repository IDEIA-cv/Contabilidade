<?php
declare(strict_types=1);

namespace Ideia\Routes;

/**
 * Tabela das ações da API. Cada módulo (um ficheiro *Routes.php nesta pasta) devolve em routes() um array
 * 'prefixo.acao' => [marcas, function (Request $req, ?Db $db, array $in): mixed]. As marcas dizem quem pode chamar a ação
 * e como; a verificação é feita por Api antes de chamar a função.
 *
 * Para acrescentar uma ação: escreva-a no ficheiro do módulo com as marcas certas (ver docs/06-api.md) e um teste.
 * Para acrescentar um módulo: crie <Nome>Routes.php com routes() e junte a classe a Route::MODULES.
 */
final class Route
{
    /** Escrita (POST). É o caso normal: não precisa de outras marcas. */
    public const WRITE = 0;
    /** Leitura (GET): também permitida ao perfil "só leitura". */
    public const READ = 1;
    /** Só o administrador (contabilista), quando há utilizadores. */
    public const ADMIN = 2;
    /** Não precisa de empresa aberta (?c=). */
    public const GLOBAL = 4;
    /** Disponível sem sessão iniciada. */
    public const PUBLIC = 8;
    /** Sem sessão só no modo local (no servidor ficaria aberta a visitantes anónimos). */
    public const PUBLIC_LOCAL = 16;
    /** Escrita permitida também ao perfil "só leitura" (ex.: mudar a própria palavra-passe). */
    public const READONLY_OK = 32;
    /** Dados do Pessoal: exige o acesso ao Pessoal. */
    public const PAYROLL = 64;
    /** Todas as marcas juntas (para validar a tabela). */
    public const FLAGS_ALL = self::READ | self::ADMIN | self::GLOBAL | self::PUBLIC | self::PUBLIC_LOCAL | self::READONLY_OK | self::PAYROLL;

    /** Módulos da API (um ficheiro por módulo nesta pasta). */
    public const MODULES = [
        SystemRoutes::class, CompanyRoutes::class, SalesRoutes::class, PurchasesRoutes::class, EfaturaRoutes::class,
        LedgerRoutes::class, BankRoutes::class, ReportsRoutes::class, PayrollRoutes::class, StatsRoutes::class,
        CorporateRoutes::class, ImportRoutes::class,
    ];

    /** @var array<string, array{0: int, 1: \Closure}>|null */
    private static ?array $table = null;

    /** Todas as ações: nome => [marcas, função]. Uma ação repetida em dois módulos é um erro do programa. */
    public static function table(): array
    {
        if (self::$table === null) {
            $all = [];
            foreach (self::MODULES as $module) {
                foreach ($module::routes() as $action => $route) {
                    if (isset($all[$action])) {
                        throw new \LogicException("Ação da API repetida: {$action} ({$module})");
                    }
                    $all[$action] = $route;
                }
            }
            self::$table = $all;
        }
        return self::$table;
    }

    /** @return array{0: int, 1: \Closure}|null */
    public static function find(string $action): ?array
    {
        return self::table()[$action] ?? null;
    }

    public static function has(string $action, int $flag): bool
    {
        $r = self::find($action);
        return $r !== null && ($r[0] & $flag) === $flag;
    }

    /** Nomes das ações com uma marca (ex.: todas as de leitura). */
    public static function with(int $flag): array
    {
        return array_keys(array_filter(self::table(), static fn($r) => ($r[0] & $flag) === $flag));
    }
}
