<?php

declare(strict_types=1);

namespace App\Exceptions;

use LogicException;

/**
 * M-103: tentativa de alterar ou apagar um registro de uma tabela só de inserção do Mimoo PDV (venda,
 * pagamento, estorno, movimentação de estoque...). Estorno e ajuste são registros novos.
 */
class AppendOnlyViolationException extends LogicException
{
    public function __construct(string $table, string $operation)
    {
        parent::__construct(
            "A tabela {$table} é só de inserção: {$operation} não é permitido (estorno e ajuste são registros novos)."
        );
    }
}
