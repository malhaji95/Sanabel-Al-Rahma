<?php

namespace App\Filament\Resources\MediaKitItemResource\Pages;

use App\Filament\Resources\MediaKitItemResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListMediaKitItems extends ListRecords
{
    protected static string $resource = MediaKitItemResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
