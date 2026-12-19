<?php

namespace App\Filament\Resources\ComplaintResource\Pages;

use App\Filament\Resources\ComplaintResource;
use App\Models\Complaint;
use App\Services\ComplaintService;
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
        $service = app(ComplaintService::class);

        // T-499 — the CMP-… reference every door issues, when the row is written.
        $data['reference_no'] = $service->issueReference();

        /*
         | T-499 — «الشكوى بحق» is stored on every filing, this one too, and
         | against an office with one active holder it names him, as the
         | contact desk does (ComplaintService::against).
         */
        [$office, $holder] = $service->against((string) ($data['against_office'] ?? ''));
        $data['against_office'] = $office;
        $data['against_user_id'] = $holder ?? ($data['against_user_id'] ?? null);

        // T-499 — and a ticket that goes to oversight is filed, not decided,
        // by a desk without its key, whatever kind was picked.
        if (Complaint::goesToOversight($data['category'] ?? null, $office)
            && ! app(PermissionService::class)->has($user, 'handle_confidential_complaint')) {
            $data['status'] = 'new';
            $data['owner_id'] = null;
            $data['resolution_ar'] = null;
        }

        return $data;
    }
}
