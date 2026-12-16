<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M-103 (Mimoo PDV): Local de estoque: o Ateliê, uma feira ou um aparelho.
 */
class PosStockLocation extends PosModel
{
    protected $table = 'pos_stock_locations';

    protected $fillable = [
        'id',
        'device_id',
        'type',
        'name',
        'event_id',
        'holder_device_id',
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
     * @return BelongsTo<PosEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(PosEvent::class, 'event_id');
    }
}
