<?php

use App\Livewire\AmbassadorPage;
use App\Models\Ambassador;
use App\Models\AmbassadorPoint;
use App\Models\AppNotification;
use App\Models\Campaign;
use App\Models\Complaint;
use App\Models\Donation;
use App\Models\DonationAssignment;
use App\Models\Donor;
use App\Models\Fund;
use App\Services\AmbassadorPoints;
use App\Services\ComplaintEscalation;
use App\Services\DonationService;
use Illuminate\Support\Carbon;
use Livewire\Livewire;

/*
 | T-486 — the ambassador's dashboard (V4.1 interface أ), §11's sunbulas and
 | levels, the four notices «دون بيانات فردية», and the objection of §14.
 */

beforeEach(function () {
    seedCore();
    Carbon::setTestNow('2026-03-10 10:00:00');

    $this->person = userWithRole('donor');
    $this->amb = Ambassador::create([
        'user_id' => $this->person->getKey(),
        'charter_version' => 'v1',
        'charter_accepted_at' => now(),
        'privacy_accepted_at' => now(),
    ]);
    $this->amb->update(['status' => Ambassador::ACTIVE, 'activated_at' => now()]);
    $this->points = app(AmbassadorPoints::class);
});

/** A ledger line, written as the engine writes one. */
function seenLine(Ambassador $ambassador, int $points, string $status = 'approved', string $source = 'financial', string $period = '2026-03'): AmbassadorPoint
{
    return AmbassadorPoint::create([
        'ambassador_id' => $ambassador->getKey(),
        'donor_id' => Donor::create(['name_ar' => 'س', 'email' => uniqid('s').'@example.test'])->getKey(),
        'source' => $source,
        'period' => $period,
        'points' => $points,
        'status' => $status,
        'settles_at' => $status === 'pending' ? now()->addDays(30) : null,
        'approved_at' => $status === 'approved' ? now() : null,
        'reason' => $points < 0 ? 'refund' : 'formula',
    ]);
}

function seenGives(Ambassador $ambassador, string $name, int $amount, ?int $campaignId = null): Donation
{
    $donation = Donation::create([
        'donor_id' => Donor::create(['name_ar' => $name, 'email' => uniqid('g').'@example.test'])->getKey(),
        'amount' => $amount,
        'currency' => 'SYP',
        'transaction_ref' => uniqid('SEEN-', true),
        'status' => 'pending',
        'route' => 'platform',
        'designation' => 'general',
        'campaign_id' => $campaignId,
        'fund_id' => Fund::byKey(Fund::OPERATIONAL)->id,
    ]);

    DonationAssignment::create([
        'donation_id' => $donation->getKey(),
        'kind' => DonationAssignment::AMBASSADOR,
        'subject_type' => Ambassador::class,
        'subject_id' => $ambassador->getKey(),
    ]);

    return app(DonationService::class)->verify($donation, null);
}

function seenPage()
{
    return Livewire::actingAs(test()->person)->test(AmbassadorPage::class);
}

/*
 | §11 — sunbulas and levels.
 */

it('counts a sunbula for every hundred approved points, without spending them', function () {
    seenLine($this->amb, 99);
    expect($this->points->summary($this->amb)['sunbulas'])->toBe(0);

    seenLine($this->amb, 1);
    seenLine($this->amb, 250);
    // Pending points are no sunbula yet.
    seenLine($this->amb, 500, 'pending');

    expect($this->points->summary($this->amb))
        ->sunbulas->toBe(3)
        ->approved->toBe(350);
});

it('crosses silver at 500, gold at 1,000 and platinum at 2,000', function () {
    seenLine($this->amb, 499);
    expect($this->points->summary($this->amb))->level->toBeNull()
        ->next_level->toBe('silver')->remaining->toBe(1);

    seenLine($this->amb, 1);
    expect($this->points->summary($this->amb))->level->toBe('silver')
        ->next_level->toBe('gold')->remaining->toBe(500);

    seenLine($this->amb, 500);
    expect($this->points->summary($this->amb)['level'])->toBe('gold');

    seenLine($this->amb, 999);
    expect($this->points->summary($this->amb)['level'])->toBe('gold');

    seenLine($this->amb, 1);
    expect($this->points->summary($this->amb))->level->toBe('platinum')
        ->next_level->toBeNull()->remaining->toBeNull();
});

it('takes the level back down when a refund takes the points back', function () {
    seenLine($this->amb, 1_100);
    expect($this->points->summary($this->amb)['level'])->toBe('gold');

    seenLine($this->amb, -600);

    expect($this->points->summary($this->amb))
        ->level->toBe('silver')
        ->sunbulas->toBe(5)
        ->cancelled->toBe(600);
});

/*
 | Answer (2) — pending, approved and cancelled, apart.
 */

