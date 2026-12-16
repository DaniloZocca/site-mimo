<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Models\Pos\PosDevice;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Pos\Support\PosSyncClient;

/**
 * M-105: o token do aparelho e os cabeçalhos do sync (CONTEXTO §11 do app) em push e pull.
 */
#[Group('characterization')]
class PosDeviceAuthTest extends CharacterizationTestCase
{
    use PosSyncClient;

    public function test_sem_token_da_401(): void
    {
        $this->getJson('/api/pos/sync/pull')->assertStatus(401)->assertJsonPath('code', 'device_token_required');
        $this->postJson('/api/pos/sync/push', [])->assertStatus(401)->assertJsonPath('code', 'device_token_required');
    }

    public function test_token_desconhecido_da_401(): void
    {
        $this->pair();
        $this->tokens[self::PHONE_A] = str_repeat('x', 43);

        $this->pull()->assertStatus(401)->assertJsonPath('code', 'device_token_invalid');
    }

    public function test_aparelho_revogado_da_401_e_as_vendas_ficam(): void
    {
        $this->pair();
        $this->push([...$this->catalogOps(), ...$this->saleOps()])->assertOk();

        Artisan::call('mimoo:pdv-revogar', ['aparelho' => 'A']);

        $this->pull()->assertStatus(401)->assertJsonPath('code', 'device_revoked');
        $this->push($this->saleOps(2))->assertStatus(401)->assertJsonPath('code', 'device_revoked');
        $this->assertDatabaseHas('pos_sales', ['id' => self::ulid('SA', 1)]);
    }

    public function test_revogado_volta_so_com_pareamento_novo(): void
    {
        $this->pair();
        Artisan::call('mimoo:pdv-revogar', ['aparelho' => self::PHONE_A]);

        $this->pair();

        $this->pull()->assertOk();
        $this->assertNull(PosDevice::query()->findOrFail(self::PHONE_A)->revoked_at);
    }

    public function test_x_device_id_de_outro_aparelho_da_403(): void
    {
        $this->pair();

        $this->getJson('/api/pos/sync/pull', ['X-Device-Id' => self::PHONE_B] + $this->syncHeaders())
            ->assertStatus(403)->assertJsonPath('code', 'device_mismatch');
    }

    public function test_sem_versao_do_app_ou_do_schema_da_400(): void
    {
        $this->pair();
        $headers = $this->syncHeaders();

        $this->getJson('/api/pos/sync/pull', ['X-App-Version' => ''] + $headers)
            ->assertStatus(400)->assertJsonPath('code', 'sync_headers_required');
        $this->getJson('/api/pos/sync/pull', ['X-Schema-Version' => 'v3'] + $headers)
            ->assertStatus(400)->assertJsonPath('code', 'sync_headers_required');
    }

    public function test_grava_ultimo_contato_e_versoes_sem_mexer_na_versao_do_cadastro(): void
    {
        $this->pair();
        $before = PosDevice::query()->findOrFail(self::PHONE_A)->server_updated_at;
        $this->travel(5)->minutes();

        $this->pull()->assertOk();

        $device = PosDevice::query()->findOrFail(self::PHONE_A);
        $this->assertSame('2026-09-23 15:05:00.000', $device->last_seen_at?->format('Y-m-d H:i:s.v'));
        $this->assertSame('0.2.0', $device->app_version);
        $this->assertSame(3, $device->schema_version);
        $this->assertEquals($before, $device->server_updated_at);
    }

    public function test_sync_tem_limite_de_60_por_minuto_por_aparelho(): void
    {
        $this->pair();
        for ($i = 0; $i < 60; $i++) {
            $this->pull()->assertOk();
        }

        $this->pull()->assertStatus(429);
    }
}
