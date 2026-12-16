<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * M-103 (Mimoo PDV): Variação vendável (SKU) com peso, tempo de impressão e montagem para o custo.
 */
class PosVariant extends PosModel
{
    protected $table = 'pos_variants';

    protected $fillable = [
        'id',
        'device_id',
        'product_id',
        'sku',
        'size',
        'color_label',
        'swatch',
        'filament_id',
        'weight_mg',
        'print_seconds',
        'assembly_minutes',
        'packaging_id',
        'barcode',
        'active',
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
            'swatch' => 'array',
            'weight_mg' => 'integer',
            'print_seconds' => 'integer',
            'assembly_minutes' => 'integer',
            'active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<PosProduct, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(PosProduct::class, 'product_id');
    }

    /**
     * @return BelongsTo<PosFilament, $this>
     */
    public function filament(): BelongsTo
    {
        return $this->belongsTo(PosFilament::class, 'filament_id');
    }

    /**
     * @return HasMany<PosPrice, $this>
     */
    public function prices(): HasMany
    {
        return $this->hasMany(PosPrice::class, 'variant_id');
    }

    /**
     * M-106: componentes da variação (painel).
     *
     * @return HasMany<PosVariantComponent, $this>
     */
    public function components(): HasMany
    {
        return $this->hasMany(PosVariantComponent::class, 'variant_id');
    }

    /**
     * @return BelongsTo<PosComponent, $this>
     */
    public function packaging(): BelongsTo
    {
        return $this->belongsTo(PosComponent::class, 'packaging_id');
    }
}
