<?php

use App\Filament\Pages\AccountantStatements;
use App\Filament\Resources\DonationResource\Pages\CreateDonation;
use App\Filament\Resources\DonationResource\Pages\EditDonation;
use App\Models\Ambassador;
use App\Models\AuditLog;
use App\Models\Donation;
use App\Models\DonationAssignment;
use App\Models\DonationImport;
use App\Models\DonationImportRow;
use App\Models\Donor;
use App\Models\Fund;
use App\Services\AccountantStatement;
use App\Services\AmbassadorAttribution;
use App\Services\DonationService;
use Illuminate\Database\QueryException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;

/*
 | T-435 — phase two, item 22: a statement line no donation answers to.
 |
 | «يبقى معلّقاً، ويجوز للمحاسب تسجيله تبرّعاً عامّاً باسم "متبرع غير معروف"
 | بسببٍ مكتوب وموافقة شخصٍ ثانٍ.»
 */

beforeEach(function () {
    seedCore();
    $this->accountant = userWithRole('finance');
    $this->treasurer = userWithRole('treasurer');
    $this->director = userWithRole('executive_director');
    $this->statements = app(AccountantStatement::class);
});

function unmatchedDonation(string $ref, int $amount = 100000): Donation
{
    return app(DonationService::class)->record([
        'donor_id' => Donor::factory()->create()->id,
        'amount' => $amount,
        'currency' => config('sanabel.currency'),
        'transaction_ref' => $ref,
    ]);
}

function unmatchedStatement(array $lines): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'stmt').'.csv';
    $handle = fopen($path, 'w');

    fputcsv($handle, ['رقم العملية', 'المبلغ', 'العملة', 'التاريخ']);

    foreach ($lines as $line) {
        fputcsv($handle, $line);
    }

    fclose($handle);

    return new UploadedFile($path, 'statement.csv', 'text/csv', null, true);
}

/** Stages a statement by the accountant and approves it by the treasurer. */
function approvedStatement(array $lines, $test): DonationImport
{
    $import = $test->statements->stage(unmatchedStatement($lines), $test->accountant);
    $test->statements->approve($import, $test->treasurer);

    return $import->refresh();
}

function lineOf(DonationImport $import, int $rowNo): DonationImportRow
{
    return $import->rows()->where('row_no', $rowNo)->firstOrFail();
}

it('lets the accountant propose a line nobody claimed, with a reason, and writes no money', function () {
    $import = approvedStatement([['TRX-U01', '70000', config('sanabel.currency'), '2026-12-01']], $this);
    $row = lineOf($import, 1);

    expect($row->outcome)->toBe('no_match');

    $before = Donation::count();

    $this->statements->proposeUnknown($row, $this->accountant, '  حوالة بلا اسم من فرع البنك  ');

    $row->refresh();

    expect($row->outcome)->toBe('unknown_proposed')
        ->and($row->unknown_reason_ar)->toBe('حوالة بلا اسم من فرع البنك')
        ->and($row->unknown_proposed_by)->toBe($this->accountant->id)
        ->and($row->unknown_proposed_at)->not->toBeNull()
        ->and($row->donation_id)->toBeNull()
        ->and(Donation::count())->toBe($before);

    $audit = AuditLog::where('action', 'statement_line_unknown_proposed')->sole();

    expect($audit->actor_id)->toBe($this->accountant->id)
        ->and($audit->entity_type)->toBe(DonationImportRow::class)
        ->and($audit->entity_id)->toBe($row->id)
        ->and($audit->reason_ar)->toBe('حوالة بلا اسم من فرع البنك');
});

