<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos;

use App\Filament\Resources\Pos\PosProductResource\Pages;
use App\Filament\Resources\Pos\PosProductResource\RelationManagers\VariantsRelationManager;
use App\Models\Pos\PosProduct;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * M-106: produtos do Mimoo PDV (separados de `products` da loja). Sem apagar: "Arquivado" tira da venda sem
 * quebrar as vendas antigas. Sem foto por enquanto.
 */
class PosProductResource extends Resource
{
    protected static ?string $model = PosProduct::class;

    protected static ?string $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?string $navigationGroup = 'Mimoo PDV';

    protected static ?string $modelLabel = 'Produto (PDV)';

    protected static ?string $pluralModelLabel = 'Produtos (PDV)';

    protected static ?int $navigationSort = 10;

    public const STATUSES = ['active' => 'À venda', 'paused' => 'Pausado', 'archived' => 'Arquivado'];

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('code')->label('Código')->required()->maxLength(30),
            Forms\Components\TextInput::make('name')->label('Nome')->required()->maxLength(150),
            Forms\Components\TextInput::make('short_name')->label('Nome curto (grade de venda)')->required()->maxLength(22),
            Forms\Components\TextInput::make('category')->label('Categoria')->required()->maxLength(60),
            Forms\Components\TagsInput::make('tags')->label('Etiquetas')->default([])->nestedRecursiveRules(['max:60']),
            Forms\Components\Select::make('status')->label('Situação')->options(self::STATUSES)->default('active')->required(),
            Forms\Components\TextInput::make('sort_order')->label('Ordem na grade')->integer()->default(0)->required(),
            Forms\Components\Textarea::make('note')->label('Observação')->maxLength(2000)->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereNull('deleted_at')->withCount('variants'))
            ->columns([
                Tables\Columns\TextColumn::make('code')->label('Código')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('name')->label('Nome')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('category')->label('Categoria')->sortable(),
                Tables\Columns\TextColumn::make('status')->label('Situação')->badge()
                    ->formatStateUsing(fn (string $state): string => self::STATUSES[$state] ?? $state),
                Tables\Columns\TextColumn::make('variants_count')->label('Variações'),
            ])
            ->defaultSort('sort_order')
            ->filters([Tables\Filters\SelectFilter::make('status')->label('Situação')->options(self::STATUSES)])
            ->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [VariantsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPosProducts::route('/'),
            'create' => Pages\CreatePosProduct::route('/create'),
            'edit' => Pages\EditPosProduct::route('/{record}/edit'),
        ];
    }
}
