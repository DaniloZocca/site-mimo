<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosCostSettingResource\Pages;

use App\Filament\Resources\Pos\PosCostSettingResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListPosCostSettings extends ListRecords
{
    protected static string $resource = PosCostSettingResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()->label('Novos parâmetros')];
    }
}