it('refuses a proposal with no reason, on a statement not approved, on a matched line, or by someone who verifies no money', function () {
    $currency = config('sanabel.currency');
    unmatchedDonation('TRX-R01', 100000);
    unmatchedDonation('TRX-R02', 100000);
    $verified = unmatchedDonation('TRX-R03', 50000);
    app(DonationService::class)->verify($verified, $this->treasurer->id);

    $approved = approvedStatement([
        ['TRX-U10', '70000', $currency, '2026-12-01'],
        ['TRX-R02', '999', $currency, '2026-12-01'],
        ['TRX-R03', '50000', $currency, '2026-12-01'],
        ['TRX-U11', '70000', 'USD', '2026-12-01'],
        ['TRX-U12', '0', $currency, '2026-12-01'],
        ['TRX-U13', '-500', $currency, '2026-12-01'],
    ], $this);

    $staged = $this->statements->stage(unmatchedStatement([['TRX-U20', '70000', $currency, '2026-12-01']]), $this->accountant);
    $discarded = $this->statements->stage(unmatchedStatement([['TRX-U21', '70000', $currency, '2026-12-01']]), $this->accountant);
    $this->statements->discard($discarded, $this->treasurer, 'ملف خاطئ');

    $refusals = [
        [lineOf($approved, 1), $this->accountant, '   ', 'reason_required'],
        [lineOf($approved, 1), $this->director, 'سبب', 'not_allowed'],
        [lineOf($staged, 1), $this->accountant, 'سبب', 'import_not_approved'],
        [lineOf($discarded->refresh(), 1), $this->accountant, 'سبب', 'import_not_approved'],
        [lineOf($approved, 2), $this->accountant, 'سبب', 'not_unmatched'],
        [lineOf($approved, 3), $this->accountant, 'سبب', 'not_unmatched'],
        [lineOf($approved, 4), $this->accountant, 'سبب', 'foreign_currency'],
        [lineOf($approved, 5), $this->accountant, 'سبب', 'not_positive'],
        [lineOf($approved, 6), $this->accountant, 'سبب', 'not_positive'],
    ];

    foreach ($refusals as [$row, $maker, $reason, $message]) {
        $outcome = $row->outcome;

        expect(fn () => $this->statements->proposeUnknown($row, $maker, $reason))
            ->toThrow(RuntimeException::class, __('sanabel.statement.unknown.'.$message));

        expect($row->refresh()->outcome)->toBe($outcome)
            ->and($row->unknown_proposed_by)->toBeNull();
    }

    // A ready line of an approved statement was verified by approve(); a
    // ready line of a staged one is still not a line nobody claimed.
    unmatchedDonation('TRX-R04', 100000);
    $stagedReady = $this->statements->stage(unmatchedStatement([['TRX-R04', '100000', $currency, '2026-12-01']]), $this->accountant);
    expect(fn () => $this->statements->proposeUnknown(lineOf($stagedReady, 1), $this->accountant, 'سبب'))
        ->toThrow(RuntimeException::class);

    expect(AuditLog::where('action', 'statement_line_unknown_proposed')->count())->toBe(0);
});

it('does not let the proposer approve their own proposal', function () {
    $import = approvedStatement([['TRX-U30', '70000', config('sanabel.currency'), '2026-12-01']], $this);
    $row = lineOf($import, 1);
    $this->statements->proposeUnknown($row, $this->accountant, 'حوالة بلا اسم');

    $before = Donation::count();

    expect(fn () => $this->statements->approveUnknown($row, $this->accountant))
        ->toThrow(RuntimeException::class, __('sanabel.statement.unknown.checker_not_independent'));

    // Nor somebody who verifies no money.
    expect(fn () => $this->statements->approveUnknown($row, $this->director))
        ->toThrow(RuntimeException::class, __('sanabel.statement.unknown.not_allowed'));

    expect(Donation::count())->toBe($before)
        ->and(Donor::where('is_unknown', true)->count())->toBe(0)
        ->and($row->refresh()->outcome)->toBe('unknown_proposed')
        ->and($row->donation_id)->toBeNull();
});

it('refuses an approval of a line nobody proposed', function () {
    $import = approvedStatement([['TRX-U31', '70000', config('sanabel.currency'), '2026-12-01']], $this);

    expect(fn () => $this->statements->approveUnknown(lineOf($import, 1), $this->treasurer))
        ->toThrow(RuntimeException::class, __('sanabel.statement.unknown.not_proposed'));

    expect(Donor::where('is_unknown', true)->count())->toBe(0);
});

