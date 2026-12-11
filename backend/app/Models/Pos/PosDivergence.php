<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use App\Models\Pos\Concerns\AppendOnly;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * M-105 (Mimoo PDV): fato que o celular registrou offline e o servidor aceitou, mas que contraria o que o
 * servidor sabe (saldo negativo, segunda feira aberta no mesmo aparelho, venda em feira já fechada). Fica
 * para o painel resolver (passo 2.4). Só de inserção; `created_at` é a hora do servidor.
 */
class PosDivergence extends PosModel
{
    use AppendOnly;

    public const NEGATIVE_STOCK = 'negative_stock';

    public const SECOND_OPEN_EVENT = 'second_open_event';

    public const SALE_IN_CLOSED_EVENT = 'sale_in_closed_event';

    protected $table = 'pos_divergences';

    protected $fillable = [
        'device_id',
        'kind',
        'entity',
        'entity_id',
        'op_id',
        'detail',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'detail' => 'array',
            'created_at' => UtcDateTime::class,
        ];
    }

    /**
     * M-106: a resolução do painel (no máximo uma; a divergência em si não muda).
     *
     * @return HasOne<PosDivergenceResolution, $this>
     */
    public function resolution(): HasOne
    {
        return $this->hasOne(PosDivergenceResolution::class, 'divergence_id');
    }

    /**
     * @return BelongsTo<PosDevice, $this>
     */
    public function device(): BelongsTo
    {
        return $this->belongsTo(PosDevice::class, 'device_id');
    }
}
