<?php

use App\Livewire\DonorPortal;
use App\Livewire\GeneralDonation;
use App\Models\Ambassador;
use App\Models\AmbassadorPoint;
use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\DonationAssignment;
use App\Models\Donor;
use App\Models\FeeRule;
use App\Models\Fund;
use App\Models\HouseholdMember;
use App\Models\SponsorshipInstallment;
use App\Models\SponsorshipRate;
use App\Services\AmbassadorAttribution;
use App\Services\AmbassadorPoints;
use App\Services\DonationRefundService;
use App\Services\DonationService;
use App\Services\SponsorshipService;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Livewire\Livewire;

/*
 | T-485 — سفير سنابل الوفاء, stage two: the points engine (V4.1 §09, §10,
 | §13, §14) and the association's answers of 15 December (T-468).
 |
 | Every example of §10 is a test here, and so are the association's own two:
 | «ألف في كل شهر» gives 40 and then 10, and «500 ثم 500 خلال 30 يومًا» gives 30.
 */

beforeEach(function () {
    seedCore();
    Carbon::setTestNow('2026-03-10 10:00:00');

    $this->amb = earnerAmbassador();
    $this->other = earnerAmbassador();
    $this->points = app(AmbassadorPoints::class);
});

function earnerAmbassador(): Ambassador
{
    $ambassador = Ambassador::create([
        'user_id' => userWithRole('donor')->getKey(),
        'charter_version' => 'v1',
        'charter_accepted_at' => now(),
        'privacy_accepted_at' => now(),
    ]);
    $ambassador->update(['status' => Ambassador::ACTIVE, 'activated_at' => now()]);

    return $ambassador;
}

function earnerDonor(array $attributes = []): Donor
{
    return Donor::create(array_merge(['name_ar' => 'متبرع', 'email' => uniqid('d').'@example.test'], $attributes));
}

/** Verified money, given on a day, through an ambassador or nobody. */
function earnerGives(?Ambassador $ambassador, Donor $donor, int $amount, ?string $at = null, ?Campaign $campaign = null, bool $verify = true): Donation
{
    if ($at !== null) {
        Carbon::setTestNow($at);
    }

    $donation = Donation::create([
        'donor_id' => $donor->getKey(),
        'amount' => $amount,
        'currency' => 'SYP',
        'transaction_ref' => uniqid('AMB-', true),
        'status' => 'pending',
        'route' => 'platform',
        'designation' => 'general',
        'campaign_id' => $campaign?->getKey(),
        'fund_id' => Fund::byKey(Fund::OPERATIONAL)->id,
    ]);

    if ($ambassador) {
        DonationAssignment::create([
            'donation_id' => $donation->getKey(),
            'kind' => DonationAssignment::AMBASSADOR,
            'subject_type' => Ambassador::class,
            'subject_id' => $ambassador->getKey(),
            'via' => DonationAssignment::VIA_LINK,
        ]);
    }

    return $verify ? app(DonationService::class)->verify($donation, null) : $donation;
}

/** A refund of the whole donation, prepared, approved and executed. */
function earnerRefunds(Donation $donation, int $gross): void
{
    if (! FeeRule::query()->where('channel', 'bank')->exists()) {
        FeeRule::create(['channel' => 'bank', 'percent_bp' => 0, 'fixed_amount' => 0, 'effective_from' => now()->subYear()]);
    }

    $refunds = app(DonationRefundService::class);
    $refund = $refunds->prepare($donation, userWithRole('finance'), [
        'reason' => 'wrong_amount', 'requested_on' => now()->toDateString(),
        'gross' => $gross, 'channel' => 'bank', 'wallet' => '0933000000',
    ]);
    $refunds->approve($refund, userWithRole('executive_director'));
    $refunds->execute($refund->fresh(), userWithRole('treasurer'), uniqid('BANK-'), transferProof());
}

function earned(Ambassador $ambassador, ?string $source = null): int
{
    return (int) AmbassadorPoint::query()
        ->where('ambassador_id', $ambassador->getKey())
        ->when($source, fn ($q) => $q->where('source', $source))
        ->sum('points');
}

/*
 | §09 — the formula itself, on its own.
 */

