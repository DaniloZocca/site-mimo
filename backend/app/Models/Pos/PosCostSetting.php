<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;

/**
 * M-103 (Mimoo PDV): Parâmetros de custo versionados por `valid_from` (nova versão em vez de editar a vigente).
 */
class PosCostSetting extends PosModel
{
    protected $table = 'pos_cost_settings';

    protected $fillable = [
        'id',
        'device_id',
        'kwh_price_micro',
        'printer_kwh_per_hour_milli',
        'labor_per_hour_cents',
        'default_margin_bp',
        'valid_from',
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
            'kwh_price_micro' => 'integer',
            'printer_kwh_per_hour_milli' => 'integer',
            'labor_per_hour_cents' => 'integer',
            'default_margin_bp' => 'integer',
            'valid_from' => UtcDateTime::class,
        ];
    }
}
