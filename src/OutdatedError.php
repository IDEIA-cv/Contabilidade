<?php
declare(strict_types=1);

namespace Ideia;

/** Ação fiscal numa versão que já não conhece uma regra em vigor: a interface pede confirmação e repete o pedido. */
final class OutdatedError extends UserError
{
}
