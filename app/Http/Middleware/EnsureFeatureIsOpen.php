<?php

namespace App\Http\Middleware;

use App\Models\Beneficiary;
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
        if (Features::enabled($feature, $this->caseRegion($request))) {
            return $next($request);
        }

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
     */
    private function caseRegion(Request $request): ?int
    {
        $fileNumber = trim((string) $request->query('case'));

        if ($fileNumber === '') {
            return null;
        }

        return Beneficiary::published()->where('file_number', $fileNumber)->value('region_id');
    }
}
