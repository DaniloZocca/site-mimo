<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use App\Models\Pos\Concerns\AppendOnly;

/**
 * M-103 (Mimoo PDV): Operação do outbox do celular já aplicada pelo push (chave `op_id`): o push repetido responde "duplicada". Só de inserção.
 */
class PosProcessedOp extends PosModel
{
    use AppendOnly;

    protected $table = 'pos_processed_ops';

    protected $primaryKey = 'op_id';

    protected $fillable = [
        'device_id',
        'op_id',
        'entity',
        'entity_id',
        'op',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'received_at' => UtcDateTime::class,
        ];
    }
}
