<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Models\Pos\PosDevice;
use App\Models\Pos\PosDivergence;
use App\Models\Pos\PosFilament;
use App\Models\Pos\PosModel;
use App\Models\Pos\PosPrice;
use App\Models\Pos\PosProcessedOp;
use App\Models\Pos\PosProduct;
use App\Models\Pos\PosSale;
use App\Models\Pos\PosStockMovement;
use App\Services\Pos\PosSyncTime;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Pos\Support\PosSyncClient;

/**
 * M-105 (Mimoo PDV, passo 2.2): `POST /api/pos/sync/push`. Ajustes do Zocca cobertos aqui:
 * 1. recusa só dado malformado; fato offline (saldo negativo, segunda feira aberta, venda em feira
 *    fechada) entra e vira divergência;
 * 2. update de cadastro com `base_server_updated_at`: mudou no servidor depois = `conflict`;
 * 5. lote acima de 128 KB = 413 `payload_too_large`.
 */
#[Group('characterization')]
class PosSyncPushTest extends CharacterizationTestCase
{
    use PosSyncClient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->pair();
    }

    public function test_aceita_catalogo_e_venda_com_o_id_e_a_hora_do_celular(): void
    {
        $ops = [...$this->catalogOps(), ...$this->saleOps()];

        $this->push($ops)
            ->assertOk()
            ->assertJsonPath('accepted', array_column($ops, 'op_id'))
            ->assertJsonPath('duplicates', [])
            ->assertJsonPath('rejected', [])
            ->assertJsonPath('server_time', '2026-09-23T15:00:00.000Z');

        $sale = PosSale::query()->findOrFail(self::ulid('SA', 1));
        $this->assertSame('V-A-0001', $sale->short_code);
        $this->assertSame(3000, $sale->total_cents);
        $this->assertSame('2026-09-23 14:59:00.123', $sale->created_at?->format('Y-m-d H:i:s.v'));
        $this->assertSame('2026-09-23 15:00:00.000', $sale->received_at?->format('Y-m-d H:i:s.v'));
        $this->assertSame(['vaquinha'], PosProduct::query()->sole()->tags);
        $this->assertSame(count($ops), PosProcessedOp::query()->count());
    }

    public function test_push_duplicado_nao_duplica(): void
    {
        $ops = [...$this->catalogOps(), ...$this->saleOps()];
        $this->push($ops)->assertOk();

        $this->push($ops)
            ->assertOk()
            ->assertJsonPath('accepted', [])
            ->assertJsonPath('duplicates', array_column($ops, 'op_id'));

        $this->assertSame(1, PosSale::query()->count());
        $this->assertSame(1, PosStockMovement::query()->count());
        $this->assertSame(count($ops), PosProcessedOp::query()->count());
    }

    public function test_mesmo_op_id_repetido_no_lote_vira_duplicado(): void
    {
        $ops = $this->catalogOps();

        $this->push([...$ops, $ops[0]])
            ->assertOk()
            ->assertJsonPath('duplicates', [$ops[0]['op_id']]);
    }

    public function test_referencia_que_ainda_nao_chegou_e_retentavel(): void
    {
        $sale = $this->saleOps();

        $this->push($sale)
            ->assertOk()
            ->assertJsonPath('accepted', [$sale[0]['op_id'], $sale[2]['op_id']])
            ->assertJsonPath('rejected.0', ['op_id' => $sale[1]['op_id'], 'reason' => 'missing_reference', 'retryable' => true, 'fields' => ['variant_id']])
            ->assertJsonPath('rejected.1.fields', ['variant_id', 'location_id']);

        // Chegou o catálogo: o reenvio das recusadas entra
        $retry = [$sale[1], $sale[3]];
        $this->push($this->catalogOps())->assertOk();
        $this->push($retry)
            ->assertOk()
            ->assertJsonPath('rejected', [])
            ->assertJsonPath('accepted', array_column($retry, 'op_id'));
    }

    /**
     * @return iterable<string, array{0: string, 1: array<string, mixed>, 2: list<string>}>
     */
    public static function malformed(): iterable
    {
        yield 'total diferente de subtotal menos desconto' => ['sales', ['discount_cents' => 500], ['total_cents']];
        yield 'subtotal negativo' => ['sales', ['subtotal_cents' => -1], ['subtotal_cents']];
        yield 'código de venda fora do formato' => ['sales', ['short_code' => 'A-0001'], ['short_code']];
        yield 'valor em texto' => ['sales', ['total_cents' => '3000'], ['total_cents']];
        yield 'valor quebrado' => ['sales', ['total_cents' => 3000.5], ['total_cents']];
        yield 'troco que não fecha' => ['payments', ['change_cents' => 1999], ['change_cents']];
        yield 'recebido menor que o valor' => ['payments', ['received_cents' => 2000, 'change_cents' => -1000], ['received_cents']];
        yield 'troco fora do dinheiro' => ['payments', ['method' => 'pix_static', 'status' => 'pending_confirmation'], ['received_cents', 'change_cents']];
        yield 'cartão sem débito/crédito' => ['payments', ['method' => 'card_machine', 'received_cents' => null, 'change_cents' => null], ['card_type']];
        yield 'card_type fora da maquininha' => ['payments', ['card_type' => 'debit'], ['card_type']];
        yield 'parcelas no débito' => ['payments', ['method' => 'card_machine', 'card_type' => 'debit', 'installments' => 2, 'received_cents' => null, 'change_cents' => null], ['installments']];
        yield 'forma de pagamento desconhecida' => ['payments', ['method' => 'boleto'], ['method', 'received_cents', 'change_cents']];
        yield 'ajuste sem motivo' => ['stock_movements', ['type' => 'adjust', 'reason' => '  '], ['reason']];
        yield 'movimentação com quantidade zero' => ['stock_movements', ['qty' => 0], ['qty']];
        yield 'tipo de movimentação desconhecido' => ['stock_movements', ['type' => 'presente'], ['type']];
        yield 'data fora do ISO do app' => ['sales', ['created_at' => '2026-09-23 14:59:00'], ['created_at']];
        yield 'data relativa' => ['payments', ['created_at' => 'now'], ['created_at']];
        yield 'id em minúsculas' => ['sale_items', ['id' => strtolower(self::ulid('SM', 1))], ['id']];
    }

    /**
     * @param  array<string, mixed>  $patch
     * @param  list<string>  $fields
     */
    #[DataProvider('malformed')]
    public function test_recusa_dado_malformado_sem_derrubar_o_lote(string $entity, array $patch, array $fields): void
    {
        $this->push($this->catalogOps())->assertOk();
        $ops = $this->saleOps();
        foreach ($ops as $i => $op) {
            if ($op['entity'] === $entity) {
                $ops[$i]['payload'] = array_merge($op['payload'], $patch);
                $bad = $ops[$i]['op_id'];
            }
        }

        $response = $this->push($ops)->assertOk();

        $rejected = $response->json('rejected');
        $this->assertSame([['op_id' => $bad, 'reason' => 'invalid_payload', 'retryable' => false, 'fields' => $fields]], array_values(array_filter(
            $rejected,
            fn (array $r): bool => $r['op_id'] === $bad,
        )));
        $this->assertNull(PosProcessedOp::query()->find($bad));
    }

    public function test_device_id_de_outro_aparelho_e_recusado(): void
    {
        $this->push($this->catalogOps())->assertOk();
        $this->pair(self::PHONE_B, 'B');
        $ops = $this->saleOps(1, ['device_id' => self::PHONE_B]);

        $this->push($ops)
            ->assertOk()
            ->assertJsonPath('rejected.0', ['op_id' => $ops[0]['op_id'], 'reason' => 'device_mismatch', 'retryable' => false, 'fields' => ['device_id']]);
        $this->assertSame(0, PosSale::query()->count());
    }

    public function test_lote_de_outro_aparelho_da_403(): void
    {
        $this->postJson('/api/pos/sync/push', ['device_id' => self::PHONE_B, 'ops' => $this->catalogOps()], $this->syncHeaders())
            ->assertStatus(403)->assertJsonPath('code', 'device_mismatch');
    }

    public function test_evento_so_aceita_insert(): void
    {
        $this->push([...$this->catalogOps(), ...$this->saleOps()])->assertOk();
        $update = $this->op('sales', ['id' => self::ulid('SA', 1), 'total_cents' => 1], 'update');
        $delete = $this->op('payments', ['id' => self::ulid('PG', 1)], 'delete');

        $this->push([$update, $delete])
            ->assertOk()
            ->assertJsonPath('rejected.0.reason', 'op_not_allowed')
            ->assertJsonPath('rejected.1.reason', 'op_not_allowed');
        $this->assertSame(3000, PosSale::query()->sole()->total_cents);
    }

    public function test_campo_desconhecido_e_entidade_desconhecida_sao_recusados(): void
    {
        $ops = $this->catalogOps();
        $ops[0]['payload']['cor_favorita'] = 'roxo';
        $unknown = $this->op('clientes', ['id' => self::ulid('CE', 1)]);

        $this->push([$ops[0], $unknown])
            ->assertOk()
            ->assertJsonPath('rejected.0', ['op_id' => $ops[0]['op_id'], 'reason' => 'unknown_fields', 'retryable' => false, 'fields' => ['cor_favorita']])
            ->assertJsonPath('rejected.1.reason', 'unknown_entity');
    }

    public function test_venda_com_short_code_repetido_e_recusada(): void
    {
        $this->push([...$this->catalogOps(), ...$this->saleOps()])->assertOk();
        $again = $this->saleOps(2, ['short_code' => 'V-A-0001']);

        $this->push([$again[0]])->assertOk()->assertJsonPath('rejected.0.reason', 'unique_violation');
    }

    public function test_texto_do_celular_e_gravado_como_veio(): void
    {
        $this->push($this->catalogOps())->assertOk();
        $ops = $this->saleOps(1, ['customer_origin' => '  Instagram ']);

        $this->push($ops)->assertOk()->assertJsonPath('rejected', []);
        $this->assertSame('  Instagram ', PosSale::query()->sole()->customer_origin);
    }

    // ---- Ajuste 1: fato offline entra e vira divergência ------------------------------------------

    public function test_saldo_negativo_entra_e_vira_divergencia(): void
    {
        $this->push([...$this->catalogOps(), $this->productionOp(1, 1)])->assertOk();

        $this->push($this->saleOps(1, qty: 2))->assertOk()->assertJsonPath('rejected', []);

        $divergence = PosDivergence::query()->sole();
        $this->assertSame(PosDivergence::NEGATIVE_STOCK, $divergence->kind);
        $this->assertSame('stock_movements', $divergence->entity);
        $this->assertSame(self::ulid('MV', 1), $divergence->entity_id);
        $this->assertSame(-1, $divergence->detail['balance']);
    }

    public function test_saldo_suficiente_nao_gera_divergencia(): void
    {
        $this->push([...$this->catalogOps(), $this->productionOp(1, 5), ...$this->saleOps()])->assertOk();

        $this->assertSame(0, PosDivergence::query()->count());
    }

    public function test_segunda_feira_aberta_no_mesmo_aparelho_entra_e_vira_divergencia(): void
    {
        $first = $this->eventOp(1, 'open');
        $second = $this->eventOp(2, 'open');

        $this->push([$first, $second])->assertOk()->assertJsonPath('rejected', []);

        $divergence = PosDivergence::query()->sole();
        $this->assertSame(PosDivergence::SECOND_OPEN_EVENT, $divergence->kind);
        $this->assertSame(self::ulid('EV', 2), $divergence->entity_id);
        $this->assertSame([self::ulid('EV', 1)], $divergence->detail['open_event_ids']);
    }

    public function test_feiras_abertas_em_aparelhos_diferentes_nao_divergem(): void
    {
        $this->pair(self::PHONE_B, 'B');
        $this->push([$this->eventOp(1, 'open')])->assertOk();
        $this->push([$this->eventOp(2, 'open', self::PHONE_B)], self::PHONE_B)->assertOk()->assertJsonPath('rejected', []);

        $this->assertSame(0, PosDivergence::query()->count());
    }

    public function test_venda_em_feira_fechada_no_servidor_entra_e_vira_divergencia(): void
    {
        $this->push([...$this->catalogOps(), $this->productionOp(1, 5), $this->eventOp(1, 'open')])->assertOk();
        $this->push([$this->op('events', ['id' => self::ulid('EV', 1), 'status' => 'closed', 'updated_at' => '2026-09-23T15:00:00.000Z'], 'update')])
            ->assertOk()->assertJsonPath('rejected', []);

        $this->push($this->saleOps(1, ['event_id' => self::ulid('EV', 1)]))->assertOk()->assertJsonPath('rejected', []);

        $divergence = PosDivergence::query()->sole();
        $this->assertSame(PosDivergence::SALE_IN_CLOSED_EVENT, $divergence->kind);
        $this->assertSame(self::ulid('SA', 1), $divergence->entity_id);
    }

    // ---- Ajuste 2: base_server_updated_at e conflict -----------------------------------------------

    public function test_preco_do_filamento_editado_no_painel_depois_da_edicao_offline_da_conflict(): void
    {
        $this->push($this->catalogOps())->assertOk();
        $base = $this->pull()->json('changes.filaments.upserted.0.server_updated_at');
        $this->assertNull($base, 'o pull só enxerga 2 s depois');
        $this->travel(3)->seconds();
        $base = $this->pull()->json('changes.filaments.upserted.0.server_updated_at');
        $this->assertSame('2026-09-23T15:00:00.000Z', $base);

        // Celular offline muda o preço; antes de ele subir, o dono muda no painel
        $offline = $this->op('filaments', ['id' => self::ulid('FM', 1), 'price_per_kg_cents' => 13000, 'updated_at' => '2026-09-23T15:01:00.000Z'], 'update', $base);
        $this->travel(5)->minutes();
        $this->panelEdit(PosFilament::query()->findOrFail(self::ulid('FM', 1)), ['price_per_kg_cents' => 15000]);

        $this->push([$offline])
            ->assertOk()
            ->assertJsonPath('rejected.0', ['op_id' => $offline['op_id'], 'reason' => 'conflict', 'retryable' => false]);

        $this->assertSame(15000, PosFilament::query()->findOrFail(self::ulid('FM', 1))->price_per_kg_cents);
        $this->assertNull(PosProcessedOp::query()->find($offline['op_id']));

        // O próximo pull traz a versão do servidor
        $this->travel(3)->seconds();
        $this->pull()
            ->assertJsonPath('changes.filaments.upserted.0.price_per_kg_cents', 15000)
            ->assertJsonPath('changes.filaments.upserted.0.server_updated_at', '2026-09-23T15:05:03.000Z');
    }

    public function test_update_com_a_versao_atual_do_servidor_e_aceito(): void
    {
        $this->push($this->catalogOps())->assertOk();
        $this->travel(1)->minutes();
        $this->panelEdit(PosFilament::query()->findOrFail(self::ulid('FM', 1)), ['price_per_kg_cents' => 15000]);
        $base = PosSyncTime::iso(PosFilament::query()->findOrFail(self::ulid('FM', 1))->server_updated_at);

        $this->push([$this->op('filaments', ['id' => self::ulid('FM', 1), 'price_per_kg_cents' => 16000, 'updated_at' => '2026-09-23T15:02:00.000Z'], 'update', $base)])
            ->assertOk()->assertJsonPath('rejected', []);

        $filament = PosFilament::query()->findOrFail(self::ulid('FM', 1));
        $this->assertSame(16000, $filament->price_per_kg_cents);
        $this->assertSame(self::PHONE_A, $filament->getAttribute('server_updated_by'));
        $this->assertSame('Multifila', $filament->brand);
    }

    public function test_update_sem_base_conflita_com_edicao_do_painel(): void
    {
        $this->push($this->catalogOps())->assertOk();
        $this->travel(1)->minutes();
        $this->panelEdit(PosFilament::query()->findOrFail(self::ulid('FM', 1)), ['price_per_kg_cents' => 15000]);

        $this->push([$this->op('filaments', ['id' => self::ulid('FM', 1), 'price_per_kg_cents' => 16000, 'updated_at' => '2026-09-23T15:02:00.000Z'], 'update')])
            ->assertOk()->assertJsonPath('rejected.0.reason', 'conflict');
    }

    public function test_edicoes_seguidas_do_mesmo_aparelho_nao_conflitam_entre_si(): void
    {
        // Insert e dois updates no mesmo lote: o celular ainda não conhece nenhuma versão do servidor
        $ops = $this->catalogOps();
        $ops[] = $this->op('filaments', ['id' => self::ulid('FM', 1), 'price_per_kg_cents' => 13000, 'updated_at' => '2026-09-23T15:01:00.000Z'], 'update');
        $ops[] = $this->op('filaments', ['id' => self::ulid('FM', 1), 'price_per_kg_cents' => 14000, 'updated_at' => '2026-09-23T15:02:00.000Z'], 'update');

        $this->push($ops)->assertOk()->assertJsonPath('rejected', []);
        $this->assertSame(14000, PosFilament::query()->findOrFail(self::ulid('FM', 1))->price_per_kg_cents);
    }

    public function test_preco_de_venda_e_linha_nova_e_o_painel_mais_recente_continua_valendo(): void
    {
        // No app o preço de venda não é update: setPrice grava uma linha nova em price_list (valid_from)
        $this->push($this->catalogOps())->assertOk();
        $this->travel(10)->minutes();
        $panel = new PosPrice([
            'id' => self::ulid('CF', 2), 'device_id' => self::PHONE_A, 'variant_id' => self::ulid('VA', 1),
            'sale_price_cents' => 2000, 'valid_from' => '2026-09-23T15:10:00.000Z',
            'created_at' => '2026-09-23T15:10:00.000Z', 'updated_at' => '2026-09-23T15:10:00.000Z',
        ]);
        $panel->forceFill(['server_updated_at' => PosSyncTime::now(), 'server_updated_by' => null])->save();

        $offline = $this->op('price_list', [
            'id' => self::ulid('CF', 1), 'device_id' => self::PHONE_A, 'variant_id' => self::ulid('VA', 1),
            'sale_price_cents' => 1800, 'valid_from' => '2026-09-23T15:01:00.000Z', 'valid_to' => null,
            'created_at' => '2026-09-23T15:01:00.000Z', 'updated_at' => '2026-09-23T15:01:00.000Z', 'deleted_at' => null,
        ]);
        $this->push([$offline])->assertOk()->assertJsonPath('rejected', []);

        $current = PosPrice::query()->where('variant_id', self::ulid('VA', 1))->orderByDesc('valid_from')->first();
        $this->assertSame(2000, $current?->sale_price_cents);
    }

    public function test_update_nao_troca_dono_nem_data_de_criacao(): void
    {
        $this->push($this->catalogOps())->assertOk();

        $this->push([$this->op('products', ['id' => self::ulid('PR', 1), 'device_id' => self::PHONE_B, 'updated_at' => '2026-09-23T15:01:00.000Z'], 'update')])
            ->assertOk()->assertJsonPath('rejected.0.reason', 'invalid_payload')
            ->assertJsonPath('rejected.0.fields', ['device_id']);
    }

    public function test_update_parcial_valida_o_registro_inteiro(): void
    {
        $this->push($this->catalogOps())->assertOk();

        $this->push([$this->op('variants', ['id' => self::ulid('VA', 1), 'size' => 'GG', 'updated_at' => '2026-09-23T15:01:00.000Z'], 'update')])
            ->assertOk()->assertJsonPath('rejected.0.fields', ['size']);
    }

    public function test_delete_de_cadastro_e_soft_delete(): void
    {
        $this->push($this->catalogOps())->assertOk();

        $this->push([$this->op('products', ['id' => self::ulid('PR', 1), 'updated_at' => '2026-09-23T15:01:00.000Z'], 'delete')])
            ->assertOk()->assertJsonPath('rejected', []);

        $this->assertSame('2026-09-23 15:01:00.000', PosProduct::query()->sole()->deleted_at?->format('Y-m-d H:i:s.v'));
    }

    public function test_ultima_venda_do_aparelho_so_aumenta(): void
    {
        $seq = fn (int $n): array => $this->op('devices', ['id' => self::PHONE_A, 'last_sale_seq' => $n, 'updated_at' => '2026-09-23T15:01:00.000Z'], 'update');

        $this->push([$seq(5), $seq(3)])->assertOk()->assertJsonPath('rejected', []);
        $this->assertSame(5, PosDevice::query()->findOrFail(self::PHONE_A)->last_sale_seq);

        $this->push([$this->op('devices', ['id' => self::PHONE_A, 'letter' => 'Z', 'updated_at' => '2026-09-23T15:01:00.000Z'], 'update')])
            ->assertOk()->assertJsonPath('rejected.0.fields', ['letter']);
        $this->pair(self::PHONE_B, 'B');
        $this->push([$this->op('devices', ['id' => self::PHONE_B, 'last_sale_seq' => 9, 'updated_at' => '2026-09-23T15:01:00.000Z'], 'update')])
            ->assertOk()->assertJsonPath('rejected.0.reason', 'op_not_allowed');
    }

    // ---- Envelope e tamanho ------------------------------------------------------------------------

    public function test_lote_acima_de_200_operacoes_da_422(): void
    {
        $ops = array_fill(0, 201, $this->catalogOps()[0]);

        $this->push($ops)->assertStatus(422)->assertJsonPath('code', 'invalid_batch');
    }

    public function test_corpo_acima_de_128_kb_da_413_payload_too_large(): void
    {
        $ops = $this->catalogOps();
        $ops[0]['payload']['name'] = str_repeat('x', 130 * 1024);

        $this->push($ops)->assertStatus(413)->assertJsonPath('code', 'payload_too_large');
        $this->assertSame(0, PosProcessedOp::query()->count());
    }

    /**
     * @return array<string, mixed>
     */
    private function eventOp(int $n, string $status, string $device = self::PHONE_A): array
    {
        return $this->op('events', [
            'id' => self::ulid('EV', $n), 'device_id' => $device, 'name' => 'AnimeCon '.$n, 'venue' => null,
            'city' => 'São Paulo', 'starts_on' => '2026-09-23', 'ends_on' => '2026-09-24', 'booth_cost_cents' => 30000,
            'travel_cost_cents' => 0, 'status' => $status, 'created_at' => self::PHONE_NOW,
            'updated_at' => self::PHONE_NOW, 'deleted_at' => null,
        ]);
    }

    /**
     * Edição pelo painel (passo 2.4): grava com `server_updated_by` vazio.
     *
     * @param  array<string, mixed>  $changes
     */
    private function panelEdit(PosModel $row, array $changes): void
    {
        $row->fill($changes)->forceFill(['server_updated_at' => PosSyncTime::now(), 'server_updated_by' => null])->save();
    }
}
