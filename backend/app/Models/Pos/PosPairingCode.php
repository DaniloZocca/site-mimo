<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;

/**
 * M-105 (Mimoo PDV): código de uso único do QR de pareamento. Guarda só o SHA-256 do código, vale 15 min
 * e é gasto pelo `POST /api/pos/devices/pair` (`used_at` + `device_id`). Gerado por `mimoo:pdv-convite`.
 */
class PosPairingCode extends PosModel
{
    protected $table = 'pos_pairing_codes';

    protected $fillable = [
        'code_hash',
        'expires_at',
        'created_at',
    ];

    protected $hidden = ['code_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'expires_at' => UtcDateTime::class,
            'used_at' => UtcDateTime::class,
            'created_at' => UtcDateTime::class,
        ];
    }
}
