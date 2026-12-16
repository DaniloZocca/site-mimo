<?php

declare(strict_types=1);

namespace App\Filament\Pages;

use App\Services\Pos\PosReports;
use Carbon\CarbonImmutable;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Forms\Form;
use Filament\Pages\Page;

/**
 * M-106 (Mimoo PDV): vendas por canal no período: Site (pedidos pagos, só itens), cada feira e Ateliê. Só
 * agregados, só leitura; nenhum dado de cliente.
 *
 * @property Form $form
 */
class PosChannelSales extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $navigationGroup = 'Mimoo PDV';

    protected static ?string $navigationLabel = 'Vendas por canal';

    protected static ?string $title = 'Vendas por canal';

    protected static ?string $slug = 'pdv/vendas-por-canal';

    protected static ?int $navigationSort = 3;

    protected static string $view = 'filament.pages.pos-channel-sales';

    /** @var array{from: ?string, to: ?string} */
    public array $period = ['from' => null, 'to' => null];

    public function mount(): void
    {
        $today = CarbonImmutable::now(PosReports::TIMEZONE);
        $this->form->fill([
            'from' => $today->startOfMonth()->format('Y-m-d'),
            'to' => $today->format('Y-m-d'),
        ]);
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                Forms\Components\DatePicker::make('from')->label('De')->required()->live(),
                Forms\Components\DatePicker::make('to')->label('Até')->required()->live()->afterOrEqual('from'),
            ])
            ->columns(2)
            ->statePath('period');
    }

    /**
     * @return list<array{channel: string, label: string, orders: int, pieces: int, revenue_cents: int, average_ticket_cents: int}>
     */
    public function getRows(): array
    {
        $from = $this->period['from'] ?? null;
        $to = $this->period['to'] ?? null;
        if (! is_string($from) || ! is_string($to) || $from === '' || $to === '' || $to < $from) {
            return [];
        }

        return app(PosReports::class)->salesByChannel(
            CarbonImmutable::parse($from, PosReports::TIMEZONE),
            CarbonImmutable::parse($to, PosReports::TIMEZONE),
        );
    }
}
