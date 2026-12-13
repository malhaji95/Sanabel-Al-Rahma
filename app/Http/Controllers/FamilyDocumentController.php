<?php

namespace App\Http\Controllers;

use App\Models\Beneficiary;
use App\Models\Media;
use App\Services\AuditTrail;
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

        if (! $user->can('view', $media)) {
            AuditTrail::refused('read', $media, $user, __('sanabel.permissions.denied'));

            abort(403, __('sanabel.permissions.denied'));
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
