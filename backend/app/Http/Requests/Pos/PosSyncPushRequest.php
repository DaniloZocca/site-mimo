<?php

declare(strict_types=1);

namespace App\Http\Requests\Pos;

use App\Models\Pos\PosDevice;
use App\Services\Pos\PosSyncSchema;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * M-105: envelope do `POST /api/pos/sync/push` (CONTEXTO §11 do app). Só confere a forma do lote; cada
 * operação é validada pelo `PosSyncPushService`, que recusa uma a uma sem derrubar o lote.
 */
class PosSyncPushRequest extends FormRequest
{
    public const MAX_OPS = 200;

    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'device_id' => ['required', 'string'],
            'ops' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_OPS],
            'ops.*' => ['required', 'array'],
            'ops.*.op_id' => ['required', PosSyncSchema::ULID],
            'ops.*.entity' => ['required', 'string', 'max:40'],
            'ops.*.entity_id' => ['required', PosSyncSchema::ULID],
            'ops.*.op' => ['required', Rule::in(['insert', 'update', 'delete'])],
            'ops.*.created_at' => ['required', PosSyncSchema::ISO],
            'ops.*.payload' => ['required', 'array'],
            'ops.*.base_server_updated_at' => ['nullable', PosSyncSchema::ISO],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['*' => 'Lote do sync inválido.'];
    }

    public function device(): PosDevice
    {
        /** @var PosDevice $device */
        $device = $this->attributes->get('pos_device');

        return $device;
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [
            function (\Illuminate\Validation\Validator $validator): void {
                if ($this->input('device_id') !== $this->device()->id) {
                    $validator->errors()->add('device_id', 'O lote é de outro aparelho.');
                }
            },
        ];
    }

    protected function failedValidation(Validator $validator): never
    {
        $mismatch = $validator->errors()->has('device_id') && $this->filled('device_id');

        throw new HttpResponseException(response()->json([
            'code' => $mismatch ? 'device_mismatch' : 'invalid_batch',
            'message' => $mismatch ? 'O lote é de outro aparelho.' : 'Lote do sync inválido.',
            'fields' => array_keys($validator->errors()->toArray()),
        ], $mismatch ? 403 : 422));
    }
}
