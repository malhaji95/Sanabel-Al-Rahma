<?php

namespace App\Services;

use App\Models\Ambassador;
use App\Models\Donation;
use App\Models\DonationAssignment;
use App\Models\Donor;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cookie;

/**
 * T-364 — the link carries who brought it.
 *
 * An ambassador's whole function is that somebody gave who would not
 * otherwise have been asked, and the only way the system can know that is the
 * link they shared. So a visit through `/s/{code}` is remembered, and a
 * donation recorded while it is remembered carries the tag of T-345 — one tag,
 * no amount, the money counted once.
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
 * T-485 — V4.1 §08 and answer (4) of 15 December give the window:
 *
 *   «رمز صريح صالح يختاره المتبرع أولًا، ثم آخر رابط صالح خلال 30 يومًا
 *   بموافقة التخزين، وإلا بلا إسناد. للمتبرع حذف الإسناد.»
 *
 *   · a code the donor types on the form wins over any link;
 *   · then the last link opened, for `ambassador_referral_days` from the
 *     moment it was opened. The visit remembers it; the device remembers it
 *     for the same thirty days only once the visitor agrees to the storage;
 *   · the donor may take it off — the stored link, or the tag on a donation
 *     of theirs that is still pending;
 *   · no device fingerprint. Nothing else is read.
 *
 * Bound per request (AppServiceProvider), so a code typed on a form reaches
 * the donation recorded in the same request and no other.
 */
class AmbassadorAttribution
{
    /** Where the visit is remembered. */
    public const SESSION_KEY = 'ambassador_code';

    /** T-485 — and when the link was opened, as a Unix time. */
    public const OPENED_KEY = 'ambassador_opened_at';

    /** T-485 — the visitor agreed to keep it on this device. */
    public const CONSENT_KEY = 'ambassador_consented';

    /** T-485 — the device's copy, encrypted like every cookie of this app. */
    public const COOKIE = 'sanabel_ref';

    /** T-485 — a code typed on the form, for this request only. */
    private ?string $explicit = null;

    public static function referralDays(): int
    {
        return max(1, (int) Setting::value('ambassador_referral_days', config('sanabel.setting_defaults.ambassador_referral_days', 30)));
    }

    public function remember(string $code, ?Carbon $openedAt = null): void
    {
        $openedAt ??= now();

        session([self::SESSION_KEY => $code, self::OPENED_KEY => $openedAt->getTimestamp()]);

        // Already agreed on this device: the newer link replaces the older.
        if (session(self::CONSENT_KEY) || request()->cookie(self::COOKIE)) {
            $this->keepOnDevice();
        }
    }

    /** T-485 — «بموافقة التخزين»: the visitor said yes. */
    public function consent(): void
    {
        if (! session(self::SESSION_KEY)) {
            return;
        }

        session([self::CONSENT_KEY => true]);
        $this->keepOnDevice();
    }

    public function forget(): void
    {
        session()->forget([self::SESSION_KEY, self::OPENED_KEY, self::CONSENT_KEY]);
        Cookie::queue(Cookie::forget(self::COOKIE));
    }

    /**
     * T-485 — a code the donor typed. It wins over any link, for the donation
     * recorded in this request. A blank clears it.
     */
    public function useCode(?string $code): void
    {
        $code = strtoupper(trim((string) $code));
        $this->explicit = $code === '' ? null : $code;
    }

    /** The active ambassador a typed code names, if it names one. */
    public function validCode(?string $code): ?Ambassador
    {
        $code = strtoupper(trim((string) $code));

        return $code === '' ? null : Ambassador::active()->where('code', $code)->first();
    }

    /** Whether the visitor is carrying a link the device has not been asked to keep. */
    public function awaitsConsent(): bool
    {
        return session(self::SESSION_KEY) !== null
            && ! session(self::CONSENT_KEY)
            && ! request()->cookie(self::COOKIE);
    }

    /** The active ambassador this visit came through, if any. */
    public function current(): ?Ambassador
    {
        return $this->currentWithVia()[0];
    }

