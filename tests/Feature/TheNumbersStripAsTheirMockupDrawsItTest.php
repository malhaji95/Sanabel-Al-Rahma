<?php

use App\Livewire\PlatformCounters;
use App\Models\Campaign;
use App\Models\Disbursement;
use App\Models\Setting;
use App\Services\PlatformStats;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 | T-441 — «مثل الصورة ولكن نحتاج أعتماد أضافية ولكن بدون تفعيلهم يكون متاح من
 | لوحة التحكم نفعلهم إذا شفناهم لازمين: فزعات مكتمله، الأسر المنشور. ضروري
 | كتابة ملاحظة المصروفات», 13 December.
 */

const NUMBERS_STRIP_MIGRATION = 'database/migrations/2026_12_14_040000_the_numbers_strip_as_their_mockup_draws_it.php';

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    Cache::forget('platform.stats.v2');
});

/** One payment to one family, in whatever state the test needs it. */
function paymentTo(int $beneficiaryId, int $amount, string $status): Disbursement
{
    return Disbursement::create([
        'beneficiary_id' => $beneficiaryId,
        'amount' => $amount,
        'currency' => 'SYP',
        'period' => now()->startOfMonth(),
        'status' => $status,
        // T-475 — a payment is placed by the day it went out, as
        // DisbursementService::execute writes it.
        'executed_at' => now(),
    ]);
}

/** The keys of the figures drawn, in the order they are drawn. */
function figuresDrawn(): array
{
    preg_match_all('/data-figure="([a-z_]+)"/', Livewire\Livewire::test(PlatformCounters::class)->html(), $m);

    return $m[1];
}

it('draws the six of the mockup, in its order and under its words', function () {
    expect(figuresDrawn())->toBe([
        'stat_donated', 'stat_disbursed', 'stat_beneficiaries',
        'stat_donations', 'stat_campaigns', 'stat_covered',
    ]);

    $html = Livewire\Livewire::test(PlatformCounters::class)->html();

    $positions = array_map(fn (string $label) => mb_strpos($html, '>'.$label.'<'), [
        'إجمالي التبرعات الواردة',
        'إجمالي المساعدات المصروفة',
        'الأسر المستفيدة',
        'عمليات التبرع',
        'فزعة',
        'الأسر المكتملة',
    ]);

    expect($positions)->not->toContain(false);

    $sorted = $positions;
    sort($sorted);

    expect($positions)->toBe($sorted)
        // Two to a row, as the mockup draws it.
        ->and($html)->toContain('grid grid-cols-2"');
});

it('keeps the two extras and the bands off until the association turns them on', function () {
    $html = Livewire\Livewire::test(PlatformCounters::class)->html();

    expect($html)->not->toContain('فزعات مكتملة')
        ->and($html)->not->toContain('الأسر المنشورة')
        ->and($html)->not->toContain(__('sanabel.masked.priority.critical'));

    Setting::put('stat_campaigns_completed', true);
    Setting::put('stat_families', true);

    expect(figuresDrawn())->toBe([
        'stat_donated', 'stat_disbursed', 'stat_beneficiaries',
        'stat_donations', 'stat_campaigns', 'stat_covered',
        'stat_campaigns_completed', 'stat_families',
    ]);

    $html = Livewire\Livewire::test(PlatformCounters::class)->html();

    expect($html)->toContain('>فزعات مكتملة<')
        ->and($html)->toContain('>الأسر المنشورة<');
});

it('counts as disbursed only what actually went out', function () {
    $family = publishedCase($this->region);

    paymentTo($family->id, 10_000, 'executed');
    paymentTo($family->id, 20_000, 'received');
    paymentTo($family->id, 40_000, 'reconciled');

    foreach (['confirmed', 'in_order', 'approved', 'rejected', 'failed', 'disputed'] as $status) {
        paymentTo($family->id, 1_000_000, $status);
    }

    expect(app(PlatformStats::class)->all()['disbursed'])->toBe(70_000);
});

