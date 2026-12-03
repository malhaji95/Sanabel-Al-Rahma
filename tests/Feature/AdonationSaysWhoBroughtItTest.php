<?php

use App\Models\Beneficiary;
use App\Models\Donation;
use App\Models\DonationAssignment;
use App\Models\Donor;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-345 — «التبرع ممكن يحمل اكتر من وسم، بس المبلغ بينحسب مرة وحدة بس، وكل
 | وسم باخد اثرو غير المالي لحالو», 3 December.
 |
 | Both new paths asked for the same missing feature: the ambassador document's
 | clause 08 wants a donation to say who brought it, the Baraem document's
 | clause 05 wants it to name a child's file. One table serves both, and the
 | association asked for exactly that — «نؤكد ضرورة بناء المكونات المشتركة
 | مرة واحدة … مع دعم تعدد أنواع الإسناد دون ازدواج المعالجة المالية».
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
});

it('cannot hold a figure, which is how the money is counted once', function () {
    /*
     | The guarantee is structural and not a rule somebody remembers. There is
     | no amount on this table, so no amount can be double counted through it.
     | The money lives in `donation_allocations`, where it always did.
     */
    $columns = Schema::getColumnListing('donation_assignments');

    foreach (['amount', 'currency', 'value', 'share'] as $forbidden) {
        expect($columns)->not->toContain($forbidden);
    }

    expect(Schema::getColumnListing('donation_allocations'))->toContain('amount');
});

it('carries two labels at once and moves no money', function () {
    $case = publishedCase($this->region);
    $donation = Donation::factory()->create(['amount' => 100000, 'status' => 'pending']);

    $before = [
        'donation' => $donation->amount,
        'allocations' => DB::table('donation_allocations')->count(),
        'allocated' => (int) DB::table('donation_allocations')->sum('amount'),
    ];

    $ambassador = Donor::factory()->create(['name_ar' => 'سفير الوفاء']);

    DonationAssignment::create([
        'donation_id' => $donation->id,
        'kind' => DonationAssignment::AMBASSADOR,
        'subject_type' => Donor::class,
        'subject_id' => $ambassador->id,
    ]);

    DonationAssignment::create([
        'donation_id' => $donation->id,
        'kind' => DonationAssignment::CHILD,
        'subject_type' => Beneficiary::class,
        'subject_id' => $case->id,
    ]);

    $donation->refresh();

    expect($donation->assignments)->toHaveCount(2)
        ->and($donation->amount)->toBe($before['donation'])
        ->and(DB::table('donation_allocations')->count())->toBe($before['allocations'])
        ->and((int) DB::table('donation_allocations')->sum('amount'))->toBe($before['allocated']);
});

it('refuses a second label of the same kind', function () {
    $donation = Donation::factory()->create(['status' => 'pending']);
    $one = Donor::factory()->create();
    $two = Donor::factory()->create();

    DonationAssignment::create([
        'donation_id' => $donation->id, 'kind' => DonationAssignment::AMBASSADOR,
        'subject_type' => Donor::class, 'subject_id' => $one->id,
    ]);

    // Two ambassadors on one donation is the first step towards paying the
    // same money's reward twice.
    expect(fn () => DonationAssignment::create([
        'donation_id' => $donation->id, 'kind' => DonationAssignment::AMBASSADOR,
        'subject_type' => Donor::class, 'subject_id' => $two->id,
    ]))->toThrow(QueryException::class);
});

it('freezes the label once the money is verified', function () {
    $donation = Donation::factory()->create(['status' => 'pending']);
    $ambassador = Donor::factory()->create();

    $assignment = DonationAssignment::create([
        'donation_id' => $donation->id, 'kind' => DonationAssignment::AMBASSADOR,
        'subject_type' => Donor::class, 'subject_id' => $ambassador->id,
    ]);

    $donation->update(['status' => 'verified', 'verified_at' => now()]);
    $assignment->refresh()->load('donation');

    /*
     | Rule 5 — verified money is immutable, and what it earned somebody is
     | part of it. Moving the label afterwards moves an award already given.
     */
    $other = Donor::factory()->create();

    expect(fn () => $assignment->update(['subject_id' => $other->id]))
        ->toThrow(RuntimeException::class)
        ->and(fn () => $assignment->delete())
        ->toThrow(RuntimeException::class);
});

it('lets a label be corrected and taken off before the money is verified', function () {
    $donation = Donation::factory()->create(['status' => 'pending']);
    $first = Donor::factory()->create();
    $second = Donor::factory()->create();

    $assignment = DonationAssignment::create([
        'donation_id' => $donation->id, 'kind' => DonationAssignment::AMBASSADOR,
        'subject_type' => Donor::class, 'subject_id' => $first->id,
    ]);

    $assignment->update(['subject_id' => $second->id]);
    expect($assignment->fresh()->subject_id)->toBe($second->id);

    $assignment->delete();
    expect(DonationAssignment::where('donation_id', $donation->id)->count())->toBe(0);
});

it('writes every label to the audit log', function () {
    $donation = Donation::factory()->create(['status' => 'pending']);
    $ambassador = Donor::factory()->create();

    DonationAssignment::create([
        'donation_id' => $donation->id, 'kind' => DonationAssignment::AMBASSADOR,
        'subject_type' => Donor::class, 'subject_id' => $ambassador->id,
    ]);

    // Rule 4 — a label decides who is rewarded, so who attached it is kept.
    expect(DB::table('audit_log')->where('entity_type', DonationAssignment::class)->count())
        ->toBeGreaterThan(0);
});
