<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosFilamentResource\Pages;

use App\Filament\Resources\Pos\Concerns\WritesThroughPosPanel;
use App\Filament\Resources\Pos\PosFilamentResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePosFilament extends CreateRecord
{
    use WritesThroughPosPanel;

    public const POS_ENTITY = 'filaments';

    protected static string $resource = PosFilamentResource::class;
}
