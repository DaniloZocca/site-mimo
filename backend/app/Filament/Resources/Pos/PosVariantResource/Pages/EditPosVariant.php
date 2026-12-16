<?php

declare(strict_types=1);

namespace App\Filament\Resources\Pos\PosVariantResource\Pages;

use App\Filament\Resources\Pos\Concerns\WritesThroughPosPanel;
use App\Filament\Resources\Pos\PosVariantResource;
use Filament\Resources\Pages\EditRecord;

class EditPosVariant extends EditRecord
{
    use WritesThroughPosPanel;

    public const POS_ENTITY = 'variants';

    protected static string $resource = PosVariantResource::class;
}
