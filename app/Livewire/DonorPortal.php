<?php

namespace App\Livewire;

use App\Exceptions\DuplicateTransactionRef;
use App\Http\Resources\MaskedCaseResource;
use App\Livewire\Concerns\CarriesAmbassadorCode;
use App\Livewire\Concerns\OffersDonationExtras;
use App\Models\Donation;
use App\Models\DonationAssignment;
use App\Models\Gift;
use App\Payments\PaymentGateway;
use App\Services\ComplaintService;
use App\Services\GiftService;
use App\Services\MediaService;
use App\Services\TransferRouting;
use Illuminate\Support\Collection;
use Livewire\Component;

/**
 * T-26 — my donations, my badge, and a general donation.
 *
 * A general donation names no family: it reaches the association's wallet and
 * the association decides where it goes. The earmarked kind goes through the
 * basket instead, on its own screen.
 */
class DonorPortal extends Component
{
    use CarriesAmbassadorCode;
    use OffersDonationExtras;

    public ?int $generalAmount = null;

    public string $generalRef = '';

    public ?string $error = null;

    public ?string $notice = null;

    public function recordGeneral(): void
    {
        $this->error = $this->notice = null;

        $this->validate([
            'generalAmount' => ['required', 'integer', 'min:1', 'max:'.Donation::maxAmount()],
            'generalRef' => ['required', 'string', 'max:191'],
        ], attributes: [
            'generalAmount' => __('sanabel.public.amount'),
            'generalRef' => __('sanabel.donation.transaction_ref'),
        ]);

        $donor = auth()->user()->donorAccount();

        if (! $donor) {
            $this->error = __('sanabel.public.donor_account_required');

            return;
        }

        // T-498 — the fees and the share, beside the donation and not in it.
        $extras = $this->donationExtras((int) $this->generalAmount);

        // T-485 — a code typed on the form wins over any link.
        if (! $this->useAmbassadorCode()) {
            return;
        }

        try {
            app(PaymentGateway::class)->record([
                'donor_id' => $donor->id,
                'amount' => (int) $this->generalAmount,
                'transaction_ref' => $this->generalRef,
                'designation' => 'general',
            ] + $extras);
        } catch (DuplicateTransactionRef $e) {
            $this->error = $e->getMessage();

            return;
        }

        $this->generalAmount = null;
        $this->generalRef = '';
        $this->resetDonationExtras();
        $this->notice = __('sanabel.public.transfer_recorded');
    }

    /**
     * T-204 — the file numbers behind one transfer, confirmed or not.
     *
     * Masked either way: `MaskedCaseResource` is the only thing a donor is
     * ever served a family through (rule 2), and a file number is all of a
     * family that appears here.
     *
     * @return Collection<int,string>
     */
    private function fileNumbersOn(Donation $donation): Collection
    {
        $families = $donation->allocations
            ->map(fn ($allocation) => $allocation->beneficiary)
            ->filter();

        if ($families->isEmpty()) {
            $families = $donation->basket?->items
                ->map(fn ($item) => $item->beneficiary)
                ->filter() ?? collect();
        }

        return $families
            ->map(fn ($family) => (new MaskedCaseResource($family))->resolve()['file_number'])
            ->unique()
            ->values();
    }

    /**
     * T-485 — «للمتبرع حذف الإسناد». The donor takes the ambassador's tag off
     * a donation of their own that is still pending. Once the money is
     * confirmed the tag is frozen (T-345) and only an approved correction
     * moves it.
     */
    public function removeAttribution(int $donationId): void
    {
        $this->error = $this->notice = null;

        $donation = Donation::query()
            ->whereKey($donationId)
            ->where('donor_id', auth()->user()->donor?->getKey())
            ->first();

        if (! $donation) {
            return;
        }

        if ($donation->status !== 'pending') {
            $this->error = __('sanabel.ambassador_points.attribution_frozen');

            return;
        }

        $donation->assignments()->where('kind', DonationAssignment::AMBASSADOR)->get()->each->delete();

        $this->notice = __('sanabel.ambassador_points.attribution_removed');
    }

