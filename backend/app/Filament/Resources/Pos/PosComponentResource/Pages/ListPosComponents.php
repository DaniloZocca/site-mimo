<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosComponentResource\Pages;

use App\Filament\Resources\Pos\PosComponentResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListPosComponents extends ListRecords
{
    protected static string $resource = PosComponentResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
