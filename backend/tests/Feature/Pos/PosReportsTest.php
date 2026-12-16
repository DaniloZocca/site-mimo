<?php

declare(strict_types=1);

namespace Tests\Feature\Pos;

use App\Enums\OrderStatus;
use App\Filament\Pages\PosChannelSales;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Pos\PosEvent;
use App\Models\Pos\PosSale;
use App\Models\ProductionLog;
use App\Models\User;
use App\Services\Pos\PosReports;
use Carbon\CarbonImmutable;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\Characterization\Support\CharacterizationTestCase;
use Tests\Feature\Pos\Support\PosSyncClient;

/**
 * M-106 (Mimoo PDV, passo 2.4): contas do painel. Feira com as regras do app (`fair.ts`): estornada fora,
 * CMV half-up na soma, líquido = bruto − banca − deslocamento. Vendas por canal (ajuste 2 do Zocca): Site
 * pelo critério único de pago, sem revisão, cancelado e frete; só agregados.
 */
#[Group('characterization')]
class PosReportsTest extends CharacterizationTestCase
{
    use PosSyncClient;

    private const EVENT = '01JEPDV0EV0000000000000001';

    private const EVENT_LOCATION = '01JEPDV0EK0000000000000001';

    protected function setUp(): void
    {
        parent::setUp();
        $this->pair();
        $this->actingAs(User::factory()->create(['is_admin' => true]));
        Filament::setCurrentPanel(Filament::getPanel('admin'));
    }

    /**
     * Feira com 10 chaveiros levados, 3 vendas de 2 (uma com R$ 5,00 de desconto, uma estornada) e 1 perda.
     */
    private function fair(): void
    {
        $stamp = ['device_id' => self::PHONE_A, 'created_at' => self::PHONE_NOW];
        $catalog = $stamp + ['updated_at' => self::PHONE_NOW, 'deleted_at' => null];
        $ops = [
            ...$this->catalogOps(),
            $this->op('events', [
                'id' => self::EVENT, 'name' => 'Anime Fest', 'venue' => null, 'city' => 'Curitiba',
                'starts_on' => '2026-09-23', 'ends_on' => '2026-09-24', 'booth_cost_cents' => 20000,
                'travel_cost_cents' => 5000, 'status' => 'open',
            ] + $catalog),
            $this->op('stock_locations', [
                'id' => self::EVENT_LOCATION, 'type' => 'event', 'name' => 'Anime Fest', 'event_id' => self::EVENT,
                'holder_device_id' => null,
            ] + $catalog),
            $this->productionOp(1, 10),
            $this->op('stock_movements', ['id' => self::ulid('AX', 1), 'variant_id' => self::ulid('VA', 1), 'location_id' => self::ulid('WH', 1), 'qty' => -10, 'type' => 'allocate_out', 'ref_type' => null, 'ref_id' => null, 'reason' => null] + $stamp),
            $this->op('stock_movements', ['id' => self::ulid('AY', 1), 'variant_id' => self::ulid('VA', 1), 'location_id' => self::EVENT_LOCATION, 'qty' => 10, 'type' => 'allocate_in', 'ref_type' => null, 'ref_id' => null, 'reason' => null] + $stamp),
            $this->op('stock_movements', ['id' => self::ulid('PS', 1), 'variant_id' => self::ulid('VA', 1), 'location_id' => self::EVENT_LOCATION, 'qty' => -1, 'type' => 'loss', 'ref_type' => null, 'ref_id' => null, 'reason' => 'Quebrou'] + $stamp),
        ];

        foreach ([1, 2, 3] as $n) {
            $discount = $n === 2 ? 500 : 0;
            $sale = $this->saleOps($n, ['event_id' => self::EVENT, 'discount_cents' => $discount, 'total_cents' => 3000 - $discount], ['amount_cents' => 3000 - $discount, 'change_cents' => 2000 + $discount]);
            $sale[3]['payload']['location_id'] = self::EVENT_LOCATION;
            array_push($ops, ...$sale);
        }
        $ops[] = $this->op('sale_voids', ['id' => self::ulid('VD', 3), 'sale_id' => self::ulid('SA', 3), 'reason' => 'Cliente desistiu'] + $stamp);
        $ops[] = $this->op('stock_movements', ['id' => self::ulid('MV', 503), 'variant_id' => self::ulid('VA', 1), 'location_id' => self::EVENT_LOCATION, 'qty' => 2, 'type' => 'sale_void', 'ref_type' => 'sale', 'ref_id' => self::ulid('SA', 3), 'reason' => null] + $stamp);

        $this->push($ops)->assertOk()->assertJsonPath('rejected', []);
    }

    public function test_resultado_da_feira_com_as_contas_do_app(): void
    {
        $this->fair();
        $event = PosEvent::query()->findOrFail(self::EVENT);

        // Faturamento 3000 + 2500; CMV 4 × 1.239.360 µ = 4.957.440 µ → R$ 495,74 (half-up: ,744 → ,74)
        $this->assertSame([
            'sales' => 2,
            'voided' => 1,
            'pieces' => 4,
            'revenue_cents' => 5500,
            'cmv_cents' => 496,
            'gross_profit_cents' => 5004,
            'booth_cost_cents' => 20000,
            'travel_cost_cents' => 5000,
            'net_profit_cents' => -19996,
        ], app(PosReports::class)->eventResult($event));
    }

    public function test_cmv_arredonda_uma_vez_na_soma(): void
    {
        $this->assertSame(50, PosReports::microToCents(495_000));
        $this->assertSame(49, PosReports::microToCents(494_999));
        $this->assertSame(-50, PosReports::microToCents(-495_000));
    }

