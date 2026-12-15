<?php

/*
 | T-481 — the inventory of the forty notifications found notices that no
 | test saw written by the event they announce. Each is driven here through
 | the real step, and the row is asked for: its recipient, and a payload
 | that carries a reference and nothing about the family (rule 10).
 |
 | complaint_received, delivery_confirmed and sponsorship_lapsed are driven
 | through their events in AfamilyWithoutAnAccountHearsBySmsTest.
 */

use App\Models\AppNotification;
use App\Models\Beneficiary;
use App\Models\Donor;
use App\Models\User;
use App\Services\CaseService;
use App\Services\CoverageService;
use App\Services\DonationService;
use App\Services\GraduationService;

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
});

/** The one in-app row of a notice, which every notice writes. */
function t481Told(string $key): AppNotification
{
    return AppNotification::query()->where('template_key', $key)->where('channel', 'in_app')->sole();
}

function t481Donation(string $ref): array
{
    $user = userWithRole('donor');
    $donor = Donor::factory()->create(['user_id' => $user->id]);

    $donation = app(DonationService::class)->record([
        'donor_id' => $donor->id,
        'amount' => 25_000,
        'transaction_ref' => $ref,
    ]);

    return [$donation, $user];
}

/** A file the delegate opened, through the field and the supervisor, waiting on the director. */
function t481AwaitingApproval(User $delegate): Beneficiary
{
    $supervisor = userWithRole('area_supervisor', ['region_id' => test()->region->id]);
    $case = familyOf(test()->region, attributes: ['created_by' => $delegate->id, 'status' => 'pending_visit']);
    $service = app(CaseService::class);

    declaresNoTie($delegate, $case);
    $case = $service->verifyInField($case, $delegate);
    declaresNoTie($supervisor, $case);

    return $service->endorse($case, $supervisor);
}

it('tells the donor when the transfer is verified', function () {
    [$donation, $user] = t481Donation('T481-VER');

    app(DonationService::class)->verify($donation, userWithRole('finance')->id);

    $row = t481Told('donation_verified');
    expect($row->recipient_id)->toBe($user->id)
        ->and($row->payload_json)->toBe(['ref' => 'T481-VER']);
});

it('tells the donor when the transfer is rejected, with the reason', function () {
    [$donation, $user] = t481Donation('T481-REJ');

    app(DonationService::class)->reject($donation, userWithRole('finance')->id, 'رقم العملية غير مطابق');

    $row = t481Told('donation_rejected');
    expect($row->recipient_id)->toBe($user->id)
        ->and($row->payload_json)->toBe(['ref' => 'T481-REJ', 'reason' => 'رقم العملية غير مطابق']);
});

it('tells the delegate who opened the file that it was approved', function () {
    $delegate = userWithRole('delegate', ['region_id' => $this->region->id]);
    $director = userWithRole('executive_director');
    $case = t481AwaitingApproval($delegate);

    declaresNoTie($director, $case);
    app(CaseService::class)->approve($case, $director);

    $row = t481Told('case_approved');
    expect($row->recipient_id)->toBe($delegate->id)
        ->and($row->payload_json)->toBe(['file_number' => $case->file_number]);
});

it('tells the delegate who opened the file that it was rejected', function () {
    $delegate = userWithRole('delegate', ['region_id' => $this->region->id]);
    $director = userWithRole('executive_director');
    $case = t481AwaitingApproval($delegate);

    declaresNoTie($director, $case);
    app(CaseService::class)->reject($case, $director, 'الدخل يكفي الأسرة');

    $row = t481Told('case_rejected');
    expect($row->recipient_id)->toBe($delegate->id)
        ->and($row->payload_json)->toBe(['file_number' => $case->file_number]);
});

it('tells whoever opened the file that its coverage moved when a gift to it is verified', function () {
    $opener = userWithRole('delegate', ['region_id' => $this->region->id]);
    $case = publishedCase($this->region, attributes: ['created_by' => $opener->id]);

    fundFor($case, app(CoverageService::class)->needAmount($case));

    $row = t481Told('coverage_updated');
    expect($row->recipient_id)->toBe($opener->id)
        ->and($row->payload_json)->toBe(['file_number' => $case->file_number]);
});

it('tells whoever opened the file that it is due for reassessment', function () {
    $opener = userWithRole('delegate', ['region_id' => $this->region->id]);
    $case = publishedCase($this->region, attributes: ['created_by' => $opener->id]);
    $case->forceFill(['next_assessment_due_at' => now()->subDay()])->save();

    app(CaseService::class)->flagOverdueReassessments();

    $row = t481Told('reassessment_due');
    expect($row->recipient_id)->toBe($opener->id)
        ->and($row->payload_json)->toBe(['file_number' => $case->file_number]);
});

it('tells the delegate who studied a graduation what the director decided, either way', function (string $decision) {
    $case = publishedCase($this->region);
    $delegate = userWithRole('delegate', ['region_id' => $this->region->id]);
    $supervisor = userWithRole('area_supervisor', ['region_id' => $this->region->id]);
    $director = userWithRole('executive_director');
    $graduation = app(GraduationService::class);

    $request = $graduation->study(
        $case, $delegate, app(CoverageService::class)->needAmount($case) + 50_000,
        now()->subMonths(4), 'الابن الأكبر صار موظفاً بعقد دائم.',
    );
    $graduation->recommend($request, $supervisor, 'support', 'موافق');

    $decision === 'approve'
        ? $graduation->approve($request->refresh(), $director)
        : $graduation->refuse($request->refresh(), $director, 'دراسة بعد ستة أشهر.');

    $row = t481Told('graduation_decided');
    expect($row->recipient_id)->toBe($delegate->id)
        ->and($row->payload_json)->toBe(['file_number' => $case->file_number]);
})->with(['approve', 'refuse']);

it('tells whoever asked to reopen a file that the request was refused', function () {
    $case = publishedCase($this->region);
    app(CaseService::class)->confirmDelivery($case, userWithRole('admin'), 'in_kind', proofMediaId: 42);
    $case = app(CaseService::class)->close($case->refresh());
    $officer = userWithRole('data_officer');

    $request = app(CaseService::class)->requestReopen($case, $officer, CaseService::reopenReasons()[0]);
    app(CaseService::class)->refuseReopen($request, userWithRole('executive_director'), 'الأسرة ما زالت مستغنية');

    $row = t481Told('case_reopen_refused');
    expect($row->recipient_id)->toBe($officer->id)
        ->and($row->payload_json)->toBe(['file_number' => $case->file_number]);
});
