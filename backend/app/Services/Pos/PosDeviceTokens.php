<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\Pos\PosDevice;
use App\Models\Pos\PosPairingCode;
use Illuminate\Support\Facades\DB;

/**
 * M-105 (Mimoo PDV, passo 2.2): token por aparelho, sem Sanctum (decisão do Zocca).
 *
 * - Convite: código aleatório de 128 bits (base64url), de uso único, vale 15 min; só o SHA-256 vai ao banco.
 * - Token do aparelho: `random_bytes(32)` em base64url, entregue uma vez no pareamento; só o SHA-256 vai ao
 *   banco (`pos_devices.token_hash`, único). Parear de novo troca o token (o antigo deixa de valer).
 * - Revogar = `revoked_at`; o middleware recusa com 401 `device_revoked`.
 */
final class PosDeviceTokens
{
    public const PAIRING_TTL_MINUTES = 15;

    /**
     * @return array{code: string, expires_at: string}
     */
    public function createPairingCode(): array
    {
        $code = self::randomToken(16);
        $now = PosSyncTime::now();
        $expires = $now->addMinutes(self::PAIRING_TTL_MINUTES);

        PosPairingCode::query()->create([
            'code_hash' => self::hash($code),
            'expires_at' => $expires,
            'created_at' => $now,
        ]);

        return ['code' => $code, 'expires_at' => PosSyncTime::iso($expires)];
    }

    /**
     * Gasta o código e grava o aparelho com um token novo. `null` = código inválido, vencido ou usado;
     * `letter_in_use` = outra máquina ativa já usa a letra (o código não é gasto).
     *
     * @param  array{id: string, name: string, letter: string, role: string, last_sale_seq: int, created_at: string, updated_at: string}  $device
     * @return array{device: PosDevice, token: string}|'letter_in_use'|null
     */
    public function pair(string $code, array $device): array|string|null
    {
        return DB::transaction(function () use ($code, $device): array|string|null {
            $now = PosSyncTime::now();

            $pairing = PosPairingCode::query()
                ->where('code_hash', self::hash($code))
                ->whereNull('used_at')
                ->where('expires_at', '>', PosSyncTime::storage($now))
                ->first();
            if ($pairing === null) {
                return null;
            }

            // M-106: a letra do painel fica reservada mesmo antes de a linha dele existir
            $letterTaken = $device['letter'] === PosPanel::PANEL_LETTER || PosDevice::query()
                ->where('letter', $device['letter'])
                ->whereKeyNot($device['id'])
                ->whereNull('revoked_at')
                ->whereNull('deleted_at')
                ->exists();
            if ($letterTaken) {
                return 'letter_in_use';
            }

            // Update condicional: dois pareamentos simultâneos com o mesmo código, só um gasta
            $spent = PosPairingCode::query()
                ->whereKey($pairing->getKey())
                ->whereNull('used_at')
                ->update(['used_at' => PosSyncTime::storage($now), 'device_id' => $device['id']]);
            if ($spent !== 1) {
                return null;
            }

            $token = self::randomToken(32);
            $row = PosDevice::query()->find($device['id']) ?? new PosDevice([
                'id' => $device['id'],
                'device_id' => $device['id'],
                'created_at' => $device['created_at'],
            ]);
            $row->fill([
                'name' => $device['name'],
                'letter' => $device['letter'],
                'role' => $device['role'],
                'last_sale_seq' => max($device['last_sale_seq'], (int) $row->getAttribute('last_sale_seq')),
                'updated_at' => $device['updated_at'],
            ])->forceFill([
                'token_hash' => self::hash($token),
                'revoked_at' => null,
                'server_updated_at' => $now,
                'server_updated_by' => $device['id'],
            ])->save();

            return ['device' => $row, 'token' => $token];
        });
    }

    public function findByToken(string $token): ?PosDevice
    {
        return PosDevice::query()->where('token_hash', self::hash($token))->first();
    }

    public static function hash(string $secret): string
    {
        return hash('sha256', $secret);
    }

    private static function randomToken(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }
}
