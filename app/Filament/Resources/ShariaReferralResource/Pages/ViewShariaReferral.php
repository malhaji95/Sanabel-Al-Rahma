<?php

namespace App\Filament\Resources\ShariaReferralResource\Pages;

use App\Filament\Resources\ShariaReferralResource;
use Filament\Actions;
use Filament\Resources\Pages\ViewRecord;

class ViewShariaReferral extends ViewRecord
{
    protected static string $resource = ShariaReferralResource::class;

    protected function getHeaderActions(): array
    {
        return [ShariaReferralResource::opinionAction(Actions\Action::make('record_opinion'))];
    }
}
