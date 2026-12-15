<?php

use App\Filament\Pages\AmbassadorDashboard;
use App\Filament\Pages\AmbassadorRecognition;
use App\Filament\Resources\AmbassadorPointCorrectionResource;
use App\Filament\Resources\AmbassadorPointResource;
use App\Filament\Resources\AmbassadorPointResource\Pages\ListAmbassadorPoints;
use App\Filament\Resources\AmbassadorResource;
use App\Models\Ambassador;
use App\Models\AmbassadorAnnualResult;
use App\Models\AmbassadorPoint;
use App\Models\AmbassadorPointCorrection;
use App\Models\AppNotification;
use App\Models\Donation;
use App\Models\DonationAssignment;
use App\Models\Donor;
use App\Models\Fund;
use App\Models\Setting;
use App\Services\AmbassadorCorrections;
use App\Services\AmbassadorKpis;
use App\Services\AmbassadorPoints;
use App\Services\AmbassadorYear;
use App\Services\DonationService;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 | T-488 — the administration of the ambassador path (V4.1 §12, §13, §14 and
 | interface ج): corrections by three hands, the hold, the reconciliation,
 | the dashboard's definitions, and the year closed.
 */

beforeEach(function () {
    seedCore();
    Carbon::setTestNow('2026-03-10 10:00:00');

    $this->desk = userWithRole('executive_director');      // requests (manage_campaigns)
    $this->finance = userWithRole('finance');               // verifies (verify_payment)
    $this->deputy = userWithRole('deputy_executive_director'); // decides
    $this->a = handsAmbassador();
    $this->b = handsAmbassador();
});

function handsAmbassador(): Ambassador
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

function handsGive(?Ambassador $ambassador, Donor $donor, int $amount, ?string $at = null): Donation
{
    if ($at) {
        Carbon::setTestNow($at);
    }

    $donation = Donation::create([
        'donor_id' => $donor->getKey(), 'amount' => $amount, 'currency' => 'SYP',
        'transaction_ref' => uniqid('HANDS-', true), 'status' => 'pending', 'route' => 'platform',
        'designation' => 'general', 'fund_id' => Fund::byKey(Fund::OPERATIONAL)->id,
    ]);

    if ($ambassador) {
        DonationAssignment::create([
            'donation_id' => $donation->getKey(), 'kind' => DonationAssignment::AMBASSADOR,
            'subject_type' => Ambassador::class, 'subject_id' => $ambassador->getKey(),
        ]);
    }

    return app(DonationService::class)->verify($donation, null);
}

function handsDonor(string $name = 'متبرع'): Donor
{
    return Donor::create(['name_ar' => $name, 'email' => uniqid('h').'@example.test']);
}

/*
 | §13 — three hands.
 */

it('refuses the requester as verifier, in the service, the model and the database', function () {
    $donation = handsGive($this->a, handsDonor(), 5_000);
    $corrections = app(AmbassadorCorrections::class);

    $correction = $corrections->request($this->desk, [
        'kind' => 'attribution', 'donation_id' => $donation->getKey(),
        'to_ambassador_id' => $this->b->getKey(), 'reason_ar' => 'الرابط كان للسفير الثاني',
    ]);

    $own = $corrections->request(userWithRole('executive_director'), [
        'kind' => 'points', 'ambassador_id' => $this->a->getKey(), 'donor_id' => $donation->donor_id,
        'period' => '2026-03', 'points' => 5, 'reason_ar' => 'نقاط فاتت',
    ]);

    // The model.
    expect(fn () => $own->update(['status' => 'verified', 'verified_by' => $own->requested_by, 'verified_at' => now()]))
        ->toThrow(RuntimeException::class);

    // The database, past the model.
    expect(fn () => DB::transaction(fn () => DB::table('ambassador_point_corrections')->where('id', $correction->id)->update([
        'status' => 'verified', 'verified_by' => $correction->requested_by, 'verified_at' => now(),
    ])))->toThrow(QueryException::class);

    // And a decider who verified is refused too.
    $corrections->verify($correction, $this->finance);
    expect(fn () => DB::transaction(fn () => DB::table('ambassador_point_corrections')->where('id', $correction->id)->update([
        'status' => 'approved', 'decided_by' => $this->finance->id, 'decided_at' => now(),
    ])))->toThrow(QueryException::class);

    expect(fn () => $corrections->decide($correction->fresh(), $this->desk, true))->toThrow(RuntimeException::class);
});

