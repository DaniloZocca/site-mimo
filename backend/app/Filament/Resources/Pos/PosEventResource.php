<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos;

use App\Filament\Resources\Pos\PosEventResource\Pages;
use App\Models\Pos\PosEvent;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * M-106: feiras do Mimoo PDV, só leitura (nascem e fecham no celular). O detalhe mostra o resultado e
 * levado × vendido × sobra com as mesmas contas do app.
 */
class PosEventResource extends Resource
{
    protected static ?string $model = PosEvent::class;

    protected static ?string $navigationIcon = 'heroicon-o-building-storefront';

    protected static ?string $navigationGroup = 'Mimoo PDV';

    protected static ?string $modelLabel = 'Feira';

    protected static ?string $pluralModelLabel = 'Feiras';

    protected static ?int $navigationSort = 1;

    public const STATUSES = ['planned' => 'Planejada', 'open' => 'Aberta', 'closed' => 'Fechada'];

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereNull('deleted_at'))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Feira')->searchable(),
                Tables\Columns\TextColumn::make('city')->label('Cidade')->placeholder('—'),
                Tables\Columns\TextColumn::make('starts_on')->label('Início')->date('d/m/Y')->sortable(),
                Tables\Columns\TextColumn::make('ends_on')->label('Fim')->date('d/m/Y'),
                Tables\Columns\TextColumn::make('status')->label('Situação')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state)
                    ->color(fn (string $state): string => match ($state) {
                        'open' => 'success',
                        'closed' => 'gray',
                        default => 'warning',
                    }),
            ])
            ->defaultSort('starts_on', 'desc')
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
            'index' => Pages\ListPosEvents::route('/'),
            'view' => Pages\ViewPosEvent::route('/{record}'),
        ];
    }
}
