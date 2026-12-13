<?php

namespace App\Http\Controllers;

use App\Models\Beneficiary;
use App\Models\Media;
use App\Services\AuditTrail;
use App\Services\MedicalAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * T-426 — the door a family's own paper is opened through.
 *
 * The documents tab handed out a signed link straight to the store, made when
 * the table was drawn, so the opening itself was never seen: «تسجيل فتح
 * الحقول الحساسة» could record that a list was shown and never that an
 * identity card was opened. T-291 met the same thing on the governance
 * documents and answered it the same way.
 *
 * The link is still the store's short-lived one. What changes is that it is
 * made at the moment of opening, after the permission is asked, and the
 * opening is written down.
 */
class FamilyDocumentController extends Controller
{
    public function show(Request $request, Media $media): RedirectResponse
    {
        $user = $request->user();

        /*
         | The owner is loaded through the family's region scope, so a paper
         | of a family outside the account's region answers as if it were not
         | there, before any policy is asked and with nothing written: a 403
         | would confirm the file exists (T-360).
         */
        abort_unless($media->owner instanceof Beneficiary, 404);

        /*
         | T-429 — the paper is the family's, so the family's own policy is
         | asked as well. MediaPolicy::view opens the screen to anyone who
         | may attach papers or read a full case anywhere, which let a family
         | account or a partner association that did not register the file
         | open another family's paper by its number. Only a family owner is
         | served at all (above), so no other owner type reaches here.
         */
        if (! $user->can('view', $media) || ! $user->can('view', $media->owner)) {
            AuditTrail::refused('read', $media, $user, __('sanabel.permissions.denied'));

            abort(403, __('sanabel.permissions.denied'));
        }

        /*
         | T-433 — a medical paper is a medical detail: it carries the
         | diagnosis and the doctor. Refused, and the refusal written down,
         | for a reader of the file who may not see them.
         */
        if ($media->kind === MedicalAccess::MEDIA_KIND && ! MedicalAccess::canView($user, $media->owner)) {
            AuditTrail::refused('read', $media, $user, __('sanabel.health.details_restricted'));

            abort(403, __('sanabel.health.details_restricted'));
        }

        // Nothing that has not cleared its checks is served, whoever asks.
        abort_unless($media->isServable(), 404);

        AuditTrail::read($media, $user, [
            'file_number' => $media->owner->file_number,
            'kind' => $media->kind,
        ]);

        return redirect()->away($media->signedUrl());
    }
}