it('shows pending, approved and cancelled points apart', function () {
    seenLine($this->amb, 40, 'pending');
    seenLine($this->amb, 100);
    seenLine($this->amb, -30);

    $page = seenPage();

    expect($page->viewData('summary'))
        ->pending->toBe(40)
        ->approved->toBe(70)
        ->cancelled->toBe(30);

    $page->assertSee(__('sanabel.ambassador_points.pending'))
        ->assertSee(__('sanabel.ambassador_points.approved'))
        ->assertSee(__('sanabel.ambassador_points.cancelled'));
});

it('groups the log and the monthly summary by month and source, never by donor', function () {
    foreach (range(1, 3) as $i) {
        seenLine($this->amb, 40, 'pending');
    }
    seenLine($this->amb, 10, 'pending', 'reach');

    $log = seenPage()->viewData('log');

    expect($log)->toHaveCount(2)
        ->and(array_keys($log->first()))->toBe(['month', 'source', 'pending', 'approved', 'cancelled']);
});

it('files a later refund under the month it takes back, and withholds a month’s financial line below three donors', function () {
    foreach (range(1, 3) as $i) {
        seenLine($this->amb, 40);
    }

    // In April, March's money partly given back: the line is March's.
    Carbon::setTestNow('2026-04-12 10:00:00');
    seenLine($this->amb, -30);
    // And April's money came from one donor.
    seenLine($this->amb, 50, 'approved', 'financial', '2026-04');

    $page = seenPage();

    expect($page->viewData('log')->pluck('month')->all())->toBe(['2026-03'])
        ->and($page->viewData('log')->first())->toMatchArray(['source' => 'financial', 'approved' => 90, 'cancelled' => 30])
        ->and($page->viewData('monthly')->pluck('month')->all())->toBe(['2026-03'])
        ->and($page->viewData('financialWithheld'))->toBeTrue()
        // Withheld from the lines, never from the totals.
        ->and($page->viewData('summary')['approved'])->toBe(140);

    $page->assertSee(__('sanabel.ambassador_points.financial_withheld', ['count' => 3]));
});

/*
 | Interface ج — nothing about a single donor.
 */

it('withholds the totals below three donors and names nobody above it', function () {
    seenGives($this->amb, 'متبرعة أولى', 10_000);
    seenGives($this->amb, 'متبرع ثان', 7_000);

    $page = seenPage();
    expect($page->viewData('donors'))->toBeNull()
        ->and($page->viewData('giving'))->toBeNull();
    $page->assertDontSee('17,000')->assertDontSee('7,000');

    seenGives($this->amb, 'متبرع ثالث', 5_000);

    $page = seenPage();
    expect($page->viewData('donors'))->toBe(3)
        ->and($page->viewData('giving'))->toBe(22_000);

    $html = $page->html();
    foreach (['متبرعة أولى', 'متبرع ثان', 'متبرع ثالث', '7,000', '5,000', 'SEEN-'] as $private) {
        expect($html)->not->toContain($private);
    }
});

it('shows a campaign’s total only once three donors gave to it', function () {
    $campaign = Campaign::create([
        'title_ar' => 'حملة الدفء', 'body_ar' => 'مازوت', 'goal_amount' => 1_000_000, 'currency' => 'SYP',
        'wallet_encrypted' => '0922222222', 'surplus_policy_text_ar' => 'إلى الصندوق العام.',
        'status' => 'active', 'is_published' => true,
    ]);

    seenGives($this->amb, 'أ', 10_000, $campaign->getKey());
    seenGives($this->amb, 'ب', 10_000, $campaign->getKey());
    seenGives($this->amb, 'ج', 10_000);

    expect(seenPage()->viewData('campaigns'))->toHaveCount(0);

    seenGives($this->amb, 'د', 10_000, $campaign->getKey());

    expect(seenPage()->viewData('campaigns')->first())->toBe(['title' => 'حملة الدفء', 'total' => 30_000]);
});

/*
 | The four notices, once each and with no figure.
 */

it('tells the ambassador of the first confirmed donation once', function () {
    seenGives($this->amb, 'أ', 1_000);
    seenGives($this->amb, 'ب', 1_000);

    $sent = AppNotification::where('template_key', 'ambassador_first_donation')->where('channel', 'in_app');

    expect($sent->count())->toBe(1)
        ->and($sent->first()->recipient_id)->toBe($this->person->getKey());
});

it('tells of a sunbula and a level once each, with no amount in it', function () {
    foreach (range(1, 13) as $i) {
        seenGives($this->amb, 'م'.$i, 1_000);   // 40 points each: 520
    }

    Carbon::setTestNow('2026-04-20 10:00:00');
    $this->points->settleDue();
    $this->points->settleDue();
    $this->points->noticeCrossings($this->amb->fresh());

    $sunbula = AppNotification::where('template_key', 'ambassador_sunbula')->where('channel', 'in_app')->get();
    $level = AppNotification::where('template_key', 'ambassador_level')->where('channel', 'in_app')->get();

    expect($sunbula)->toHaveCount(1)
        ->and($sunbula->first()->payload_json)->toBe(['count' => 5])
        ->and($level)->toHaveCount(1)
        ->and($level->first()->payload_json)->toBe(['level' => 'الفضي']);

    // A refund that drops the level and a gift that crosses it again does not
    // say «silver» a second time.
    seenLine($this->amb->fresh(), -100);
    seenLine($this->amb->fresh(), 100);
    $this->points->noticeCrossings($this->amb->fresh());

    expect(AppNotification::where('template_key', 'ambassador_level')->where('channel', 'in_app')->count())->toBe(1);
});

