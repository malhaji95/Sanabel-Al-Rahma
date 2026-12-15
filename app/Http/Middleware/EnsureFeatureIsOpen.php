<?php

namespace App\Http\Middleware;

use App\Livewire\GeneralDonation;
use App\Services\Features;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * T-355 — the door itself, not the heading above it.
 *
 * A reader reaches a closed path from a bookmark, from a message somebody
 * forwarded, or from a search result, and none of those ask the bar whether
 * the heading is still there. So the route answers.
 *
 * It answers 503 and not 404. A closed door is not a door that was never
 * there: the page exists, the association shut it, and it will open again.
 * `Retry-After` says the same thing to whatever is reading without eyes, and
 * a reader gets a sentence in Arabic and the way back.
 */
class EnsureFeatureIsOpen
{
    public function handle(Request $request, Closure $next, string $feature): Response
    {
        /*
         | T-429 — the family is looked up only for a door that is piloted.
         | A door open or shut for everybody does not depend on the place,
         | and the page behind it looks the family up again anyway.
         */
        $region = Features::mode($feature) === Features::REGIONS
            ? $this->caseRegion($request, $feature)
            : null;

        if (Features::enabled($feature, $region)) {
            return $next($request);
        }

        return self::closed($request, $feature);
    }

    /**
     * The answer a closed door gives. T-478 — also given by a page behind
     * the catch-all route whose address a door owns (/launch-campaign).
     */
    public static function closed(Request $request, string $feature): Response
    {
        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('sanabel.features.closed_body'),
            ], 503, ['Retry-After' => '3600']);
        }

        return response()
            ->view('public.feature-closed', ['feature' => $feature], 503)
            ->header('Retry-After', '3600');
    }

    /**
     * T-428 — the region of the family the address names, if it names one.
     *
     * `/donate?case=` is the one gated door that arrives with a family in
     * hand. A door piloted in one area opens there for whoever comes, signed
     * in or not, because the place is the family's and not the reader's.
     *
     * T-429 — and only there. `?case=` added to /campaigns, /gift, /register
     * or /sponsorships carries no family into those pages, so it must not
     * carry a pilot region into their doors either. And the donation page
     * reads the family's region only for a file it will actually carry: a
     * file whose month is answered is dropped by the page, so it opens
     * nothing.
     */
    private function caseRegion(Request $request, string $feature): ?int
    {
        if ($feature !== 'general_donation') {
            return null;
        }

        return GeneralDonation::carriedCase(null, (string) $request->query('case'))?->region_id;
    }
}
