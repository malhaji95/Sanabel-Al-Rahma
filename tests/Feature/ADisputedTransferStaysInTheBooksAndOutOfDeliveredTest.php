<?php

use App\Filament\Pages\FundLedgerPage;
use App\Filament\Pages\ImpactReport;
use App\Filament\Pages\OperationalReports;
use App\Filament\Resources\DisbursementResource\Pages\ListDisbursements;
use App\Livewire\FamilyPortal;
use App\Models\AuditLog;
use App\Models\Disbursement;
use App\Models\Donor;
use App\Models\Fund;
use App\Models\Setting;
use App\Models\User;
use App\Services\DisbursementService;
use App\Services\DonationService;
use App\Services\FundLedger;
use App\Services\GeneralMoneyService;
use App\Services\PlatformStats;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/*
 | T-474 — «تظهر الدفعات التي تم تحويلها فعلياً ضمن التقارير المالية، مع
 | تمييزها بأنها محل اعتراض، ولا تحتسب ضمن المساعدات المؤكد وصولها حتى
 | معالجة الاعتراض وتأكيد الاستلام», 15 December.
 |
 | A transfer the family says did not arrive left the fund all the same: the
 | books keep it, marked. What the association tells the public or a partner
 | reached a family does not count it.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();
    $this->service = app(DisbursementService::class);
    $this->finance = userWithRole('finance');
    $this->operational = Fund::byKey(Fund::OPERATIONAL);

    $this->family = publishedCase($this->region);
    $this->account = userWithRole('beneficiary');
    $this->family->forceFill(['user_id' => $this->account->id])->save();

    /*
     | Money for this family in the operational fund, and a payment drawn on
     | it through the four hands, the way the desk does it.
     */
    $this->paid = function (int $amount, string $ref): Disbursement {
        $donation = app(DonationService::class)->record([
            'donor_id' => Donor::factory()->create()->id,
            'amount' => $amount,
            'currency' => config('sanabel.currency'),
            'transaction_ref' => 'DON-'.$ref,
            'fund_id' => $this->operational->id,
        ]);
        app(DonationService::class)->verify($donation, $this->finance->id);

        app(GeneralMoneyService::class)->allocate($donation->refresh(), $this->family, $amount, Carbon::today()->startOfMonth(), $this->finance);

        $line = $this->service->confirm($this->family, $amount, userWithRole('case_officer'));
        $order = $this->service->submit($this->service->gather([$line], userWithRole('treasurer')));
        $this->service->approve($order, userWithRole('executive_director'));

        return $this->service->execute($line->refresh(), userWithRole('treasurer'), $ref, proof: transferProof());
    };

    $this->actingAs(userWithRole('admin'));
});

function opsMoney(): array
{
    $page = new OperationalReports;
    $page->month = now()->startOfMonth()->toDateString();

    return $page->getReport()['money'];
}

it('keeps a disputed transfer in the money out of the operational reports, and says how much is disputed', function () {
    ($this->paid)(4_000, 'TRF-474-A');
    $disputed = ($this->paid)(6_000, 'TRF-474-B');

    $this->service->disputeReceipt($disputed, $this->account, 'لم يصلني المبلغ');

    $money = opsMoney();

    expect($money['disbursed'])->toBe(10_000)
        ->and($money['disbursed_disputed'])->toBe(6_000);

    // And on the page, under its own words.
    expect(Livewire\Livewire::test(OperationalReports::class)->html())
        ->toContain(__('sanabel.reports.keys.money.disbursed_disputed'));
});

it('leaves a disputed transfer out of every figure of help that reached a family', function () {
    ($this->paid)(4_000, 'TRF-474-C');
    $disputed = ($this->paid)(6_000, 'TRF-474-D');

    $this->service->disputeReceipt($disputed, $this->account, 'لم يصلني المبلغ');

    // The books: out of the fund.
    expect(opsMoney()['disbursed'])->toBe(10_000);

    // The public strip: only what was not disputed.
    $stats = app(PlatformStats::class)->all();
    expect($stats['disbursed'])->toBe(4_000);

    // The impact report: the same.
    Setting::put('impact_report_min_cell', 1);
    $impact = new ImpactReport;
    $impact->filters = ['from' => now()->startOfMonth()->toDateString(), 'to' => now()->toDateString()];
    $report = $impact->getReport();

    expect($report['support_amount']['value'])->toBe(4_000);
});

it('keeps a disputed transfer in the fund ledger, marked, and the balance where the money left it', function () {
    $disputed = ($this->paid)(6_000, 'TRF-474-E');

    $this->service->disputeReceipt($disputed, $this->account, 'لم يصلني المبلغ');

    $out = collect(app(FundLedger::class)->for($this->operational))->firstWhere('kind', 'disbursement');

    expect($out)->not->toBeNull()
        ->and($out['ref'])->toBe('TRF-474-E')
        ->and($out['amount'])->toBe(-6_000)
        ->and($out['disputed'])->toBeTrue();

    // Six thousand came in and six thousand left: the dispute brings nothing back.
    expect(app(FundLedger::class)->balance($this->operational))->toBe(0);

    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    passTwoFactor();
    $this->actingAs($this->finance);

    expect(Livewire\Livewire::test(FundLedgerPage::class)->html())
        ->toContain('TRF-474-E')
        ->toContain(__('sanabel.ledger.disputed'));
});

