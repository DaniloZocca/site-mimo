<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * M-103 (Mimoo PDV): Kit com preço próprio.
 */
class PosBundle extends PosModel
{
    protected $table = 'pos_bundles';

    protected $fillable = [
        'id',
        'device_id',
        'name',
        'price_cents',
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
            'price_cents' => 'integer',
        ];
    }

    /**
     * @return HasMany<PosBundleItem, $this>
     */
    public function items(): HasMany
    {
        return $this->hasMany(PosBundleItem::class, 'bundle_id');
    }
}