it('moves an approved attribution by difference rows only, and never edits the ledger', function () {
    $donor = handsDonor();
    $donation = handsGive($this->a, $donor, 5_000);
    $before = AmbassadorPoint::orderBy('id')->get(['id', 'ambassador_id', 'points', 'status'])->toArray();
    expect(collect($before)->sum('points'))->toBe(80);

    $corrections = app(AmbassadorCorrections::class);
    $correction = $corrections->request($this->desk, [
        'kind' => 'attribution', 'donation_id' => $donation->getKey(),
        'to_ambassador_id' => $this->b->getKey(), 'reason_ar' => 'الرابط كان للسفير الثاني',
    ]);

    // The tag of a confirmed donation is frozen until the correction is approved.
    expect(fn () => DonationAssignment::where('donation_id', $donation->id)->first()->update(['subject_id' => $this->b->id]))
        ->toThrow(RuntimeException::class);

    $corrections->verify($correction, $this->finance);
    $corrections->decide($correction->fresh(), $this->deputy, true, 'ثبت من سجل الرابط');

    // The old lines are exactly as they were.
    expect(AmbassadorPoint::whereIn('id', collect($before)->pluck('id'))->orderBy('id')
        ->get(['id', 'ambassador_id', 'points', 'status'])->toArray())->toBe($before);

    $new = AmbassadorPoint::whereNotIn('id', collect($before)->pluck('id'))->get();

    expect($new->every(fn ($p) => $p->reason === 'correction' && $p->correction_id === $correction->id))->toBeTrue()
        ->and((int) AmbassadorPoint::where('ambassador_id', $this->a->id)->sum('points'))->toBe(0)
        // Financial and reach move; the new-donor bonus was given once, to
        // nobody again («مرة مؤسسيًا») — a points correction can give it.
        ->and((int) AmbassadorPoint::where('ambassador_id', $this->b->id)->sum('points'))->toBe(60)
        ->and(DonationAssignment::where('donation_id', $donation->id)->value('subject_id'))->toBe($this->b->id);
});

it('lets an approved correction move a tag once, and only in the save that names it', function () {
    $corrections = app(AmbassadorCorrections::class);
    $approve = function (array $data) use ($corrections) {
        $correction = $corrections->request($this->desk, $data + ['kind' => 'attribution', 'reason_ar' => 'تصحيح الإسناد']);
        $corrections->verify($correction, $this->finance);

        return $corrections->decide($correction->fresh(), $this->deputy, true);
    };

    $moved = handsGive($this->a, handsDonor(), 5_000);
    $approve(['donation_id' => $moved->getKey(), 'to_ambassador_id' => $this->b->getKey()]);
    $tag = DonationAssignment::where('donation_id', $moved->id)->first();

    // The number the tag carries from its move does not move it again.
    expect(fn () => $tag->update(['subject_id' => $this->a->id]))->toThrow(RuntimeException::class)
        ->and($tag->fresh()->subject_id)->toBe($this->b->id);

    // A correction that took a tag off cannot put one back on.
    $taken = handsGive($this->a, handsDonor(), 5_000);
    $removal = $approve(['donation_id' => $taken->getKey(), 'to_ambassador_id' => null]);
    expect(DonationAssignment::where('donation_id', $taken->id)->exists())->toBeFalse()
        ->and($removal->fresh()->applied_at)->not->toBeNull();

    expect(fn () => DonationAssignment::create([
        'donation_id' => $taken->getKey(), 'kind' => DonationAssignment::AMBASSADOR,
        'subject_type' => Ambassador::class, 'subject_id' => $this->a->getKey(), 'correction_id' => $removal->getKey(),
    ]))->toThrow(RuntimeException::class);
    expect(DonationAssignment::where('donation_id', $taken->id)->exists())->toBeFalse();
});

