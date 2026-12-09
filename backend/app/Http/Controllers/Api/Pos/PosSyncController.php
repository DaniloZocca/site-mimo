<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Pos;

use App\Exceptions\InvalidPosCheckpointException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Pos\PosSyncPushRequest;
use App\Models\Pos\PosDevice;
use App\Services\Pos\PosSyncPullService;
use App\Services\Pos\PosSyncPushService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * M-105: `POST /api/pos/sync/push` e `GET /api/pos/sync/pull` do Mimoo PDV (contrato no
 * `docs/api/pos-sync.yaml` do app).
 */
class PosSyncController extends Controller
{
    public function push(PosSyncPushRequest $request, PosSyncPushService $service): JsonResponse
    {
        /** @var list<array<string, mixed>> $ops */
        $ops = $request->validated('ops');

        return response()->json($service->push($request->device(), $ops));
    }

    public function pull(Request $request, PosSyncPullService $service): JsonResponse
    {
        $checkpoint = $request->query('checkpoint');
        $limit = $request->query('limit', (string) PosSyncPullService::MAX_LIMIT);

        if (($checkpoint !== null && ! is_string($checkpoint))
            || ! is_string($limit) || preg_match('/^\d{1,3}$/', $limit) !== 1
            || (int) $limit < 1 || (int) $limit > PosSyncPullService::MAX_LIMIT) {
            return response()->json(['code' => 'invalid_request', 'message' => 'Parâmetros do pull inválidos.'], 422);
        }

        /** @var PosDevice $device */
        $device = $request->attributes->get('pos_device');

        try {
            return response()->json($service->pull($device, $checkpoint, (int) $limit));
        } catch (InvalidPosCheckpointException) {
            return response()->json(['code' => 'invalid_checkpoint', 'message' => 'Checkpoint do sync inválido.'], 422);
        }
    }
}
