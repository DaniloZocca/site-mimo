<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosProductResource\RelationManagers;

use App\Filament\Resources\Pos\PosFields;
use App\Filament\Resources\Pos\PosVariantResource;
use App\Models\Pos\PosProduct;
use App\Models\Pos\PosVariant;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * M-106: variações do produto, só a lista. Criar e editar abre a tela da variação (custo, preço e componentes).
 */
class VariantsRelationManager extends RelationManager
{
    protected static string $relationship = 'variants';

    protected static ?string $title = 'Variações';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereNull('deleted_at'))
            ->columns([
                Tables\Columns\TextColumn::make('sku')->label('SKU'),
                Tables\Columns\TextColumn::make('size')->label('Tamanho'),
                Tables\Columns\TextColumn::make('color_label')->label('Cor'),
                Tables\Columns\TextColumn::make('current_price')->label('Preço atual')
                    ->state(fn (PosVariant $record): string => ($cents = PosVariantResource::currentPriceCents($record)) === null ? '—' : PosFields::brl($cents)),
                Tables\Columns\IconColumn::make('active')->label('Ativa')->boolean(),
            ])
            ->headerActions([
                Tables\Actions\Action::make('newVariant')->label('Nova variação')
                    ->url(function (): string {
                        /** @var PosProduct $product */
                        $product = $this->getOwnerRecord();

                        return PosVariantResource::getUrl('create', ['product' => $product->getKey()]);
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('open')->label('Abrir')
                    ->url(fn (PosVariant $record): string => PosVariantResource::getUrl('edit', ['record' => $record])),
            ]);
    }
}
