<?php

namespace App\Services;

use App\Models\Ambassador;
use App\Models\Donation;
use App\Models\DonationAssignment;

/**
 * T-364 — the link carries who brought it.
 *
 * An ambassador's whole function is that somebody gave who would not
 * otherwise have been asked, and the only way the system can know that is the
 * link they shared. So a visit through `/s/{code}` is remembered for the
 * visit, and a donation recorded while it is remembered carries the tag of
 * T-345 — one tag, no amount, the money counted once.
 *
 * Four refusals, and each of them is a way the count could otherwise be
 * wrong rather than a rule somebody asked for:
 *
 *   · a code nobody holds attributes nothing;
 *   · an ambassador who is suspended or closed attributes nothing. Their link
 *     still answers — a link on a printed card does not stop existing — and
 *     it brings no credit while the account is stopped;
 *   · an ambassador never brings their own donation, which is the one case
 *     a person can arrange for themselves;
 *   · and a donation recorded at the desk is not attributed by whatever a
 *     clerk's own browser happens to remember.
 *
 * How long the attribution lasts is the visit, deliberately. The association
 * has not set a window, and a number invented here would be a number nobody
 * agreed: the day they say «thirty days», it is a setting and this is where
 * it is read.
 */
class AmbassadorAttribution
{
    /** Where the visit is remembered. */
    public const SESSION_KEY = 'ambassador_code';

    public function remember(string $code): void
    {
        session([self::SESSION_KEY => $code]);
    }

    public function forget(): void
    {
        session()->forget(self::SESSION_KEY);
    }

    /** The active ambassador this visit came through, if any. */
    public function current(): ?Ambassador
    {
        $code = session(self::SESSION_KEY);

        if (! is_string($code) || $code === '') {
            return null;
        }

        return Ambassador::active()->where('code', $code)->first();
    }

    /**
     * Marks the donation, when there is somebody to mark it with.
     *
     * Returns null far more often than not, and that is the ordinary case:
     * most donations come to the association directly.
     */
    public function tag(Donation $donation): ?DonationAssignment
    {
        /*
         | A donation recorded at the desk belongs to whoever brought it in
         | person, and a clerk's own browser is not evidence of that. Only an
         | account that is nobody or is a donor may carry an attribution.
         */
        $user = auth()->user();

        if ($user !== null && $user->donor === null) {
            return null;
        }

        /*
         | T-449 — money from «متبرع غير معروف» is a bank statement line two
         | staff recorded (T-435). Nobody brought it, whatever the browser
         | of the staff member who approved it remembers.
         */
        if ($donation->donor?->is_unknown) {
            return null;
        }

        $ambassador = $this->current();

        if ($ambassador === null) {
            return null;
        }

        // The one case a person can arrange for themselves.
        if ($ambassador->user_id !== null
            && $donation->donor?->user_id !== null
            && (int) $ambassador->user_id === (int) $donation->donor->user_id) {
            return null;
        }

        return DonationAssignment::create([
            'donation_id' => $donation->getKey(),
            'kind' => DonationAssignment::AMBASSADOR,
            'subject_type' => Ambassador::class,
            'subject_id' => $ambassador->getKey(),
        ]);
    }
}
