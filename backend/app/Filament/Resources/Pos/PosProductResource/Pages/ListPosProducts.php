<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosProductResource\Pages;

use App\Filament\Resources\Pos\PosProductResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListPosProducts extends ListRecords
{
    protected static string $resource = PosProductResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
