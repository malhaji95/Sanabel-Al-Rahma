<?php

namespace App\Filament\Resources\BreakGlassGrantResource\Pages;

use App\Filament\Resources\BreakGlassGrantResource;
use App\Models\BreakGlassGrant;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;

class ListBreakGlassGrants extends ListRecords
{
    protected static string $resource = BreakGlassGrantResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Actions\CreateAction::make()
                // While the association has named nobody, the button is not
                // there to be pressed and told «no».
                ->visible(fn () => BreakGlassGrant::mayGrant(auth()->user())),
        ];
    }
}