it('writes an approved points correction as one adjustment line', function () {
    $donor = handsDonor();
    $corrections = app(AmbassadorCorrections::class);

    $correction = $corrections->request($this->desk, [
        'kind' => 'points', 'ambassador_id' => $this->a->getKey(), 'donor_id' => $donor->getKey(),
        'period' => '2026-02', 'points' => -15, 'reason_ar' => 'نقاط حُسبت مرتين',
    ]);
    $corrections->verify($correction, $this->finance);
    $corrections->decide($correction->fresh(), $this->deputy, true);

    $line = AmbassadorPoint::sole();

    expect($line->source)->toBe('adjustment')
        ->and($line->points)->toBe(-15)
        ->and($line->status)->toBe('approved');

    // The engine leaves an adjustment alone.
    app(AmbassadorPoints::class)->recomputeDonor($donor, 'reconciliation');
    expect(AmbassadorPoint::count())->toBe(1);
});

it('tells each next hand, by number only', function () {
    $correction = app(AmbassadorCorrections::class)->request($this->desk, [
        'kind' => 'points', 'ambassador_id' => $this->a->getKey(), 'donor_id' => handsDonor()->getKey(),
        'period' => '2026-02', 'points' => 5, 'reason_ar' => 'نقاط فاتت',
    ]);

    $sent = AppNotification::where('template_key', 'ambassador_correction_requested')->where('channel', 'in_app');
    expect($sent->pluck('recipient_id'))->toContain($this->finance->id)
        ->and($sent->first()->payload_json)->toBe(['id' => $correction->id]);
});

/*
 | §14 — the hold, and the reconciliation.
 */

it('lets a hold block settlement without cancelling anything, released by another hand', function () {
    handsGive($this->a, handsDonor(), 1_000);
    $this->a->update(['points_held_at' => now(), 'points_held_by' => $this->desk->id, 'points_hold_reason_ar' => 'نمط مريب']);

    Carbon::setTestNow('2026-05-01 10:00:00');
    app(AmbassadorPoints::class)->settleDue();

    expect(AmbassadorPoint::where('status', 'approved')->count())->toBe(0)
        ->and(AmbassadorPoint::where('points', '<', 0)->count())->toBe(0);

    // Not by the hand that held it.
    $this->actingAs($this->desk);
    expect(AmbassadorResource::mayRelease($this->a->fresh()))->toBeFalse();

    $this->actingAs($this->deputy);
    expect(AmbassadorResource::mayRelease($this->a->fresh()))->toBeTrue();

    $this->a->update(['points_held_at' => null, 'points_held_by' => null, 'points_hold_reason_ar' => null]);
    app(AmbassadorPoints::class)->settleDue();
    expect(AmbassadorPoint::where('status', 'approved')->sum('points'))->toEqual(40);
});

it('records the daily reconciliation and tells the desk when it found a difference', function () {
    $donor = handsDonor();
    handsGive($this->a, $donor, 1_000);

    // A line written past the engine: the next run finds the gap.
    DB::table('ambassador_points')->insert([
        'ambassador_id' => $this->a->id, 'donor_id' => $donor->id, 'source' => 'financial', 'period' => '2026-03',
        'points' => 7, 'status' => 'pending', 'settles_at' => now()->addDays(30), 'reason' => 'formula',
        'basis_json' => json_encode(['rule' => AmbassadorPoints::rule()]), 'created_at' => now(),
    ]);

    $this->artisan('sanabel:ambassador-points')->assertSuccessful();

    expect(AmbassadorPoint::where('reason', 'reconciliation')->sum('points'))->toEqual(-7)
        ->and(Setting::value('ambassador_reconciliation_last'))->toMatchArray(['donors' => 1, 'rows' => 1])
        ->and(AppNotification::where('template_key', 'ambassador_reconciliation_diff')->where('channel', 'in_app')->first()->payload_json)
        ->toBe(['count' => 1]);
});

/*
 | §12 — the annual index.
 */

