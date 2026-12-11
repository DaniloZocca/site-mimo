<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosFilamentResource\Pages;

use App\Filament\Resources\Pos\PosFilamentResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListPosFilaments extends ListRecords
{
    protected static string $resource = PosFilamentResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
