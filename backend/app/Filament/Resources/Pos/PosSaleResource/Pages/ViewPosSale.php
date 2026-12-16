<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosSaleResource\Pages;

use App\Filament\Resources\Pos\PosFields;
use App\Filament\Resources\Pos\PosSaleResource;
use App\Models\Pos\PosSale;
use App\Models\Pos\PosSaleItem;
use App\Support\DecimalInput;
use Filament\Infolists\Components;
use Filament\Infolists\Infolist;
use Filament\Resources\Pages\ViewRecord;

/**
 * M-106: detalhe da venda: itens (preço e custo do momento), pagamentos e estorno.
 */
class ViewPosSale extends ViewRecord
{
    protected static string $resource = PosSaleResource::class;

    public function infolist(Infolist $infolist): Infolist
    {
        /** @var PosSale $sale */
        $sale = $this->getRecord();
        $sale->loadMissing(['items.variant.product', 'payments', 'void', 'event']);
        $brl = fn (?int $cents): string => $cents === null ? '—' : PosFields::brl($cents);

        return $infolist->schema([
            Components\Section::make('Venda')->schema([
                Components\TextEntry::make('short_code')->label('Venda'),
                Components\TextEntry::make('created_at')->label('Quando')->dateTime('d/m/Y H:i', 'America/Sao_Paulo'),
                Components\TextEntry::make('event.name')->label('Feira')->placeholder('Ateliê'),
                Components\TextEntry::make('subtotal_cents')->label('Subtotal')->formatStateUsing(fn (int $state): string => $brl($state)),
                Components\TextEntry::make('discount_cents')->label('Desconto')->formatStateUsing(fn (int $state): string => $brl($state)),
                Components\TextEntry::make('total_cents')->label('Total')->formatStateUsing(fn (int $state): string => $brl($state))->weight('bold'),
                Components\TextEntry::make('void.reason')->label('Estornada')->placeholder('Não')->color('danger'),
            ])->columns(3),
            Components\Section::make('Itens')->schema([
                Components\RepeatableEntry::make('items')->label('')->schema([
                    Components\TextEntry::make('variant.sku')->label('SKU'),
                    Components\TextEntry::make('variant.product.name')->label('Produto'),
                    Components\TextEntry::make('qty')->label('Qtd.'),
                    Components\TextEntry::make('unit_price_cents_snapshot')->label('Preço unitário')
                        ->formatStateUsing(fn (int $state): string => $brl($state)),
                    Components\TextEntry::make('discount_cents')->label('Desconto')
                        ->formatStateUsing(fn (int $state): string => $brl($state)),
                    Components\TextEntry::make('cost')->label('Custo unitário')
                        ->state(fn (PosSaleItem $record): string => 'R$ '.DecimalInput::format((int) $record->unit_cost_micro_snapshot, 6)),
                ])->columns(6),
            ]),
            Components\Section::make('Pagamentos')->schema([
                Components\RepeatableEntry::make('payments')->label('')->schema([
                    Components\TextEntry::make('method')->label('Forma')
                        ->formatStateUsing(fn (string $state): string => PosSaleResource::METHODS[$state] ?? $state),
                    Components\TextEntry::make('card_type')->label('Cartão')->placeholder('—')
                        ->formatStateUsing(fn (string $state): string => $state === 'credit' ? 'Crédito' : 'Débito'),
                    Components\TextEntry::make('amount_cents')->label('Valor')->formatStateUsing(fn (int $state): string => $brl($state)),
                    Components\TextEntry::make('bank_account')->label('Conta')->placeholder('—'),
                    Components\TextEntry::make('status')->label('Situação')
                        ->formatStateUsing(fn (string $state): string => $state === 'confirmed' ? 'Confirmado' : 'Pix a confirmar'),
                ])->columns(5),
            ]),
        ]);
    }
}
