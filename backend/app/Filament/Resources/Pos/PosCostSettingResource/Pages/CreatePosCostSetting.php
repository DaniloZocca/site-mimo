<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosCostSettingResource\Pages;

use App\Exceptions\PosPanelValidationException;
use App\Filament\Resources\Pos\PosCostSettingResource;
use App\Models\Pos\PosCostSetting;
use App\Services\Pos\PosPanel;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * M-106: "Novos parâmetros" vira linha nova valendo a partir de agora (o formulário vem com os atuais).
 */
class CreatePosCostSetting extends CreateRecord
{
    protected static string $resource = PosCostSettingResource::class;

    protected function fillForm(): void
    {
        $current = PosCostSetting::query()->whereNull('deleted_at')->orderByDesc('valid_from')->orderByDesc('id')->first();
        $this->form->fill($current?->only(['kwh_price_micro', 'printer_kwh_per_hour_milli', 'labor_per_hour_cents', 'default_margin_bp']) ?? []);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(PosPanel::class)->newCostSettings([
                'kwh_price_micro' => (int) $data['kwh_price_micro'],
                'printer_kwh_per_hour_milli' => (int) $data['printer_kwh_per_hour_milli'],
                'labor_per_hour_cents' => (int) $data['labor_per_hour_cents'],
                'default_margin_bp' => (int) $data['default_margin_bp'],
            ]);
        } catch (PosPanelValidationException $e) {
            Notification::make()->danger()->title('Não foi possível salvar')->body('Confira: '.implode(', ', $e->fields).'.')->send();
            $this->halt();
        }
    }
}