it('records a verified general donation from the unknown donor when a second hand approves', function () {
    $import = approvedStatement([['TRX-U40', '70000', config('sanabel.currency'), '2026-12-01']], $this);
    $row = lineOf($import, 1);
    $this->statements->proposeUnknown($row, $this->accountant, 'حوالة بلا اسم');

    $donation = $this->statements->approveUnknown($row, $this->treasurer);

    $donation->refresh();

    expect($donation->donor->is_unknown)->toBeTrue()
        ->and($donation->donor->name_ar)->toBe('متبرع غير معروف')
        ->and($donation->designation)->toBe('general')
        ->and($donation->fund_id)->toBe(Fund::byKey(Fund::OPERATIONAL)->id)
        ->and($donation->status)->toBe('verified')
        ->and($donation->verified_by)->toBe($this->treasurer->id)
        ->and($donation->transaction_ref)->toBe('TRX-U40')
        ->and($donation->amount)->toBe(70000)
        ->and($donation->currency)->toBe(config('sanabel.currency'))
        ->and($donation->allocations()->count())->toBe(0);

    $row->refresh();

    expect($row->outcome)->toBe('recorded_unknown')
        ->and($row->donation_id)->toBe($donation->id)
        ->and($row->unknown_approved_by)->toBe($this->treasurer->id)
        ->and($row->unknown_approved_at)->not->toBeNull();

    $audit = AuditLog::where('action', 'statement_line_unknown_approved')->sole();

    expect($audit->actor_id)->toBe($this->treasurer->id)
        ->and($audit->entity_id)->toBe($row->id)
        ->and($audit->after_json['donation_id'])->toBe($donation->id);

    // Once is all: the line is no longer a proposal.
    expect(fn () => $this->statements->approveUnknown($row, $this->director))
        ->toThrow(RuntimeException::class);
});

it('gives every unclaimed line to the one same unknown donor', function () {
    $currency = config('sanabel.currency');
    $import = approvedStatement([
        ['TRX-U50', '70000', $currency, '2026-12-01'],
        ['TRX-U51', '30000', $currency, '2026-12-02'],
    ], $this);

    foreach ([1, 2] as $no) {
        $this->statements->proposeUnknown(lineOf($import, $no), $this->accountant, 'حوالة بلا اسم');
        $this->statements->approveUnknown(lineOf($import, $no), $this->treasurer);
    }

    $unknown = Donor::where('is_unknown', true)->sole();

    expect($unknown->donations()->pluck('transaction_ref')->sort()->values()->all())->toBe(['TRX-U50', 'TRX-U51']);
});

it('refuses the approval when the reference already belongs to a donation (rule 1)', function () {
    $currency = config('sanabel.currency');
    $import = approvedStatement([['TRX-U60', '70000', $currency, '2026-12-01']], $this);
    $row = lineOf($import, 1);
    $this->statements->proposeUnknown($row, $this->accountant, 'حوالة بلا اسم');

    // A donor says, after the reading, that the transfer was theirs.
    unmatchedDonation('TRX-U60', 70000);
    $before = Donation::count();

    expect(fn () => $this->statements->approveUnknown($row, $this->treasurer))
        ->toThrow(RuntimeException::class, __('sanabel.donations.duplicate_ref'));

    expect(Donation::count())->toBe($before)
        ->and(Donation::where('transaction_ref', 'TRX-U60')->count())->toBe(1)
        ->and($row->refresh()->outcome)->toBe('unknown_proposed')
        ->and($row->donation_id)->toBeNull()
        ->and(Donor::where('is_unknown', true)->count())->toBe(0);
});

it('refuses the same line read in two statements the second time it is approved', function () {
    $currency = config('sanabel.currency');
    $first = lineOf(approvedStatement([['TRX-U70', '70000', $currency, '2026-12-01']], $this), 1);
    $second = lineOf(approvedStatement([['TRX-U70', '70000', $currency, '2026-12-01']], $this), 1);

    $this->statements->proposeUnknown($first, $this->accountant, 'حوالة بلا اسم');
    $this->statements->proposeUnknown($second, $this->accountant, 'حوالة بلا اسم');

    $this->statements->approveUnknown($first, $this->treasurer);

    expect(fn () => $this->statements->approveUnknown($second, $this->treasurer))
        ->toThrow(RuntimeException::class, __('sanabel.donations.duplicate_ref'));

    expect(Donation::where('transaction_ref', 'TRX-U70')->count())->toBe(1)
        ->and($second->refresh()->outcome)->toBe('unknown_proposed');
});

