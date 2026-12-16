<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosSaleResource\Pages;

use App\Filament\Resources\Pos\PosSaleResource;
use Filament\Resources\Pages\ListRecords;

class ListPosSales extends ListRecords
{
    protected static string $resource = PosSaleResource::class;
}
