<?php

declare(strict_types=1);

namespace Tests\Feature\Pos\Support;

use App\Services\Pos\PosDeviceTokens;
use Illuminate\Testing\TestResponse;

/**
 * M-105: o celular do Mimoo PDV falando com o sync: pareia pelo convite, monta operações do outbox como o
 * app grava (registro inteiro no insert, patch no update) e chama push/pull com os cabeçalhos do §11.
 */
trait PosSyncClient
{
    protected const PHONE_A = '01JEPDV0DV0000000000000001';

    protected const PHONE_B = '01JEPDV0DV0000000000000002';

    protected const PHONE_NOW = '2026-09-23T14:59:00.123Z';

    /** @var array<string, string> token por aparelho */
    protected array $tokens = [];

    private int $opSeq = 0;

    /** ULID válido (Crockford, maiúsculas) com um prefixo legível: `ulid('SA', 1)`. */
    protected static function ulid(string $tag, int $n): string
    {
        return '01JEPDV0'.$tag.str_pad((string) $n, 16, '0', STR_PAD_LEFT);
    }

    protected function pairingCode(): string
    {
        return app(PosDeviceTokens::class)->createPairingCode()['code'];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    protected function deviceRow(string $id = self::PHONE_A, string $letter = 'A', array $overrides = []): array
    {
        return array_merge([
            'id' => $id,
            'name' => 'Celular '.$letter,
            'letter' => $letter,
            'role' => 'owner',
            'last_sale_seq' => 0,
            'created_at' => '2026-09-01T10:00:00.000Z',
            'updated_at' => '2026-09-01T10:00:00.000Z',
        ], $overrides);
    }

    protected function pairRequest(string $code, string $id = self::PHONE_A, string $letter = 'A'): TestResponse
    {
        return $this->postJson('/api/pos/devices/pair', ['code' => $code, 'device' => $this->deviceRow($id, $letter)]);
    }

    protected function pair(string $id = self::PHONE_A, string $letter = 'A'): string
    {
        $response = $this->pairRequest($this->pairingCode(), $id, $letter)->assertCreated();

        return $this->tokens[$id] = (string) $response->json('token');
    }

    /**
     * @return array<string, string>
     */
    protected function syncHeaders(string $device = self::PHONE_A): array
    {
        return [
            'Authorization' => 'Bearer '.$this->tokens[$device],
            'X-Device-Id' => $device,
            'X-App-Version' => '0.2.0',
            'X-Schema-Version' => '3',
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $ops
     */
    protected function push(array $ops, string $device = self::PHONE_A): TestResponse
    {
        return $this->postJson('/api/pos/sync/push', ['device_id' => $device, 'ops' => $ops], $this->syncHeaders($device));
    }

    protected function pull(?string $checkpoint = null, int $limit = 500, string $device = self::PHONE_A): TestResponse
    {
        $query = http_build_query(array_filter(['checkpoint' => $checkpoint, 'limit' => $limit], fn ($v) => $v !== null));

        return $this->getJson('/api/pos/sync/pull?'.$query, $this->syncHeaders($device));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function op(string $entity, array $payload, string $op = 'insert', ?string $base = null): array
    {
        $this->opSeq++;
        $built = [
            'op_id' => self::ulid('QP', $this->opSeq),
            'entity' => $entity,
            'entity_id' => $payload['id'],
            'op' => $op,
            'created_at' => self::PHONE_NOW,
            'payload' => $payload,
        ];
        if ($base !== null) {
            $built['base_server_updated_at'] = $base;
        }

        return $built;
    }

    /**
     * Catálogo mínimo do aparelho: material, filamento, produto, variação e o Ateliê.
     *
     * @return list<array<string, mixed>>
     */
    protected function catalogOps(string $device = self::PHONE_A): array
    {
        $stamp = ['device_id' => $device, 'created_at' => self::PHONE_NOW, 'updated_at' => self::PHONE_NOW];

        return [
            $this->op('materials', ['id' => self::ulid('MA', 1), 'name' => 'PLA Silk', 'deleted_at' => null] + $stamp),
            $this->op('filaments', [
                'id' => self::ulid('FM', 1), 'material_id' => self::ulid('MA', 1), 'brand' => 'Multifila',
                'color' => 'Rosa', 'price_per_kg_cents' => 12000, 'active' => 1, 'deleted_at' => null,
            ] + $stamp),
            $this->op('products', [
                'id' => self::ulid('PR', 1), 'code' => 'CH001', 'name' => 'Chaveiro Vaquinha',
                'short_name' => 'Chaveiro Vaquinha', 'category' => 'Chaveiros', 'tags' => '["vaquinha"]',
                'photo_path' => null, 'status' => 'active', 'sort_order' => 1, 'note' => null, 'deleted_at' => null,
            ] + $stamp),
            $this->op('variants', [
                'id' => self::ulid('VA', 1), 'product_id' => self::ulid('PR', 1), 'sku' => 'CH001-ROSA',
                'size' => null, 'color_label' => 'Rosa', 'swatch' => ['#FF85B2'], 'filament_id' => self::ulid('FM', 1),
                'weight_mg' => 12500, 'print_seconds' => 3600, 'assembly_minutes' => 5, 'packaging_id' => null,
                'barcode' => null, 'active' => 1, 'deleted_at' => null,
            ] + $stamp),
            $this->op('stock_locations', [
                'id' => self::ulid('WH', 1), 'type' => 'warehouse', 'name' => 'Ateliê', 'event_id' => null,
                'holder_device_id' => null, 'deleted_at' => null,
            ] + $stamp),
        ];
    }

    /**
     * Venda de 2 chaveiros a R$ 15,00 em dinheiro (recebeu R$ 50,00, troco R$ 20,00) com item, pagamento e
     * baixa no Ateliê, na ordem em que o `registerSale` do app grava no outbox.
     *
     * @param  array<string, mixed>  $sale
     * @param  array<string, mixed>  $payment
     * @return list<array<string, mixed>>
     */
    protected function saleOps(int $n = 1, array $sale = [], array $payment = [], string $device = self::PHONE_A, int $qty = 2): array
    {
        $saleId = self::ulid('SA', $n);
        $letter = $device === self::PHONE_A ? 'A' : 'B';
        $stamp = ['device_id' => $device, 'created_at' => self::PHONE_NOW];
        $subtotal = 1500 * $qty;

        return [
            $this->op('sales', array_merge([
                'id' => $saleId, 'short_code' => sprintf('V-%s-%04d', $letter, $n), 'event_id' => null,
                'customer_origin' => null, 'subtotal_cents' => $subtotal, 'discount_cents' => 0,
                'total_cents' => $subtotal, 'discount_reason' => null,
            ] + $stamp, $sale)),
            $this->op('sale_items', [
                'id' => self::ulid('SM', $n), 'sale_id' => $saleId, 'variant_id' => self::ulid('VA', 1),
                'bundle_id' => null, 'qty' => $qty, 'unit_price_cents_snapshot' => 1500,
                'unit_cost_micro_snapshot' => 1_239_360, 'discount_cents' => 0,
            ] + $stamp),
            $this->op('payments', array_merge([
                'id' => self::ulid('PG', $n), 'sale_id' => $saleId, 'method' => 'cash', 'card_type' => null,
                'amount_cents' => $subtotal, 'received_cents' => 5000, 'change_cents' => 5000 - $subtotal,
                'bank_account' => null, 'card_brand' => null, 'installments' => null, 'external_ref' => null,
                'status' => 'confirmed',
            ] + $stamp, $payment)),
            $this->op('stock_movements', [
                'id' => self::ulid('MV', $n), 'variant_id' => self::ulid('VA', 1), 'location_id' => self::ulid('WH', 1),
                'qty' => -$qty, 'type' => 'sale', 'ref_type' => 'sale', 'ref_id' => $saleId, 'reason' => null,
            ] + $stamp),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function productionOp(int $n, int $qty, string $device = self::PHONE_A): array
    {
        return $this->op('stock_movements', [
            'id' => self::ulid('MV', 900 + $n), 'device_id' => $device, 'variant_id' => self::ulid('VA', 1),
            'location_id' => self::ulid('WH', 1), 'qty' => $qty, 'type' => 'production_in', 'ref_type' => null,
            'ref_id' => null, 'reason' => null, 'created_at' => self::PHONE_NOW,
        ]);
    }
}
