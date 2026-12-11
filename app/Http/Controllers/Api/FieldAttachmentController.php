<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Beneficiary;
use App\Models\Media;
use App\Services\MediaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * T-354 — the papers a delegate photographed in the house.
 *
 * The answers travel as JSON in one request (T-351); these do not. Six
 * photographs are several megabytes, and a telephone that loses its signal
 * halfway through a queue of them must not lose the queue — so each paper is
 * its own request, and the device keeps every one it has not been told landed.
 *
 * The family is named by the identifier the device gave it, not by a database
 * key the device has never seen. That also means a paper cannot arrive before
 * its family: until the family itself has synced there is nothing to attach
 * it to, and saying so by name is what lets the device try again later rather
 * than throw the photograph away.
 */
class FieldAttachmentController extends Controller
{
    public const KIND = 'field';

    public function __construct(private readonly MediaService $media) {}

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can_('record_visit'), 403, __('sanabel.permissions.denied'));

        $max = (int) config('sanabel.field.attachment_max_bytes', 6 * 1024 * 1024);

        $validated = $request->validate([
            'client_uuid' => ['required', 'uuid'],
            // The size is checked here as well as in `MediaService`, because
            // the two limits are not the same number: the desk may file an
            // eight-megabyte scan, and a telephone may not.
            'file' => ['required', 'file', 'max:'.(int) ceil($max / 1024)],
        ]);

        /*
         | The ordinary query, so the region scope decides which families this
         | delegate can reach — «المناديب يقدر يطلع على بيانات قريته فقط». A
         | family in the next village answers exactly as one that does not
         | exist, which is the honest answer to give a device.
         */
        $family = Beneficiary::where('client_uuid', $validated['client_uuid'])->first();

        if ($family === null) {
            return response()->json([
                'reason' => __('sanabel.field.attachment_family_first'),
            ], 404);
        }

        $held = Media::where('owner_type', Beneficiary::class)
            ->where('owner_id', $family->getKey())
            ->where('kind', self::KIND)
            ->count();

        $room = (int) config('sanabel.field.attachments_per_family', 6);

        if ($held >= $room) {
            // The device counts too, and refuses the seventh before the
            // delegate takes it. This is the same rule on the side that is
            // not a telephone somebody may have rooted.
            return response()->json([
                'reason' => __('sanabel.field.attachments_full', ['count' => $room]),
            ], 422);
        }

        try {
            $paper = $this->media->store(
                $request->file('file'),
                $family,
                self::KIND,
                $request->user(),
            );
        } catch (\RuntimeException $e) {
            // A type the system will not take is not worth retrying, so the
            // reason goes back in the words the delegate reads and the device
            // drops it rather than carrying it for a week.
            return response()->json(['reason' => $e->getMessage()], 422);
        }

        return response()->json([
            'id' => $paper->getKey(),
            'size_bytes' => $paper->size_bytes,
            // What the family now holds, so the device can show six of six
            // without asking a second time.
            'held' => $held + 1,
            'room' => $room,
        ], 201);
    }
}