it('works the monthly formula exactly as §10 states it', function () {
    $rule = AmbassadorPoints::rule();

    expect(AmbassadorPoints::financialPoints(999, $rule))->toBe(0)
        ->and(AmbassadorPoints::financialPoints(1_000, $rule))->toBe(10)
        ->and(AmbassadorPoints::financialPoints(30_000, $rule))->toBe(300)
        ->and(AmbassadorPoints::financialPoints(31_000, $rule))->toBe(301)
        ->and(AmbassadorPoints::financialPoints(100_000, $rule))->toBe(370)
        ->and(AmbassadorPoints::financialPoints(329_999, $rule))->toBe(599)
        ->and(AmbassadorPoints::financialPoints(330_000, $rule))->toBe(600)
        ->and(AmbassadorPoints::financialPoints(5_000_000, $rule))->toBe(600);
});

/*
 | §10 — every example, through the ledger.
 */

it('gives one new donor of 100,000 in a month 370 + 10 + 20 = 400', function () {
    earnerGives($this->amb, earnerDonor(), 100_000);

    expect(earned($this->amb))->toBe(400)
        ->and(earned($this->amb, 'financial'))->toBe(370)
        ->and(earned($this->amb, 'reach'))->toBe(10)
        ->and(earned($this->amb, 'new'))->toBe(20);
});

it('gives twenty new donors of 1,000 each 800', function () {
    foreach (range(1, 20) as $i) {
        earnerGives($this->amb, earnerDonor(), 1_000);
    }

    expect(earned($this->amb))->toBe(800);
});

it('gives a hundred new donors of 100 each nothing', function () {
    foreach (range(1, 100) as $i) {
        earnerGives($this->amb, earnerDonor(), 100);
    }

    expect(earned($this->amb))->toBe(0);
});

it('counts 10,000 in ten payments in a month as one payment: 130', function () {
    $donor = earnerDonor();

    foreach (range(1, 10) as $day) {
        earnerGives($this->amb, $donor, 1_000, sprintf('2026-03-%02d 09:00:00', $day + 1));
    }

    expect(earned($this->amb))->toBe(130)
        ->and(earned($this->amb, 'financial'))->toBe(100);
});

it('caps the financial points at 30,000 → 300, 31,000 → 301 and 330,000 → 600', function () {
    earnerGives($this->amb, earnerDonor(), 30_000);
    earnerGives($this->other, earnerDonor(), 31_000);
    $third = earnerAmbassador();
    earnerGives($third, earnerDonor(), 400_000);

    expect(earned($this->amb, 'financial'))->toBe(300)
        ->and(earned($this->other, 'financial'))->toBe(301)
        ->and(earned($third, 'financial'))->toBe(600);
});

/*
 | The association's answer (1) of 15 December.
 */

it('gives 1,000 in each of two months 40 and then 10', function () {
    $donor = earnerDonor();

    earnerGives($this->amb, $donor, 1_000, '2026-03-10 10:00:00');
    expect(earned($this->amb))->toBe(40);

    earnerGives($this->amb, $donor, 1_000, '2026-04-05 10:00:00');
    expect(earned($this->amb))->toBe(50);
});

it('gives 500 and then 500 inside thirty days 30', function () {
    $donor = earnerDonor();

    earnerGives($this->amb, $donor, 500, '2026-03-10 10:00:00');
    earnerGives($this->amb, $donor, 500, '2026-04-02 10:00:00');

    expect(earned($this->amb))->toBe(30)
        ->and(earned($this->amb, 'financial'))->toBe(0)
        ->and(earned($this->amb, 'reach'))->toBe(10)
        ->and(earned($this->amb, 'new'))->toBe(20);
});

/*
 | The new-donor bonus.
 */

it('gives the new bonus to the first ambassador even when another one brought the rest', function () {
    $donor = earnerDonor();

    earnerGives($this->amb, $donor, 500, '2026-03-10 10:00:00');
    earnerGives($this->other, $donor, 600, '2026-03-20 10:00:00');

    expect(earned($this->amb, 'new'))->toBe(20)
        ->and(earned($this->other, 'new'))->toBe(0);
});

