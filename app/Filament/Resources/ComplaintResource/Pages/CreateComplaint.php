<?php

namespace App\Filament\Resources\ComplaintResource\Pages;

use App\Filament\Resources\ComplaintResource;
use App\Models\Complaint;
use App\Services\PermissionService;
use Filament\Resources\Pages\CreateRecord;

class CreateComplaint extends CreateRecord
{
    protected static string $resource = ComplaintResource::class;

    /*
     | T-422 — after T-417, acting on a confidential report needs its own key,
     | but the create form still offered status, owner and answer beside the
     | confidential category. Somebody without the key could therefore file a
     | confidential report already closed, with an answer, by a desk of their
     | choosing — acting on it in the same breath as filing it.
     |
     | Filing is allowed (an intake desk takes the call); deciding is not. The
     | report is written as new, with no owner and no answer, for somebody who
     | holds the key to pick up.
     */
    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $user = auth()->user();

        if (($data['category'] ?? null) === Complaint::CONFIDENTIAL_CATEGORY
            && ! app(PermissionService::class)->has($user, 'handle_confidential_complaint')) {
            $data['status'] = 'new';
            $data['owner_id'] = null;
            $data['resolution_ar'] = null;
        }

        return $data;
    }
}
