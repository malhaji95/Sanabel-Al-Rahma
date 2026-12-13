<?php

namespace App\Filament\Resources\NavLinkResource\Pages;

use App\Filament\Resources\NavLinkResource;
use Filament\Resources\Pages\CreateRecord;

class CreateNavLink extends CreateRecord
{
    protected static string $resource = NavLinkResource::class;

    /** Every row made here is a heading of the bar, whatever the form held. */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return ['block' => 'nav_link'] + $data;
    }
}
