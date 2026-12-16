<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Pos\PosDeviceTokens;
use App\Services\Pos\PosSyncTime;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * M-105 (Mimoo PDV): autentica o celular pelo token do aparelho (`Authorization: Bearer`) e exige os
 * cabeçalhos do sync (CONTEXTO §11 do app): `X-Device-Id` igual ao dono do token, `X-App-Version` e
 * `X-Schema-Version`. Grava `last_seen_at`, `app_version` e `schema_version` (sem mexer no
 * `server_updated_at`, que é a versão do cadastro). O aparelho fica em `$request->attributes['pos_device']`.
 */
final class AuthenticatePosDevice
{
    public function __construct(private readonly PosDeviceTokens $tokens) {}

    public function handle(Request $request, Closure $next): Response
    {
        $token = $request->bearerToken();
        if ($token === null || $token === '') {
            return $this->error(401, 'device_token_required', 'Este aparelho não está pareado com o site.');
        }

        $device = $this->tokens->findByToken($token);
        if ($device === null) {
            return $this->error(401, 'device_token_invalid', 'Token do aparelho inválido. Pareie o aparelho de novo.');
        }
        if ($device->revoked_at !== null || $device->deleted_at !== null) {
            return $this->error(401, 'device_revoked', 'Este aparelho foi bloqueado no site.');
        }

        if ($request->header('X-Device-Id') !== $device->id) {
            return $this->error(403, 'device_mismatch', 'O aparelho do cabeçalho não é o dono do token.');
        }

        $appVersion = (string) $request->header('X-App-Version', '');
        $schemaVersion = (string) $request->header('X-Schema-Version', '');
        if ($appVersion === '' || strlen($appVersion) > 30 || preg_match('/^\d{1,5}$/', $schemaVersion) !== 1) {
            return $this->error(400, 'sync_headers_required', 'Faltam os cabeçalhos X-App-Version e X-Schema-Version.');
        }

        $device->forceFill([
            'last_seen_at' => PosSyncTime::now(),
            'app_version' => $appVersion,
            'schema_version' => (int) $schemaVersion,
        ])->save();

        $request->attributes->set('pos_device', $device);

        return $next($request);
    }

    private function error(int $status, string $code, string $message): JsonResponse
    {
        return response()->json(['code' => $code, 'message' => $message], $status);
    }
}
