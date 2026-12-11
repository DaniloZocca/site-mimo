<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Support\DecimalInput;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * M-106 (ajuste 1 do Zocca): custo em micro digitado no painel do PDV vira inteiro sem float e sem passar
 * pelo centavo; vírgula e ponto como decimal, milhar só junto com o outro separador (regra do M-30).
 */
class PosDecimalInputTest extends TestCase
{
    /** @return array<string, array{string, int}> */
    public static function microValidos(): array
    {
        return [
            '0,3977' => ['0,3977', 397_700],
            '0.3977' => ['0.3977', 397_700],
            '1.234,5678' => ['1.234,5678', 1_234_567_800],
            '0,000001' => ['0,000001', 1],
            '1,234.5678' => ['1,234.5678', 1_234_567_800],
            '12' => ['12', 12_000_000],
            '0,9' => ['0,9', 900_000],
            '1.234' => ['1.234', 1_234_000],
            'R$ 2,50' => ['R$ 2,50', 2_500_000],
            '0' => ['0', 0],
        ];
    }

    #[DataProvider('microValidos')]
    public function test_converte_em_micro(string $digitado, int $micro): void
    {
        $this->assertSame($micro, DecimalInput::toMicro($digitado));
    }

    /** @return array<string, array{string}> */
    public static function microRecusados(): array
    {
        return [
            'sete casas (não arredonda)' => ['0,0000001'],
            'negativo' => ['-1'],
            'letras' => ['abc'],
            'vazio' => [''],
            'separador no fim' => ['5,'],
            'milhar com o mesmo separador' => ['1.234.5'],
            'grupo de milhar errado' => ['12.34,5'],
            'dois decimais' => ['1,2,3'],
        ];
    }

    #[DataProvider('microRecusados')]
    public function test_recusa_em_vez_de_adivinhar(string $digitado): void
    {
        $this->assertNull(DecimalInput::toMicro($digitado));
    }

    public function test_respeita_o_limite_do_campo(): void
    {
        $this->assertSame(100_000_000, DecimalInput::toMicro('100', 100_000_000));
        $this->assertNull(DecimalInput::toMicro('100,000001', 100_000_000));
    }

    public function test_formata_sem_perder_casas(): void
    {
        $this->assertSame('0,3977', DecimalInput::format(397_700, 6));
        $this->assertSame('0,000001', DecimalInput::format(1, 6));
        $this->assertSame('1234,5678', DecimalInput::format(1_234_567_800, 6));
        $this->assertSame('0', DecimalInput::format(0, 6));
        $this->assertSame(397_700, DecimalInput::toMicro(DecimalInput::format(397_700, 6)));
    }

    public function test_horas_em_segundos_como_o_app(): void
    {
        // Vetor do CONTEXTO §7.2 do app: Flor Passador de Linha, 1,36 h = 4896 s
        $this->assertSame(4896, DecimalInput::hoursToSeconds('1,36'));
        $this->assertSame('1,36', DecimalInput::secondsToHours(4896));
        $this->assertSame(1, DecimalInput::hoursToSeconds('0,0003')); // 1,08 s → 1
        $this->assertSame(1, DecimalInput::hoursToSeconds('0,0004')); // 1,44 s → 1
        $this->assertSame(2, DecimalInput::hoursToSeconds('0,0005')); // 1,8 s → 2
        $this->assertNull(DecimalInput::hoursToSeconds('1000'));
        foreach ([0, 1, 59, 3599, 4896, 999 * 3600] as $seconds) {
            $this->assertSame($seconds, DecimalInput::hoursToSeconds(DecimalInput::secondsToHours($seconds)));
        }
    }

    public function test_peso_e_margem(): void
    {
        $this->assertSame(6870, DecimalInput::toScaled('6,87', 3));
        $this->assertSame(3750, DecimalInput::toScaled('37,5', 2));
        $this->assertNull(DecimalInput::toScaled('6,8701', 3));
    }
}
