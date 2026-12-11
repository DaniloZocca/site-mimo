<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosProductResource\Pages;

use App\Filament\Resources\Pos\Concerns\WritesThroughPosPanel;
use App\Filament\Resources\Pos\PosProductResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePosProduct extends CreateRecord
{
    use WritesThroughPosPanel;

    public const POS_ENTITY = 'products';

    protected static string $resource = PosProductResource::class;
}
