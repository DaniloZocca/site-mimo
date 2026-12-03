<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\Customer;
use Illuminate\Support\Facades\DB;

/**
 * M-98: apaga uma conta de cliente. É o único caminho de exclusão no código (hoje: o botão "Excluir minha conta"
 * da Área do Cliente) e apaga o mesmo que o SQL do runbook manual (docs/consultas/m-41-excluir-conta-cliente.sql):
 * o cadastro, o token de "nova senha" e todas as sessões de login da conta.
 *
 * Não toca nos pedidos: eles não são ligados à conta (só ao e-mail) e ficam guardados pela obrigação fiscal e de
 * defesa do consumidor (Política de Privacidade).
 */
class CustomerAccountDeletionService
{
    public function delete(Customer $customer): void
    {
        DB::transaction(function () use ($customer): void {
            DB::table('customer_password_reset_tokens')->where('email', $customer->email)->delete();

            DB::table((string) config('session.table', 'sessions'))
                ->where('user_id', (string) $customer->getKey())
                ->delete();

            // Pela query, e não por $customer->delete(): nenhum evento do model roda e nada regrava a linha.
            Customer::whereKey($customer->getKey())->delete();
        }, attempts: 3); // MariaDB: deadlock (1213) com a gravação da sessão do mesmo cliente repete a transação.
    }
}
