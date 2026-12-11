<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Pos\PosDeviceTokens;
use Illuminate\Console\Command;

/**
 * M-105 (Mimoo PDV): gera o convite de pareamento de um celular (o painel tem o mesmo em Aparelhos → Gerar convite, M-106).
 * O texto do QR é um JSON com o endereço da API e o código (uso único, 15 min). O código não vai para log.
 */
class PosPairingCodeCommand extends Command
{
    protected $signature = 'mimoo:pdv-convite';

    protected $description = 'Gera o código de pareamento (QR) de um celular do Mimoo PDV, de uso único e válido por 15 minutos.';

    public function handle(PosDeviceTokens $tokens): int
    {
        $pairing = $tokens->createPairingCode();
        $qr = json_encode([
            'v' => 1,
            'api' => rtrim((string) config('app.url'), '/').'/api/pos',
            'code' => $pairing['code'],
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $this->line('Código de pareamento: '.$pairing['code']);
        $this->line('Vale até (UTC): '.$pairing['expires_at'].' — uso único.');
        $this->line('Texto do QR: '.$qr);

        return self::SUCCESS;
    }
}
