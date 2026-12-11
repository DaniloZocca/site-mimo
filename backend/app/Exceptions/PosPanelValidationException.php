<?php

declare(strict_types=1);

namespace App\Exceptions;

use InvalidArgumentException;

/**
 * M-106: gravação do painel do Mimoo PDV que não passa nas regras do sync (`PosSyncSchema`). Leva só os
 * nomes dos campos, nunca os valores.
 */
class PosPanelValidationException extends InvalidArgumentException
{
    /**
     * @param  list<string>  $fields
     */
    public function __construct(public readonly array $fields)
    {
        parent::__construct('Campos inválidos: '.implode(', ', $fields).'.');
    }
}
