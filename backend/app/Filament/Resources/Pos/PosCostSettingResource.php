<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos;

use App\Filament\Resources\Pos\PosCostSettingResource\Pages;
use App\Models\Pos\PosCostSetting;
use App\Support\DecimalInput;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * M-106: parâmetros do custo (kWh, consumo da impressora, hora de trabalho, margem padrão). Nunca edita:
 * "Novos parâmetros" grava uma linha nova que vale a partir de agora; as antigas ficam de histórico.
 */
class PosCostSettingResource extends Resource
{
    protected static ?string $model = PosCostSetting::class;

    protected static ?string $navigationIcon = 'heroicon-o-calculator';

    protected static ?string $navigationGroup = 'Mimoo PDV';

    protected static ?string $modelLabel = 'Parâmetros de custo';

    protected static ?string $pluralModelLabel = 'Parâmetros de custo';

    protected static ?int $navigationSort = 15;

    public static function form(Form $form): Form
    {
        return $form->schema([
            PosFields::micro('kwh_price_micro', 'Preço do kWh', PosFields::MAX_KWH_PRICE_MICRO),
            PosFields::scaled('printer_kwh_per_hour_milli', 'Consumo da impressora (kWh por hora)', 3, PosFields::MAX_KWH_PER_HOUR_MILLI)
                ->helperText('Até 3 casas (ex.: 0,12).'),
            PosFields::money('labor_per_hour_cents', 'Hora de trabalho', PosFields::MAX_LABOR_CENTS),
            PosFields::scaled('default_margin_bp', 'Margem padrão', 2, PosFields::MAX_MARGIN_BP)->suffix('%')
                ->helperText('Em %, até 2 casas (ex.: 150 ou 37,5).'),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereNull('deleted_at'))
            ->columns([
                Tables\Columns\TextColumn::make('valid_from')->label('Vale desde')->dateTime('d/m/Y H:i', 'America/Sao_Paulo')->sortable(),
                Tables\Columns\TextColumn::make('kwh_price_micro')->label('kWh')
                    ->formatStateUsing(fn (int $state): string => 'R$ '.DecimalInput::format($state, DecimalInput::MICRO_PLACES)),
                Tables\Columns\TextColumn::make('printer_kwh_per_hour_milli')->label('kWh/h')
                    ->formatStateUsing(fn (int $state): string => DecimalInput::format($state, 3)),
                Tables\Columns\TextColumn::make('labor_per_hour_cents')->label('Hora de trabalho')
                    ->formatStateUsing(fn (int $state): string => PosFields::brl($state)),
                Tables\Columns\TextColumn::make('default_margin_bp')->label('Margem')
                    ->formatStateUsing(fn (int $state): string => DecimalInput::format($state, 2).' %'),
            ])
            ->defaultSort('valid_from', 'desc');
    }

    public static function canEdit($record): bool
    {
        return false;
    }

    public static function canDelete($record): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPosCostSettings::route('/'),
            'create' => Pages\CreatePosCostSetting::route('/create'),
        ];
    }
}
