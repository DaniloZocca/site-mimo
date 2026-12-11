<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos;

use App\Exceptions\PosPanelValidationException;
use App\Filament\Resources\Pos\PosDivergenceResource\Pages;
use App\Models\Pos\PosDivergence;
use App\Services\Pos\PosPanel;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * M-106: fatos do celular que contrariam o servidor (saldo negativo, segunda feira aberta, venda em feira
 * fechada). A divergência não muda: "Marcar como resolvida" grava uma resolução com nota.
 */
class PosDivergenceResource extends Resource
{
    protected static ?string $model = PosDivergence::class;

    protected static ?string $navigationIcon = 'heroicon-o-exclamation-triangle';

    protected static ?string $navigationGroup = 'Mimoo PDV';

    protected static ?string $modelLabel = 'Divergência';

    protected static ?string $pluralModelLabel = 'Divergências';

    protected static ?int $navigationSort = 4;

    public const KINDS = [
        PosDivergence::NEGATIVE_STOCK => 'Saldo negativo',
        PosDivergence::SECOND_OPEN_EVENT => 'Segunda feira aberta',
        PosDivergence::SALE_IN_CLOSED_EVENT => 'Venda em feira fechada',
    ];

    public static function getNavigationBadge(): ?string
    {
        $open = PosDivergence::query()->whereDoesntHave('resolution')->count();

        return $open === 0 ? null : (string) $open;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['device', 'resolution']))
            ->columns([
                Tables\Columns\TextColumn::make('created_at')->label('Recebida')->dateTime('d/m/Y H:i', 'America/Sao_Paulo')->sortable(),
                Tables\Columns\TextColumn::make('kind')->label('Tipo')->badge()->color('warning')
                    ->formatStateUsing(fn (string $state): string => self::KINDS[$state] ?? $state),
                Tables\Columns\TextColumn::make('device.letter')->label('Aparelho'),
                Tables\Columns\TextColumn::make('detail')->label('Detalhe')->limit(80)
                    ->formatStateUsing(fn (mixed $state): string => is_array($state) ? (string) json_encode($state, JSON_UNESCAPED_UNICODE) : (string) $state),
                Tables\Columns\TextColumn::make('resolution.note')->label('Resolução')->placeholder('Aberta')->limit(60),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                Tables\Filters\TernaryFilter::make('resolved')->label('Situação')
                    ->placeholder('Todas')->trueLabel('Resolvidas')->falseLabel('Abertas')
                    ->default(false)
                    ->queries(
                        true: fn (Builder $q) => $q->whereHas('resolution'),
                        false: fn (Builder $q) => $q->whereDoesntHave('resolution'),
                    ),
                Tables\Filters\SelectFilter::make('kind')->label('Tipo')->options(self::KINDS),
            ])
            ->actions([
                Tables\Actions\Action::make('resolve')
                    ->label('Marcar como resolvida')
                    ->icon('heroicon-o-check')
                    ->visible(fn (PosDivergence $record): bool => $record->resolution === null)
                    ->form([Forms\Components\Textarea::make('note')->label('O que foi feito')->required()->maxLength(500)])
                    ->action(function (PosDivergence $record, array $data): void {
                        try {
                            $done = app(PosPanel::class)->resolveDivergence($record, (string) $data['note'], auth()->id());
                        } catch (PosPanelValidationException) {
                            $done = false;
                        }
                        $done
                            ? Notification::make()->success()->title('Divergência resolvida.')->send()
                            : Notification::make()->warning()->title('Ela já estava resolvida ou a nota está vazia.')->send();
                    }),
            ]);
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
            'index' => Pages\ListPosDivergences::route('/'),
        ];
    }
}
