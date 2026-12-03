<?php

declare(strict_types=1);

namespace Tests\Feature\CustomerAccount;

use App\Models\Customer;
use App\Models\Order;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;

/**
 * M-98 (parte A): o cliente exclui a própria conta pela Área do Cliente, confirmando a senha.
 * Apaga cadastro, token de nova senha e todas as sessões da conta; os pedidos com o mesmo e-mail ficam.
 */
class CustomerAccountDeletionTest extends CharacterizationTestCase
{
    private const WRONG_PASSWORD = 'A senha não confere. Confira e tente de novo.';

    public function test_senha_certa_apaga_conta_token_e_todas_as_sessoes_dela_e_desloga(): void
    {
        $ana = $this->loggedIn('ana@exemplo.com');
        $bia = Customer::factory()->create(['email' => 'bia@exemplo.com']);

        foreach (['ana@exemplo.com', 'bia@exemplo.com'] as $email) {
            DB::table('customer_password_reset_tokens')->insert(['email' => $email, 'token' => Str::random(60), 'created_at' => now()]);
        }
        $this->insertSession('sessao-ana-celular', (string) $ana->id);
        $this->insertSession('sessao-ana-notebook', (string) $ana->id);
        $this->insertSession('sessao-bia', (string) $bia->id);
        $this->insertSession('sessao-admin', '1');
        $this->insertSession('sessao-visitante', null);

        $this->deleteJson('/api/conta', ['password' => 'gatinho123'])->assertNoContent();

        $this->assertDatabaseMissing('customers', ['id' => $ana->id]);
        $this->assertDatabaseMissing('customer_password_reset_tokens', ['email' => 'ana@exemplo.com']);
        $this->assertSame(0, DB::table('sessions')->where('user_id', (string) $ana->id)->count());

        $this->assertDatabaseHas('customers', ['id' => $bia->id]);
        $this->assertDatabaseHas('customer_password_reset_tokens', ['email' => 'bia@exemplo.com']);
        foreach (['sessao-bia', 'sessao-admin', 'sessao-visitante'] as $session) {
            $this->assertDatabaseHas('sessions', ['id' => $session]);
        }

        $this->assertGuest('customer');
        $this->getJson('/api/conta/me')->assertStatus(401);
    }

    public function test_conta_com_lembrar_de_mim_nao_volta_depois_de_excluida(): void
    {
        $ana = Customer::factory()->create(['email' => 'ana@exemplo.com', 'password' => 'gatinho123']);
        $this->postJson('/api/conta/login', ['email' => 'ana@exemplo.com', 'password' => 'gatinho123', 'remember' => true])->assertOk();
        $this->assertNotEmpty($ana->fresh()->remember_token);

        $this->deleteJson('/api/conta', ['password' => 'gatinho123'])->assertNoContent();

        $this->assertSame(0, Customer::count());
    }

    public function test_pedidos_com_o_mesmo_email_ficam_iguais(): void
    {
        $this->loggedIn('ana@exemplo.com');
        $order = Order::factory()->create(['customer_email' => 'Ana@Exemplo.com']);
        $before = DB::table('orders')->where('id', $order->id)->first();

        $this->deleteJson('/api/conta', ['password' => 'gatinho123'])->assertNoContent();

        $this->assertEquals($before, DB::table('orders')->where('id', $order->id)->first());
    }

    public function test_senha_errada_da_422_e_nao_apaga_nada(): void
    {
        $ana = $this->loggedIn('ana@exemplo.com');

        $this->deleteJson('/api/conta', ['password' => 'outra1234'])
            ->assertStatus(422)
            ->assertJsonPath('errors.password.0', self::WRONG_PASSWORD);

        $this->assertDatabaseHas('customers', ['id' => $ana->id]);
        $this->assertAuthenticatedAs($ana, 'customer');
    }

    public function test_sem_senha_da_422_com_mensagem_propria(): void
    {
        $this->loggedIn('ana@exemplo.com');

        $this->deleteJson('/api/conta', [])
            ->assertStatus(422)
            ->assertJsonPath('errors.password.0', 'Digite sua senha para confirmar.');

        $this->assertSame(1, Customer::count());
    }

    public function test_sem_login_da_401(): void
    {
        Customer::factory()->create(['email' => 'ana@exemplo.com', 'password' => 'gatinho123']);

        $this->deleteJson('/api/conta', ['password' => 'gatinho123'])->assertStatus(401);

        $this->assertSame(1, Customer::count());
    }

    public function test_sem_token_csrf_da_419(): void
    {
        $this->app->bind(PreventRequestForgery::class, fn (Application $app) => new class($app, $app->make(Encrypter::class)) extends PreventRequestForgery
        {
            protected function runningUnitTests(): bool
            {
                return false;
            }
        });
        $ana = Customer::factory()->create(['password' => 'gatinho123']);

        $this->actingAs($ana, 'customer')
            ->deleteJson('/api/conta', ['password' => 'gatinho123'])
            ->assertStatus(419);

        $this->assertDatabaseHas('customers', ['id' => $ana->id]);
    }

    public function test_sexta_tentativa_no_mesmo_minuto_da_429_mesmo_com_a_senha_certa(): void
    {
        $ana = $this->loggedIn('ana@exemplo.com');

        foreach (range(1, 5) as $ignored) {
            $this->deleteJson('/api/conta', ['password' => 'errada1234'])->assertStatus(422);
        }

        $this->deleteJson('/api/conta', ['password' => 'gatinho123'])->assertStatus(429);
        $this->assertDatabaseHas('customers', ['id' => $ana->id]);
    }

    public function test_depois_de_excluir_o_mesmo_email_cria_uma_conta_nova(): void
    {
        $ana = $this->loggedIn('ana@exemplo.com');
        $this->deleteJson('/api/conta', ['password' => 'gatinho123'])->assertNoContent();

        $this->postJson('/api/conta/register', [
            'name' => 'Ana de Novo',
            'email' => 'ana@exemplo.com',
            'password' => 'novasenha123',
            'password_confirmation' => 'novasenha123',
        ])->assertStatus(202);

        $nova = Customer::where('email', 'ana@exemplo.com')->firstOrFail();
        $this->assertNotSame((string) $ana->id, (string) $nova->id);
        $this->assertNull($nova->email_verified_at);
    }

    public function test_log_nao_leva_email_nome_nem_id_da_conta(): void
    {
        $ana = $this->loggedIn('ana@exemplo.com');
        Log::spy();

        $this->deleteJson('/api/conta', ['password' => 'gatinho123'])->assertNoContent();

        Log::shouldHaveReceived('info')->once()->withArgs(function (string $message, array $context) use ($ana): bool {
            $dump = $message.json_encode($context);

            return $message === 'Conta de cliente excluída.'
                && $context === ['motivo' => 'pedido_do_cliente']
                && ! str_contains($dump, 'ana@exemplo.com')
                && ! str_contains($dump, (string) $ana->name)
                && ! str_contains($dump, (string) $ana->id);
        });
    }

    private function loggedIn(string $email): Customer
    {
        $customer = Customer::factory()->create(['email' => $email, 'password' => 'gatinho123']);
        $this->postJson('/api/conta/login', ['email' => $email, 'password' => 'gatinho123'])->assertOk();

        return $customer;
    }

    private function insertSession(string $id, ?string $userId): void
    {
        DB::table('sessions')->insert([
            'id' => $id,
            'user_id' => $userId,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'teste',
            'payload' => '',
            'last_activity' => now()->getTimestamp(),
        ]);
    }
}
