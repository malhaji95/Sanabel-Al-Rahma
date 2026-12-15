<?php

namespace App\Filament\Resources\AmbassadorPointCorrectionResource\Pages;

use App\Filament\Resources\AmbassadorPointCorrectionResource;
use App\Services\AmbassadorCorrections;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Database\Eloquent\Model;

/** T-488 — the first hand: the request goes through the service and its refusals. */
class CreateAmbassadorPointCorrection extends CreateRecord
{
    protected static string $resource = AmbassadorPointCorrectionResource::class;

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return app(AmbassadorCorrections::class)->request(auth()->user(), $data);
        } catch (\RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            throw new Halt;
        }
    }
}
