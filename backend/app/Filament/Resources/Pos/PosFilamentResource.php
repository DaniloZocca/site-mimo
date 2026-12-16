<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos;

use App\Filament\Resources\Pos\PosFilamentResource\Pages;
use App\Models\Pos\PosFilament;
use App\Models\Pos\PosMaterial;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * M-106: filamentos do Mimoo PDV (marca, cor e preço por kg, que entra no custo das peças).
 */
class PosFilamentResource extends Resource
{
    protected static ?string $model = PosFilament::class;

    protected static ?string $navigationIcon = 'heroicon-o-swatch';

    protected static ?string $navigationGroup = 'Mimoo PDV';

    protected static ?string $modelLabel = 'Filamento';

    protected static ?string $pluralModelLabel = 'Filamentos';

    protected static ?int $navigationSort = 12;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Select::make('material_id')
                ->label('Material')
                ->options(fn (): array => PosMaterial::query()->whereNull('deleted_at')->orderBy('name')->pluck('name', 'id')->all())
                ->required()
                ->searchable(),
            Forms\Components\TextInput::make('brand')->label('Marca')->required()->maxLength(100),
            Forms\Components\TextInput::make('color')->label('Cor')->required()->maxLength(100),
            PosFields::money('price_per_kg_cents', 'Preço por kg'),
            Forms\Components\Toggle::make('active')->label('Ativo')->default(true),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereNull('deleted_at')->with('material'))
            ->columns([
                Tables\Columns\TextColumn::make('material.name')->label('Material')->sortable(),
                Tables\Columns\TextColumn::make('brand')->label('Marca')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('color')->label('Cor')->searchable(),
                Tables\Columns\TextColumn::make('price_per_kg_cents')->label('R$/kg')
                    ->formatStateUsing(fn (int $state): string => PosFields::brl($state))->sortable(),
                Tables\Columns\IconColumn::make('active')->label('Ativo')->boolean(),
            ])
            ->defaultSort('brand')
            ->filters([Tables\Filters\TernaryFilter::make('active')->label('Ativo')])
            ->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPosFilaments::route('/'),
            'create' => Pages\CreatePosFilament::route('/create'),
            'edit' => Pages\EditPosFilament::route('/{record}/edit'),
        ];
    }
}