    public function test_levado_vendido_e_sobra_da_feira(): void
    {
        $this->fair();

        $this->assertSame([[
            'variant_id' => self::ulid('VA', 1),
            'sku' => 'CH001-ROSA',
            'name' => 'Chaveiro Vaquinha',
            'taken' => 10,
            'sold' => 6,
            'voided' => 2,
            'adjusted' => -1,
            'count_diff' => 0,
            'returned' => 0,
            'expected_left' => 5,
            'divergent' => false,
        ]], app(PosReports::class)->eventStock(PosEvent::query()->findOrFail(self::EVENT)));
    }

    public function test_paginas_do_pdv_abrem(): void
    {
        $this->fair();

        foreach ([
            '/admin/pos/pos-events', '/admin/pos/pos-events/'.self::EVENT, '/admin/pos/pos-sales',
            '/admin/pos/pos-sales/'.self::ulid('SA', 2), '/admin/pos/pos-divergences', '/admin/pos/pos-devices',
            '/admin/pos/pos-products', '/admin/pos/pos-products/'.self::ulid('PR', 1).'/edit',
            '/admin/pos/pos-variants/'.self::ulid('VA', 1).'/edit', '/admin/pos/pos-filaments',
            '/admin/pos/pos-components', '/admin/pos/pos-cost-settings', '/admin/pos/pos-cost-settings/create',
            '/admin/pos/pos-materials', '/admin/pdv/vendas-por-canal',
        ] as $url) {
            $this->get($url)->assertOk();
        }

        $this->get('/admin/pos/pos-events/'.self::EVENT)->assertSee('Lucro líquido')->assertSee('-199,96');
    }

    // ---- Ajuste 2: vendas por canal ----------------------------------------------------------------------

    public function test_scope_pago_deixa_fora_pendente_revisao_e_cancelado(): void
    {
        $paid = collect(Order::PAID_STATUSES)->map(fn (OrderStatus $s) => Order::factory()->status($s)->create());
        Order::factory()->status(OrderStatus::PENDING_PAYMENT)->create();
        Order::factory()->status(OrderStatus::CANCELLED)->create(['paid_at' => now()]);
        $review = Order::factory()->status(OrderStatus::CANCELLED)->create();
        ProductionLog::factory()->create(['order_id' => $review->id, 'is_internal' => true, 'code' => ProductionLog::CODE_PAYMENT_REVIEW]);

        $this->assertEqualsCanonicalizing($paid->pluck('id')->all(), Order::query()->paid()->pluck('id')->all());
    }

    public function test_vendas_por_canal_somam_site_sem_frete_e_pdv_sem_estorno(): void
    {
        $this->fair();
        $this->push($this->saleOps(4))->assertOk(); // Ateliê: 2 peças, R$ 30,00

        // Site: dois pagos (R$ 100,00 com R$ 15,00 de frete; R$ 63,00 com R$ 18,00), um pendente, um cancelado
        $a = Order::factory()->status(OrderStatus::IN_QUEUE)->create(['total_cents' => 10000, 'shipping_cost_cents' => 1500]);
        OrderItem::factory()->create(['order_id' => $a->id, 'quantity' => 2, 'unit_price_cents' => 4250]);
        $b = Order::factory()->status(OrderStatus::DELIVERED)->create(['total_cents' => 6300, 'shipping_cost_cents' => 1800]);
        OrderItem::factory()->create(['order_id' => $b->id, 'quantity' => 1, 'unit_price_cents' => 4500]);
        $pending = Order::factory()->status(OrderStatus::PENDING_PAYMENT)->create();
        OrderItem::factory()->create(['order_id' => $pending->id, 'quantity' => 5]);
        Order::factory()->status(OrderStatus::CANCELLED)->create();
        // Fora do período
        Order::factory()->status(OrderStatus::DELIVERED)->create(['created_at' => now()->subMonths(2)]);

        $rows = app(PosReports::class)->salesByChannel(CarbonImmutable::parse('2026-09-01'), CarbonImmutable::parse('2026-09-30'));
        $byChannel = collect($rows)->keyBy('channel');

        $this->assertSame(['channel' => 'site', 'label' => 'Site', 'orders' => 2, 'pieces' => 3, 'revenue_cents' => 13000, 'average_ticket_cents' => 6500], $byChannel['site']);
        $this->assertSame(['channel' => 'event:'.self::EVENT, 'label' => 'Feira: Anime Fest', 'orders' => 2, 'pieces' => 4, 'revenue_cents' => 5500, 'average_ticket_cents' => 2750], $byChannel['event:'.self::EVENT]);
        $this->assertSame(['channel' => 'atelier', 'label' => 'Ateliê', 'orders' => 1, 'pieces' => 2, 'revenue_cents' => 3000, 'average_ticket_cents' => 3000], $byChannel['atelier']);

        // Só agregados: nada de cliente
        $json = (string) json_encode($rows);
        foreach (['Fernanda', 'example.com', '52998224725', 'MIMOO-'] as $private) {
            $this->assertStringNotContainsString($private, $json);
        }
    }

    public function test_relatorio_nao_escreve_nas_tabelas_da_loja(): void
    {
        Order::factory()->status(OrderStatus::SHIPPED)->create();
        $writes = [];
        DB::listen(function ($query) use (&$writes): void {
            if (preg_match('/^\s*(insert|update|delete)/i', $query->sql) === 1) {
                $writes[] = $query->sql;
            }
        });

        Livewire::test(PosChannelSales::class)
            ->fillForm(['from' => '2026-09-01', 'to' => '2026-09-30'])
            ->assertSee('Site');

        $this->assertSame([], array_values(array_filter($writes, fn (string $sql): bool => preg_match('/"?(orders|order_items)"?/', $sql) === 1)));
        $this->assertSame(0, PosSale::query()->count());
    }
}
