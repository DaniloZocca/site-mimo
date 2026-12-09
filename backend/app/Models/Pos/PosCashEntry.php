<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use App\Models\Pos\Concerns\AppendOnly;

/**
 * M-103 (Mimoo PDV): Lançamento de caixa (fundo de troco da feira, aporte, retirada). Só de inserção.
 */
class PosCashEntry extends PosModel
{
    use AppendOnly;

    protected $table = 'pos_cash_entries';

    protected $fillable = [
        'id',
        'device_id',
        'type',
        'amount_cents',
        'bank_account',
        'note',
        'event_id',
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
            'amount_cents' => 'integer',
        ];
    }
}
