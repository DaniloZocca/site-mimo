<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;

/**
 * M-103 (Mimoo PDV): Celular do PDV (letra do código da venda, papel, última venda). `revoked_at`, `last_seen_at`, `app_version` e `schema_version` são só do servidor.
 */
class PosDevice extends PosModel
{
    protected $table = 'pos_devices';

    protected $fillable = [
        'id',
        'device_id',
        'name',
        'letter',
        'role',
        'last_sale_seq',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    /** M-105: só o hash do token do aparelho fica no banco, e nem ele sai em JSON. */
    protected $hidden = ['token_hash'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
            'updated_at' => UtcDateTime::class,
            'deleted_at' => UtcDateTime::class,
            'revoked_at' => UtcDateTime::class,
            'last_seen_at' => UtcDateTime::class,
            'server_updated_at' => UtcDateTime::class,
            'last_sale_seq' => 'integer',
            'schema_version' => 'integer',
        ];
    }
}
