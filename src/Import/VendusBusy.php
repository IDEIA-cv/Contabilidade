<?php
declare(strict_types=1);

namespace Ideia\Import;

use Ideia\UserError;

/** O Vendus atingiu o limite de pedidos: é preciso esperar $wait segundos e repetir. */
final class VendusBusy extends UserError
{
    public function __construct(public int $wait)
    {
        parent::__construct("O Vendus pediu para esperar {$wait} segundos (limite de pedidos).");
    }
}