    public function render()
    {
        $donor = auth()->user()->donor;

        $donations = $donor
            ? $donor->donations()
                ->with([
                    'allocations.beneficiary',
                    // T-204 — the basket the transfer came from, so a gift
                    // still waiting on the treasurer can name its families.
                    'basket.items.beneficiary',
                    'transferRecord',
                    'receipt',
                    'assignments',
                ])
                ->latest('id')->take(50)->get()
            : collect();

        /*
         | T-268 — the giver's own cards, and the one thing that was written
         | for them and never drawn.
         |
         | `GiftService::shareLink()` has built the giver's prefilled
         | WhatsApp message since T-241 and nothing ever called it: the
         | giver was told in a notification that the card was ready, and
         | handed no list, no card and no way to send it on.
         |
         | It belongs here and nowhere else. The card's own public page
         | deliberately carries nothing of the recipient — «the recipient's
         | number» is named in it as a thing never shown — and the share
         | link is that number. This page is the giver's own, behind their
         | own account, so it is the one place both may appear.
         */
        $gifts = $donor
            ? Gift::query()
                ->whereHas('donation', fn ($q) => $q->where('donor_id', $donor->getKey()))
                ->where('status', 'issued')
                ->latest('issued_at')
                ->take(25)
                ->get()
            : collect();

        return view('livewire.donor-portal', [
            'donor' => $donor,
            'gifts' => $gifts->map(fn (Gift $gift) => [
                'reference_no' => $gift->reference_no,
                'recipient' => $gift->recipient_name_ar,
                'amount' => $gift->amount,
                'issued_at' => $gift->issued_at?->translatedFormat('Y-m-d'),
                'card' => app(GiftService::class)->cardUrl($gift),
                'share' => app(GiftService::class)->shareLink($gift),
            ]),
            // T-497 — «شكاواي»: what this account filed, read-only.
            'complaints' => app(ComplaintService::class)->filedBy(auth()->user()),
            // The same wallet the basket sends earmarked money to.
            'generalRoute' => app(TransferRouting::class)->wallet(),
            // T-498 — the two options and the breakdown for the amount typed.
            'extras' => $this->donationExtrasView((int) $this->generalAmount),
            'donations' => $donations->map(fn (Donation $donation) => [
                // T-203 — the platform's number, beside the bank's.
                'reference_no' => $donation->reference_no,
                'transaction_ref' => $donation->transaction_ref,
                'amount' => $donation->amount,
                'status' => $donation->status,
                'status_label' => __('sanabel.donations.'.$donation->status),
                'designation' => $donation->designation,
                // A short-lived signed link, so the file itself stays private.
                // A record still waiting on its checks (T-58) simply does not
                // appear: the donor's own page is not the place to explain it.
                // T-485 — a pending donation carrying an ambassador's tag,
                // which the donor may take off («للمتبرع حذف الإسناد»).
                'id' => $donation->getKey(),
                'attributed' => $donation->assignments->contains('kind', DonationAssignment::AMBASSADOR),
                'transfer_record' => $donation->transferRecord?->isServable()
                    ? app(MediaService::class)->temporaryUrl($donation->transferRecord, 15)
                    : null,
                'designation_label' => __('sanabel.designation.'.$donation->designation),
                /*
                 | T-181 — «نعم نحتاج إضافة غير المؤكدة ومعها تاريخ والمبلغ
                 | والحالة, ويعرض سبب الرفض والإيصال», 29 October.
                 |
                 | The waiting row was already here with its date, its amount
                 | and its status; these two were not. A donor told «مرفوضة»
                 | and nothing else has no idea whether to send the money
                 | again or to send a clearer photograph of the slip.
                 |
                 | The reason is shown only on a refusal: on any other row it
                 | is either empty or stale, and a reason beside a verified
                 | transfer reads like a complaint about money that arrived.
                 */
                'reject_reason' => $donation->status === 'rejected' ? $donation->reject_reason : null,
                // Their own slip, behind the same short-lived signed link the
                // association's own paper uses: the file itself stays private.
                'receipt' => $donation->receipt?->isServable()
                    ? app(MediaService::class)->temporaryUrl($donation->receipt, 15)
                    : null,
                /*
                 | T-262 — the receipt the platform issues, as against the
                 | slip above, which is the one the donor sent us. A reversal
                 | row has none: it is the association's correcting entry and
                 | not money anybody handed over.
                 */
                'issued_receipt' => $donation->reversal_of_id === null
                    ? route('donation.receipt', ['token' => $donation->receipt_token])
                    : null,
                'created_at' => $donation->created_at->translatedFormat('Y-m-d'),
                /*
                 | T-204 — «المفروض رقم ملف الفقير يكون ظاهر عنده, لو بدون
                 | تأكيد الطلب; إذا ما كان موجود رح يسبب لنا مشكلة»,
                 | 1 November, over a row reading «مخصص لملفات محددة» with a
                 | dash where the file numbers belong.
                 |
                 | The dash was right and useless. Allocations are written
                 | when the treasurer matches the transfer, so between the
                 | donor sending the money and the desk confirming it the
                 | row said «earmarked» and named nothing — and a donor who
                 | cannot see which family they paid for cannot check that
                 | the association matched it to the right one.
                 |
                 | The basket is where the donor chose those families, and it
                 | is theirs. So: the allocations once they exist, and the
                 | basket until they do.
                 */
                'cases' => $this->fileNumbersOn($donation),
            ]),
        ])->layout('layouts.app');
    }
}
