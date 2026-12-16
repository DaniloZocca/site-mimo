<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosMaterialResource\Pages;

use App\Filament\Resources\Pos\Concerns\WritesThroughPosPanel;
use App\Filament\Resources\Pos\PosMaterialResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePosMaterial extends CreateRecord
{
    use WritesThroughPosPanel;

    public const POS_ENTITY = 'materials';

    protected static string $resource = PosMaterialResource::class;
}
