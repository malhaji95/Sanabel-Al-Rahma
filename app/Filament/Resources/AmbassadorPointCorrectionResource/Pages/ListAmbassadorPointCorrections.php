<?php

namespace App\Filament\Resources\AmbassadorPointCorrectionResource\Pages;

use App\Filament\Resources\AmbassadorPointCorrectionResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListAmbassadorPointCorrections extends ListRecords
{
    protected static string $resource = AmbassadorPointCorrectionResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