it('gives no new bonus when the threshold is reached after day thirty', function () {
    $donor = earnerDonor();

    earnerGives($this->amb, $donor, 500, '2026-03-10 10:00:00');
    earnerGives($this->amb, $donor, 600, '2026-04-10 10:00:00');

    expect(earned($this->amb, 'new'))->toBe(0)
        // The reach is still the year's.
        ->and(earned($this->amb, 'reach'))->toBe(10);
});

it('gives no new bonus when the first donation came through nobody', function () {
    $donor = earnerDonor();

    earnerGives(null, $donor, 500, '2026-03-10 10:00:00');
    earnerGives($this->amb, $donor, 1_000, '2026-03-12 10:00:00');

    expect(earned($this->amb, 'new'))->toBe(0)
        ->and(earned($this->amb))->toBe(20);
});

it('holds the new bonus to once per donor in the database itself, whichever ambassador', function () {
    $donor = earnerDonor();
    earnerGives($this->amb, $donor, 1_000);

    expect(fn () => DB::transaction(fn () => AmbassadorPoint::create([
        'ambassador_id' => $this->other->getKey(),
        'donor_id' => $donor->getKey(),
        'source' => 'new',
        'period' => '2026-03-11',
        'points' => 20,
        'reason' => 'formula',
    ])))->toThrow(QueryException::class);
});

/*
 | «أول تبرع مؤكد» is the first confirmed donation, whatever is left on it.
 */

it('keeps the first donation first when it is reversed, and a later gift still verifies', function () {
    $donor = earnerDonor();
    $first = earnerGives($this->amb, $donor, 1_000, '2026-03-10 10:00:00');
    expect(earned($this->amb, 'new'))->toBe(20);

    Carbon::setTestNow('2026-03-12 10:00:00');
    app(DonationService::class)->reverse($first, userWithRole('finance')->getKey(), 'خطأ');
    expect(earned($this->amb, 'new'))->toBe(0);

    $later = earnerGives($this->amb, $donor, 1_000, '2026-03-20 10:00:00');

    expect($later->status)->toBe('verified')
        // Taken back is not given again, and the key's day never moved.
        ->and(earned($this->amb, 'new'))->toBe(0)
        ->and(AmbassadorPoint::where('source', 'new')->pluck('period')->unique()->values()->all())->toBe(['2026-03-10'])
        ->and(earned($this->amb))->toBe(20);
});

it('reverses or refunds the first donation behind a later gift without throwing', function () {
    $donor = earnerDonor();
    $first = earnerGives($this->amb, $donor, 1_000, '2026-03-10 10:00:00');
    earnerGives($this->amb, $donor, 2_000, '2026-03-15 10:00:00');

    Carbon::setTestNow('2026-03-18 10:00:00');
    earnerRefunds($first, 1_000);

    // The 2,000 inside the window still reaches 1,000: the bonus stays, on its first day.
    expect($first->fresh()->refunds()->where('status', 'executed')->exists())->toBeTrue()
        ->and(earned($this->amb, 'new'))->toBe(20)
        ->and(AmbassadorPoint::where('donor_id', $donor->id)->where('source', 'new')->pluck('period')->unique()->values()->all())
        ->toBe(['2026-03-10']);

    $second = earnerDonor();
    $gift = earnerGives($this->amb, $second, 1_000, '2026-03-20 10:00:00');
    earnerGives($this->amb, $second, 2_000, '2026-03-21 10:00:00');

    Carbon::setTestNow('2026-03-22 10:00:00');
    app(DonationService::class)->reverse($gift, userWithRole('finance')->getKey(), 'خطأ');

    expect($gift->fresh()->status)->toBe('reversed')
        ->and((int) AmbassadorPoint::where('donor_id', $second->id)->where('source', 'new')->sum('points'))->toBe(20)
        ->and(AmbassadorPoint::where('donor_id', $second->id)->where('source', 'new')->pluck('period')->unique()->values()->all())
        ->toBe(['2026-03-20']);
});

