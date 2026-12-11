<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\Concerns;

use App\Exceptions\PosPanelValidationException;
use App\Models\Pos\PosModel;
use App\Services\Pos\PosPanel;
use Filament\Notifications\Notification;
use Illuminate\Database\Eloquent\Model;

/**
 * M-106: página de criar/editar do painel do Mimoo PDV. A gravação passa pelo `PosPanel` (regras do sync,
 * `server_updated_at` e `server_updated_by` = painel), nunca direto pelo model.
 *
 * A página define `POS_ENTITY` (nome da tabela no sync: `products`, `variants`…).
 */
trait WritesThroughPosPanel
{
    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        return $this->throughPanel(fn (PosPanel $panel): PosModel => $panel->create(static::POS_ENTITY, $data));
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        /** @var PosModel $record */
        return $this->throughPanel(fn (PosPanel $panel): PosModel => $panel->update(static::POS_ENTITY, $record, $data));
    }

    /**
     * @param  callable(PosPanel): PosModel  $write
     */
    private function throughPanel(callable $write): PosModel
    {
        try {
            return $write(app(PosPanel::class));
        } catch (PosPanelValidationException $e) {
            Notification::make()
                ->danger()
                ->title('Não foi possível salvar')
                ->body('Confira os campos: '.implode(', ', $e->fields).'.')
                ->send();

            $this->halt();
        }
    }
}
