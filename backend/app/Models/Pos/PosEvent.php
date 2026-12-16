<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * M-103 (Mimoo PDV): Feira (datas, custo da banca e do deslocamento, status).
 */
class PosEvent extends PosModel
{
    protected $table = 'pos_events';

    protected $fillable = [
        'id',
        'device_id',
        'name',
        'venue',
        'city',
        'starts_on',
        'ends_on',
        'booth_cost_cents',
        'travel_cost_cents',
        'status',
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
            'booth_cost_cents' => 'integer',
            'travel_cost_cents' => 'integer',
        ];
    }

    /**
     * @return HasMany<PosSale, $this>
     */
    public function sales(): HasMany
    {
        return $this->hasMany(PosSale::class, 'event_id');
    }
}
