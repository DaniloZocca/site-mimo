<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosVariantResource\RelationManagers;

use App\Exceptions\PosPanelValidationException;
use App\Filament\Resources\Pos\PosFields;
use App\Models\Pos\PosVariant;
use App\Services\Pos\PosPanel;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * M-106: histórico de preços da variação. Nunca edita uma linha: "Novo preço" grava outra, que vale a partir
 * de agora (o app usa a mais recente).
 */
class PricesRelationManager extends RelationManager
{
    protected static string $relationship = 'prices';

    protected static ?string $title = 'Preço de venda';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereNull('deleted_at'))
            ->columns([
                Tables\Columns\TextColumn::make('sale_price_cents')->label('Preço')
                    ->formatStateUsing(fn (int $state): string => PosFields::brl($state)),
                Tables\Columns\TextColumn::make('valid_from')->label('Vale desde')->dateTime('d/m/Y H:i', 'America/Sao_Paulo'),
            ])
            ->defaultSort('valid_from', 'desc')
            ->headerActions([
                Tables\Actions\Action::make('newPrice')
                    ->label('Novo preço')
                    ->form([PosFields::money('sale_price_cents', 'Preço de venda', positive: true)])
                    ->action(function (array $data): void {
                        /** @var PosVariant $variant */
                        $variant = $this->getOwnerRecord();
                        try {
                            app(PosPanel::class)->newPrice($variant, (int) $data['sale_price_cents']);
                        } catch (PosPanelValidationException) {
                            Notification::make()->danger()->title('Preço inválido')->send();

                            return;
                        }
                        Notification::make()->success()->title('Preço novo salvo. Chega ao celular no próximo sync.')->send();
                    }),
            ]);
    }
}
