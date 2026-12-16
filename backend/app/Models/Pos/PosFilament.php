<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M-103 (Mimoo PDV): Filamento (marca + cor) com o preço por kg.
 */
class PosFilament extends PosModel
{
    protected $table = 'pos_filaments';

    protected $fillable = [
        'id',
        'device_id',
        'material_id',
        'brand',
        'color',
        'price_per_kg_cents',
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
            'price_per_kg_cents' => 'integer',
            'active' => 'boolean',
        ];
    }

    /**
     * @return BelongsTo<PosMaterial, $this>
     */
    public function material(): BelongsTo
    {
        return $this->belongsTo(PosMaterial::class, 'material_id');
    }
}
