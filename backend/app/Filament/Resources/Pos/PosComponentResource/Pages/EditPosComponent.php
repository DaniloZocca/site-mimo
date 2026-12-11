<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosComponentResource\Pages;

use App\Filament\Resources\Pos\Concerns\WritesThroughPosPanel;
use App\Filament\Resources\Pos\PosComponentResource;
use Filament\Resources\Pages\EditRecord;

class EditPosComponent extends EditRecord
{
    use WritesThroughPosPanel;

    public const POS_ENTITY = 'components';

    protected static string $resource = PosComponentResource::class;
}
