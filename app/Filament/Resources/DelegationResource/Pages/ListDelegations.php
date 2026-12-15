<?php

namespace App\Filament\Resources\DelegationResource\Pages;

use App\Filament\Resources\DelegationResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListDelegations extends ListRecords
{
    protected static string $resource = DelegationResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
