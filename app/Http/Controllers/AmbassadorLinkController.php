<?php

namespace App\Http\Controllers;

use App\Models\Ambassador;
use App\Services\AmbassadorAttribution;
use Illuminate\Http\RedirectResponse;

/**
 * T-364 — «الرابط الشخصي الثابت».
 *
 * One address, two segments, read aloud down a telephone as often as it is
 * clicked. It remembers who sent the visitor and puts them on the front page,
 * which is where somebody arriving from a friend's message should land.
 *
 * A code nobody holds is not an error page. Somebody mistyped a link, or an
 * ambassador's account was closed months after the card was printed, and
 * neither of those is a reason to tell a would-be donor that something is
 * broken: they are simply taken to the association's front page, and nothing
 * is remembered.
 */
class AmbassadorLinkController extends Controller
{
    public function __construct(private readonly AmbassadorAttribution $attribution) {}

    public function visit(string $code): RedirectResponse
    {
        $ambassador = Ambassador::active()->where('code', $code)->first();

        if ($ambassador === null) {
            $this->attribution->forget();

            return redirect()->route('home');
        }

        $this->attribution->remember($ambassador->code);

        return redirect()->route('home');
    }
}
