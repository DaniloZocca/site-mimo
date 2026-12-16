<?php

declare(strict_types=1);

namespace App\Http\Requests\Pos;

use App\Services\Pos\PosPanel;
use App\Services\Pos\PosSyncSchema;
use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\Rule;

/**
 * M-105: pareamento do celular pelo QR (`POST /api/pos/devices/pair`): o código do convite e a linha
 * `devices` do próprio aparelho, como o app a guarda.
 */
class PosPairRequest extends FormRequest
{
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
            'code' => ['required', 'string', 'max:64'],
            'device' => ['required', 'array'],
            // M-106: o id fixo do painel não pareia
            'device.id' => ['required', PosSyncSchema::ULID, Rule::notIn([PosPanel::PANEL_DEVICE_ID])],
            'device.name' => ['required', 'string', 'max:100'],
            'device.letter' => ['required', 'string', 'regex:/^[A-Z]$/'],
            'device.role' => ['required', Rule::in(['owner', 'helper'])],
            'device.last_sale_seq' => ['required', 'integer:strict', 'min:0'],
            'device.created_at' => ['required', PosSyncSchema::ISO],
            'device.updated_at' => ['required', PosSyncSchema::ISO],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'code.required' => 'Leia o QR de pareamento do site.',
            '*' => 'Dados do aparelho inválidos.',
        ];
    }

    protected function failedValidation(Validator $validator): never
    {
        throw new HttpResponseException(response()->json([
            'code' => 'invalid_request',
            'message' => 'Dados do pareamento inválidos.',
            'fields' => array_keys($validator->errors()->toArray()),
        ], 422));
    }
}
