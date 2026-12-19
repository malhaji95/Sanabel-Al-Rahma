<?php

namespace App\Http\Controllers;

use App\Models\Beneficiary;
use App\Models\Complaint;
use App\Models\Media;
use App\Services\AuditTrail;
use App\Services\MedicalAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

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
 *
 * T-477 — and it is written down as what it was. A paper shown in the
 * browser is a `read`; a paper handed over as a file is `downloaded`, so
 * «تنزيل ملف» in the log finds the family's papers too. Asked for as a
 * download (`?download=1`), it is streamed from here as an attachment. A
 * HEIC or HEIF photograph is one most browsers cannot show and save
 * instead, so its link is a download whatever was asked: this door cannot
 * tell it was only looked at.
 */
class FamilyDocumentController extends Controller
{
    /** What a browser shows in its own window rather than saving (T-477). */
    private const SHOWN_INLINE = ['application/pdf', 'image/jpeg', 'image/png', 'image/webp'];

    public function show(Request $request, Media $media): RedirectResponse|StreamedResponse
    {
        $user = $request->user();
        $download = $request->boolean('download')
            || ! in_array($media->mime, self::SHOWN_INLINE, true);
        $action = $download ? 'downloaded' : 'read';

        /*
         | The owner is loaded through the family's region scope, so a paper
         | of a family outside the account's region answers as if it were not
         | there, before any policy is asked and with nothing written: a 403
         | would confirm the file exists (T-360).
         */
        $owner = $media->owner;

        abort_unless($owner instanceof Beneficiary || $owner instanceof Complaint, 404);

        /*
         | T-499 — a complaint's attachment is the reporter's, served by the
         | same door to whoever may act on that ticket (ComplaintPolicy::update)
         | and to nobody else: not a reader who only oversees, never the
         | person it is about, never a desk without the confidential keys on
         | a ticket that went to oversight.
         */
        if ($owner instanceof Complaint) {
            if (! $user->can('update', $owner)) {
                AuditTrail::refused($action, $media, $user, __('sanabel.permissions.denied'));

                abort(403, __('sanabel.permissions.denied'));
            }

            return $this->serve($request, $media, $download, ['reference_no' => $owner->reference_no, 'kind' => $media->kind]);
        }

        /*
         | T-429 — the paper is the family's, so the family's own policy is
         | asked as well. MediaPolicy::view opens the screen to anyone who
         | may attach papers or read a full case anywhere, which let a family
         | account or a partner association that did not register the file
         | open another family's paper by its number. Only a family owner is
         | served at all (above), so no other owner type reaches here.
         */
        if (! $user->can('view', $media) || ! $user->can('view', $media->owner)) {
            AuditTrail::refused($action, $media, $user, __('sanabel.permissions.denied'));

            abort(403, __('sanabel.permissions.denied'));
        }

        /*
         | T-433 — a medical paper is a medical detail: it carries the
         | diagnosis and the doctor. Refused, and the refusal written down,
         | for a reader of the file who may not see them.
         */
        if ($media->kind === MedicalAccess::MEDIA_KIND && ! MedicalAccess::canView($user, $media->owner)) {
            AuditTrail::refused($action, $media, $user, __('sanabel.health.details_restricted'));

            abort(403, __('sanabel.health.details_restricted'));
        }

        return $this->serve($request, $media, $download, [
            'file_number' => $owner->file_number,
            'kind' => $media->kind,
        ]);
    }

    /** Written down and handed out, once every check above has passed. */
    private function serve(Request $request, Media $media, bool $download, array $context): RedirectResponse|StreamedResponse
    {
        $user = $request->user();

        // Nothing that has not cleared its checks is served, whoever asks.
        abort_unless($media->isServable(), 404);

        $disk = Storage::disk(config('sanabel.media_disk'));

        // A file streamed from here has to be there before it is written down.
        abort_if($request->boolean('download') && ! $disk->exists($media->storage_key), 404);

        if ($download) {
            AuditTrail::downloaded($media, $user, $context);
        } else {
            AuditTrail::read($media, $user, $context);
        }

        if (! $request->boolean('download')) {
            return redirect()->away($media->signedUrl());
        }

        // Named by its kind and number, never by the family; a kind with no
        // name of its own is a plain «وثيقة», never a translation key.
        $extension = pathinfo($media->storage_key, PATHINFO_EXTENSION) ?: 'pdf';
        $label = Lang::has('sanabel.document.kinds.'.$media->kind)
            ? __('sanabel.document.kinds.'.$media->kind)
            : __('sanabel.document.kind_fallback');

        return $disk->download(
            $media->storage_key,
            $label.' '.$media->getKey().'.'.$extension,
            ['X-Robots-Tag' => 'noindex, nofollow'],
        );
    }
}