it('works the index out of a hand-made year', function () {
    $d1 = handsDonor();
    $d2 = handsDonor();
    handsGive($this->a, $d1, 1_000, '2026-01-10 10:00:00');
    handsGive($this->a, $d1, 1_000, '2026-02-10 10:00:00');
    handsGive($this->a, $d2, 2_000, '2026-03-10 10:00:00');

    Carbon::setTestNow('2026-12-01 10:00:00');
    app(AmbassadorPoints::class)->settleDue();

    $row = app(AmbassadorYear::class)->compute(2026)->firstWhere('ambassador_id', $this->a->id);

    // 35×min(1, 40/3000) + 35×min(1, 2/50) + 20×3/12 + 10×min(1, 1/20) = 7.3667
    expect($row)->toMatchArray([
        'financial_points' => 40, 'new_count' => 2, 'qualifying_months' => 3,
        'returning_count' => 1, 'unique_qualified' => 2, 'index_score' => 737, 'rank' => 1,
    ]);
});

it('reads the year on the Damascus calendar on a server that keeps its dates in UTC', function () {
    config(['app.timezone' => 'UTC']);
    date_default_timezone_set('UTC');

    // 22:30 UTC on 31 December is 1 January in Damascus.
    handsGive($this->a, handsDonor(), 1_000, '2026-12-31 22:30:00');

    $row = app(AmbassadorYear::class)->compute(2027)->firstWhere('ambassador_id', $this->a->id);

    expect($row)->not->toBeNull()
        ->and($row['qualifying_months'])->toBe(1)
        ->and(app(AmbassadorYear::class)->compute(2026)->firstWhere('ambassador_id', $this->a->id))->toBeNull();
});

it('breaks ties by new donors, then qualifying months, then unique, then shares the rank', function () {
    $row = fn (int $id, int $index, int $new, int $months, int $unique, int $financial = 0) => [
        'ambassador_id' => $id, 'index_score' => $index, 'new_count' => $new, 'qualifying_months' => $months,
        'unique_qualified' => $unique, 'financial_points' => $financial, 'returning_count' => 0, 'consent' => false,
    ];

    $ranked = app(AmbassadorYear::class)->rank(collect([
        $row(1, 5000, 3, 5, 4),
        $row(2, 5000, 4, 1, 1),
        $row(3, 5000, 3, 6, 1),
        $row(4, 5000, 3, 5, 5, 900),
        $row(5, 5000, 3, 5, 4),
        $row(6, 4000, 10, 12, 10),
    ]))->mapWithKeys(fn ($r) => [$r['ambassador_id'] => $r]);

    expect($ranked->map(fn ($r) => $r['rank'])->all())->toBe([2 => 1, 3 => 2, 4 => 3, 1 => 4, 5 => 4, 6 => 6])
        ->and($ranked[2]['awards'])->toBe(['ambassador_of_year'])
        ->and($ranked[4]['awards'])->toBe(['financial_impact'])
        ->and($ranked[6]['awards'])->toBe(['spreading_good', 'continuity']);
});

it('closes a year once, from 31 January, and keeps the sunbulas into the next', function () {
    handsGive($this->a, handsDonor(), 100_000, '2026-03-10 10:00:00');
    Carbon::setTestNow('2026-12-01 10:00:00');
    app(AmbassadorPoints::class)->settleDue();
    $sunbulas = app(AmbassadorPoints::class)->summary($this->a)['sunbulas'];
    expect($sunbulas)->toBe(4);

    $year = app(AmbassadorYear::class);

    Carbon::setTestNow('2027-01-30 12:00:00');
    expect(fn () => $year->close(2026, $this->deputy))->toThrow(RuntimeException::class);

    Carbon::setTestNow('2027-01-31 09:00:00');
    expect($year->close(2026, $this->deputy))->toBe(1);

    expect(fn () => $year->close(2026, $this->deputy))->toThrow(RuntimeException::class)
        ->and(fn () => AmbassadorAnnualResult::first()->update(['rank' => 9]))->toThrow(RuntimeException::class)
        ->and(fn () => AmbassadorAnnualResult::first()->delete())->toThrow(RuntimeException::class);

    // The index starts again; the sunbulas stay.
    expect($year->compute(2027))->toHaveCount(0)
        ->and(app(AmbassadorPoints::class)->summary($this->a->fresh())['sunbulas'])->toBe($sunbulas)
        ->and($year->results(2026)->first()['rank'])->toBe(1);
});

