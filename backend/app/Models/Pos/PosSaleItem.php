<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use App\Models\Pos\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M-103 (Mimoo PDV): Item da venda com o preço e o custo da hora (snapshot). Só de inserção.
 */
class PosSaleItem extends PosModel
{
    use AppendOnly;

    protected $table = 'pos_sale_items';

    protected $fillable = [
        'id',
        'device_id',
        'sale_id',
        'variant_id',
        'bundle_id',
        'qty',
        'unit_price_cents_snapshot',
        'unit_cost_micro_snapshot',
        'discount_cents',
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
            'qty' => 'integer',
            'unit_price_cents_snapshot' => 'integer',
            'unit_cost_micro_snapshot' => 'integer',
            'discount_cents' => 'integer',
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
     * @return BelongsTo<PosVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(PosVariant::class, 'variant_id');
    }
}
