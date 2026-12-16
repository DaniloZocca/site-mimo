<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos;

use App\Filament\Resources\Pos\PosMaterialResource\Pages;
use App\Models\Pos\PosMaterial;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * M-106: materiais do catálogo do Mimoo PDV (PLA Silk, PETG…), separados de `materials` da loja.
 */
class PosMaterialResource extends Resource
{
    protected static ?string $model = PosMaterial::class;

    protected static ?string $navigationIcon = 'heroicon-o-beaker';

    protected static ?string $navigationGroup = 'Mimoo PDV';

    protected static ?string $modelLabel = 'Material (PDV)';

    protected static ?string $pluralModelLabel = 'Materiais (PDV)';

    protected static ?int $navigationSort = 13;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->label('Nome')->required()->maxLength(100),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereNull('deleted_at'))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Nome')->searchable()->sortable(),
            ])
            ->defaultSort('name')
            ->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPosMaterials::route('/'),
            'create' => Pages\CreatePosMaterial::route('/create'),
            'edit' => Pages\EditPosMaterial::route('/{record}/edit'),
        ];
    }
}
