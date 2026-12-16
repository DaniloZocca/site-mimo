<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Models\Pos\PosMaterial;
use App\Models\Pos\PosSale;
use App\Services\Pos\PosSyncTime;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Pos\Support\PosSyncClient;

/**
 * M-105 (Mimoo PDV, passo 2.2): `GET /api/pos/sync/pull`. Ajuste 4 do Zocca: checkpoint ordenado por
 * (horário do servidor, tabela, id), com empate no mesmo milissegundo entre tabelas diferentes.
 */
#[Group('characterization')]
class PosSyncPullTest extends CharacterizationTestCase
{
    use PosSyncClient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pair(self::PHONE_A, 'A');
        $this->pair(self::PHONE_B, 'B');
    }

    public function test_aparelho_recebe_o_cadastro_e_as_vendas_dos_outros_sem_eco_das_proprias(): void
    {
        $this->push([...$this->catalogOps(), $this->productionOp(1, 10), ...$this->saleOps()])->assertOk();
        $this->push($this->saleOps(2, device: self::PHONE_B), self::PHONE_B)->assertOk()->assertJsonPath('rejected', []);
        $this->travel(3)->seconds();

        $mine = $this->pull()->assertOk()->json('changes');
        $this->assertSame([self::ulid('SA', 2)], array_column($mine['sales']['upserted'], 'id'));
        $this->assertArrayHasKey('products', $mine);
        $this->assertSame([self::ulid('MV', 2)], array_column($mine['stock_movements']['upserted'], 'id'));

        $theirs = $this->pull(device: self::PHONE_B)->assertOk()->json('changes');
        $this->assertSame([self::ulid('SA', 1)], array_column($theirs['sales']['upserted'], 'id'));
        $this->assertCount(2, $theirs['stock_movements']['upserted']);
    }

    public function test_registro_sai_nos_nomes_e_formatos_do_celular(): void
    {
        $this->push([...$this->catalogOps()])->assertOk();
        $this->push($this->saleOps(1, device: self::PHONE_B), self::PHONE_B)->assertOk();
        $this->travel(3)->seconds();

        $response = $this->pull()->assertOk();

        $sale = $response->json('changes.sales.upserted.0');
        $this->assertSame([
            'id' => self::ulid('SA', 1), 'device_id' => self::PHONE_B, 'short_code' => 'V-B-0001', 'event_id' => null,
            'customer_origin' => null, 'subtotal_cents' => 3000, 'discount_cents' => 0, 'total_cents' => 3000,
            'discount_reason' => null, 'created_at' => '2026-09-23T14:59:00.123Z',
        ], $sale);

        $variant = $response->json('changes.variants.upserted.0');
        $this->assertSame(['#FF85B2'], $variant['swatch']);
        $this->assertTrue($variant['active']);
        $this->assertSame('2026-09-23T15:00:00.000Z', $variant['server_updated_at']);

        $devices = $response->json('changes.devices.upserted');
        $this->assertCount(2, $devices);
        $this->assertStringNotContainsString('token', (string) json_encode($devices));
        $this->assertSame('2026-09-23T15:00:03.000Z', $response->json('server_time'));
    }

    public function test_so_le_ate_2_segundos_atras(): void
    {
        $this->push($this->catalogOps())->assertOk();

        $this->pull()->assertOk()->assertJsonPath('changes', [])->assertJsonPath('checkpoint', null);

        $this->travel(2)->seconds();
        $this->assertArrayHasKey('materials', $this->pull()->json('changes'));
    }

    public function test_cadastro_apagado_vai_em_deleted(): void
    {
        $this->push($this->catalogOps())->assertOk();
        $this->push([$this->op('materials', ['id' => self::ulid('MA', 1), 'updated_at' => '2026-09-23T15:00:00.000Z'], 'delete')])->assertOk();
        $this->travel(3)->seconds();

        $this->pull()->assertJsonPath('changes.materials', ['upserted' => [], 'deleted' => [self::ulid('MA', 1)]]);
    }

    public function test_pagina_com_has_more_e_continua_do_checkpoint_sem_repetir_nem_pular(): void
    {
        $this->push([...$this->catalogOps(), $this->productionOp(1, 10)])->assertOk();
        for ($n = 1; $n <= 3; $n++) {
            $this->travel(1)->seconds();
            $this->push($this->saleOps($n, device: self::PHONE_B), self::PHONE_B)->assertOk();
        }
        $this->travel(3)->seconds();

        $all = $this->collect(limit: 500);
        $paged = $this->collect(limit: 4);

        $this->assertSame($all, $paged);
        // 5 do cadastro + 2 aparelhos + 3 vendas do B × 4 linhas; a produção do próprio A não volta
        $this->assertCount(5 + 2 + 3 * 4, $all);
    }

    public function test_empate_no_mesmo_milissegundo_entre_tabelas_desempata_por_tabela_e_id(): void
    {
        // Tudo no mesmo push: o servidor grava todas as linhas com o mesmo horário (tempo congelado)
        $this->push([...$this->catalogOps(), $this->productionOp(1, 10), ...$this->saleOps()], self::PHONE_A)->assertOk();
        $this->travel(3)->seconds();

        $order = [];
        $checkpoint = null;
        do {
            $page = $this->pull($checkpoint, 1, self::PHONE_B)->assertOk();
            foreach ($page->json('changes') as $entity => $change) {
                foreach ($change['upserted'] as $row) {
                    $order[] = 'pos_'.$entity.':'.$row['id'];
                }
            }
            $checkpoint = $page->json('checkpoint');
        } while ($page->json('has_more'));

        // Mesmo ms: a tabela na ordem das dependências (o pai antes do filho), depois o id
        $this->assertSame([
            'pos_materials:'.self::ulid('MA', 1),
            'pos_filaments:'.self::ulid('FM', 1),
            'pos_products:'.self::ulid('PR', 1),
            'pos_variants:'.self::ulid('VA', 1),
            'pos_devices:'.self::PHONE_A,
            'pos_devices:'.self::PHONE_B,
            'pos_stock_locations:'.self::ulid('WH', 1),
            'pos_sales:'.self::ulid('SA', 1),
            'pos_sale_items:'.self::ulid('SM', 1),
            'pos_payments:'.self::ulid('PG', 1),
            'pos_stock_movements:'.self::ulid('MV', 1),
            'pos_stock_movements:'.self::ulid('MV', 901),
        ], $order);

        // 2 aparelhos + 5 do cadastro + 1 produção + 4 linhas da venda, todos em 15:00:00.000
        $this->assertCount(2 + 5 + 1 + 4, $order);
    }

    public function test_linha_que_chega_depois_com_horario_maior_aparece_no_proximo_pull(): void
    {
        $this->push($this->catalogOps())->assertOk();
        $this->travel(3)->seconds();
        $checkpoint = $this->pull()->json('checkpoint');

        $this->travel(1)->seconds();
        $this->push($this->saleOps(1, device: self::PHONE_B), self::PHONE_B)->assertOk();
        $this->travel(3)->seconds();

        $changes = $this->pull($checkpoint)->assertOk()->json('changes');
        $this->assertSame(['sales', 'sale_items', 'payments', 'stock_movements'], array_keys($changes));
        $this->pull($this->pull($checkpoint)->json('checkpoint'))->assertJsonPath('changes', []);
    }

    public function test_checkpoint_sem_mudanca_continua_o_mesmo(): void
    {
        $this->push($this->catalogOps())->assertOk();
        $this->travel(3)->seconds();
        $checkpoint = $this->pull()->json('checkpoint');

        $this->pull($checkpoint)->assertJsonPath('checkpoint', $checkpoint)->assertJsonPath('has_more', false);
    }

    public function test_checkpoint_alterado_da_422(): void
    {
        $forged = rtrim(strtr(base64_encode('{"t":"2026-09-23 15:00:00.000","tb":"users","id":"x"}'), '+/', '-_'), '=');

        $this->pull('nao-e-checkpoint')->assertStatus(422)->assertJsonPath('code', 'invalid_checkpoint');
        $this->pull($forged)->assertStatus(422)->assertJsonPath('code', 'invalid_checkpoint');
    }

    public function test_limite_fora_de_1_a_500_da_422(): void
    {
        $this->pull(limit: 501)->assertStatus(422)->assertJsonPath('code', 'invalid_request');
        $this->pull(limit: 0)->assertStatus(422);
    }

    public function test_edicao_do_painel_volta_para_o_aparelho_que_criou(): void
    {
        $this->push($this->catalogOps())->assertOk();
        $this->travel(3)->seconds();
        $checkpoint = $this->pull()->json('checkpoint');

        $material = PosMaterial::query()->findOrFail(self::ulid('MA', 1));
        $material->fill(['name' => 'PLA Silk Premium'])->forceFill(['server_updated_at' => PosSyncTime::now(), 'server_updated_by' => null])->save();
        $this->travel(3)->seconds();

        $this->pull($checkpoint)->assertJsonPath('changes.materials.upserted.0.name', 'PLA Silk Premium');
        $this->assertSame(0, PosSale::query()->count());
    }

    /**
     * @return list<string>
     */
    private function collect(int $limit): array
    {
        $seen = [];
        $checkpoint = null;
        do {
            $page = $this->pull($checkpoint, $limit)->assertOk();
            foreach ($page->json('changes') as $entity => $change) {
                foreach ([...$change['upserted'], ...array_map(fn ($id) => ['id' => $id], $change['deleted'])] as $row) {
                    $seen[] = $entity.':'.$row['id'];
                }
            }
            $checkpoint = $page->json('checkpoint');
        } while ($page->json('has_more'));

        sort($seen);

        return $seen;
    }
}