it('earns no bonus by refunding a direct first gift, and never a second one through another ambassador', function () {
    $donor = earnerDonor();
    $direct = earnerGives(null, $donor, 500, '2026-03-10 10:00:00');
    earnerGives($this->amb, $donor, 1_000, '2026-03-12 10:00:00');

    Carbon::setTestNow('2026-03-14 10:00:00');
    earnerRefunds($direct, 500);

    expect(earned($this->amb, 'new'))->toBe(0);

    $next = earnerDonor();
    $first = earnerGives($this->amb, $next, 1_000, '2026-03-20 10:00:00');
    Carbon::setTestNow('2026-03-21 10:00:00');
    app(DonationService::class)->reverse($first, userWithRole('finance')->getKey(), 'خطأ');
    earnerGives($this->other, $next, 5_000, '2026-03-22 10:00:00');

    expect(earned($this->other, 'new'))->toBe(0)
        ->and(AmbassadorPoint::where('donor_id', $next->id)->where('source', 'new')->where('points', '>', 0)->count())->toBe(1);
});

/*
 | Reach.
 */

it('gives reach once a year, and again the next year', function () {
    $donor = earnerDonor();

    earnerGives($this->amb, $donor, 1_000, '2026-03-10 10:00:00');
    earnerGives($this->amb, $donor, 1_000, '2026-05-10 10:00:00');
    expect(earned($this->amb, 'reach'))->toBe(10);

    earnerGives($this->amb, $donor, 1_000, '2027-02-10 10:00:00');
    expect(earned($this->amb, 'reach'))->toBe(20)
        ->and(AmbassadorPoint::where('source', 'reach')->pluck('period')->sort()->values()->all())->toBe(['2026', '2027']);
});

it('counts months and years on the Damascus calendar', function () {
    $donor = earnerDonor();

    // 22:30 UTC on 31 March is 1 April in Damascus.
    earnerGives($this->amb, $donor, 1_000, '2026-03-31 22:30:00 UTC');

    expect(AmbassadorPoint::where('source', 'financial')->value('period'))->toBe('2026-04');
});

/*
 | «لا نقاط للذاتي أو المجهول».
 */

it('gives nothing for an ambassador’s own money, by account or by telephone', function () {
    $own = earnerDonor(['user_id' => $this->amb->user_id, 'phone_hash' => Donor::hashPhone('0933111222')]);
    earnerGives($this->amb, $own, 50_000);

    // The same telephone on a guest record is still the ambassador.
    $guest = earnerDonor(['phone_hash' => Donor::hashPhone('0933111222')]);
    earnerGives($this->amb, $guest, 50_000);

    expect(earned($this->amb))->toBe(0);
});

it('gives nothing for the unknown donor', function () {
    earnerGives($this->amb, Donor::unknown(), 50_000);

    expect(earned($this->amb))->toBe(0);
});

it('gives nothing for a donation recorded at the desk', function () {
    $this->get('/s/'.$this->amb->code);
    $this->actingAs(userWithRole('treasurer'));

    $donation = app(DonationService::class)->record([
        'donor_id' => earnerDonor()->getKey(),
        'amount' => 50_000,
        'transaction_ref' => 'DESK-1',
    ]);
    app(DonationService::class)->verify($donation, null);

    expect(earned($this->amb))->toBe(0);
});

/*
 | §14 — the same event a hundred times, and the money given back.
 */

it('writes one row per key however many times the event repeats', function () {
    $donor = earnerDonor();
    earnerGives($this->amb, $donor, 5_000);
    $rows = AmbassadorPoint::count();

    foreach (range(1, 100) as $i) {
        $this->points->recomputeDonor($donor, 'reconciliation');
    }

    expect(AmbassadorPoint::count())->toBe($rows)->toBe(3)
        ->and(earned($this->amb))->toBe(80);
});

