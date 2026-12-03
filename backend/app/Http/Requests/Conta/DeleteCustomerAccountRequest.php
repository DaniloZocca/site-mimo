<?php

declare(strict_types=1);

namespace App\Http\Requests\Conta;

use Illuminate\Foundation\Http\FormRequest;

/**
 * M-98: "Excluir minha conta" pede a senha da conta de novo.
 */
class DeleteCustomerAccountRequest extends FormRequest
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
            'password' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'password.required' => 'Digite sua senha para confirmar.',
            'password.string' => 'Digite sua senha para confirmar.',
            'password.max' => 'A senha não confere. Confira e tente de novo.',
        ];
    }
}
