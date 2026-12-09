<?php

declare(strict_types=1);

namespace App\Models\Pos;

use App\Exceptions\AppendOnlyViolationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * M-103: builder das tabelas de evento do Mimoo PDV (`Concerns\AppendOnly`). Inserir e ler funcionam;
 * todo update, delete, incremento, upsert e truncate em massa é recusado antes de chegar ao banco.
 *
 * @template TModel of Model
 *
 * @extends Builder<TModel>
 */
class AppendOnlyBuilder extends Builder
{
    public function update(array $values): never
    {
        $this->refuse('update');
    }

    public function delete(): never
    {
        $this->refuse('delete');
    }

    public function forceDelete(): never
    {
        $this->refuse('forceDelete');
    }

    public function increment($column, $amount = 1, array $extra = []): never
    {
        $this->refuse('increment');
    }

    public function decrement($column, $amount = 1, array $extra = []): never
    {
        $this->refuse('decrement');
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function incrementEach(array $columns, array $extra = []): never
    {
        $this->refuse('incrementEach');
    }

    /**
     * @param  array<string, float|int|numeric-string>  $columns
     * @param  array<string, mixed>  $extra
     */
    public function decrementEach(array $columns, array $extra = []): never
    {
        $this->refuse('decrementEach');
    }

    public function upsert(array $values, $uniqueBy, $update = null): never
    {
        $this->refuse('upsert');
    }

    public function touch($column = null): never
    {
        $this->refuse('touch');
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @param  array<string, mixed>|callable  $values
     */
    public function updateOrInsert(array $attributes, array|callable $values = []): never
    {
        $this->refuse('updateOrInsert');
    }

    /**
     * @param  array<string, mixed>  $values
     */
    public function updateFrom(array $values): never
    {
        $this->refuse('updateFrom');
    }

    public function truncate(): never
    {
        $this->refuse('truncate');
    }

    private function refuse(string $operation): never
    {
        throw new AppendOnlyViolationException($this->getModel()->getTable(), $operation);
    }
}
