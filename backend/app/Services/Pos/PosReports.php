<?php

declare(strict_types=1);

namespace App\Services\Pos;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Pos\PosDivergence;
use App\Models\Pos\PosEvent;
use App\Models\Pos\PosSale;
use App\Models\Pos\PosSaleItem;
use App\Models\Pos\PosStockLocation;
use App\Models\Pos\PosStockMovement;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;

/**
 * M-106 (Mimoo PDV, passo 2.4): contas do painel, só leitura. Mesmas regras do app (`src/domain/fair.ts`):
 * venda estornada fica fora; CMV = Σ qty × custo snapshot em micro, arredondado half-up uma vez, na soma;
 * lucro líquido = bruto − banca − deslocamento (as taxas da maquininha esperam a P8).
 */
final class PosReports
{
    private const MICRO_PER_CENT = 10_000;

    /** O dia do relatório é o dia da loja. */
    public const TIMEZONE = 'America/Sao_Paulo';

    /** Micro → centavos, half-up (o único arredondamento do dinheiro, regra 1 do app). */
    public static function microToCents(int $micro): int
    {
        $magnitude = abs($micro);
        $rounded = intdiv($magnitude, self::MICRO_PER_CENT) + (($magnitude % self::MICRO_PER_CENT) * 2 >= self::MICRO_PER_CENT ? 1 : 0);

        return $micro < 0 ? -$rounded : $rounded;
    }

    /**
     * Resultado da feira (vendas não estornadas).
     *
     * @return array{sales: int, voided: int, pieces: int, revenue_cents: int, cmv_cents: int, gross_profit_cents: int, booth_cost_cents: int, travel_cost_cents: int, net_profit_cents: int}
     */
    public function eventResult(PosEvent $event): array
    {
        $sales = PosSale::query()->where('event_id', $event->getKey())->withExists('void')->get();
        $valid = $sales->where('void_exists', false);

        $items = PosSaleItem::query()->whereIn('sale_id', $valid->modelKeys())->get(['qty', 'unit_cost_micro_snapshot']);
        $cmvMicro = 0;
        foreach ($items as $item) {
            $cmvMicro += $item->qty * $item->unit_cost_micro_snapshot;
        }

        $revenue = (int) $valid->sum('total_cents');
        $cmv = self::microToCents($cmvMicro);
        $gross = $revenue - $cmv;
        $booth = (int) $event->booth_cost_cents;
        $travel = (int) $event->travel_cost_cents;

        return [
            'sales' => $valid->count(),
            'voided' => $sales->count() - $valid->count(),
            'pieces' => (int) $items->sum('qty'),
            'revenue_cents' => $revenue,
            'cmv_cents' => $cmv,
            'gross_profit_cents' => $gross,
            'booth_cost_cents' => $booth,
            'travel_cost_cents' => $travel,
            'net_profit_cents' => $gross - $booth - $travel,
        ];
    }

    /**
     * Levado × vendido × sobra por variação, do livro-razão do(s) local(is) da feira (como o `fairStockSummary`).
     *
     * @return list<array{variant_id: string, sku: string, name: string, taken: int, sold: int, voided: int, adjusted: int, expected_left: int, count_diff: int, returned: int, divergent: bool}>
     */
    public function eventStock(PosEvent $event): array
    {
        $locations = PosStockLocation::query()->where('event_id', $event->getKey())->pluck('id');
        $movements = PosStockMovement::query()
            ->with('variant.product')
            ->whereIn('location_id', $locations)
            ->orderBy('created_at')->orderBy('id')
            ->get();

        $lines = [];
        foreach ($movements as $m) {
            $key = (string) $m->variant_id;
            $lines[$key] ??= [
                'variant_id' => $key,
                'sku' => (string) $m->variant?->sku,
                'name' => (string) $m->variant?->product?->name,
                'taken' => 0, 'sold' => 0, 'voided' => 0, 'adjusted' => 0, 'count_diff' => 0, 'returned' => 0,
                'sold_without_stock' => false,
            ];
            $qty = (int) $m->qty;
            match ($m->type) {
                'allocate_in', 'allocate_out' => $lines[$key]['taken'] += $qty,
                'sale' => $lines[$key]['sold'] -= $qty,
                'sale_void' => $lines[$key]['voided'] += $qty,
                'return_out' => $lines[$key]['returned'] -= $qty,
                'adjust' => $m->reason === 'Contagem no fechamento'
                    ? $lines[$key]['count_diff'] += $qty
                    : $lines[$key]['adjusted'] += $qty,
                default => $lines[$key]['adjusted'] += $qty,
            };
            if ($m->type === 'sale' && $m->reason === 'Vendido sem saldo') {
                $lines[$key]['sold_without_stock'] = true;
            }
        }

        return array_values(array_map(function (array $l): array {
            $expected = $l['taken'] - $l['sold'] + $l['voided'] + $l['adjusted'];
            $divergent = $l['sold_without_stock'] || $expected < 0 || $l['count_diff'] !== 0;
            unset($l['sold_without_stock']);

            return $l + ['expected_left' => $expected, 'divergent' => $divergent];
        }, $lines));
    }

