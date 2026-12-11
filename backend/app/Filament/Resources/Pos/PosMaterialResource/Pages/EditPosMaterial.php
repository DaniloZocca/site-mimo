<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosMaterialResource\Pages;

use App\Filament\Resources\Pos\Concerns\WritesThroughPosPanel;
use App\Filament\Resources\Pos\PosMaterialResource;
use Filament\Resources\Pages\EditRecord;

class EditPosMaterial extends EditRecord
{
    use WritesThroughPosPanel;

    public const POS_ENTITY = 'materials';

    protected static string $resource = PosMaterialResource::class;
}
