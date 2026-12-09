<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pos;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\PosPairRequest;
use App\Services\Pos\PosDeviceTokens;
use App\Services\Pos\PosSyncTime;
use Illuminate\Http\JsonResponse;

/**
 * M-105: `POST /api/pos/devices/pair`. Troca o código do QR pelo token do aparelho, que só aparece aqui.
 */
class PosPairController extends Controller
{
    public function __invoke(PosPairRequest $request, PosDeviceTokens $tokens): JsonResponse
    {
        /** @var array{code: string, device: array{id: string, name: string, letter: string, role: string, last_sale_seq: int, created_at: string, updated_at: string}} $data */
        $data = $request->validated();
        $result = $tokens->pair($data['code'], $data['device']);

        if ($result === null) {
            return response()->json([
                'code' => 'pairing_code_invalid',
                'message' => 'Código de pareamento inválido ou vencido. Gere um QR novo no site.',
            ], 422);
        }

        if ($result === 'letter_in_use') {
            return response()->json([
                'code' => 'letter_in_use',
                'message' => 'Outro aparelho ativo já usa a letra '.$data['device']['letter'].'.',
            ], 409);
        }

        return response()->json([
            'device_id' => $result['device']->id,
            'token' => $result['token'],
            'server_time' => PosSyncTime::iso(PosSyncTime::now()),
        ], 201)->header('Cache-Control', 'no-store');
    }
}
