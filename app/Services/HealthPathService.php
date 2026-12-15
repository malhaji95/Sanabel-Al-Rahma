<?php

namespace App\Services;

use App\Models\Beneficiary;
use App\Models\Provider;
use App\Models\Referral;
use App\Models\ReferralRequest;
use App\Models\Region;
use App\Models\Scopes\RegionScope;
use App\Models\User;
use App\Policies\BeneficiaryPolicy;
use Illuminate\Support\Facades\DB;

/**
 * T-145 — the queue in front of the health path.
 *
 * «ونحتاج يكون عنده تقديم مسار الصحي اللي هو تقديم على اطباء او مشافي او
 * صيدلية», 28 October.
 *
 * A household asks for a doctor, a hospital or a pharmacy; the association
 * answers by issuing the card it already issues, or by declining with a
 * reason. Nothing about the card, the provider's quota or the redemption
 * moves: this is what comes before them, and all it adds is that the asking
 * is written down.
 */
class HealthPathService
{
    public function __construct(private readonly NotificationService $notifications) {}

    /** A household's own asking, in their words. */
    public function apply(
        Beneficiary $case,
        string $providerType,
        ?string $specialtyAr = null,
        ?string $noteAr = null,
    ): ReferralRequest {
        if (! in_array($providerType, ReferralRequest::TYPES, true)) {
            throw new \RuntimeException(__('sanabel.health_path.unknown_type'));
        }

        /*
         | One open asking per kind at a time. A family that telephones three
         | times has one need, and three rows would be three cards.
         */
        $open = ReferralRequest::where('beneficiary_id', $case->getKey())
            ->where('provider_type', $providerType)
            ->where('status', 'open')
            ->first();

        if ($open) {
            throw new \RuntimeException(__('sanabel.health_path.already_open'));
        }

        $request = ReferralRequest::create([
            'beneficiary_id' => $case->getKey(),
            'provider_type' => $providerType,
            'specialty_ar' => $specialtyAr,
            'note_ar' => $noteAr,
            'status' => 'open',
        ]);

        // Whoever issues the cards hears that one has been asked for — the
        // association's key, not the provider's.
        // payload carries the file number and the kind, never the words the
        // family wrote (rule 10).
        foreach ($this->pathDesk($case) as $userId) {
            $this->notifications->send($userId, 'health_path_requested', [
                'file_number' => $case->file_number,
            ]);
        }

        return $request;
    }

    /**
     * T-481 — who hears of a new asking: whoever issues the cards, and the
     * health path's own people, «مسؤول المسار الصحي مسؤول عن المسار كاملاً».
     * The manager is the whole path; an officer works an area (T-448) and
     * hears of the files in it.
     *
     * @return list<int>
     */
    private function pathDesk(Beneficiary $case): array
    {
        $path = User::query()
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->whereIn('key', BeneficiaryPolicy::HEALTH_PATH_ROLES))
            ->with('role')
            ->get()
            ->filter(fn (User $user) => ! RegionScope::limits($user)
                || ($user->region_id && in_array((int) $case->region_id, Region::descendantIds($user->region_id), true)))
            ->modelKeys();

        return array_values(array_unique([...User::holdersOf('issue_referral'), ...$path]));
    }

    /**
     * The association answers it with the card the provider will redeem.
     *
     * The card is issued by the service that has always issued them, so the
     * validity window, the code and the quota behave exactly as they do for a
     * card issued without an asking behind it.
     */
    public function issue(ReferralRequest $request, Provider $provider, User $handler): Referral
    {
        if (! $request->isOpen()) {
            throw new \RuntimeException(__('sanabel.health_path.not_open'));
        }

        if ($provider->type !== $request->provider_type) {
            throw new \RuntimeException(__('sanabel.health_path.type_mismatch'));
        }

        /*
         | T-314 — «استبعاد الاتفاقيات غير الفعالة» (§4.3), enforced where §6
         | says it must be: «التحقق ... على الخادم, وليس عبر إخفاء الأزرار في
         | JavaScript».
         |
         | The picker on the screen already left an inactive provider out of
         | the list. That is a list, not a rule: the service it called checked
         | the provider's type and nothing else, so a request that did not come
         | through that dropdown was issued a card against a suspended
         | provider. And the agreement's own end date was read by nothing at
         | all — not the screen, not the service — so a card went out under an
         | agreement that had expired months before.
         */
        if ($provider->status !== 'active') {
            throw new \RuntimeException(__('sanabel.health_path.provider_not_active'));
        }

        /*
         | The last day of a term is inside it. `valid_until` is cast to a
         | date, so it is midnight on that day: `isPast()` would refuse an
         | agreement on the very day it runs until, which is a day the
         | association is still paying for.
         */
        if ($provider->valid_until && $provider->valid_until->lt(now()->startOfDay())) {
            throw new \RuntimeException(__('sanabel.health_path.agreement_expired', [
                'date' => $provider->valid_until->toDateString(),
            ]));
        }

        return DB::transaction(function () use ($request, $provider, $handler) {
            $referral = app(ReferralService::class)->issue($request->beneficiary, $provider);

            $request->forceFill([
                'status' => 'issued',
                'referral_id' => $referral->getKey(),
                'handled_by' => $handler->getKey(),
                'handled_at' => now(),
            ])->save();

            // The household is told that their card is waiting, and the code
            // is not in the message: they read it on their own page.
            // T-481 — a family with no active account by SMS to its file.
            $this->notifications->toFamily(
                $request->beneficiary,
                'health_path_issued',
                ['file_number' => $request->beneficiary->file_number],
                'referral_request:'.$request->getKey(),
            );

            return $referral;
        });
    }

    /** Declined, with the reason on the row — never a silent close. */
    public function decline(ReferralRequest $request, User $handler, string $reasonAr): ReferralRequest
    {
        if (! $request->isOpen()) {
            throw new \RuntimeException(__('sanabel.health_path.not_open'));
        }

        if (blank($reasonAr)) {
            throw new \RuntimeException(__('sanabel.health_path.reason_required'));
        }

        $request->forceFill([
            'status' => 'declined',
            'decline_reason_ar' => $reasonAr,
            'handled_by' => $handler->getKey(),
            'handled_at' => now(),
        ])->save();

        $this->notifications->toFamily(
            $request->beneficiary,
            'health_path_declined',
            ['file_number' => $request->beneficiary->file_number],
            'referral_request:'.$request->getKey(),
        );

        return $request->refresh();
    }
}