it('rewrites the original month for a partial refund, as a difference row', function () {
    FeeRule::create(['channel' => 'bank', 'percent_bp' => 0, 'fixed_amount' => 0, 'effective_from' => now()->subYear()]);
    $donor = earnerDonor();
    $donation = earnerGives($this->amb, $donor, 5_000, '2026-03-28 10:00:00');

    // The next month, 2,500 of it goes back.
    Carbon::setTestNow('2026-04-12 10:00:00');
    $refunds = app(DonationRefundService::class);
    $refund = $refunds->prepare($donation, userWithRole('finance'), [
        'reason' => 'wrong_amount', 'requested_on' => now()->toDateString(),
        'gross' => 2_500, 'channel' => 'bank', 'wallet' => '0933000000',
    ]);
    $refunds->approve($refund, userWithRole('executive_director'));
    $refunds->execute($refund->fresh(), userWithRole('treasurer'), 'BANK-REF-1', transferProof());

    $march = AmbassadorPoint::where('source', 'financial')->where('period', '2026-03')->orderBy('id')->get();

    expect($march->pluck('points')->all())->toBe([50, -30])
        ->and($march->last()->reason)->toBe('refund')
        ->and(AmbassadorPoint::where('period', '2026-04')->exists())->toBeFalse()
        ->and(earned($this->amb))->toBe(50);
});

it('takes everything back for a full reversal, with negative rows', function () {
    $donor = earnerDonor();
    $donation = earnerGives($this->amb, $donor, 5_000);

    app(DonationService::class)->reverse($donation, userWithRole('finance')->getKey(), 'خطأ');

    expect(earned($this->amb))->toBe(0)
        ->and(AmbassadorPoint::where('points', '<', 0)->where('reason', 'reversal')->count())->toBe(3);
});

/*
 | Answer (2) — pending, then settled thirty days after the first confirmation.
 */

it('settles the points thirty days after the donor’s first confirmed donation', function () {
    earnerGives($this->amb, earnerDonor(), 1_000, '2026-03-10 10:00:00');

    expect(AmbassadorPoint::where('status', 'pending')->sum('points'))->toEqual(40);

    Carbon::setTestNow('2026-04-08 10:00:00');
    $this->points->settleDue();
    expect(AmbassadorPoint::where('status', 'approved')->count())->toBe(0);

    Carbon::setTestNow('2026-04-09 10:00:01');
    $this->artisan('sanabel:ambassador-points')->assertSuccessful();

    expect(AmbassadorPoint::where('status', 'approved')->sum('points'))->toEqual(40)
        ->and(AmbassadorPoint::where('status', 'pending')->count())->toBe(0);
});

it('keeps a suspended or closed ambassador’s points pending', function () {
    earnerGives($this->amb, earnerDonor(), 1_000, '2026-03-10 10:00:00');
    $this->amb->update(['status' => Ambassador::SUSPENDED, 'suspended_at' => now()]);

    Carbon::setTestNow('2026-05-01 10:00:00');
    $this->points->settleDue();
    expect(AmbassadorPoint::where('status', 'approved')->count())->toBe(0);

    $this->amb->update(['status' => Ambassador::CLOSED, 'closed_at' => now()]);
    $this->points->settleDue();
    expect(AmbassadorPoint::where('status', 'approved')->count())->toBe(0);
});

it('takes reversed points off the approved ones at once, even on hold, and never shows pending below nothing', function () {
    $points = fn (string $status) => (int) AmbassadorPoint::where('ambassador_id', $this->amb->id)->where('status', $status)->sum('points');

    $donor = earnerDonor();
    earnerGives($this->amb, $donor, 1_000, '2026-03-01 10:00:00');
    $big = earnerGives($this->amb, $donor, 5_000, '2026-03-02 10:00:00');   // March 60, reach 10, new 20

    Carbon::setTestNow('2026-03-31 10:00:01');
    $this->points->settleDue();
    expect($points('approved'))->toBe(90)->and($points('pending'))->toBe(0);

    // Another gift the same month, still pending; then the points are held.
    earnerGives($this->amb, $donor, 1_000, '2026-03-31 12:00:00');
    $this->amb->update(['points_held_at' => now(), 'points_hold_reason_ar' => 'مراجعة']);
    expect($points('pending'))->toBe(10);

    Carbon::setTestNow('2026-04-02 10:00:00');
    app(DonationService::class)->reverse($big, userWithRole('finance')->getKey(), 'خطأ');

    // March: 60 approved and 10 pending become 20 — 40 off the approved at once, 10 off the pending.
    expect($points('approved'))->toBe(50)->and($points('pending'))->toBe(0)
        ->and(AmbassadorPoint::where('points', '<', 0)->where('status', 'approved')->sum('points'))->toEqual(-40)
        ->and(AmbassadorPoint::where('status', 'pending')->sum('points'))->toEqual(0);

    // Released, the pending pair settles together and changes nothing.
    $this->amb->update(['points_held_at' => null, 'points_hold_reason_ar' => null]);
    Carbon::setTestNow('2026-04-03 10:00:00');
    $this->points->settleDue();

    expect($points('approved'))->toBe(50)->and($points('pending'))->toBe(0)
        ->and(AmbassadorPoint::where('status', 'pending')->count())->toBe(0);
});

