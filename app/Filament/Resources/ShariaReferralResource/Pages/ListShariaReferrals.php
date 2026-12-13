<?php

namespace App\Filament\Resources\ShariaReferralResource\Pages;

use App\Filament\Resources\ShariaReferralResource;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListShariaReferrals extends ListRecords
{
    protected static string $resource = ShariaReferralResource::class;

    protected function getHeaderActions(): array
    {
        return [Actions\CreateAction::make()];
    }
}
