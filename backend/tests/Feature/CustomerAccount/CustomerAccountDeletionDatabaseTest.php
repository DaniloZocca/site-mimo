<?php

declare(strict_types=1);

namespace Tests\Feature\CustomerAccount;

use App\Models\Customer;
use App\Models\Order;
use App\Services\CustomerAccountDeletionService;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * M-98 no banco de verdade (MariaDB no CI): a sessão gravada pelo próprio Laravel guarda o UUID nativo da conta
 * em `sessions.user_id` (texto); o serviço de exclusão e o SQL do runbook precisam achar essa linha.
 */
class CustomerAccountDeletionDatabaseTest extends TestCase
{
    use DatabaseTransactions;

    public function test_servico_apaga_a_sessao_gravada_pelo_laravel_e_mantem_o_pedido(): void
    {
        config(['session.driver' => 'database']);
        $customer = $this->customerWithStoredSession();
        $order = Order::factory()->create(['customer_email' => $customer->email]);

        app(CustomerAccountDeletionService::class)->delete($customer);

        $this->assertDatabaseMissing('customers', ['id' => $customer->getKey()]);
        $this->assertDatabaseMissing('sessions', ['user_id' => $customer->getKey()]);
        $this->assertDatabaseHas('orders', ['id' => $order->id]);
    }

    /**
     * O operador roda o SQL pelo phpMyAdmin, cuja conexão pode usar outra collation (utf8mb4_unicode_ci).
     */
    public function test_sql_do_runbook_roda_com_a_collation_do_phpmyadmin(): void
    {
        config(['session.driver' => 'database']);
        $customer = $this->customerWithStoredSession();
        $other = Customer::factory()->create(['email' => 'outra-'.uniqid().'@exemplo.com']);
        DB::table('sessions')->insert([
            'id' => 'sessao-outra-'.uniqid(),
            'user_id' => (string) $other->getKey(),
            'ip_address' => '127.0.0.1',
            'user_agent' => 'teste',
            'payload' => '',
            'last_activity' => now()->getTimestamp(),
        ]);

        if (DB::connection()->getDriverName() === 'mariadb') {
            DB::statement('SET collation_connection = utf8mb4_unicode_ci');
        }

        $sql = (string) file_get_contents(base_path('../docs/consultas/m-41-excluir-conta-cliente.sql'));
        $sql = str_replace('EMAIL_DA_CONTA', strtoupper($customer->email), $sql);
        $statements = collect(explode(';', (string) preg_replace('/^--.*$/m', '', $sql)))
            ->map(fn (string $statement): string => trim($statement))
            ->reject(fn (string $statement): bool => in_array(strtoupper($statement), ['', 'BEGIN', 'COMMIT'], true))
            ->values();

        foreach ($statements->slice(0, 3) as $statement) {
            DB::delete($statement);
        }

        $this->assertSame(0, (int) DB::selectOne($statements[3])->contas_restantes);
        $this->assertDatabaseMissing('sessions', ['user_id' => $customer->getKey()]);
        $this->assertDatabaseHas('sessions', ['user_id' => $other->getKey()]);
        $this->assertDatabaseHas('customers', ['id' => $other->getKey()]);
    }

    private function customerWithStoredSession(): Customer
    {
        $customer = Customer::factory()->create(['email' => 'exclusao-'.uniqid().'@exemplo.com']);
        $this->actingAs($customer, 'customer')->getJson('/api/conta/me')->assertOk();
        $this->assertDatabaseHas('sessions', ['user_id' => $customer->getKey()]);

        return $customer;
    }
}