it('holds only the money confirmed after its campaign reached the goal, until the campaign is settled', function () {
    $campaign = Campaign::create([
        'title_ar' => 'عملية', 'body_ar' => 'عملية قلب', 'goal_amount' => 10_000, 'currency' => 'SYP',
        'wallet_encrypted' => '0922222222', 'surplus_policy_text_ar' => 'إلى الصندوق العام.',
        'status' => 'active', 'is_published' => true,
    ]);

    earnerGives($this->amb, earnerDonor(), 10_000, '2026-03-10 10:00:00', $campaign);   // reaches the goal: 130
    earnerGives($this->other, earnerDonor(), 2_000, '2026-03-11 10:00:00', $campaign);  // the late transfer: 50

    Carbon::setTestNow('2026-04-20 10:00:00');
    $this->points->settleDue();

    $approved = fn (Ambassador $a) => (int) AmbassadorPoint::where('ambassador_id', $a->id)->where('status', 'approved')->sum('points');

    expect($approved($this->amb))->toBe(130)
        ->and($approved($this->other))->toBe(0);

    // The association settles the campaign; the late transfer's points follow.
    $campaign->fresh()->forceFill(['status' => 'completed'])->save();
    $this->points->settleDue();

    expect($approved($this->other))->toBe(50);
});

/*
 | §14 «مطابقة يومية وإيقاف النتائج المتأثرة عند الفرق».
 */

it('writes a reconciliation difference pending, holds that ambassador until a person releases it, and carries on past a failing donor', function () {
    $broken = earnerDonor();
    earnerGives($this->amb, $broken, 1_000, '2026-03-09 10:00:00');

    $donor = earnerDonor();
    earnerGives($this->amb, $donor, 1_000, '2026-03-10 10:00:00');                     // 40, through the hooks
    earnerGives($this->other, earnerDonor(), 1_000, '2026-03-10 10:00:00');             // 40, untouched

    // A gift confirmed past the hooks: only the reconciliation can find it.
    $missed = earnerGives($this->amb, $donor, 2_000, '2026-03-11 10:00:00', verify: false);
    DB::table('donations')->where('id', $missed->id)->update(['status' => 'verified', 'verified_at' => now()]);

    $failing = new class extends AmbassadorPoints
    {
        public ?int $failFor = null;

        public function recomputeDonor(Donor $donor, string $reason = 'formula', ?int $correctionId = null): int
        {
            if ($donor->getKey() === $this->failFor) {
                throw new RuntimeException('boom');
            }

            return parent::recomputeDonor($donor, $reason, $correctionId);
        }
    };
    $failing->failFor = $broken->getKey();
    $this->app->instance(AmbassadorPoints::class, $failing);
    Log::spy();

    Carbon::setTestNow('2026-03-12 07:45:00');
    $this->artisan('sanabel:ambassador-points')->assertSuccessful();

    $line = AmbassadorPoint::where('reason', 'reconciliation')->sole();

    expect($line->points)->toBe(20)
        ->and($line->status)->toBe('pending')
        ->and($line->settles_at)->toBeNull()
        ->and($this->amb->fresh()->pointsHeld())->toBeTrue()
        ->and($this->amb->fresh()->points_hold_reason_ar)->toBe(__('sanabel.ambassador_points.reconciliation_hold'))
        ->and($this->other->fresh()->pointsHeld())->toBeFalse();

    Log::shouldHaveReceived('warning')->once()
        ->with('ambassador points reconciliation failed', ['donor_id' => $broken->getKey(), 'error' => RuntimeException::class]);

    // Past the thirty days, only the ambassador nobody reviewed waits.
    Carbon::setTestNow('2026-04-20 10:00:00');
    $this->points->settleDue();

    $approved = fn (Ambassador $a) => (int) AmbassadorPoint::where('ambassador_id', $a->id)->where('status', 'approved')->sum('points');
    expect($approved($this->other))->toBe(40)
        ->and($approved($this->amb))->toBe(0);

    // A person looks, and releases it.
    $this->amb->update(['points_held_at' => null, 'points_hold_reason_ar' => null]);
    $this->points->settleDue();

    expect($approved($this->amb))->toBe(100)
        ->and(AmbassadorPoint::where('ambassador_id', $this->amb->id)->where('status', 'pending')->count())->toBe(0);
});

