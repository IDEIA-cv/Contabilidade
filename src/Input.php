<?php
declare(strict_types=1);

namespace Ideia;

/** Leitura dos dados que chegam do browser (JSON ou formulário), igual em toda a aplicação. */
final class Input
{
    /**
     * Interruptor (caixa de seleção, opção sim/não): o JSON manda true/false e um formulário manda "1"/"0" ou
     * "true"/"false". Falso: em falta, vazio, false, 0, "0", "false", "off", "no", "não".
     */
    public static function flag(mixed $v): bool
    {
        if (is_string($v)) {
            return !in_array(strtolower(trim($v)), ['', '0', 'false', 'off', 'no', 'não'], true);
        }
        return is_scalar($v) && (bool) $v;
    }
}
