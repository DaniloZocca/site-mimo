<?php

declare(strict_types=1);

namespace App\Rules;

use App\Support\DecimalInput;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;

/**
 * M-106: campo do painel do Mimoo PDV com até N casas decimais (custo em micro, kWh, margem, peso, horas).
 */
class ValidDecimalInput implements ValidationRule
{
    public function __construct(private readonly int $places, private readonly int $max) {}

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (DecimalInput::toScaled($value, $this->places, $this->max) === null) {
            $fail("Valor inválido. Use vírgula ou ponto para as casas decimais (até {$this->places}), sem sinal, até ".DecimalInput::format($this->max, $this->places).'.');
        }
    }
}
