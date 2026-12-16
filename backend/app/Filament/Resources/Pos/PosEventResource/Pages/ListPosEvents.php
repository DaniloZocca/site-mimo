<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosEventResource\Pages;

use App\Filament\Resources\Pos\PosEventResource;
use Filament\Resources\Pages\ListRecords;

class ListPosEvents extends ListRecords
{
    protected static string $resource = PosEventResource::class;
}
