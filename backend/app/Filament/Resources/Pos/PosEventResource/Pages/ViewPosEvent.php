<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosEventResource\Pages;

use App\Filament\Resources\Pos\PosDivergenceResource;
use App\Filament\Resources\Pos\PosEventResource;
use App\Filament\Resources\Pos\PosFields;
use App\Models\Pos\PosEvent;
use App\Services\Pos\PosReports;
use Filament\Infolists\Components;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;

/**
 * M-106: resultado da feira (faturamento, CMV, lucros) e levado × vendido × sobra por SKU.
 */
class ViewPosEvent extends ViewRecord
{
    protected static string $resource = PosEventResource::class;

    public function infolist(Infolist $infolist): Infolist
    {
        /** @var PosEvent $event */
        $event = $this->getRecord();
        $reports = app(PosReports::class);
        $result = $reports->eventResult($event);
        $money = fn (string $key): string => PosFields::brl($result[$key]);

        return $infolist->schema([
            Components\Section::make('Feira')->schema([
                Components\TextEntry::make('name')->label('Nome'),
                Components\TextEntry::make('venue')->label('Local')->placeholder('—'),
                Components\TextEntry::make('city')->label('Cidade')->placeholder('—'),
                Components\TextEntry::make('starts_on')->label('Início')->date('d/m/Y'),
                Components\TextEntry::make('ends_on')->label('Fim')->date('d/m/Y'),
                Components\TextEntry::make('status')->label('Situação')
                    ->formatStateUsing(fn (string $state): string => PosEventResource::STATUSES[$state] ?? $state),
            ])->columns(3),
            Components\Section::make('Resultado')
                ->description('Sem as vendas estornadas. Taxas da maquininha ainda fora do lucro líquido (P8).')
                ->schema([
                    Components\TextEntry::make('r_sales')->label('Vendas')->state((string) $result['sales']),
                    Components\TextEntry::make('r_voided')->label('Estornadas')->state((string) $result['voided']),
                    Components\TextEntry::make('r_pieces')->label('Peças')->state((string) $result['pieces']),
                    Components\TextEntry::make('r_revenue')->label('Faturamento')->state($money('revenue_cents')),
                    Components\TextEntry::make('r_cmv')->label('CMV')->state($money('cmv_cents')),
                    Components\TextEntry::make('r_gross')->label('Lucro bruto')->state($money('gross_profit_cents')),
                    Components\TextEntry::make('r_booth')->label('Banca')->state($money('booth_cost_cents')),
                    Components\TextEntry::make('r_travel')->label('Deslocamento')->state($money('travel_cost_cents')),
                    Components\TextEntry::make('r_net')->label('Lucro líquido')->state($money('net_profit_cents'))->weight('bold'),
                ])->columns(3),
            Components\Section::make('Estoque da feira')->schema([
                Components\RepeatableEntry::make('stock')
                    ->label('')
                    ->state($reports->eventStock($event))
                    ->schema([
                        Components\TextEntry::make('sku')->label('SKU'),
                        Components\TextEntry::make('name')->label('Produto'),
                        Components\TextEntry::make('taken')->label('Levado'),
                        Components\TextEntry::make('sold')->label('Vendido'),
                        Components\TextEntry::make('voided')->label('Estornado'),
                        Components\TextEntry::make('adjusted')->label('Ajustes'),
                        Components\TextEntry::make('expected_left')->label('Sobra esperada'),
                        Components\TextEntry::make('count_diff')->label('Contagem'),
                        Components\TextEntry::make('divergent')->label('Divergência')
                            ->formatStateUsing(fn (bool $state): string => $state ? 'Sim' : '—')
                            ->color(fn (bool $state): string => $state ? 'danger' : 'gray'),
                    ])->columns(9),
            ]),
            Components\Section::make('Divergências')->schema([
                Components\TextEntry::make('divergences')->label('')
                    ->state(fn (): string => ($n = $reports->eventDivergences($event)->count()) === 0
                        ? 'Nenhuma.'
                        : "{$n} registrada(s). Veja e resolva em Divergências.")
                    ->url(PosDivergenceResource::getUrl('index')),
            ]),
        ]);
    }
}