it('keeps a payment in the fund ledger once the family confirms it, unmarked', function () {
    $received = ($this->paid)(6_000, 'TRF-474-F');

    $this->service->confirmReceipt($received, $this->account);

    $out = collect(app(FundLedger::class)->for($this->operational))->firstWhere('kind', 'disbursement');

    expect($out)->not->toBeNull()
        ->and($out['disputed'])->toBeFalse()
        ->and(app(FundLedger::class)->balance($this->operational))->toBe(0);
});

it('names a disputed line «محل اعتراض» wherever its status is shown', function () {
    expect(__('sanabel.disbursement.statuses.disputed'))->toContain('محل اعتراض');
});

it('says «عاد للمالية» only once the desk has handed the line back', function () {
    $disputed = ($this->paid)(6_000, 'TRF-474-G');
    $this->service->disputeReceipt($disputed, $this->account, 'لم يصلني المبلغ');

    // On the family's own page, before anybody has handed it on.
    $html = Livewire\Livewire::actingAs($this->account)->test(FamilyPortal::class)->html();
    expect($html)->toContain(__('sanabel.disbursement.statuses.disputed'))
        ->not->toContain('عاد للمالية');

    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    passTwoFactor();

    $list = fn () => Livewire\Livewire::actingAs($this->finance)
        ->test(ListDisbursements::class)->html();

    expect($list())->toContain(__('sanabel.disbursement.statuses.disputed'))
        ->not->toContain('عاد للمالية');

    $this->service->returnToTreasurer($disputed->refresh(), userWithRole('case_officer'));

    expect($list())->toContain(__('sanabel.disbursement.disputed_returned'));
});

it('lets the family settle its own objection from its page, and the payment counts as delivered again', function () {
    $disputed = ($this->paid)(6_000, 'TRF-474-H');
    $this->service->disputeReceipt($disputed, $this->account, 'لم يصلني المبلغ');

    expect(app(PlatformStats::class)->all()['disbursed'])->toBe(0);

    Livewire\Livewire::actingAs($this->account)
        ->test(FamilyPortal::class)
        ->assertSee(__('sanabel.disbursement.disputed_can_confirm'))
        ->call('confirm', $disputed->id)
        ->assertSet('notice', __('sanabel.disbursement.thanks_confirmed'));

    // The strip keeps its figures a few minutes; ask it afresh.
    Cache::flush();

    expect($disputed->refresh()->status)->toBe('received')
        ->and(app(PlatformStats::class)->all()['disbursed'])->toBe(6_000);
});

it('lets finance record the settlement with a note, never the hand that moved the money', function () {
    $disputed = ($this->paid)(6_000, 'TRF-474-I');
    $this->service->disputeReceipt($disputed, $this->account, 'لم يصلني المبلغ');
    $disputed->refresh();

    // The hand that moved the money does not certify that it landed.
    $executor = User::find($disputed->executed_by);
    expect(fn () => $this->service->settleDispute($disputed, $executor, 'وصل بعد يومين'))
        ->toThrow(RuntimeException::class, __('sanabel.disbursement.no_same_hand'));

    // A note is required.
    expect(fn () => $this->service->settleDispute($disputed, $this->finance, '   '))
        ->toThrow(RuntimeException::class, __('sanabel.disbursement.settle_note_required'));

    expect($disputed->refresh()->status)->toBe('disputed');

    // From the payment list, by finance.
    Filament\Facades\Filament::setCurrentPanel(Filament\Facades\Filament::getPanel('admin'));
    passTwoFactor();

    Livewire\Livewire::actingAs($this->finance)
        ->test(ListDisbursements::class)
        ->callTableAction('settleDispute', $disputed, data: ['outcome' => 'received', 'note' => ''])
        ->assertHasTableActionErrors(['note' => 'required'])
        ->callTableAction('settleDispute', $disputed, data: ['outcome' => 'received', 'note' => 'تأكدنا من البنك أنه وصل'])
        ->assertHasNoTableActionErrors();

    $disputed->refresh();
    expect($disputed->status)->toBe('received')
        ->and($disputed->dispute_settled_by)->toBe($this->finance->id)
        ->and($disputed->dispute_settlement_ar)->toBe('تأكدنا من البنك أنه وصل')
        ->and(app(PlatformStats::class)->all()['disbursed'])->toBe(6_000);

    // Audited, as every write on a payment is.
    $row = AuditLog::where('entity_type', Disbursement::class)
        ->where('entity_id', $disputed->id)->where('action', 'updated')
        ->latest('id')->first();
    expect($row->actor_id)->toBe($this->finance->id)
        ->and($row->after_json['status'])->toBe('received');
});
