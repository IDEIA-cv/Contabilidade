<?php
declare(strict_types=1);

namespace Ideia\Import;

/** Lançada no fim de uma pré-visualização para anular a transação: nada do que se experimentou fica gravado. */
final class PreviewDone extends \RuntimeException
{
}
