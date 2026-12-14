<?php
declare(strict_types=1);

namespace Ideia;

/**
 * Peças comuns das páginas para imprimir (faturas, recibos, cartas, contas): a barra "Fechar / Imprimir" e o único
 * script que estas páginas têm. Os botões não usam onclick: o script liga-os pelos atributos data-print e data-close e,
 * com ?autoprint=1 no endereço (ou data-autoprint no script), abre logo a janela de impressão. Assim a política de segurança das páginas (Download)
 * só deixa correr este script (pelo seu hash), e nunca código que viesse nos dados.
 */
final class PrintPage
{
    public const SCRIPT_BODY = "document.querySelectorAll('[data-print]').forEach((b) => b.addEventListener('click', () => window.print()));"
        . "document.querySelectorAll('[data-close]').forEach((b) => b.addEventListener('click', () => window.close()));"
        . "if ('autoprint' in document.currentScript.dataset || /[?&]autoprint=1/.test(location.search)) addEventListener('load', () => setTimeout(() => window.print(), 300));";

    /** Script da página: vai no fim do <body> (os botões já existem quando corre). Com $autoprint abre logo a impressão. */
    public static function script(bool $autoprint = false): string
    {
        return '<script' . ($autoprint ? ' data-autoprint' : '') . '>' . self::SCRIPT_BODY . '</script>';
    }

    /** Barra do topo (não sai na impressão). */
    public static function bar(): string
    {
        return '<div class="bar"><button type="button" data-close>Fechar</button><button type="button" class="primary" data-print>Imprimir / guardar PDF</button></div>';
    }

    /** Botão simples de imprimir (recibos de vencimento e declarações). */
    public static function button(): string
    {
        return '<p class="np"><button type="button" data-print>Imprimir / guardar PDF</button></p>';
    }

    /** Valor para script-src da política de segurança: só o script acima. */
    public static function cspHash(): string
    {
        return "'sha256-" . base64_encode(hash('sha256', self::SCRIPT_BODY, true)) . "'";
    }
}