it('tells the ambassadors who shared a campaign that it is funded', function () {
    $campaign = Campaign::create([
        'title_ar' => 'عملية', 'body_ar' => 'عملية قلب', 'goal_amount' => 20_000, 'currency' => 'SYP',
        'wallet_encrypted' => '0922222222', 'surplus_policy_text_ar' => 'إلى الصندوق العام.',
        'status' => 'active', 'is_published' => true,
    ]);

    seenGives($this->amb, 'أ', 10_000, $campaign->getKey());
    expect(AppNotification::where('template_key', 'ambassador_opportunity_funded')->count())->toBe(0);

    seenGives($this->amb, 'ب', 10_000, $campaign->getKey());

    $sent = AppNotification::where('template_key', 'ambassador_opportunity_funded')->where('channel', 'in_app')->get();

    expect($campaign->fresh()->status)->toBe('funded')
        ->and($sent)->toHaveCount(1)
        ->and($sent->first()->payload_json)->toBe(['ref' => $campaign->fresh()->reference_no]);
});

it('tells of a funded campaign once, even when it is funded a second time', function () {
    $campaign = Campaign::create([
        'title_ar' => 'عملية', 'body_ar' => 'عملية قلب', 'goal_amount' => 20_000, 'currency' => 'SYP',
        'wallet_encrypted' => '0922222222', 'surplus_policy_text_ar' => 'إلى الصندوق العام.',
        'status' => 'active', 'is_published' => true,
    ]);

    seenGives($this->amb, 'أ', 20_000, $campaign->getKey());
    expect($campaign->fresh()->status)->toBe('funded');

    // The goal is raised, the campaign reopens, and a second gift funds it again.
    $campaign->fresh()->forceFill(['goal_amount' => 30_000])->save();
    $campaign->fresh()->closeFundingIfMet();
    expect($campaign->fresh()->status)->toBe('active');

    seenGives($this->amb, 'ب', 10_000, $campaign->getKey());

    expect($campaign->fresh()->status)->toBe('funded')
        ->and(AppNotification::where('template_key', 'ambassador_opportunity_funded')->where('channel', 'in_app')->count())->toBe(1);
});

/*
 | §14 — the objection.
 */

it('accepts an objection inside thirty days of the month’s end, and refuses it on day thirty-one', function () {
    Carbon::setTestNow('2026-04-30 12:00:00');

    seenPage()
        ->set('objectionMonth', '2026-03')
        ->set('objectionBody', 'لم تظهر نقاط تبرع وصل عبر رابطي.')
        ->call('object')
        ->assertHasNoErrors();

    $complaint = Complaint::first();
    expect($complaint->category)->toBe('ambassador_points')
        ->and($complaint->submitted_by)->toBe($this->person->getKey())
        // T-499 — «الشكوى بحق»: about the points, «لا أحد محدد».
        ->and($complaint->against_office)->toBe('none');

    Carbon::setTestNow('2026-05-01 00:30:00');

    seenPage()
        ->set('objectionMonth', '2026-03')
        ->set('objectionBody', 'لم تظهر نقاط تبرع وصل عبر رابطي.')
        ->call('object')
        ->assertHasErrors('objectionMonth');

    expect(Complaint::count())->toBe(1);
});

it('gives an objection ten working days, whatever its priority', function () {
    expect(ComplaintEscalation::dueWorkingDays('normal', 'ambassador_points'))->toBe(10)
        ->and(ComplaintEscalation::dueWorkingDays('urgent', 'ambassador_points'))->toBe(10)
        ->and(ComplaintEscalation::dueWorkingDays('normal', 'service'))->toBe(3);
});

it('lists the ambassador’s own objections, and keeps the category off the public desk', function () {
    seenPage()
        ->set('objectionMonth', '2026-03')
        ->set('objectionBody', 'نقاط شهر آذار ناقصة كما أظن.')
        ->call('object');

    seenPage()->assertSee(Complaint::first()->reference_no);

    $this->get(route('contact'))->assertDontSee(__('sanabel.complaint_category.ambassador_points'));
});

it('records the separate consent to public recognition, and takes it back', function () {
    seenPage()->call('toggleRecognition');
    expect($this->amb->fresh()->recognition_consent_at)->not->toBeNull();

    seenPage()->call('toggleRecognition');
    expect($this->amb->fresh()->recognition_consent_at)->toBeNull();
});
