<?php

namespace App\Http\Middleware;

use App\Http\Controllers\AmbassadorLinkController;
use App\Services\AmbassadorAttribution;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * T-485 — «يمرر رمز الإحالة عبر URL (ref) خلال التسجيل والدفع» (V4.1 §08).
 *
 * A link to a donation page or the registration page may carry `?ref=CODE`.
 * The server checks the code against an active ambassador and remembers it
 * exactly as `/s/{code}` does; a code nobody holds is ignored, and the page
 * answers as it always did. On any other page `ref` is not read at all.
 */
class RememberAmbassadorRef
{
    /** The pages that take it: the four donation forms, registration, and the link itself. */
    public const ROUTES = [
        'donate.general', 'gift.give', 'donor.basket', 'donor.portal', 'register', 'ambassador.link',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $ref = $request->query('ref');

        if ($request->isMethod('GET') && $request->routeIs(...self::ROUTES)
            && is_string($ref) && $ref !== '' && strlen($ref) <= 32) {
            $attribution = app(AmbassadorAttribution::class);
            $ambassador = $attribution->validCode($ref);

            if ($ambassador !== null) {
                $attribution->remember($ambassador->code);
                AmbassadorLinkController::stampOpened($ambassador);
            }
        }

        return $next($request);
    }
}
