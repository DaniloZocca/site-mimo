<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * M-103 (Mimoo PDV): Material de impressão (PLA Silk, PETG...).
 */
class PosMaterial extends PosModel
{
    protected $table = 'pos_materials';

    protected $fillable = [
        'id',
        'device_id',
        'name',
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
        ];
    }

    /**
     * @return HasMany<PosFilament, $this>
     */
    public function filaments(): HasMany
    {
        return $this->hasMany(PosFilament::class, 'material_id');
    }
}
