<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosDivergenceResource\Pages;

use App\Filament\Resources\Pos\PosDivergenceResource;
use Filament\Resources\Pages\ListRecords;

class ListPosDivergences extends ListRecords
{
    protected static string $resource = PosDivergenceResource::class;
}
