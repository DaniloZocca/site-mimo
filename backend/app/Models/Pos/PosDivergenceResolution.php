<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Casts\UtcDateTime;
use App\Models\Pos\Concerns\AppendOnly;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * M-106 (Mimoo PDV, passo 2.4): resolução de uma divergência pelo painel (a divergência não muda). Só de
 * inserção, uma por divergência; `created_at` é a hora do servidor. Fica só no servidor (fora do sync).
 */
class PosDivergenceResolution extends PosModel
{
    use AppendOnly;

    protected $table = 'pos_divergence_resolutions';

    protected $fillable = [
        'divergence_id',
        'note',
        'resolved_by',
        'created_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'created_at' => UtcDateTime::class,
        ];
    }

    /**
     * @return BelongsTo<PosDivergence, $this>
     */
    public function divergence(): BelongsTo
    {
        return $this->belongsTo(PosDivergence::class, 'divergence_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }
}