it('counts a family once however many payments reached it', function () {
    $twice = publishedCase($this->region);
    $once = publishedCase($this->region);
    $waiting = publishedCase($this->region);

    paymentTo($twice->id, 10_000, 'executed');
    paymentTo($twice->id, 10_000, 'received');
    paymentTo($once->id, 10_000, 'reconciled');
    paymentTo($waiting->id, 10_000, 'approved');

    expect(app(PlatformStats::class)->all()['beneficiaries'])->toBe(2);
});

it('counts published campaigns, and as completed only those executed and closed', function () {
    // T-475 — «فزعات مكتملة» is the impact report's: a published campaign
    // moved to `completed`, dated by the audit row that moved it.
    $published = function (string $status) {
        $campaign = Campaign::factory()->create([
            'is_published' => true,
            'status' => 'active',
            'surplus_policy_text_ar' => 'يُصرف الفائض على أقرب حالة.',
        ]);

        if ($status !== 'active') {
            $campaign->update(['status' => $status]);
        }

        return $campaign;
    };

    foreach (['active', 'funded', 'awaiting_execution', 'completed', 'cancelled'] as $status) {
        $published($status);
    }

    Campaign::factory()->create(['is_published' => false, 'status' => 'active'])->update(['status' => 'completed']);

    $stats = app(PlatformStats::class)->all();

    expect($stats['campaigns'])->toBe(5)
        ->and($stats['campaigns_completed'])->toBe(1);
});

it('writes the note on the gap whenever the disbursed figure is shown, and only then', function () {
    $note = 'يشمل الفرق بين التبرعات الواردة والمساعدات المصروفة مبالغ مخصّصة للكفالات والمشاريع والحملات الجارية، تُصرف وفق تخصيصها ومواعيد استحقاقها.';

    expect(Livewire\Livewire::test(PlatformCounters::class)->html())->toContain($note);

    Setting::put('stat_disbursed', false);

    expect(Livewire\Livewire::test(PlatformCounters::class)->html())->not->toContain($note);
});

it('brings a database that holds the old switches to the new layout, once', function () {
    // As a database seeded before today holds them.
    DB::table('settings')->whereIn('key', [
        'stat_disbursed', 'stat_beneficiaries', 'stat_campaigns', 'stat_campaigns_completed',
    ])->delete();
    Setting::put('stat_families', true);
    Setting::put('stat_bands', true);
    // Off before, so the migration is seen turning it on.
    Setting::put('stat_donated', false);
    Setting::put('platform_wallet_account', 'unchanged');

    (require base_path(NUMBERS_STRIP_MIGRATION))->up();
    Setting::forgetLoaded();

    foreach ([
        'stat_donated' => true, 'stat_disbursed' => true, 'stat_beneficiaries' => true,
        'stat_donations' => true, 'stat_campaigns' => true, 'stat_covered' => true,
        'stat_campaigns_completed' => false, 'stat_families' => false, 'stat_bands' => false,
    ] as $key => $on) {
        expect(Setting::value($key))->toBe($on, $key);
    }

    expect(Setting::value('platform_wallet_account'))->toBe('unchanged');
});

it('keeps its figures under a key of their own shape, so an old cached answer is never read back', function () {
    // As the cache holds it the moment before a deploy: the old shape.
    Cache::put('platform.stats', ['families' => 1, 'donated' => 1], 60);

    $stats = app(PlatformStats::class)->all();

    expect($stats)->toHaveKeys(['disbursed', 'beneficiaries', 'campaigns', 'campaigns_completed']);

    expect(Livewire\Livewire::test(PlatformCounters::class)->html())->toContain('data-figure="stat_disbursed"');
});

it('leaves a database with no switches yet to its seeder', function () {
    DB::table('settings')->delete();

    (require base_path(NUMBERS_STRIP_MIGRATION))->up();

    expect(DB::table('settings')->count())->toBe(0);
});
