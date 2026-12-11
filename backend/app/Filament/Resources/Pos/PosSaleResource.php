<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos;

use App\Filament\Resources\Pos\PosSaleResource\Pages;
use App\Models\Pos\PosSale;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * M-106: vendas do Mimoo PDV (só leitura; venda é evento do celular, só de inserção).
 */
class PosSaleResource extends Resource
{
    protected static ?string $model = PosSale::class;

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?string $navigationGroup = 'Mimoo PDV';

    protected static ?string $modelLabel = 'Venda (PDV)';

    protected static ?string $pluralModelLabel = 'Vendas (PDV)';

    protected static ?int $navigationSort = 2;

    public const METHODS = ['cash' => 'Dinheiro', 'pix_static' => 'Pix', 'card_machine' => 'Cartão', 'other' => 'Outro'];

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with('event')->withExists('void'))
            ->columns([
                Tables\Columns\TextColumn::make('short_code')->label('Venda')->searchable(),
                Tables\Columns\TextColumn::make('created_at')->label('Quando')->dateTime('d/m/Y H:i', 'America/Sao_Paulo')->sortable(),
                Tables\Columns\TextColumn::make('event.name')->label('Feira')->placeholder('Ateliê'),
                Tables\Columns\TextColumn::make('total_cents')->label('Total')
                    ->formatStateUsing(fn (int $state): string => PosFields::brl($state)),
                Tables\Columns\IconColumn::make('void_exists')->label('Estornada')->boolean()
                    ->trueColor('danger')->falseIcon('heroicon-o-minus')->falseColor('gray'),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\SelectFilter::make('event_id')->label('Feira')->relationship('event', 'name'),
                Tables\Filters\TernaryFilter::make('voided')->label('Estornada')
                    ->queries(
                        true: fn (Builder $q) => $q->whereHas('void'),
                        false: fn (Builder $q) => $q->whereDoesntHave('void'),
                    ),
            ])
            ->actions([Tables\Actions\ViewAction::make()]);
    }

    public static function canCreate(): bool
    {
        return false;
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
            'index' => Pages\ListPosSales::route('/'),
            'view' => Pages\ViewPosSale::route('/{record}'),
        ];
    }
}