it('holds points while a refund is being prepared against their money', function () {
    FeeRule::create(['channel' => 'bank', 'percent_bp' => 0, 'fixed_amount' => 0, 'effective_from' => now()->subYear()]);
    $donation = earnerGives($this->amb, earnerDonor(), 1_000, '2026-03-10 10:00:00');

    app(DonationRefundService::class)->prepare($donation, userWithRole('finance'), [
        'reason' => 'wrong_amount', 'requested_on' => now()->toDateString(),
        'gross' => 500, 'channel' => 'bank', 'wallet' => '0933000000',
    ]);

    Carbon::setTestNow('2026-05-01 10:00:00');
    $this->points->settleDue();

    expect(AmbassadorPoint::where('status', 'approved')->count())->toBe(0);
});

/*
 | Answer (3) — instalments count for twelve months.
 */

it('counts an instalment paid in month 12 and not one paid in month 13', function () {
    $donor = earnerDonor();
    $family = Beneficiary::factory()->create();

    $sponsorship = app(SponsorshipService::class)->create([
        'donor_id' => $donor->getKey(),
        'beneficiary_id' => $family->getKey(),
        'amount' => 1_000,
        'currency' => 'SYP',
        'start_date' => '2026-03-01',
        'end_date' => '2027-04-30',
        'status' => 'active',
        'ambassador_id' => $this->amb->getKey(),
        'ambassador_attributed_at' => '2026-03-10 10:00:00',
    ]);

    $pay = function (string $period, string $at) use ($donor, $sponsorship) {
        $donation = earnerGives(null, $donor, 1_000, $at);
        app(SponsorshipService::class)->markPaid(
            SponsorshipInstallment::where('sponsorship_id', $sponsorship->id)->where('period', $period)->first(),
            $donation->getKey(),
        );
    };

    $pay('2027-02', '2027-02-15 10:00:00');   // month 12 since the link
    expect(AmbassadorPoint::where('period', '2027-02')->sum('points'))->toEqual(10);

    $pay('2027-03', '2027-03-15 10:00:00');   // month 13
    expect(AmbassadorPoint::where('period', '2027-03')->exists())->toBeFalse();
});

it('records who brought a sponsorship taken through a link', function () {
    $donorUser = userWithRole('donor');
    $donor = earnerDonor(['user_id' => $donorUser->getKey()]);
    $family = publishedCase(regionWithRates());
    SponsorshipRate::create(['kind' => 'orphan', 'amount' => 1_000, 'currency' => 'SYP', 'months' => 12, 'is_active' => true]);
    HouseholdMember::factory()->child()->create(['beneficiary_id' => $family->getKey(), 'is_orphan' => true]);

    $this->actingAs($donorUser);
    $this->get('/s/'.$this->amb->code);

    $made = app(SponsorshipService::class)->sponsorOrphans($family, $donor, 1, $donorUser);

    expect($made->first()->ambassador_id)->toBe($this->amb->getKey())
        ->and($made->first()->ambassador_attributed_at)->not->toBeNull();
});

/*
 | Answer (4) and §08 — the referral window, and who names the ambassador.
 */

it('attributes a donation on day thirty after the link, and not on day thirty-one', function () {
    $this->get('/s/'.$this->amb->code);

    Carbon::setTestNow(now()->addDays(30));
    expect(app(AmbassadorAttribution::class)->current()?->getKey())->toBe($this->amb->getKey());

    Carbon::setTestNow(now()->addDays(1)->addMinute());
    expect(app(AmbassadorAttribution::class)->current())->toBeNull();
});

