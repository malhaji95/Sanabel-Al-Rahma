<?php

namespace App\Http\Controllers;

use App\Models\GovernanceDocument;
use App\Models\GovernanceDocumentVersion;
use App\Models\Media;
use App\Services\AuditTrail;
use App\Services\GovernanceAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * T-291 — the door a guarded document is opened through.
 *
 * Everywhere else in the system a file is handed out as a signed link
 * straight to the store: short-lived, private, and perfectly adequate for a
 * lease or an identity paper. It cannot serve here, for two reasons the
 * association's own conditions name. A signed link is checked once, when it
 * is made, and whoever holds it opens the file without passing this way
 * again — so «تسجيل فتح وتنزيل الوثائق السرية» would record the asking and
 * never the opening. And a link already issued does not notice that the
 * document has since been reclassified.
 *
 * So a confidential or secret document is read through the application: the
 * permission is checked at the moment of opening, the opening is written
 * down, and the bytes are streamed. The public and internal ones keep the
 * signed link, because logging every glance at the staff handbook would bury
 * the lines that matter.
 *
 * T-477 — «رفع وتنزيل وتصدير الملفات والوثائق الحساسة» reaches the internal
 * ones too. Everything above `public` writes `downloaded` in the audit log
 * as it is handed over, as every other sensitive paper does; a guarded one
 * keeps its own book as well. Only the public documents go unlogged. The
 * internal ones still leave by the store's link, so this door cannot tell
 * a glance from a download and writes the download.
 */
class GovernanceDocumentController extends Controller
{
    public function __construct(private readonly GovernanceAccess $access) {}

    public function show(Request $request, GovernanceDocumentVersion $version): StreamedResponse|RedirectResponse
    {
        $document = $version->document;
        $ability = $request->boolean('download') ? 'download' : 'view';

        // Checked and written down in one act, so no path exists that reads
        // without recording.
        abort_unless($this->access->check($request->user(), $document, $ability), 403);

        $media = $version->media;

        abort_if($media === null || ! $media->isServable(), 404);

        // Not guarded: the ordinary signed link, as everywhere else.
        if (! $document->isRestricted()) {
            $this->writeDown($request, $version, $media);

            return redirect()->away($media->signedUrl());
        }

        $disk = Storage::disk(config('sanabel.media_disk'));

        abort_unless($disk->exists($media->storage_key), 404);

        $this->writeDown($request, $version, $media);

        return $disk->download(
            $media->storage_key,
            $this->filename($document, $version, $media->storage_key),
            ['X-Robots-Tag' => 'noindex, nofollow'],
        );
    }

    /** T-477 — the audit log's row, for anything above `public`. */
    private function writeDown(Request $request, GovernanceDocumentVersion $version, Media $media): void
    {
        $document = $version->document;

        if ($document->classification === 'public') {
            return;
        }

        AuditTrail::downloaded($media, $request->user(), [
            'kind' => $media->kind,
            'owner_type' => class_basename($document),
            'owner_id' => $document->getKey(),
            'version_no' => $version->version_no,
            'classification' => $document->classification,
        ]);
    }

    /** A name that says what it is and which version, and nothing about anybody. */
    private function filename(GovernanceDocument $document, GovernanceDocumentVersion $version, string $key): string
    {
        $extension = pathinfo($key, PATHINFO_EXTENSION) ?: 'pdf';

        return $document->title_ar.' — '.__('sanabel.need_breakdown.version').' '.$version->version_no.'.'.$extension;
    }
}