/*
 | Interface ج — the definitions behind the cards.
 */

it('counts activated, producing, active, continuing and stopped as defined', function () {
    $c = handsAmbassador();

    // a: link opened today, donations in Jan, Feb and Mar — active and continuing.
    $this->a->forceFill(['first_link_opened_at' => '2026-01-01', 'last_link_opened_at' => '2026-03-10'])->saveQuietly();
    $donor = handsDonor();
    handsGive($this->a, $donor, 1_000, '2026-01-15 10:00:00');
    handsGive($this->a, $donor, 1_000, '2026-02-15 10:00:00');
    handsGive($this->a, $donor, 1_000, '2026-03-09 10:00:00');

    // b: opened its link once, long ago, nothing since — stopped.
    $this->b->forceFill(['first_link_opened_at' => '2025-12-01', 'last_link_opened_at' => '2025-12-01'])->saveQuietly();

    // c: registered only.
    Carbon::setTestNow('2026-03-10 12:00:00');
    $cards = app(AmbassadorKpis::class)->cards(Carbon::parse('2026-01-01'), now());

    expect($cards['funnel']['values'])->toBe(['registered' => 3, 'activated' => 2, 'producing' => 1])
        ->and($cards['activity']['values'])->toBe(['active' => 1, 'continuing' => 1, 'stopped' => 1])
        ->and($cards['donors']['values'])->toBe(['new' => 1, 'returning' => 1, 'unique' => 1])
        ->and($cards['net']['values'])->toBe(['SYP' => 3_000])
        ->and($cards['conversion']['values']['conversion'])->toEqual(50.0)
        ->and($cards['conversion']['values']['path_cost'])->toBeNull()
        ->and($cards['activity']['definition'])->toBe(__('sanabel.ambassador_kpis.definitions.activity'))
        ->and($cards['activity'])->toHaveKeys(['period', 'updated_at']);
});

it('exports the ledger with the donor’s number and no name', function () {
    handsGive($this->a, handsDonor('اسم لا يُصدَّر'), 1_000);
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $response = Livewire::actingAs($this->desk)->test(ListAmbassadorPoints::class)->instance()->export();

    ob_start();
    $response->sendContent();
    $csv = ob_get_clean();

    expect($csv)->toContain($this->a->code)
        ->and($csv)->not->toContain('اسم لا يُصدَّر')
        ->and(substr_count($csv, "\n"))->toBe(4);
});

it('lets the council read and write nothing', function () {
    $council = userWithRole('council');
    $donation = handsGive($this->a, handsDonor(), 1_000);

    expect($council->can('viewAny', AmbassadorPoint::class))->toBeTrue()
        ->and($council->can('viewAny', AmbassadorPointCorrection::class))->toBeTrue()
        ->and($council->can('create', AmbassadorPointCorrection::class))->toBeFalse()
        ->and($council->can('update', $this->a))->toBeFalse()
        ->and(fn () => app(AmbassadorCorrections::class)->request($council, [
            'kind' => 'attribution', 'donation_id' => $donation->id, 'to_ambassador_id' => $this->b->id, 'reason_ar' => 'محاولة',
        ]))->toThrow(RuntimeException::class)
        ->and(fn () => app(AmbassadorYear::class)->close(2025, $council))->toThrow(RuntimeException::class);
});

it('opens the dashboard, the ledger, the corrections and the recognition screens', function () {
    passTwoFactor();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    handsGive($this->a, handsDonor('اسم في الشاشة'), 1_000);

    $this->actingAs($this->desk);

    foreach ([
        AmbassadorDashboard::getUrl(),
        AmbassadorRecognition::getUrl(),
        AmbassadorPointResource::getUrl('index'),
        AmbassadorPointCorrectionResource::getUrl('index'),
        AmbassadorPointCorrectionResource::getUrl('create'),
        AmbassadorResource::getUrl('index'),
    ] as $url) {
        $this->get($url)->assertSuccessful()->assertDontSee('اسم في الشاشة');
    }
});
