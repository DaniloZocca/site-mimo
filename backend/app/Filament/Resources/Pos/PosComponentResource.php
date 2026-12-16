<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos;

use App\Filament\Resources\Pos\PosComponentResource\Pages;
use App\Models\Pos\PosComponent;
use App\Support\DecimalInput;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * M-106: componentes e embalagens do Mimoo PDV. O custo unitário é em micro (até 6 casas), nunca em centavos.
 */
class PosComponentResource extends Resource
{
    protected static ?string $model = PosComponent::class;

    protected static ?string $navigationIcon = 'heroicon-o-cube';

    protected static ?string $navigationGroup = 'Mimoo PDV';

    protected static ?string $modelLabel = 'Componente / embalagem';

    protected static ?string $pluralModelLabel = 'Componentes e embalagens';

    protected static ?int $navigationSort = 14;

    public const KINDS = ['part' => 'Componente', 'packaging' => 'Embalagem'];

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('name')->label('Nome')->required()->maxLength(100),
            Forms\Components\Select::make('kind')->label('Tipo')->options(self::KINDS)->required(),
            PosFields::micro('unit_cost_micro', 'Custo por unidade', PosFields::MAX_COMPONENT_MICRO),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereNull('deleted_at'))
            ->columns([
                Tables\Columns\TextColumn::make('name')->label('Nome')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('kind')->label('Tipo')->badge()
                    ->formatStateUsing(fn (string $state): string => self::KINDS[$state] ?? $state),
                Tables\Columns\TextColumn::make('unit_cost_micro')->label('Custo por unidade')
                    ->formatStateUsing(fn (int $state): string => 'R$ '.DecimalInput::format($state, DecimalInput::MICRO_PLACES))->sortable(),
            ])
            ->defaultSort('name')
            ->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPosComponents::route('/'),
            'create' => Pages\CreatePosComponent::route('/create'),
            'edit' => Pages\EditPosComponent::route('/{record}/edit'),
        ];
    }
}
