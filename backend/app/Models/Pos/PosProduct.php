<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * M-103 (Mimoo PDV): Produto do catálogo do PDV (separado de `products` da loja).
 */
class PosProduct extends PosModel
{
    protected $table = 'pos_products';

    protected $fillable = [
        'id',
        'device_id',
        'code',
        'name',
        'short_name',
        'category',
        'tags',
        'photo_path',
        'status',
        'sort_order',
        'note',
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
            'tags' => 'array',
            'sort_order' => 'integer',
        ];
    }

    /**
     * @return HasMany<PosVariant, $this>
     */
    public function variants(): HasMany
    {
        return $this->hasMany(PosVariant::class, 'product_id');
    }
}
