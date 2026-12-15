<?php

namespace App\Filament\Resources\DelegationResource\Pages;

use App\Exceptions\DelegationRefused;
use App\Filament\Resources\DelegationResource;
use App\Models\Delegation;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

class CreateDelegation extends CreateRecord
{
    protected static string $resource = DelegationResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        abort_unless(auth()->user()?->can('create', Delegation::class), 403);

        $data['granted_by'] = auth()->id();

        // «جميع صلاحيات رئيس مجلس الأمناء» is NULL, read against his role at use.
        if ($this->data['all_keys'] ?? true) {
            $data['permission_keys'] = null;
        }

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return Delegation::create($data);
        } catch (DelegationRefused $e) {
            // The model's own reasons only. A database error is also a
            // RuntimeException, and its text is not for the screen.
            Notification::make()->title($e->getMessage())->danger()->send();

            $this->halt();
        }
    }

    protected function getCreatedNotification(): ?Notification
    {
        return Notification::make()->title(__('sanabel.delegation.opened'))->success();
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('index');
    }
}
