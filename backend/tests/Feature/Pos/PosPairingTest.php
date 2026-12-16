<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Models\Pos\PosDevice;
use App\Models\Pos\PosPairingCode;
use App\Services\Pos\PosDeviceTokens;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Pos\Support\PosSyncClient;

/**
 * M-105 (Mimoo PDV, passo 2.2): pareamento do celular pelo QR e token por aparelho, sem Sanctum.
 * Ajuste 3 do Zocca: código do QR de 128 bits, throttle próprio no /pair, token de 32 bytes em base64url e
 * só o hash no banco, com índice único.
 */
#[Group('characterization')]
class PosPairingTest extends CharacterizationTestCase
{
    use PosSyncClient;

    public function test_convite_tem_128_bits_em_base64url_e_so_o_hash_vai_ao_banco(): void
    {
        $code = $this->pairingCode();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}$/', $code);
        $this->assertSame(16, strlen((string) base64_decode(strtr($code, '-_', '+/'), true)));

        $row = PosPairingCode::query()->sole();
        $this->assertSame(hash('sha256', $code), $row->code_hash);
        $this->assertNotSame($code, $row->code_hash);
        $this->assertSame('2026-09-23 15:15:00.000', $row->expires_at?->format('Y-m-d H:i:s.v'));
    }

    public function test_comando_mostra_o_texto_do_qr_com_a_api_e_o_codigo(): void
    {
        config(['app.url' => 'https://api.mimoolab.com.br']);

        Artisan::call('mimoo:pdv-convite');
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/"api":"https:\/\/api\.mimoolab\.com\.br\/api\/pos","code":"[A-Za-z0-9_-]{22}"/', $output);
        $this->assertSame(1, PosPairingCode::query()->count());
    }

    public function test_pareia_e_devolve_token_de_32_bytes_guardando_so_o_hash(): void
    {
        $response = $this->pairRequest($this->pairingCode())
            ->assertCreated()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('device_id', self::PHONE_A);

        $token = (string) $response->json('token');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $token);
        $this->assertSame(32, strlen((string) base64_decode(strtr($token, '-_', '+/'), true)));

        $device = PosDevice::query()->findOrFail(self::PHONE_A);
        $this->assertSame(hash('sha256', $token), $device->getAttribute('token_hash'));
        $this->assertSame('A', $device->letter);
        $this->assertSame(self::PHONE_A, $device->device_id);
        $this->assertArrayNotHasKey('token_hash', $device->toArray());
    }

    public function test_codigo_e_de_uso_unico(): void
    {
        $code = $this->pairingCode();
        $this->pairRequest($code)->assertCreated();

        $this->pairRequest($code, self::PHONE_B, 'B')
            ->assertStatus(422)
            ->assertJsonPath('code', 'pairing_code_invalid');
        $this->assertNull(PosDevice::query()->find(self::PHONE_B));
    }

    public function test_codigo_vence_em_15_minutos(): void
    {
        $code = $this->pairingCode();
        $this->travel(15)->minutes();

        $this->pairRequest($code)->assertStatus(422)->assertJsonPath('code', 'pairing_code_invalid');
    }

    public function test_codigo_inventado_e_recusado(): void
    {
        $this->pairRequest('AAAAAAAAAAAAAAAAAAAAAA')->assertStatus(422)->assertJsonPath('code', 'pairing_code_invalid');
    }

    public function test_letra_de_outro_aparelho_ativo_da_409_sem_gastar_o_codigo(): void
    {
        $this->pair(self::PHONE_A, 'A');
        $code = $this->pairingCode();

        $this->pairRequest($code, self::PHONE_B, 'A')->assertStatus(409)->assertJsonPath('code', 'letter_in_use');

        // O mesmo código ainda serve com outra letra
        $this->pairRequest($code, self::PHONE_B, 'B')->assertCreated();
    }

    public function test_parear_de_novo_troca_o_token_e_o_antigo_deixa_de_valer(): void
    {
        $old = $this->pair();
        $new = $this->pair();
        $this->assertNotSame($old, $new);

        $this->tokens[self::PHONE_A] = $old;
        $this->pull()->assertStatus(401)->assertJsonPath('code', 'device_token_invalid');

        $this->tokens[self::PHONE_A] = $new;
        $this->pull()->assertOk();
        $this->assertSame(1, PosDevice::query()->count());
    }

    public function test_pareamento_tem_limite_de_5_por_minuto_por_ip(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->pairRequest('codigo-errado-'.$i)->assertStatus(422);
        }

        $this->pairRequest($this->pairingCode())->assertStatus(429);
    }

    public function test_dados_do_aparelho_invalidos_dao_422(): void
    {
        $this->postJson('/api/pos/devices/pair', [
            'code' => $this->pairingCode(),
            'device' => $this->deviceRow(overrides: ['letter' => 'a', 'role' => 'dono']),
        ])->assertStatus(422)->assertJsonPath('code', 'invalid_request')
            ->assertJsonPath('fields', ['device.letter', 'device.role']);
    }

    public function test_hash_do_token_e_unico_no_banco(): void
    {
        $this->pair(self::PHONE_A, 'A');
        $this->pair(self::PHONE_B, 'B');

        $hash = PosDevice::query()->findOrFail(self::PHONE_A)->getAttribute('token_hash');

        $this->expectException(UniqueConstraintViolationException::class);
        PosDevice::query()->findOrFail(self::PHONE_B)->forceFill(['token_hash' => $hash])->save();
    }

    public function test_hash_usa_sha256(): void
    {
        $this->assertSame(hash('sha256', 'abc'), PosDeviceTokens::hash('abc'));
    }
}
