<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use App\Models\Pos\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * M-103 (Mimoo PDV): Venda registrada no celular (`V-A-0042`). Só de inserção: o estorno é um `PosSaleVoid`.
 */
class PosSale extends PosModel
{
    use AppendOnly;

    protected $table = 'pos_sales';

    protected $fillable = [
        'id',
        'device_id',
        'short_code',
        'event_id',
        'customer_origin',
        'subtotal_cents',
        'discount_cents',
        'total_cents',
        'discount_reason',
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
            'subtotal_cents' => 'integer',
            'discount_cents' => 'integer',
            'total_cents' => 'integer',
        ];
    }

    /**
     * @return HasMany<PosSaleItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PosSaleItem::class, 'sale_id');
    }

    /**
     * @return HasMany<PosPayment, $this>
     */
    public function payments(): HasMany
    {
        return $this->hasMany(PosPayment::class, 'sale_id');
    }

    /**
     * @return HasOne<PosSaleVoid, $this>
     */
    public function void(): HasOne
    {
        return $this->hasOne(PosSaleVoid::class, 'sale_id');
    }

    /**
     * @return BelongsTo<PosEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(PosEvent::class, 'event_id');
    }
}
