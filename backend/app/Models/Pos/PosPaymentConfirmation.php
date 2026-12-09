<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use App\Models\Pos\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M-103 (Mimoo PDV): Pix conferido no fechamento da feira. Só de inserção.
 */
class PosPaymentConfirmation extends PosModel
{
    use AppendOnly;

    protected $table = 'pos_payment_confirmations';

    protected $fillable = [
        'id',
        'device_id',
        'payment_id',
        'note',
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

    /**
     * @return BelongsTo<PosPayment, $this>
     */
    public function payment(): BelongsTo
    {
        return $this->belongsTo(PosPayment::class, 'payment_id');
    }
}
