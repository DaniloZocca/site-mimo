<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos;

use App\Rules\ValidDecimalInput;
use App\Rules\ValidMoneyInput;
use App\Support\DecimalInput;
use App\Support\MoneyInput;
use Closure;
use Filament\Forms\Components\TextInput;

/**
 * M-106: campos numéricos do painel do Mimoo PDV. O texto digitado vira inteiro sem float (regra 2): dinheiro
 * pelo `MoneyInput` (centavos) e o resto pelo `DecimalInput` (micro, milésimos, pontos-base, mg, segundos).
 * Limites iguais aos da tela de preços do app (`PRICING_LIMITS`).
 */
final class PosFields
{
    public const MAX_PRICE_CENTS = 10_000_000;

    public const MAX_KWH_PRICE_MICRO = 100_000_000;

    public const MAX_COMPONENT_MICRO = 100_000_000_000;

    public const MAX_KWH_PER_HOUR_MILLI = 100_000;

    public const MAX_LABOR_CENTS = 1_000_000;

    public const MAX_MARGIN_BP = 1_000_000;

    public const MAX_WEIGHT_MG = 10_000_000;

    public const MAX_PRINT_SECONDS = 999 * 3600;

    public static function money(string $name, string $label, int $max = self::MAX_PRICE_CENTS, bool $positive = false): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->prefix('R$')
            ->placeholder('0,00')
            ->required()
            ->formatStateUsing(fn (?int $state): string => MoneyInput::format($state))
            ->rule(new ValidMoneyInput)
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail) use ($max, $positive): void {
                $cents = MoneyInput::toCents($value);
                if ($cents !== null && ($cents < ($positive ? 1 : 0) || $cents > $max)) {
                    $fail('Valor fora do limite (de R$ '.MoneyInput::format($positive ? 1 : 0).' a R$ '.MoneyInput::format($max).').');
                }
            })
            ->dehydrateStateUsing(fn (mixed $state): ?int => MoneyInput::toCents($state))
            ->helperText('Vírgula ou ponto para os centavos (ex.: 5,50).');
    }

    /** Custo em micro (milionésimos de real, até 6 casas): nunca passa pelo centavo. */
    public static function micro(string $name, string $label, int $max): TextInput
    {
        return self::scaled($name, $label, DecimalInput::MICRO_PLACES, $max)
            ->prefix('R$')
            ->helperText('Até 6 casas depois da vírgula (ex.: 0,3977).');
    }

    public static function scaled(string $name, string $label, int $places, int $max): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->required()
            ->formatStateUsing(fn (?int $state): string => DecimalInput::format($state, $places))
            ->rule(new ValidDecimalInput($places, $max))
            ->dehydrateStateUsing(fn (mixed $state): ?int => DecimalInput::toScaled($state, $places, $max));
    }

    /** Horas com até 4 casas → segundos (como a tela "Editar custo" do app). */
    public static function hours(string $name, string $label): TextInput
    {
        return TextInput::make($name)
            ->label($label)
            ->suffix('h')
            ->required()
            ->formatStateUsing(fn (?int $state): string => DecimalInput::secondsToHours($state))
            ->rule(fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                if (DecimalInput::hoursToSeconds($value, self::MAX_PRINT_SECONDS) === null) {
                    $fail('Horas inválidas: até 4 casas depois da vírgula e no máximo 999 h.');
                }
            })
            ->dehydrateStateUsing(fn (mixed $state): ?int => DecimalInput::hoursToSeconds($state, self::MAX_PRINT_SECONDS));
    }

    public static function brl(int $cents): string
    {
        return 'R$ '.MoneyInput::format($cents);
    }
}
