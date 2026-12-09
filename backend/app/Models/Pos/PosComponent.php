<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;

/**
 * M-103 (Mimoo PDV): Componente (peça comprada ou embalagem) com custo em milionésimos de real.
 */
class PosComponent extends PosModel
{
    protected $table = 'pos_components';

    protected $fillable = [
        'id',
        'device_id',
        'name',
        'kind',
        'unit_cost_micro',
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
            'unit_cost_micro' => 'integer',
        ];
    }
}
