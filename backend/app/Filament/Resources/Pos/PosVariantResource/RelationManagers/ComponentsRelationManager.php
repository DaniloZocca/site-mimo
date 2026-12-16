<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosVariantResource\RelationManagers;

use App\Exceptions\PosPanelValidationException;
use App\Models\Pos\PosComponent;
use App\Models\Pos\PosVariant;
use App\Models\Pos\PosVariantComponent;
use App\Services\Pos\PosPanel;
use App\Services\Pos\PosSyncTime;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * M-106: componentes que entram no custo da variação (quantidade por peça). "Tirar" marca `deleted_at` (o
 * pull leva como apagado), pelo `PosPanel`.
 */
class ComponentsRelationManager extends RelationManager
{
    protected static string $relationship = 'components';

    protected static ?string $title = 'Componentes';

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->whereNull('deleted_at')->with('component'))
            ->columns([
                Tables\Columns\TextColumn::make('component.name')->label('Componente'),
                Tables\Columns\TextColumn::make('qty')->label('Quantidade por peça'),
            ])
            ->headerActions([
                Tables\Actions\Action::make('addComponent')
                    ->label('Adicionar componente')
                    ->form([
                        Forms\Components\Select::make('component_id')->label('Componente')->required()
                            ->options(fn (): array => PosComponent::query()->whereNull('deleted_at')->where('kind', 'part')->orderBy('name')->pluck('name', 'id')->all()),
                        Forms\Components\TextInput::make('qty')->label('Quantidade por peça')->integer()->minValue(1)->default(1)->required(),
                    ])
                    ->action(function (array $data): void {
                        /** @var PosVariant $variant */
                        $variant = $this->getOwnerRecord();
                        $this->write(fn (PosPanel $panel) => $panel->create('variant_components', [
                            'variant_id' => $variant->getKey(),
                            'component_id' => $data['component_id'],
                            'qty' => (int) $data['qty'],
                        ]));
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('editQty')
                    ->label('Quantidade')
                    ->form([Forms\Components\TextInput::make('qty')->label('Quantidade por peça')->integer()->minValue(1)->required()])
                    ->fillForm(fn (PosVariantComponent $record): array => ['qty' => $record->qty])
                    ->action(fn (PosVariantComponent $record, array $data) => $this->write(
                        fn (PosPanel $panel) => $panel->update('variant_components', $record, ['qty' => (int) $data['qty']]),
                    )),
                Tables\Actions\Action::make('remove')
                    ->label('Tirar')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->action(fn (PosVariantComponent $record) => $this->write(
                        fn (PosPanel $panel) => $panel->update('variant_components', $record, ['deleted_at' => PosSyncTime::iso(PosSyncTime::now())]),
                    )),
            ]);
    }

    /**
     * @param  callable(PosPanel): mixed  $write
     */
    private function write(callable $write): void
    {
        try {
            $write(app(PosPanel::class));
        } catch (PosPanelValidationException $e) {
            Notification::make()->danger()->title('Não foi possível salvar')->body('Confira: '.implode(', ', $e->fields).'.')->send();
        }
    }
}
