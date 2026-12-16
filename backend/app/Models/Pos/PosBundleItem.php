<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M-103 (Mimoo PDV): Variação que compõe um kit.
 */
class PosBundleItem extends PosModel
{
    protected $table = 'pos_bundle_items';

    protected $fillable = [
        'id',
        'device_id',
        'bundle_id',
        'variant_id',
        'qty',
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
            'qty' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<PosBundle, $this>
     */
    public function bundle(): BelongsTo
    {
        return $this->belongsTo(PosBundle::class, 'bundle_id');
    }

    /**
     * @return BelongsTo<PosVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(PosVariant::class, 'variant_id');
    }
}
