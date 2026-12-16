<?php

declare(strict_types=1);

namespace App\Casts;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Database\Eloquent\Model;
use InvalidArgumentException;

/**
 * M-103: datas das tabelas `pos_*` sempre em UTC com milissegundos, qualquer que seja o `app.timezone`.
 * Aceita o texto ISO-8601 que o celular grava (`2026-12-12T16:00:00.123Z`) e grava `Y-m-d H:i:s.v`.
 *
 * @implements CastsAttributes<CarbonImmutable, CarbonImmutable|DateTimeInterface|string>
 */
final class UtcDateTime implements CastsAttributes
{
    private const STORAGE_FORMAT = 'Y-m-d H:i:s.v';

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?CarbonImmutable
    {
        if ($value === null) {
            return null;
        }

        return CarbonImmutable::parse((string) $value, 'UTC')->utc();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): ?string
    {
        if ($value === null) {
            return null;
        }

        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value)->utc()->format(self::STORAGE_FORMAT);
        }

        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("Data inválida em {$key}.");
        }

        // Texto sem fuso (como o banco devolve) é UTC; com "Z" ou deslocamento, converte para UTC
        return CarbonImmutable::parse($value, 'UTC')->utc()->format(self::STORAGE_FORMAT);
    }
}
