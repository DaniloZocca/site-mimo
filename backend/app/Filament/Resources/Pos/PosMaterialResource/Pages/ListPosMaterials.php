<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosMaterialResource\Pages;

use App\Filament\Resources\Pos\PosMaterialResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListPosMaterials extends ListRecords
{
    protected static string $resource = PosMaterialResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