it('lets a typed code win over the link', function () {
    $this->get('/s/'.$this->amb->code);

    Livewire::test(GeneralDonation::class)
        ->set('amount', 1_000)
        ->set('transactionRef', 'TYPED-1')
        ->set('name', 'متبرع ضيف')
        ->set('ambassadorCode', strtolower($this->other->code))
        ->call('record')
        ->assertHasNoErrors();

    $tag = DonationAssignment::where('kind', 'ambassador')->first();

    expect($tag->subject_id)->toBe($this->other->getKey())
        ->and($tag->via)->toBe('code');
});

it('refuses a typed code nobody active holds', function () {
    Livewire::test(GeneralDonation::class)
        ->set('amount', 1_000)
        ->set('transactionRef', 'TYPED-2')
        ->set('name', 'متبرع ضيف')
        ->set('ambassadorCode', 'NOBODY0000')
        ->call('record')
        ->assertHasErrors('ambassadorCode');

    expect(Donation::count())->toBe(0);
});

it('takes `?ref=CODE` on the donation page as the link', function () {
    $this->get('/donate?ref='.$this->amb->code);

    expect(session(AmbassadorAttribution::SESSION_KEY))->toBe($this->amb->code);
});

it('reads `?ref=` on the donation and registration pages only', function () {
    $this->get('/contact?ref='.$this->amb->code);
    expect(session(AmbassadorAttribution::SESSION_KEY))->toBeNull();

    $this->get('/register?ref='.$this->amb->code);
    expect(session(AmbassadorAttribution::SESSION_KEY))->toBe($this->amb->code);
});

it('keeps the link on the device only once the visitor agrees, and forgets it when asked', function () {
    $this->get('/s/'.$this->amb->code);

    $this->post(route('ambassador.consent'))->assertCookie(AmbassadorAttribution::COOKIE);

    $this->post(route('ambassador.forget'))->assertCookieExpired(AmbassadorAttribution::COOKIE);
    expect(session(AmbassadorAttribution::SESSION_KEY))->toBeNull();
});

it('lets the donor take the attribution off a pending donation, and not a verified one', function () {
    $user = userWithRole('donor');
    $donor = earnerDonor(['user_id' => $user->getKey()]);

    $this->actingAs($user);
    $this->get('/s/'.$this->amb->code);
    $donation = app(DonationService::class)->record([
        'donor_id' => $donor->getKey(), 'amount' => 1_000, 'transaction_ref' => 'MINE-1',
    ]);
    expect($donation->assignments()->count())->toBe(1);

    Livewire::test(DonorPortal::class)->call('removeAttribution', $donation->getKey());
    expect($donation->assignments()->count())->toBe(0);

    $second = app(DonationService::class)->record([
        'donor_id' => $donor->getKey(), 'amount' => 1_000, 'transaction_ref' => 'MINE-2',
    ]);
    app(DonationService::class)->verify($second, null);

    Livewire::test(DonorPortal::class)
        ->call('removeAttribution', $second->getKey())
        ->assertSet('error', __('sanabel.ambassador_points.attribution_frozen'));
    expect($second->assignments()->count())->toBe(1);
});

it('stamps the first and the latest day the link was opened', function () {
    $this->get('/s/'.$this->amb->code);
    $first = $this->amb->fresh()->first_link_opened_at;

    Carbon::setTestNow(now()->addDays(3));
    $this->get('/s/'.$this->amb->code);

    expect($this->amb->fresh()->first_link_opened_at->equalTo($first))->toBeTrue()
        ->and($this->amb->fresh()->last_link_opened_at->isToday())->toBeTrue();
});

/*
 | §13 — «لا تعديل مباشر أو حذف لسجل النقاط».
 */

it('refuses to edit or delete a line of the ledger', function () {
    earnerGives($this->amb, earnerDonor(), 1_000);
    $point = AmbassadorPoint::first();

    expect(fn () => $point->update(['points' => 999]))->toThrow(RuntimeException::class)
        ->and(fn () => $point->delete())->toThrow(RuntimeException::class)
        // Settling is the one change a line takes.
        ->and($point->fresh()->forceFill(['status' => 'approved', 'approved_at' => now()])->save())->toBeTrue();
});
