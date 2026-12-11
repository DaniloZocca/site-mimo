<?php

declare(strict_types=1);

namespace App\Support;

/**
 * M-106: número digitado no painel do Mimoo PDV com mais casas que o centavo, convertido em inteiro escalado
 * sem float (regra 2): custo em micro (milionésimos de real, 6 casas), kWh por hora em milésimos (3 casas),
 * margem em pontos-base (2 casas), peso em mg (3 casas do grama) e horas de impressão (4 casas).
 *
 * Mesma regra do `MoneyInput` (M-30) para os separadores: vírgula ou ponto como decimal; milhar só junto com o
 * outro separador e em grupos de 3 ("1.234,5678" ou "1,234.5678"). Diferença: com um separador só, ele é
 * sempre o decimal ("1.234" = 1,234), porque aqui o normal é ter 3 a 6 casas. Casas demais, sinal, texto ou
 * valor acima do limite → null (o painel mostra erro em vez de arredondar).
 */
final class DecimalInput
{
    public const MICRO_PLACES = 6;

    public static function toMicro(mixed $input, int $max = PHP_INT_MAX): ?int
    {
        return self::toScaled($input, self::MICRO_PLACES, $max);
    }

    public static function toScaled(mixed $input, int $places, int $max = PHP_INT_MAX): ?int
    {
        if (is_int($input)) {
            $input = (string) $input;
        }
        if (! is_string($input)) {
            return null;
        }

        $text = trim(str_replace("\u{00A0}", ' ', $input));
        $text = trim((string) preg_replace('/^R\$/u', '', $text));
        if (preg_match('/^\d[\d.,]*$/', $text) !== 1) {
            return null;
        }

        $integerPart = $text;
        $decimals = '';
        $last = max((int) strrpos($text, ','), (int) strrpos($text, '.'));
        if ($last > 0) {
            // O último separador é o decimal; depois dele só dígitos (pelo menos um)
            $integerPart = substr($text, 0, $last);
            $separator = $text[$last];
            $decimals = substr($text, $last + 1);
            if ($decimals === '') {
                return null;
            }

            if (! ctype_digit($integerPart)) {
                $thousands = $separator === ',' ? '.' : ',';
                if (preg_match('/^\d{1,3}(?:'.preg_quote($thousands, '/').'\d{3})+$/', $integerPart) !== 1) {
                    return null;
                }
                $integerPart = str_replace($thousands, '', $integerPart);
            }
        }

        if (! ctype_digit($integerPart) || strlen($decimals) > $places) {
            return null;
        }

        $digits = ltrim($integerPart.str_pad($decimals, $places, '0'), '0');
        if ($digits === '') {
            return 0;
        }
        // Até 18 dígitos cabe no int de 64 bits sem estouro; o limite de cada campo vem depois
        if (strlen($digits) > 18) {
            return null;
        }

        $value = (int) $digits;

        return $value > $max ? null : $value;
    }

    /** Inteiro escalado → texto pt-BR sem zeros à direita e sem milhar (397700 com 6 → "0,3977"). */
    public static function format(?int $scaled, int $places): string
    {
        $scaled ??= 0;
        $negative = $scaled < 0;
        $text = str_pad((string) abs($scaled), $places + 1, '0', STR_PAD_LEFT);
        $integer = substr($text, 0, strlen($text) - $places);
        $fraction = rtrim(substr($text, strlen($text) - $places), '0');

        return ($negative ? '-' : '').$integer.($fraction === '' ? '' : ','.$fraction);
    }

    /** Horas com até 4 casas ("1,36") → segundos (4896), half-up no segundo, como o `parseHours` do app. */
    public static function hoursToSeconds(mixed $input, int $maxSeconds = 999 * 3600): ?int
    {
        $scaled = self::toScaled($input, 4);
        if ($scaled === null) {
            return null;
        }
        $seconds = intdiv($scaled * 36 * 2 + 100, 200);

        return $seconds > $maxSeconds ? null : $seconds;
    }

    /** Segundos → horas com até 4 casas, como o `formatHours` do app (a volta dá o mesmo segundo). */
    public static function secondsToHours(?int $seconds): string
    {
        $seconds ??= 0;

        return self::format(intdiv($seconds * 100 * 2 + 36, 72), 4);
    }
}
