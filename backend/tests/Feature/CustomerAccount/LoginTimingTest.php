<?php

declare(strict_types=1);

namespace Tests\Feature\CustomerAccount;

use App\Auth\TimingSafeEloquentUserProvider;
use App\Models\Customer;
use App\Models\User;
use App\Support\DummyPasswordHash;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\CustomerAccount\Support\CountingHasher;

/**
 * M-100 (S9): o login (loja e painel) faz o mesmo trabalho com e sem conta, para o tempo de resposta não
 * revelar quem é cliente (ou administrador). Sem conta: a senha é conferida contra um hash de mentira
 * constante (1 check, 0 make), como a conta de verdade (1 check).
 */
class LoginTimingTest extends CharacterizationTestCase
{
    private CountingHasher $hasher;

    protected function setUp(): void
    {
        parent::setUp();

        Customer::factory()->create(['email' => 'ana@exemplo.com', 'password' => 'senha-certa-123']);
        User::factory()->create(['email' => 'admin@exemplo.com', 'password' => 'senha-do-painel-1']);

        $this->hasher = CountingHasher::install();
    }

    public function test_login_sem_conta_confere_uma_senha_e_nao_gera_hash(): void
    {
        $this->postJson('/api/conta/login', ['email' => 'ninguem@exemplo.com', 'password' => 'errada123'])
            ->assertStatus(422);

        $this->assertSame(1, $this->hasher->checks);
        $this->assertSame(0, $this->hasher->makes);
    }

    public function test_login_com_conta_e_senha_errada_confere_uma_senha_e_nao_gera_hash(): void
    {
        $this->postJson('/api/conta/login', ['email' => 'ana@exemplo.com', 'password' => 'errada123'])
            ->assertStatus(422);

        $this->assertSame(1, $this->hasher->checks);
        $this->assertSame(0, $this->hasher->makes);
    }

    public function test_com_e_sem_conta_a_resposta_de_erro_e_identica(): void
    {
        $missing = $this->postJson('/api/conta/login', ['email' => 'ninguem@exemplo.com', 'password' => 'errada123']);
        $existing = $this->postJson('/api/conta/login', ['email' => 'ana@exemplo.com', 'password' => 'errada123']);

        $missing->assertStatus(422);
        $existing->assertStatus(422);
        $this->assertSame($missing->json(), $existing->json());
    }

    public function test_senha_certa_continua_entrando(): void
    {
        $this->postJson('/api/conta/login', ['email' => 'ana@exemplo.com', 'password' => 'senha-certa-123'])
            ->assertOk()
            ->assertJsonPath('customer.email', 'ana@exemplo.com');

        $this->assertSame(1, $this->hasher->checks);
    }

    public function test_painel_usa_o_mesmo_provedor_e_confere_uma_senha_sem_conta(): void
    {
        $this->assertInstanceOf(TimingSafeEloquentUserProvider::class, Auth::guard('web')->getProvider());
        $this->assertInstanceOf(TimingSafeEloquentUserProvider::class, Auth::guard('customer')->getProvider());

        $this->assertFalse(Auth::guard('web')->attempt(['email' => 'ninguem@exemplo.com', 'password' => 'errada123']));
        $this->assertSame(1, $this->hasher->checks);
        $this->assertSame(0, $this->hasher->makes);

        $this->hasher->reset();
        $this->assertFalse(Auth::guard('web')->attempt(['email' => 'admin@exemplo.com', 'password' => 'errada123']));
        $this->assertSame(1, $this->hasher->checks);

        $this->assertTrue(Auth::guard('web')->attempt(['email' => 'admin@exemplo.com', 'password' => 'senha-do-painel-1']));
    }

    public function test_busca_sem_senha_nao_confere_nada(): void
    {
        // O "Esqueci minha senha" busca a conta só pelo e-mail: nada de bcrypt à toa na fila.
        $this->assertNull(Auth::guard('customer')->getProvider()->retrieveByCredentials(['email' => 'ninguem@exemplo.com']));
        $this->assertSame(0, $this->hasher->checks);
    }

    public function test_hash_de_mentira_tem_o_custo_da_config_e_nao_confere_com_senha_nenhuma(): void
    {
        foreach ([10, 12, 13] as $rounds) {
            config(['hashing.bcrypt.rounds' => $rounds]);
            $dummy = DummyPasswordHash::forConfiguredCost();

            $info = password_get_info($dummy);
            $this->assertSame('bcrypt', $info['algoName']);
            $this->assertSame($rounds, $info['options']['cost']);
            $this->assertSame(60, strlen($dummy));
        }

        config(['hashing.bcrypt.rounds' => 4]);
        $this->assertFalse(Hash::check('', DummyPasswordHash::forConfiguredCost()));
        $this->assertFalse(Hash::check('errada123', DummyPasswordHash::forConfiguredCost()));
        $this->assertSame(DummyPasswordHash::forConfiguredCost(), DummyPasswordHash::forConfiguredCost());
    }
}
