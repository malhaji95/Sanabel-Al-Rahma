<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Scopes\RegionScope;
use App\Services\FieldFamilySync;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * T-351 — the families a delegate filled in with no signal, pushed in one
 * request when the telephone finds a network.
 *
 * Shaped on `VisitSyncController`: the same key, the same idempotency, the
 * same looser rate limit for a device coming back online with a day's work on
 * it. What arrives is validated here only for its shape; which columns a
 * device may write is `FieldFamilySync`'s business, and it answers from the
 * schema rather than from a list kept here.
 */
class FieldFamilySyncController extends Controller
{
    public function __construct(private readonly FieldFamilySync $sync) {}

    public function store(Request $request): JsonResponse
    {
        abort_unless($request->user()->can_('record_visit'), 403, __('sanabel.permissions.denied'));

        // T-414 — an account limited to a region with none chosen used to be
        // offered every region, and its families were filed wherever the
        // telephone said. It is refused, with the reason, until it is placed.
        abort_if(RegionScope::unplaced($request->user()), 403, __('sanabel.region.unassigned_body'));

        $validated = $request->validate([
            // Twenty-five is what a device may hold (T-348); the request is
            // allowed a little more than that so a retry is never refused for
            // being one over.
            'families' => ['required', 'array', 'max:30'],
            'families.*.client_uuid' => ['required', 'uuid'],
            'families.*.values' => ['required', 'array'],
            'families.*.rows' => ['nullable', 'array'],
            'families.*.reached_step' => ['nullable', 'integer', 'min:1'],
        ]);

        $accepted = [];
        $refused = [];

        foreach ($validated['families'] as $family) {
            try {
                $saved = $this->sync->sync($family, $request->user());

                $accepted[] = [
                    'client_uuid' => $family['client_uuid'],
                    'file_number' => $saved->file_number,
                    'status' => $saved->status,
                    'duplicate_review_flag' => (bool) $saved->duplicate_review_flag,
                    // Rows the database could not take, so the delegate can be
                    // told which one to finish rather than wondering.
                    'incomplete_rows' => $this->sync->droppedRows,
                ];
            } catch (QueryException $e) {
                /*
                 | T-375 — the database's own words are not a message.
                 |
                 | The line below used to be `$e->getMessage()` for every
                 | throwable alike, and the intent written beside it was
                 | right: «the reason is the message, never the stack». But a
                 | QueryException's message IS the statement — measured at
                 | nine hundred and forty-seven characters for a repeated file
                 | number, carrying the whole INSERT with the family's answers
                 | and the hash of their national number, in English, to a
                 | telephone in a village.
                 |
                 | Every refusal this service means to make is a
                 | RuntimeException with a sentence a delegate can act on.
                 | Anything the database refuses on its own is a case nobody
                 | wrote a sentence for yet, so it gets one that is true and
                 | says what to do, and the detail stays in the log where the
                 | association can read it.
                 */
                report($e);

                $refused[] = [
                    'client_uuid' => $family['client_uuid'],
                    'reason' => __('sanabel.field.refused_by_the_record'),
                ];
            } catch (\Throwable $e) {
                /*
                 | One family that cannot be written must not take the day's
                 | other files down with it. The device keeps a refused file
                 | and says why, which is the only way a delegate can act on
                 | it; the reason is the message, never the stack.
                 */
                $refused[] = [
                    'client_uuid' => $family['client_uuid'],
                    'reason' => $e->getMessage(),
                ];
            }
        }

        return response()->json([
            'accepted' => $accepted,
            'refused' => $refused,
        ], 201);
    }
}