it('is held by the database: no approval by the proposer, none without a donation, no reason-less proposal, one unknown donor', function () {
    $import = approvedStatement([['TRX-U80', '70000', config('sanabel.currency'), '2026-12-01']], $this);
    $row = lineOf($import, 1);
    $this->statements->proposeUnknown($row, $this->accountant, 'حوالة بلا اسم');

    $attempts = [
        // The proposer approving, with a donation named.
        fn () => DB::table('donation_import_rows')->where('id', $row->id)->update([
            'unknown_approved_by' => $this->accountant->id,
            'unknown_approved_at' => now(),
            'donation_id' => unmatchedDonation('TRX-X1')->id,
        ]),
        // Somebody else approving, with no donation. T-453 — PostgreSQL
        // only: MariaDB refuses a check on donation_id, whose key is set
        // null on delete, and there the service holds it (decisions, T-453).
        ...(DB::getDriverName() === 'pgsql' ? [fn () => DB::table('donation_import_rows')->where('id', $row->id)->update([
            'unknown_approved_by' => $this->treasurer->id,
            'unknown_approved_at' => now(),
        ])] : []),
        // A proposal with its reason emptied.
        fn () => DB::table('donation_import_rows')->where('id', $row->id)->update(['unknown_reason_ar' => '  ']),
        // A second unknown donor.
        fn () => DB::table('donors')->insert([
            ['name_ar' => 'أ', 'is_unknown' => true, 'created_at' => now(), 'updated_at' => now()],
            ['name_ar' => 'ب', 'is_unknown' => true, 'created_at' => now(), 'updated_at' => now()],
        ]),
    ];

    foreach ($attempts as $attempt) {
        expect(fn () => DB::transaction($attempt))->toThrow(QueryException::class);
    }

    expect($row->refresh()->unknown_approved_by)->toBeNull();
});

it('is proposed by one hand and approved by another from the screen', function () {
    $import = approvedStatement([['TRX-U90', '70000', config('sanabel.currency'), '2026-12-01']], $this);
    $row = lineOf($import, 1);

    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    passTwoFactor();

    $this->actingAs($this->accountant);
    Livewire\Livewire::test(AccountantStatements::class)
        ->callAction('proposeUnknown', data: ['reason' => 'حوالة بلا اسم من الفرع'], arguments: ['row' => $row->id])
        ->assertHasNoActionErrors();

    expect($row->refresh()->outcome)->toBe('unknown_proposed');

    // The proposer sees the reason and waits; the approval is not theirs.
    $html = Livewire\Livewire::test(AccountantStatements::class)->html();

    expect($html)->toContain('حوالة بلا اسم من الفرع')
        ->toContain(__('sanabel.statement.unknown.awaiting_other'))
        ->toContain(__('sanabel.statement.outcomes.unknown_proposed'));

    $this->actingAs($this->treasurer);
    Livewire\Livewire::test(AccountantStatements::class)
        ->assertSee(__('sanabel.statement.unknown.approve'))
        ->callAction('approveUnknown', arguments: ['row' => $row->id]);

    $row->refresh();

    expect($row->outcome)->toBe('recorded_unknown')
        ->and($row->donation->status)->toBe('verified')
        ->and($row->donation->donor->is_unknown)->toBeTrue();
})->group('AUTH-01');

/*
 | T-449 — the review of T-435.
 */

it('credits nobody’s ambassador with a statement line, whatever the approver’s browser remembers', function () {
    $ambassador = Ambassador::create([
        'user_id' => userWithRole('donor')->getKey(),
        'charter_version' => 'v1',
        'charter_accepted_at' => now(),
        'privacy_accepted_at' => now(),
    ]);
    $ambassador->update(['status' => Ambassador::ACTIVE, 'activated_at' => now()]);

    // A treasurer who also gives, and once followed an ambassador's link.
    Donor::create(['name_ar' => 'أمين يتبرع', 'user_id' => $this->treasurer->id]);
    $this->actingAs($this->treasurer->refresh());
    app(AmbassadorAttribution::class)->remember($ambassador->code);

    $import = approvedStatement([['TRX-U100', '70000', config('sanabel.currency'), '2026-12-01']], $this);
    $row = lineOf($import, 1);
    $this->statements->proposeUnknown($row, $this->accountant, 'حوالة بلا اسم');

    $donation = $this->statements->approveUnknown($row, $this->treasurer);

    expect(DonationAssignment::where('donation_id', $donation->id)->count())->toBe(0);
});

