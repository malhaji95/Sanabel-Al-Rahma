<?php

namespace App\Filament\Resources\VolunteerOpportunityResource\Pages;

use App\Filament\Resources\VolunteerOpportunityResource;
use Filament\Resources\Pages\CreateRecord;

class CreateVolunteerOpportunity extends CreateRecord
{
    protected static string $resource = VolunteerOpportunityResource::class;

    /** Always a draft: publishing is the manager's act, on its own button. */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return ['status' => 'draft'] + $data;
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
