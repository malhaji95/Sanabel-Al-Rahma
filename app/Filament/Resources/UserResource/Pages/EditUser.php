<?php

namespace App\Filament\Resources\UserResource\Pages;

use App\Filament\Resources\UserResource;
use App\Services\AccountSuspension;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    /**
     * T-472 — the «فعّال» switch turned off asks what every other stop asks:
     * not one's own account, and not the last working account that starts
     * accounts again. Moving that last account to another role is refused
     * too, its holder's own edit included. Checked and written in one
     * transaction.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        return DB::transaction(function () use ($record, $data) {
            $why = null;

            if ($record->is_active && array_key_exists('is_active', $data) && ! $data['is_active']) {
                $why = AccountSuspension::refusal($record, auth()->user());
            }

            if (! $why && array_key_exists('role_id', $data) && (int) $data['role_id'] !== (int) $record->role_id) {
                $why = AccountSuspension::roleChangeRefusal($record, $data['role_id']);
            }

            if ($why) {
                Notification::make()->title($why)->danger()->send();
                $this->halt();
            }

            return parent::handleRecordUpdate($record, $data);
        });
    }
}