    /**
     * The ambassador, and how they were named: a typed code first, then the
     * last link still inside its window.
     *
     * @return array{0: ?Ambassador, 1: ?string}
     */
    public function currentWithVia(): array
    {
        if ($this->explicit !== null) {
            return [$this->validCode($this->explicit), DonationAssignment::VIA_CODE];
        }

        [$code, $openedAt] = $this->stored();

        if ($code === null) {
            return [null, null];
        }

        // Answer (4): thirty days from opening the link, then nothing.
        if ($openedAt !== null && now()->greaterThan($openedAt->copy()->addDays(self::referralDays()))) {
            return [null, null];
        }

        return [Ambassador::active()->where('code', $code)->first(), DonationAssignment::VIA_LINK];
    }

    /**
     * Who brought money this donor gives now, after every refusal — shared
     * by a donation's tag and a sponsorship's (T-485).
     *
     * @return array{0: ?Ambassador, 1: ?string}
     */
    public function resolveFor(?Donor $donor): array
    {
        /*
         | A donation recorded at the desk belongs to whoever brought it in
         | person, and a clerk's own browser is not evidence of that. Only an
         | account that is nobody or is a donor may carry an attribution.
         */
        $user = auth()->user();

        if ($user !== null && $user->donor === null) {
            return [null, null];
        }

        /*
         | T-449 — money from «متبرع غير معروف» is a bank statement line two
         | staff recorded (T-435). Nobody brought it, whatever the browser
         | of the staff member who approved it remembers.
         */
        if ($donor?->is_unknown) {
            return [null, null];
        }

        [$ambassador, $via] = $this->currentWithVia();

        // The one case a person can arrange for themselves.
        if ($ambassador === null || ($donor !== null && self::isSelf($ambassador, $donor))) {
            return [null, null];
        }

        return [$ambassador, $via];
    }

    /**
     * «لا نقاط للذاتي» — the same account, or (T-485) the same telephone
     * number on the donor's record as on the ambassador's own.
     */
    public static function isSelf(Ambassador $ambassador, Donor $donor): bool
    {
        if ($ambassador->user_id !== null && $donor->user_id !== null
            && (int) $ambassador->user_id === (int) $donor->user_id) {
            return true;
        }

        if ($donor->phone_hash === null || $ambassador->user_id === null) {
            return false;
        }

        return Donor::query()
            ->where('user_id', $ambassador->user_id)
            ->where('phone_hash', $donor->phone_hash)
            ->exists();
    }

    /**
     * Marks the donation, when there is somebody to mark it with.
     *
     * Returns null far more often than not, and that is the ordinary case:
     * most donations come to the association directly.
     */
    public function tag(Donation $donation): ?DonationAssignment
    {
        [$ambassador, $via] = $this->resolveFor($donation->donor);

        if ($ambassador === null) {
            return null;
        }

        return DonationAssignment::create([
            'donation_id' => $donation->getKey(),
            'kind' => DonationAssignment::AMBASSADOR,
            'subject_type' => Ambassador::class,
            'subject_id' => $ambassador->getKey(),
            'via' => $via,
        ]);
    }

    /**
     * The link remembered by this visit, or by the device the visitor let
     * keep it.
     *
     * @return array{0: ?string, 1: ?Carbon}
     */
    private function stored(): array
    {
        $code = session(self::SESSION_KEY);

        if (is_string($code) && $code !== '') {
            $at = session(self::OPENED_KEY);

            // A visit from before T-485 carried no hour: it is this visit.
            return [$code, is_numeric($at) ? Carbon::createFromTimestamp((int) $at) : null];
        }

        $kept = json_decode((string) request()->cookie(self::COOKIE), true);

        if (is_array($kept) && is_string($kept['c'] ?? null) && is_numeric($kept['t'] ?? null)) {
            return [$kept['c'], Carbon::createFromTimestamp((int) $kept['t'])];
        }

        return [null, null];
    }

    private function keepOnDevice(): void
    {
        $code = session(self::SESSION_KEY);
        $at = (int) session(self::OPENED_KEY, now()->getTimestamp());

        if (! is_string($code)) {
            return;
        }

        // The cookie lives exactly as long as the link is valid, and no longer.
        $minutes = max(1, (int) ceil(($at + self::referralDays() * 86400 - now()->getTimestamp()) / 60));

        Cookie::queue(self::COOKIE, json_encode(['c' => $code, 't' => $at]), $minutes);
    }
}