    /**
     * Divergências ligadas à feira: segunda feira aberta (a própria), venda dela e movimentação nos locais dela.
     *
     * @return Builder<PosDivergence>
     */
    public function eventDivergences(PosEvent $event): Builder
    {
        $id = $event->getKey();

        return PosDivergence::query()->where(fn (Builder $q) => $q
            ->where(fn (Builder $e) => $e->where('entity', 'events')->where('entity_id', $id))
            ->orWhere(fn (Builder $s) => $s->where('entity', 'sales')
                ->whereIn('entity_id', PosSale::query()->where('event_id', $id)->select('id')))
            ->orWhere(fn (Builder $m) => $m->where('entity', 'stock_movements')
                ->whereIn('entity_id', PosStockMovement::query()
                    ->whereIn('location_id', PosStockLocation::query()->where('event_id', $id)->select('id'))
                    ->select('id'))));
    }

    /**
     * Vendas por canal no período [de, até] (dias de São Paulo, inclusive; pedido pela data em que foi feito): Site (pedidos pagos, só os itens,
     * sem frete), cada feira e Ateliê (venda do PDV sem feira). Só agregados; nenhum dado de cliente.
     *
     * @return list<array{channel: string, label: string, orders: int, pieces: int, revenue_cents: int, average_ticket_cents: int}>
     */
    public function salesByChannel(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $start = CarbonImmutable::parse($from->format('Y-m-d'), self::TIMEZONE)->startOfDay()->utc();
        $end = CarbonImmutable::parse($to->format('Y-m-d'), self::TIMEZONE)->endOfDay()->utc();
        $rows = [];

        // Site: só leitura nas tabelas da loja, pelo critério único `Order::paid()`
        $paid = Order::query()->paid()->whereBetween('created_at', [$start, $end]);
        $orders = (clone $paid)->count();
        $siteRevenue = (int) (clone $paid)->sum('total_cents') - (int) (clone $paid)->sum('shipping_cost_cents');
        $sitePieces = (int) OrderItem::query()->whereIn('order_id', (clone $paid)->select('id'))->sum('quantity');
        $rows[] = self::row('site', 'Site', $orders, $sitePieces, $siteRevenue);

        $sales = PosSale::query()
            ->whereDoesntHave('void')
            ->whereBetween('created_at', [PosSyncTime::storage($start), PosSyncTime::storage($end)])
            ->withSum('items', 'qty')
            ->get(['id', 'event_id', 'total_cents']);

        $events = PosEvent::query()->whereIn('id', $sales->pluck('event_id')->filter()->unique())->get()->keyBy('id');
        foreach ($sales->groupBy(fn (PosSale $s): string => (string) $s->event_id) as $eventId => $group) {
            $label = $eventId === '' ? 'Ateliê' : 'Feira: '.($events[$eventId]->name ?? $eventId);
            $rows[] = self::row(
                $eventId === '' ? 'atelier' : 'event:'.$eventId,
                $label,
                $group->count(),
                (int) $group->sum('items_sum_qty'),
                (int) $group->sum('total_cents'),
            );
        }

        return $rows;
    }

    /**
     * @return array{channel: string, label: string, orders: int, pieces: int, revenue_cents: int, average_ticket_cents: int}
     */
    private static function row(string $channel, string $label, int $orders, int $pieces, int $revenue): array
    {
        // Ticket médio em centavos, half-up
        $average = $orders === 0 ? 0 : intdiv($revenue * 2 + $orders, $orders * 2);

        return [
            'channel' => $channel,
            'label' => $label,
            'orders' => $orders,
            'pieces' => $pieces,
            'revenue_cents' => $revenue,
            'average_ticket_cents' => $average,
        ];
    }
}
