<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Ficheiro temporário vazio, só para o utilizador do servidor. No Apache do XAMPP (Mac) a pasta temporária do PHP pode
 * ser a de outro utilizador, sem permissão de escrita: nesse caso usa a pasta "temp" dentro da pasta de dados, que não
 * é servida pela web. Quem o cria apaga-o.
 */
final class TempFile
{
    /** @param list<string>|null $dirs pastas a tentar antes da pasta de dados (nos testes) */
    public static function create(string $prefix, ?array $dirs = null): string
    {
        foreach ($dirs ?? [sys_get_temp_dir(), (string) ini_get('upload_tmp_dir')] as $dir) {
            $file = self::in($dir, $prefix);
            if ($file !== null) {
                return $file;
            }
        }
        $own = Companies::dataDir() . '/temp';
        if (!is_dir($own)) {
            @mkdir($own, 0700);
        }
        return self::in($own, $prefix)
            ?? throw new UserError('Não foi possível criar um ficheiro temporário: o servidor não consegue escrever na pasta temporária nem na pasta de dados.');
    }

    private static function in(string $dir, string $prefix): ?string
    {
        if ($dir === '' || !@is_dir($dir) || !@is_writable($dir)) {
            return null;
        }
        $file = @tempnam($dir, $prefix);
        return $file === false ? null : $file;
    }
}
