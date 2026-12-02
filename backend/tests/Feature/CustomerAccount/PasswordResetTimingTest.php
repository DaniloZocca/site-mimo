<?php

declare(strict_types=1);

namespace Tests\Feature\CustomerAccount;

use App\Jobs\SendCustomerPasswordResetLink;
use App\Mail\CustomerResetPasswordMail;
use App\Models\Customer;
use Illuminate\Queue\DatabaseQueue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\CustomerAccount\Support\CountingHasher;

/**
 * M-100 (S9): "Esqueci minha senha" e "Criar nova senha" não revelam pelo tempo se um e-mail tem conta.
 * Esqueci: a requisição só enfileira o job (o mesmo nos dois casos); o trabalho vai para a fila.
 * Nova senha: todo caso faz exatamente uma conferência de token (bcrypt) antes de responder.
 */
class PasswordResetTimingTest extends CharacterizationTestCase
{
    private const INVALID_LINK = 'Este link de nova senha não vale mais. Peça outro.';

    private const TOKENS_TABLE = 'customer_password_reset_tokens';

    public function test_esqueci_com_e_sem_conta_so_enfileira_o_job_e_responde_igual(): void
    {
        Customer::factory()->create(['email' => 'ana@exemplo.com']);

        $existing = $this->postJson('/api/conta/forgot-password', ['email' => ' ANA@exemplo.com ']);
        $missing = $this->postJson('/api/conta/forgot-password', ['email' => 'ninguem@exemplo.com']);

        $existing->assertStatus(202);
        $missing->assertStatus(202);
        $this->assertSame($existing->json(), $missing->json());

        // Na requisição: nenhum token gravado e nenhum e-mail, com ou sem conta.
        $this->assertSame(0, DB::table(self::TOKENS_TABLE)->count());
        Mail::assertNothingQueued();

        Queue::assertPushed(SendCustomerPasswordResetLink::class, 2);
        Queue::assertPushed(SendCustomerPasswordResetLink::class, fn (SendCustomerPasswordResetLink $job): bool => $job->email === 'ana@exemplo.com');
        Queue::assertPushed(SendCustomerPasswordResetLink::class, fn (SendCustomerPasswordResetLink $job): bool => $job->email === 'ninguem@exemplo.com');
    }

    public function test_job_com_conta_grava_o_token_e_enfileira_o_email(): void
    {
        $customer = Customer::factory()->create(['email' => 'ana@exemplo.com']);

        (new SendCustomerPasswordResetLink('ana@exemplo.com'))->handle();

        $this->assertSame(1, DB::table(self::TOKENS_TABLE)->where('email', 'ana@exemplo.com')->count());
        Mail::assertQueued(CustomerResetPasswordMail::class, 1);
        Mail::assertQueued(CustomerResetPasswordMail::class, function (CustomerResetPasswordMail $mail) use ($customer): bool {
            return $mail->hasTo('ana@exemplo.com')
                && Password::broker('customers')->tokenExists($customer, $mail->token);
        });
    }

    public function test_job_sem_conta_nao_faz_nada(): void
    {
        (new SendCustomerPasswordResetLink('ninguem@exemplo.com'))->handle();

        $this->assertSame(0, DB::table(self::TOKENS_TABLE)->count());
        Mail::assertNothingQueued();
    }

    public function test_job_repetido_no_mesmo_minuto_nao_manda_outro_link(): void
    {
        Customer::factory()->create(['email' => 'ana@exemplo.com']);

        (new SendCustomerPasswordResetLink('ana@exemplo.com'))->handle();
        $firstToken = DB::table(self::TOKENS_TABLE)->value('token');
        (new SendCustomerPasswordResetLink('ana@exemplo.com'))->handle();

        Mail::assertQueued(CustomerResetPasswordMail::class, 1);
        $this->assertSame($firstToken, DB::table(self::TOKENS_TABLE)->value('token'));

        $this->travel(61)->seconds();
        (new SendCustomerPasswordResetLink('ana@exemplo.com'))->handle();
        Mail::assertQueued(CustomerResetPasswordMail::class, 2);
    }

    public function test_email_do_job_fica_criptografado_na_fila(): void
    {
        // A fila de produção é a database: o payload gravado na tabela jobs não pode ter o e-mail em texto.
        $queue = new DatabaseQueue(app('db')->connection(), 'jobs');
        $queue->setContainer(app());

        $queue->push(new SendCustomerPasswordResetLink('ana.secreta@exemplo.com'));

        $payload = (string) DB::table('jobs')->value('payload');
        $this->assertSame(SendCustomerPasswordResetLink::class, json_decode($payload, true)['displayName']);
        $this->assertStringNotContainsString('ana.secreta', $payload);
        $this->assertStringNotContainsString('ana.secreta', base64_decode((string) json_decode($payload, true)['data']['command']));
    }

    public function test_falha_ao_enfileirar_responde_igual_e_loga_so_a_classe(): void
    {
        Queue::shouldReceive('connection')->andThrow(new RuntimeException('fila fora do ar: ana@exemplo.com'));
        Log::spy();

        $this->postJson('/api/conta/forgot-password', ['email' => 'ana@exemplo.com'])->assertStatus(202);

        Log::shouldHaveReceived('error')->once()->withArgs(
            fn (string $message, array $context): bool => $context === ['exception' => RuntimeException::class]
                && ! str_contains($message, 'ana@')
        );
    }

    public function test_nova_senha_com_token_falso_confere_um_token_em_todos_os_casos(): void
    {
        $withRequest = Customer::factory()->create(['email' => 'ana@exemplo.com']);
        Customer::factory()->create(['email' => 'bia@exemplo.com']);
        Password::broker('customers')->createToken($withRequest);

        $hasher = CountingHasher::install();
        $responses = [];

        foreach (['ninguem@exemplo.com', 'bia@exemplo.com', 'ana@exemplo.com'] as $email) {
            $hasher->reset();

            $responses[$email] = $this->postJson('/api/conta/reset-password', [
                'token' => str_repeat('a', 64), 'email' => $email, 'password' => 'novinha123', 'password_confirmation' => 'novinha123',
            ])->assertStatus(422)->assertJsonPath('errors.token.0', self::INVALID_LINK)->json();

            $this->assertSame(1, $hasher->checks, "conferências de token para {$email}");
            $this->assertSame(0, $hasher->makes, "hashes novos para {$email}");
        }

        $this->assertCount(1, array_unique(array_map('json_encode', $responses)));
    }

    public function test_nova_senha_com_token_vencido_confere_um_token_e_da_422(): void
    {
        $customer = Customer::factory()->create(['email' => 'ana@exemplo.com', 'password' => 'antiga123']);
        $token = Password::broker('customers')->createToken($customer);
        $this->travel(61)->minutes();

        $hasher = CountingHasher::install();

        $this->postJson('/api/conta/reset-password', [
            'token' => $token, 'email' => 'ana@exemplo.com', 'password' => 'novinha123', 'password_confirmation' => 'novinha123',
        ])->assertStatus(422)->assertJsonPath('errors.token.0', self::INVALID_LINK);

        // O token confere (1), mas o broker recusa pela validade sem outra conferência.
        $this->assertSame(1, $hasher->checks);
        $this->assertTrue(Hash::check('antiga123', $customer->fresh()->getAuthPassword()));
    }
}
