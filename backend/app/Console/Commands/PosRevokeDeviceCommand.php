<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Pos\PosDevice;
use App\Services\Pos\PosPanel;
use App\Services\Pos\PosSyncTime;
use Illuminate\Console\Command;

/**
 * M-105 (Mimoo PDV): bloqueia o sync de um celular (perdido, trocado) até o painel do passo 2.4. O token
 * deixa de valer na hora (401 `device_revoked`); as vendas que ele já mandou continuam no servidor.
 * Para voltar a usar o aparelho, gere um convite novo e pareie de novo.
 */
class PosRevokeDeviceCommand extends Command
{
    protected $signature = 'mimoo:pdv-revogar {aparelho : letra (A, B…) ou id do aparelho}';

    protected $description = 'Bloqueia o sync de um celular do Mimoo PDV (o token deixa de valer).';

    public function handle(): int
    {
        $key = (string) $this->argument('aparelho');
        $devices = PosDevice::query()
            ->whereNull('revoked_at')
            ->whereKeyNot(PosPanel::PANEL_DEVICE_ID) // M-106: o painel não é aparelho bloqueável
            ->where(fn ($q) => $q->whereKey($key)->orWhere('letter', strtoupper($key)))
            ->get();

        if ($devices->count() !== 1) {
            $this->error($devices->isEmpty()
                ? 'Nenhum aparelho ativo com essa letra ou id.'
                : 'Mais de um aparelho ativo com essa letra: use o id.');

            return self::FAILURE;
        }

        /** @var PosDevice $device */
        $device = $devices->first();
        $device->forceFill(['revoked_at' => PosSyncTime::now()])->save();
        $this->info("Aparelho {$device->letter} ({$device->name}) bloqueado.");

        return self::SUCCESS;
    }
}
