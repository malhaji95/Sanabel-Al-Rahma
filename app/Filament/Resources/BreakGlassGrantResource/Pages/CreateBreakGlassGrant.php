<?php

namespace App\Filament\Resources\BreakGlassGrantResource\Pages;

use App\Filament\Resources\BreakGlassGrantResource;
use App\Models\BreakGlassGrant;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;

class CreateBreakGlassGrant extends CreateRecord
{
    protected static string $resource = BreakGlassGrantResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        abort_unless(BreakGlassGrant::mayGrant(auth()->user()), 403, __('sanabel.break_glass.not_authorised'));

        // The screen asks for hours because that is the sentence somebody is
        // already saying; the row keeps the two times, because «حتى متى» is
        // the question a reviewer asks.
        $hours = (int) ($this->data['hours'] ?? 1);

        $data['granted_by'] = auth()->id();
        $data['starts_at'] = now();
        $data['expires_at'] = now()->addHours(max(1, $hours));

        return $data;
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()->title(__('sanabel.break_glass.opened'))->success();
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
