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
 *
 * T-485 — and the link remembers when it was opened, because a referral is
 * valid for thirty days from that moment (answer 4). The ambassador's own row
 * keeps the first and the latest day it was opened, once a day at most, for
 * the activity states of V4.1 §03: «مفعّل بأول رابط», «نشط خلال 30 يومًا».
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
        self::stampOpened($ambassador);

        return redirect()->route('home');
    }

    /** T-485 — «بموافقة التخزين»: keep the link on this device for its thirty days. */
    public function consent(): RedirectResponse
    {
        $this->attribution->consent();

        return back()->with('status', __('sanabel.ambassador_points.referral_kept', ['days' => AmbassadorAttribution::referralDays()]));
    }

    /** T-485 — «للمتبرع حذف الإسناد»: the visitor takes the link off. */
    public function forget(): RedirectResponse
    {
        $this->attribution->forget();

        return back()->with('status', __('sanabel.ambassador_points.referral_forgotten'));
    }

    /**
     * Written past the model: a visit is not an edit of the ambassador's
     * account, and an audit row per day per link would bury the ones that are.
     */
    public static function stampOpened(Ambassador $ambassador): void
    {
        if ($ambassador->last_link_opened_at?->isToday()) {
            return;
        }

        Ambassador::query()->whereKey($ambassador->getKey())->update([
            'first_link_opened_at' => $ambassador->first_link_opened_at ?? now(),
            'last_link_opened_at' => now(),
        ]);
    }
}
