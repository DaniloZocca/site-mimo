<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use App\Models\Pos\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M-103 (Mimoo PDV): Movimentação do livro-razão de estoque (quantidade com sinal). Saldo = soma por variação e local. Só de inserção.
 */
class PosStockMovement extends PosModel
{
    use AppendOnly;

    protected $table = 'pos_stock_movements';

    protected $fillable = [
        'id',
        'device_id',
        'variant_id',
        'location_id',
        'qty',
        'type',
        'ref_type',
        'ref_id',
        'reason',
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
        ];
    }

    /**
     * @return BelongsTo<PosVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(PosVariant::class, 'variant_id');
    }

    /**
     * @return BelongsTo<PosStockLocation, $this>
     */
    public function location(): BelongsTo
    {
        return $this->belongsTo(PosStockLocation::class, 'location_id');
    }
}
