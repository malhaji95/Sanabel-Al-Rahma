<?php

namespace App\Filament\Resources\ShariaReferralResource\Pages;

use App\Filament\Resources\ShariaReferralResource;
use App\Models\ShariaReferral;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;

/**
 * T-432 — a question put to the sharia committee. What it is about is linked
 * only if the referrer may open it themself, and a confidential complaint is
 * not linked at all (ShariaReferral::booted).
 */
class CreateShariaReferral extends CreateRecord
{
    protected static string $resource = ShariaReferralResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $kind = $data['linked_kind'] ?? null;
        $id = $data['linked_id'] ?? null;
        unset($data['linked_kind']);

        $data['referred_by'] = auth()->id();
        $data['linked_type'] = null;
        $data['linked_id'] = null;

        if (blank($kind) && blank($id)) {
            return $data;
        }

        $class = array_search($kind, ShariaReferral::LINKABLE, true);
        $linked = $class && filled($id) ? $class::query()->find($id) : null;

        if (! $linked || ! auth()->user()->can('view', $linked)) {
            Notification::make()->title(__('sanabel.sharia_referral.link_not_allowed'))->danger()->send();

            $this->halt();
        }

        $data['linked_type'] = $class;
        $data['linked_id'] = $linked->getKey();

        return $data;
    }

    protected function handleRecordCreation(array $data): Model
    {
        try {
            return ShariaReferral::create($data);
        } catch (\RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            $this->halt();
        }
    }

    protected function getRedirectUrl(): string
    {
        return static::getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
