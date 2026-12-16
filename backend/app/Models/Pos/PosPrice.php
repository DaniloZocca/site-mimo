<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M-103 (Mimoo PDV): Preço de venda de uma variação a partir de `valid_from` (preço novo = linha nova).
 */
class PosPrice extends PosModel
{
    protected $table = 'pos_price_list';

    protected $fillable = [
        'id',
        'device_id',
        'variant_id',
        'sale_price_cents',
        'valid_from',
        'valid_to',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'deleted_at' => UtcDateTime::class,
            'server_updated_at' => UtcDateTime::class,
            'sale_price_cents' => 'integer',
            'valid_from' => UtcDateTime::class,
            'valid_to' => UtcDateTime::class,
        ];
    }

    /**
     * @return BelongsTo<PosVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(PosVariant::class, 'variant_id');
    }
}
