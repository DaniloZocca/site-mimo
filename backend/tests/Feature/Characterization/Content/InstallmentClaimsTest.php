<?php

declare(strict_types=1);

namespace Tests\Feature\Characterization\Content;

use Normalizer;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * M-90: no Mercado Pago da loja ("parcelado cliente"), de 2x em diante o juro é pago pelo cliente. A loja não pode
 * prometer parcelamento "sem juros" (art. 37 do CDC). Reprova "sem juros" em tudo o que o cliente vê na loja (src/).
 * Os arquivos podem ter acentos decompostos (NFD); o texto é comparado sem acento e em minúsculas.
 */
#[Group('characterization')]
class InstallmentClaimsTest extends TestCase
{
    private const FORBIDDEN = '/sem\s+juros/u';

    public function test_loja_nao_promete_parcelamento_sem_juros(): void
    {
        $root = dirname(__DIR__, 5);
        $violations = [];
        $checked = 0;

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("{$root}/src", RecursiveDirectoryIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            if (! in_array(strtolower($file->getExtension()), ['js', 'jsx', 'ts', 'tsx', 'html', 'json'], true)) {
                continue;
            }
            $checked++;
            foreach (preg_split('/\R/', (string) file_get_contents($file->getPathname())) as $index => $line) {
                if (preg_match(self::FORBIDDEN, self::plain($line)) === 1) {
                    $violations[] = substr($file->getPathname(), strlen($root) + 1).':'.($index + 1);
                }
            }
        }

        $this->assertGreaterThan(30, $checked, 'O teste não achou os arquivos da loja.');
        $this->assertSame([], $violations, 'Parcelamento "sem juros" prometido na loja (M-90): '.implode(', ', $violations));
    }

    public function test_o_teste_reconhece_a_promessa_com_acento_decomposto(): void
    {
        $this->assertSame(1, preg_match(self::FORBIDDEN, self::plain('em até 3x de R$ 29,97 Sem Juros')));
        $this->assertSame(1, preg_match(self::FORBIDDEN, self::plain((string) Normalizer::normalize('3x sem juros', Normalizer::FORM_D))));
        $this->assertSame(0, preg_match(self::FORBIDDEN, self::plain('no cartão, em até 6x com juros')));
    }

    private static function plain(string $line): string
    {
        $decomposed = (string) Normalizer::normalize($line, Normalizer::FORM_D);

        return mb_strtolower((string) preg_replace('/\p{Mn}+/u', '', $decomposed));
    }
}
