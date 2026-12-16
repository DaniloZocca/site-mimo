<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosVariantResource\Pages;

use App\Filament\Resources\Pos\PosVariantResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListPosVariants extends ListRecords
{
    protected static string $resource = PosVariantResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
