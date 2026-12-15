<?php

use App\Models\Donor;
use App\Models\Sponsorship;
use App\Models\User;
use App\Services\FamilyTimeline;
use Illuminate\Support\Facades\DB;

/*
 | T-465 — «موافقون على توصيتكم بحجب المبالغ المالية عن مسؤول التحقق
 | الميداني ومشرف المنطقة، وإظهار الأحداث دون المبالغ», 15 December.
 |
 | The field reads every event on a family's timeline and no amount on it.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();

    $this->case = publishedCase($this->region);
    $treasurer = userWithRole('treasurer');

    DB::table('disbursements')->insert([
        'beneficiary_id' => $this->case->id,
        'amount' => 456789,
        'currency' => 'SYP',
        'period' => '2026-10-01',
        'status' => 'executed',
        'executed_at' => now()->subDays(10),
        'executed_by' => $treasurer->id,
        'created_by' => $treasurer->id,
        'created_at' => now()->subDays(10),
        'updated_at' => now()->subDays(10),
    ]);

    Sponsorship::create([
        'donor_id' => Donor::factory()->create()->id,
        'beneficiary_id' => $this->case->id,
        'amount' => 123456,
        'currency' => 'SYP',
        'start_date' => now()->subDays(5)->toDateString(),
        'end_date' => now()->addMonths(6)->toDateString(),
        'status' => 'active',
    ]);

    $this->need = number_format((int) $this->case->assessments()->value('monthly_need'));
});

/** The timeline as the family screen draws it, for whoever is signed in. */
function timelineAs(User $reader, $case): string
{
    test()->actingAs($reader);

    return view('filament.forms.family-timeline', ['getRecord' => fn () => $case])->render();
}

/** What makes an event an event: when, what, which, by whom. */
function eventsAs(User $reader, $case): array
{
    return array_map(
        fn ($e) => [$e['at']->toIso8601String(), $e['kind'], $e['title'], $e['actor']],
        app(FamilyTimeline::class)->for($case, $reader),
    );
}

it('lists every event for the field verifier and the area supervisor, with no amount in it', function (string $role, string $level) {
    $officer = userWithRole('case_officer', ['region_id' => $this->region->id]);
    $reader = userWithRole($role, ['region_id' => placeIn($this->region, $level)->id]);

    // The same events, in the same order, as the case officer reads.
    expect(eventsAs($reader, $this->case))->toBe(eventsAs($officer, $this->case));

    $html = timelineAs($reader, $this->case);

    expect($html)->toContain('نُفِّذ التحويل')
        ->and($html)->toContain('بدأت كفالة')
        ->and($html)->toContain('دراسة جديدة')
        ->and($html)->toContain('2026-10')
        ->and($html)->not->toContain('456,789')
        ->and($html)->not->toContain('123,456')
        ->and($html)->not->toContain($this->need);
})->with([
    'field verifier' => ['delegate', 'village'],
    'area supervisor' => ['area_supervisor', 'area'],
    'deputy area supervisor' => ['deputy_area_supervisor', 'area'],
]);

it('still shows the case officer every amount', function () {
    $html = timelineAs(userWithRole('case_officer', ['region_id' => $this->region->id]), $this->case);

    expect($html)->toContain('456,789')
        ->and($html)->toContain('123,456')
        ->and($html)->toContain($this->need);
});
