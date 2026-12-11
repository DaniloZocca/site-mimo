<?php

declare(strict_types=1);

namespace App\Exceptions;

use InvalidArgumentException;

/**
 * M-105: checkpoint do pull do Mimoo PDV que o servidor não emitiu (texto alterado ou de outra versão).
 */
class InvalidPosCheckpointException extends InvalidArgumentException
{
    public function __construct()
    {
        parent::__construct('Checkpoint do sync inválido.');
    }
}
