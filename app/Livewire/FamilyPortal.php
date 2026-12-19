<?php

namespace App\Livewire;

use App\Models\Beneficiary;
use App\Models\Disbursement;
use App\Models\ReferralRequest;
use App\Services\ComplaintService;
use App\Services\CoverageService;
use App\Services\DisbursementService;
use App\Services\HealthPathService;
use Illuminate\Contracts\View\View;
use Livewire\Component;

/**
 * The household's own page.
 *
 * It shows them their file and the payments made to it, and it is where they
 * answer the one question nobody else may answer for them: did the money
 * arrive. The person who moved it never confirms its receipt (decision of
 * 6 October).
 *
 * Everything here belongs to the family looking at it. There is no file
 * number in a parameter and nothing to change in an address bar: the file is
 * found from the account.
 *
 * It also shows them the wallet the association holds for them, asked for on
 * 12 October so a family can check that the account on their file is the one
 * they actually use before a payment goes to it. Their own number, on their
 * own page, behind their own login: rule 2 governs what a donor sees, and a
 * donor sees none of this.
 */
class FamilyPortal extends Component
{
    public ?string $notice = null;

    public ?string $error = null;

    /** Which payment the objection box is open for. */
    public ?int $disputing = null;

    public string $reason = '';

    public function family(): ?Beneficiary
    {
        return Beneficiary::where('user_id', auth()->id())->first();
    }

    public function confirm(int $id): void
    {
        $this->run($id, fn (Disbursement $d) => app(DisbursementService::class)
            ->confirmReceipt($d, auth()->user()), __('sanabel.disbursement.thanks_confirmed'));
    }

    public function dispute(int $id): void
    {
        $this->validate(
            ['reason' => ['required', 'string', 'min:5', 'max:1000']],
            attributes: ['reason' => __('sanabel.disbursement.dispute_receipt')],
        );

        // T-499 — the confirmation carries the reference it promises.
        $this->run($id, fn (Disbursement $d) => app(DisbursementService::class)
            ->disputeReceipt($d, auth()->user(), $this->reason),
            fn (Disbursement $d) => __('sanabel.disbursement.dispute_recorded', [
                'ref' => (string) $d->complaint?->reference_no,
            ]));

        $this->reason = '';
        $this->disputing = null;
    }

    /*
     | T-145 — «ونحتاج يكون عنده تقديم مسار الصحي اللي هو تقديم على اطباء او
     | مشافي او صيدلية», 28 October. The household's own asking, from their own
     | page: the kind of place they need, what for, and in their own words.
     */
    public string $healthType = '';

    public string $healthSpecialty = '';

    public string $healthNote = '';

    public function applyForHealthPath(): void
    {
        $this->notice = $this->error = null;

        $family = $this->family();

        if (! $family) {
            $this->error = __('sanabel.disbursement.not_your_payment');

            return;
        }

        $this->validate([
            'healthType' => ['required', 'string', 'in:'.implode(',', ReferralRequest::TYPES)],
            'healthSpecialty' => ['nullable', 'string', 'max:191'],
            'healthNote' => ['nullable', 'string', 'max:1000'],
        ], attributes: [
            'healthType' => __('sanabel.health_path.provider_type'),
            'healthSpecialty' => __('sanabel.health_path.specialty'),
            'healthNote' => __('sanabel.health_path.note'),
        ]);

        try {
            app(HealthPathService::class)->apply(
                $family,
                $this->healthType,
                $this->healthSpecialty ?: null,
                $this->healthNote ?: null,
            );
        } catch (\RuntimeException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->healthType = $this->healthSpecialty = $this->healthNote = '';
        $this->notice = __('sanabel.health_path.applied');
    }

    /** @param  string|\Closure(mixed): string  $success  the notice, or how to word it from the step's result */
    private function run(int $id, callable $step, string|\Closure $success): void
    {
        $this->notice = $this->error = null;

        // Found through the family, so an id typed into the page reaches
        // nothing that is not theirs.
        $disbursement = $this->family()?->disbursements()->whereKey($id)->first();

        if (! $disbursement) {
            $this->error = __('sanabel.disbursement.not_your_payment');

            return;
        }

        try {
            $result = $step($disbursement);
        } catch (\RuntimeException $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->notice = $success instanceof \Closure ? $success($result) : $success;
    }

    public function render(): View
    {
        $family = $this->family();

        return view('livewire.family-portal', [
            'family' => $family,
            // Decrypted here rather than in the view, and only for the account
            // the file belongs to.
            'wallet' => $family?->wallet_encrypted,
            'coverage' => $family ? app(CoverageService::class)->coveragePercent($family) : 0,
            'need' => $family ? app(CoverageService::class)->needAmount($family) : 0,
            'payments' => $family
                ? $family->disbursements()
                    ->whereIn('status', ['executed', 'received', 'disputed', 'failed', 'reconciled'])
                    ->latest('executed_at')
                    ->get()
                : collect(),
            'confirmDays' => DisbursementService::confirmDays(),
            // T-497 — «شكاواي»: what this account filed, read-only.
            'complaints' => app(ComplaintService::class)->filedBy(auth()->user()),
            // T-145 — their own askings, newest first, with the card where one
            // has been issued. The code is read here and never sent in a
            // notification.
            'healthRequests' => $family
                ? ReferralRequest::where('beneficiary_id', $family->getKey())
                    ->with('referral')
                    ->latest('id')
                    ->get()
                : collect(),
            'healthTypes' => collect(ReferralRequest::TYPES)
                ->mapWithKeys(fn (string $type) => [$type => __('sanabel.provider_type.'.$type)])
                ->all(),
            // T-67 — the page layout. Without it Livewire falls back to its own
            // default, components.layouts.app, which this project does not have,
            // and the route answers 500. The other three full-page components all
            // name it; this one did not, and Livewire::test() renders a component
            // without a layout, so the suite never saw it.
        ])->layout('layouts.app');
    }
}