it('keeps a line awaiting its second hand on the screen however many statements came after', function () {
    $import = approvedStatement([['TRX-U110', '70000', config('sanabel.currency'), '2026-12-01']], $this);
    $this->statements->proposeUnknown(lineOf($import, 1), $this->accountant, 'حوالة بلا اسم');

    foreach (range(1, 21) as $n) {
        approvedStatement([['TRX-LATER-'.$n, '1000', config('sanabel.currency'), '2026-12-02']], $this);
    }

    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    passTwoFactor();
    $this->actingAs($this->treasurer);

    $page = Livewire\Livewire::test(AccountantStatements::class);

    expect($page->html())->toContain('TRX-U110')
        ->toContain(__('sanabel.statement.unknown.approve'));

    // And the rest are a page away, not gone.
    expect($page->html())->not->toContain('>TRX-LATER-1<');

    $page->call('nextPage');

    expect($page->html())->toContain('>TRX-LATER-1<');
});

it('refuses to record a line whose reference is a donation’s but for spaces and letter case', function () {
    $currency = config('sanabel.currency');
    unmatchedDonation('TRX-CASE', 70000);

    $import = approvedStatement([['trx-case ', '70000', $currency, '2026-12-01']], $this);
    $row = lineOf($import, 1);

    if (DB::getDriverName() === 'pgsql') {
        expect($row->outcome)->toBe('no_match');

        expect(fn () => $this->statements->proposeUnknown($row, $this->accountant, 'حوالة بلا اسم'))
            ->toThrow(RuntimeException::class, __('sanabel.statement.unknown.nearly_matched'));
    } else {
        // T-453 — MariaDB's collation ignores letter case and trailing
        // spaces, so there the line is the donation's own: matched, never
        // offered to the unknown donor (decisions, T-453).
        expect($row->outcome)->not->toBe('no_match');
    }

    // Proposed before the donor's own claim arrived: refused at the second hand.
    $later = lineOf(approvedStatement([['TRX-late', '50000', $currency, '2026-12-01']], $this), 1);
    $this->statements->proposeUnknown($later, $this->accountant, 'حوالة بلا اسم');
    unmatchedDonation(' trx-LATE', 50000);
    $before = Donation::count();

    expect(fn () => $this->statements->approveUnknown($later, $this->treasurer))
        ->toThrow(RuntimeException::class, __('sanabel.statement.unknown.nearly_matched'));

    expect(Donation::count())->toBe($before)
        ->and($later->refresh()->outcome)->toBe('unknown_proposed');
});

it('does not offer the unknown donor on the donation form', function () {
    $unknown = Donor::unknown();
    $known = Donor::factory()->create(['name_ar' => 'متبرع معروف']);

    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    passTwoFactor();
    $chair = userWithRole('board_director');
    $this->actingAs($chair);

    expect($chair->can('create', Donation::class))->toBeTrue();

    $page = Livewire\Livewire::test(CreateDonation::class);
    $options = $page->instance()->form->getFlatFields(withHidden: true)['donor_id']->getOptions();

    expect($options)->toHaveKey($known->id)
        ->not->toHaveKey($unknown->id);

    // Nor taken from a request that names it anyway.
    $page->fillForm(['donor_id' => $unknown->id])
        ->call('create')
        ->assertHasFormErrors(['donor_id']);
});

it('does not let the edit screen give a donation to the unknown donor, and keeps one that already has it', function () {
    // T-451 — the create screen refused it; the edit screen now does too.
    $unknown = Donor::unknown();

    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    passTwoFactor();
    $this->actingAs($this->treasurer);

    $known = unmatchedDonation('TRX-E1');

    Livewire\Livewire::test(EditDonation::class, ['record' => $known->getKey()])
        ->fillForm(['donor_id' => $unknown->id])
        ->call('save')
        ->assertHasFormErrors(['donor_id']);

    expect($known->refresh()->donor_id)->not->toBe($unknown->id);

    $already = app(DonationService::class)->record([
        'donor_id' => $unknown->id,
        'amount' => 50000,
        'currency' => config('sanabel.currency'),
        'transaction_ref' => 'TRX-E2',
    ]);

    Livewire\Livewire::test(EditDonation::class, ['record' => $already->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($already->refresh()->donor_id)->toBe($unknown->id);
});
