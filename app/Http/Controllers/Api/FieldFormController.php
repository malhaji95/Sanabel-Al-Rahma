<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Region;
use App\Models\Scopes\RegionScope;
use App\Models\User;
use App\Services\MedicalAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * T-347 — everything the field application needs to draw the family file, so
 * that it can draw it with no signal at all.
 *
 * Fetched when the delegate signs in and kept in the device's own store. Three
 * things travel: the shape of the file, the Arabic words for every list in it,
 * and the localities this delegate may file a family in.
 *
 * The localities are the delegate's subtree and nothing above it — «المناديب
 * يقدر يطلع على بيانات قريته فقط» (13 October), and a list of every village in
 * Daraa on a telephone would be both wrong and large.
 *
 * Nothing here is a family. No name, no number, no file: this is the empty
 * form, and an intercepted copy of it tells somebody only what questions the
 * association asks.
 */
class FieldFormController extends Controller
{
    /** The lists a field of type `select` or `many` draws its options from. */
    private const LISTS = [
        'relation', 'person_class', 'marital_status', 'work_status', 'occupation',
        'school_stage', 'housing_type', 'rent_period', 'missing_items', 'medicine_kinds',
        'support_source.kinds', 'support_source.purposes', 'need_addition.kinds',
        'zakat_category', 'gender', 'bands',
        // T-484
        'applicant_capacity',
    ];

    public function show(Request $request): JsonResponse
    {
        abort_unless($request->user()->can_('record_visit'), 403, __('sanabel.permissions.denied'));

        // T-414 — an account limited to a region with none chosen used to be
        // offered every region, and its families were filed wherever the
        // telephone said. It is refused, with the reason, until it is placed.
        abort_if(RegionScope::unplaced($request->user()), 403, __('sanabel.region.unassigned_body'));

        return response()->json([
            'version' => $this->version($request->user()),
            'steps' => $this->steps($request->user()),
            'lists' => $this->lists(),
            'regions' => $this->regions($request->user()),
            'limits' => [
                // T-349's device rules, carried here so the application does
                // not hold a second copy of a number the server decides.
                'unsent_families' => (int) config('sanabel.field.unsent_families', 25),
                'warn_at' => (int) config('sanabel.field.warn_at', 20),
                'keep_unsent_days' => (int) config('sanabel.field.keep_unsent_days', 7),
                // T-354 — the papers a telephone may carry home, and whether
                // they wait for a wireless network.
                'attachments_per_family' => (int) config('sanabel.field.attachments_per_family', 6),
                'attachment_max_bytes' => (int) config('sanabel.field.attachment_max_bytes', 6 * 1024 * 1024),
                // T-400 — بمَ يُصغّرُ الجهازُ الصورةَ قبلَ أن يحفظَها.
                'attachment_long_edge' => (int) config('sanabel.field.attachment_long_edge', 1600),
                'attachment_quality' => (float) config('sanabel.field.attachment_quality', 0.72),
                'attachments_wifi_only' => (bool) config('sanabel.field.attachments_wifi_only', true),
            ],
        ]);
    }

    /**
     * Changes whenever the shape does, so a telephone carrying last month's
     * form knows to ask for this month's rather than filling in fields the
     * server no longer takes.
     */
    private function version(User $user): string
    {
        return substr(hash('sha256', serialize(MedicalAccess::fieldForm($user))), 0, 16);
    }

    /** @return array<int,array<string,mixed>> */
    private function steps(User $user): array
    {
        $steps = [];

        /*
         | T-433 — the shape this account may fill in. One without the key to
         | type medical details is not offered the boxes for them, and the
         | server would not keep what it sent in them (FieldFamilySync).
         */
        foreach (MedicalAccess::fieldForm($user) as $key => $groups) {
            $steps[] = [
                'key' => $key,
                'label' => __('sanabel.'.$key),
                'groups' => array_map(fn (array $group) => [
                    ...$group,
                    'label' => $group['repeats'] ?? false
                        ? __('sanabel.beneficiary.'.($group['relation'] ?? ''))
                        : null,
                    /*
                     | T-349 — the Arabic for every box, resolved here.
                     |
                     | The schema carries the key the study's own form labels
                     | the field with, taken from that form rather than guessed
                     | from a convention: six fields break any convention, and
                     | `severity_band` and `monthly_rent` are named nowhere a
                     | pattern would look. A telephone with no signal cannot
                     | ask what to call a box, so the words travel with the
                     | shape.
                     */
                    'fields' => array_map(fn (array $field) => [
                        ...$field,
                        'label' => __($field['label']),
                    ], $group['fields']),
                ], $groups),
            ];
        }

        return $steps;
    }

    /** @return array<string,mixed> */
    private function lists(): array
    {
        $lists = [];

        foreach (self::LISTS as $key) {
            $value = __('sanabel.'.$key);

            // A list that has not been written yet is left out rather than
            // sent as its own key, which is what `__()` returns when it misses.
            if (is_array($value)) {
                $lists[$key] = $value;
            }
        }

        return $lists;
    }

    /** @return array<int,array<string,mixed>> */
    private function regions(User $user): array
    {
        $query = Region::query()->where('is_active', true);

        // A delegate holds a locality; everything under it is theirs and
        // nothing above it is.
        if ($user->region_id) {
            $query->whereIn('id', Region::descendantIds($user->region_id));
        }

        return $query->orderBy('name_ar')
            ->get(['id', 'name_ar', 'type', 'parent_id'])
            ->toArray();
    }
}
