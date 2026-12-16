<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M-103 (Mimoo PDV): Componente usado numa variação (quantidade por unidade).
 */
class PosVariantComponent extends PosModel
{
    protected $table = 'pos_variant_components';

    protected $fillable = [
        'id',
        'device_id',
        'variant_id',
        'component_id',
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
     * @return BelongsTo<PosVariant, $this>
     */
    public function variant(): BelongsTo
    {
        return $this->belongsTo(PosVariant::class, 'variant_id');
    }

    /**
     * @return BelongsTo<PosComponent, $this>
     */
    public function component(): BelongsTo
    {
        return $this->belongsTo(PosComponent::class, 'component_id');
    }
}
