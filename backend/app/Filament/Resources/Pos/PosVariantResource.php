<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos;

use App\Filament\Resources\Pos\PosVariantResource\Pages;
use App\Filament\Resources\Pos\PosVariantResource\RelationManagers\ComponentsRelationManager;
use App\Filament\Resources\Pos\PosVariantResource\RelationManagers\PricesRelationManager;
use App\Models\Pos\PosComponent;
use App\Models\Pos\PosFilament;
use App\Models\Pos\PosPrice;
use App\Models\Pos\PosProduct;
use App\Models\Pos\PosVariant;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * M-106: variação vendável (SKU) do Mimoo PDV: cor, tamanho e o que entra no custo (peso, tempo, montagem,
 * filamento, embalagem e componentes). O preço de venda fica no histórico (`pos_price_list`): "Novo preço".
 */
class PosVariantResource extends Resource
{
    protected static ?string $model = PosVariant::class;

    protected static ?string $navigationIcon = 'heroicon-o-tag';

    protected static ?string $navigationGroup = 'Mimoo PDV';

    protected static ?string $modelLabel = 'Variação (SKU)';

    protected static ?string $pluralModelLabel = 'Variações (SKU)';

    protected static ?int $navigationSort = 11;

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Section::make('Variação')->schema([
                Forms\Components\Select::make('product_id')
                    ->label('Produto')
                    ->options(fn (): array => PosProduct::query()->whereNull('deleted_at')->orderBy('name')->pluck('name', 'id')->all())
                    ->default(fn (): ?string => request()->query('product'))
                    ->required()
                    ->searchable()
                    ->disabledOn('edit'),
                Forms\Components\TextInput::make('sku')->label('SKU')->required()->maxLength(60),
                Forms\Components\Select::make('size')->label('Tamanho')->options(['P' => 'P', 'M' => 'M', 'G' => 'G'])->placeholder('Sem tamanho'),
                Forms\Components\TextInput::make('color_label')->label('Cor (texto)')->maxLength(100),
                Forms\Components\TagsInput::make('swatch')->label('Cores do chip (até 3, #RRGGBB)')->default([])
                    ->nestedRecursiveRules(['regex:/^#[0-9A-Fa-f]{6}$/'])->rules(['array', 'max:3']),
                Forms\Components\TextInput::make('barcode')->label('Código de barras')->maxLength(60),
                Forms\Components\Toggle::make('active')->label('Ativa')->default(true),
            ])->columns(2),
            Forms\Components\Section::make('Custo de produção')->schema([
                Forms\Components\Select::make('filament_id')
                    ->label('Filamento')
                    ->options(fn (): array => PosFilament::query()->whereNull('deleted_at')->orderBy('brand')->get()
                        ->mapWithKeys(fn (PosFilament $f): array => [$f->getKey() => $f->brand.' · '.$f->color])->all())
                    ->placeholder('Sem filamento')
                    ->searchable(),
                PosFields::scaled('weight_mg', 'Peso (g)', 3, PosFields::MAX_WEIGHT_MG)->suffix('g')->default(0),
                PosFields::hours('print_seconds', 'Tempo de impressão')->default(0),
                Forms\Components\TextInput::make('assembly_minutes')->label('Montagem (min)')->integer()->minValue(0)->maxValue(6000)->default(0)->required(),
                Forms\Components\Select::make('packaging_id')
                    ->label('Embalagem')
                    ->options(fn (): array => PosComponent::query()->whereNull('deleted_at')->where('kind', 'packaging')->orderBy('name')->pluck('name', 'id')->all())
                    ->placeholder('Sem embalagem'),
            ])->columns(2),
        ]);
    }

    /** Preço que vale agora: a linha mais recente de `pos_price_list` (como o app). */
    public static function currentPriceCents(PosVariant $variant): ?int
    {
        $price = PosPrice::query()
            ->where('variant_id', $variant->getKey())
            ->whereNull('deleted_at')
            ->orderByDesc('valid_from')->orderByDesc('id')
            ->value('sale_price_cents');

        return $price === null ? null : (int) $price;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereNull('deleted_at')->with('product'))
            ->columns([
                Tables\Columns\TextColumn::make('sku')->label('SKU')->searchable()->sortable(),
                Tables\Columns\TextColumn::make('product.name')->label('Produto')->searchable(),
                Tables\Columns\TextColumn::make('size')->label('Tamanho'),
                Tables\Columns\TextColumn::make('color_label')->label('Cor'),
                Tables\Columns\TextColumn::make('current_price')->label('Preço atual')
                    ->state(fn (PosVariant $record): string => ($cents = self::currentPriceCents($record)) === null ? '—' : PosFields::brl($cents)),
                Tables\Columns\IconColumn::make('active')->label('Ativa')->boolean(),
            ])
            ->defaultSort('sku')
            ->filters([Tables\Filters\TernaryFilter::make('active')->label('Ativa')])
            ->actions([Tables\Actions\EditAction::make()]);
    }

    public static function getRelations(): array
    {
        return [PricesRelationManager::class, ComponentsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListPosVariants::route('/'),
            'create' => Pages\CreatePosVariant::route('/create'),
            'edit' => Pages\EditPosVariant::route('/{record}/edit'),
        ];
    }
}
