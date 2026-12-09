<?php

declare(strict_types=1);

namespace App\Models\Pos\Concerns;

use App\Exceptions\AppendOnlyViolationException;
use App\Models\Pos\AppendOnlyBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;

/**
 * M-103: tabela de evento do Mimoo PDV, só de inserção (o mesmo que os gatilhos fazem no SQLite do
 * celular). Recusa alterar e apagar pelo model (eventos `updating`/`deleting`, `touch`) e em massa pelo
 * builder (`AppendOnlyBuilder`). O que passa por fora do Eloquent (`DB::table`, `toBase()`) não é
 * coberto: não use nas tabelas `pos_*` de evento.
 *
 * @mixin Model
 */
trait AppendOnly
{
    public static function bootAppendOnly(): void
    {
        static::updating(function (Model $model): never {
            throw new AppendOnlyViolationException($model->getTable(), 'update');
        });

        static::deleting(function (Model $model): never {
            throw new AppendOnlyViolationException($model->getTable(), 'delete');
        });
    }

    /**
     * @param  Builder  $query
     */
    public function newEloquentBuilder($query): AppendOnlyBuilder
    {
        return new AppendOnlyBuilder($query);
    }

    /**
     * Sem `updated_at` o Eloquent ignoraria o `touch()` em silêncio; aqui ele é recusado como os outros.
     *
     * @param  string|null  $attribute
     */
    public function touch($attribute = null): never
    {
        throw new AppendOnlyViolationException($this->getTable(), 'touch');
    }
}
