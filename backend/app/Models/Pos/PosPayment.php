<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use App\Models\Pos\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * M-103 (Mimoo PDV): Pagamento registrado (o PDV não cobra: só anota forma, valor e conta). Só de inserção.
 */
class PosPayment extends PosModel
{
    use AppendOnly;

    protected $table = 'pos_payments';

    protected $fillable = [
        'id',
        'device_id',
        'sale_id',
        'method',
        'card_type',
        'amount_cents',
        'received_cents',
        'change_cents',
        'bank_account',
        'card_brand',
        'installments',
        'external_ref',
        'status',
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
            'received_cents' => 'integer',
            'change_cents' => 'integer',
            'installments' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<PosSale, $this>
     */
    public function sale(): BelongsTo
    {
        return $this->belongsTo(PosSale::class, 'sale_id');
    }

    /**
     * @return HasOne<PosPaymentConfirmation, $this>
     */
    public function confirmation(): HasOne
    {
        return $this->hasOne(PosPaymentConfirmation::class, 'payment_id');
    }
}
