<?php

declare(strict_types=1);

namespace App\Services\Pos;

use Carbon\CarbonImmutable;
use DateTimeInterface;

/**
 * M-105 (Mimoo PDV): relógio e formatos do sync. O servidor grava em UTC com milissegundos
 * (`received_at`, `server_updated_at`) e conversa com o celular em ISO-8601 com `Z`, como o `Clock` do app.
 */
final class PosSyncTime
{
    public const STORAGE = 'Y-m-d H:i:s.v';

    public const ISO = 'Y-m-d\TH:i:s.v\Z';

    public static function now(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC');
    }

    public static function parse(string $value): CarbonImmutable
    {
        return CarbonImmutable::parse($value, 'UTC')->utc();
    }

    public static function iso(DateTimeInterface $value): string
    {
        return CarbonImmutable::instance($value)->utc()->format(self::ISO);
    }

    public static function storage(DateTimeInterface $value): string
    {
        return CarbonImmutable::instance($value)->utc()->format(self::STORAGE);
    }

    /** Valor de coluna no formato que o celular grava (datas em ISO com `Z`). */
    public static function exportValue(mixed $value): mixed
    {
        return $value instanceof DateTimeInterface ? self::iso($value) : $value;
    }
}
