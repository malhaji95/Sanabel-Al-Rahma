<?php

namespace App\Livewire;

use App\Exceptions\DuplicateTransactionRef;
use App\Http\Resources\MaskedCaseResource;
use App\Livewire\Concerns\CarriesAmbassadorCode;
use App\Livewire\Concerns\OffersDonationExtras;
use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Donor;
use App\Payments\PaymentGateway;
/*
 | T-135 — this used to import App\Payments\DuplicateTransactionRef, a class
 | that does not exist. PHP does not complain about catching a class it has
 | never heard of, it simply never matches — so a donor who typed a transfer
 | reference somebody had already used was answered with a server error
 | instead of «رقم الحوالة مستخدم من قبل», on the one page that is open to
 | anybody. Hard rule 1 says a duplicate is refused with a message asking for
 | review; the refusal worked and the message was unreachable.
 */
use App\Payments\ShamCash\ShamCashPayment;
use App\Services\CoverageService;
use App\Services\IdentityFormat;
use App\Services\MediaService;
use App\Services\TransferRouting;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;
use Throwable;

/**
 * T-103 — giving without picking a family.
 * T-108 — and without signing in either.
 *
 * Asked for on 15 October («ما يحتاج يحط رقم ملف») and again on 17 October
 * («تبرع سريع … ما يحتاج يدخل ايميل وكلمة مرور، مباشرة ندخل على صفحة
 * التبرع»). Until now the only way to give was to pick a file, put it in a
 * basket, reserve it, sign in and then record the transfer — five things
 * between a donor and the one thing they came to do.
 *
 * Nothing new happens to the money. The domain has had two kinds of donation
 * since the beginning and admits no third: money earmarked for the files in
 * a basket, and general money the association spends at its discretion. This
 * is the second kind, and it reaches the same wallet as every other
 * donation, because a donor never pays a household directly.
 *
 * What an account was never doing:
 *
 *   The transfer happens at the donor's own bank and the system only records
 *   what they say they sent. The reference is what identifies it, and the
 *   finance desk matches that reference against the statement before a
 *   single figure moves (rule 5). So a signed-out record is a line in a
 *   queue awaiting verification, exactly like a signed-in one.
 *
 * What an account is still for: coming back to read your own history. A
 * guest therefore still gets a donor record — the association has somebody
 * to thank, and the same name giving twice is the same row — it simply has
 * no login attached to it.
 */
class GeneralDonation extends Component
{
    use CarriesAmbassadorCode;
    use OffersDonationExtras;
    use WithFileUploads;

    /*
     | T-367 — the campaign a visitor opened and pressed «تبرع الآن» on.
     |
     | Carried through the form so the money reaches the thing the button
     | named. Without it a visitor's transfer landed in the general fund and
     | the campaign's bar stayed at zero, which is what happened on
     | 5 December and what this page is now answerable for.
     */
    public ?int $campaignId = null;

    /*
     | T-370 — and the file a visitor opened and pressed «تبرع الآن» on.
     |
     | «تأكد انه التبرع حسب الملفات او العائلات بنفس الشكل بحيث يمكن تتبعه ولا
     | يذهب لتبرع عام», 5 December. The family's own page sent a donor to an
     | empty basket and the list sent a visitor here with nothing in the
     | address, so money given for one household arrived belonging to none.
     */
    public ?int $beneficiaryId = null;

    public ?int $amount = null;

    public string $transactionRef = '';

    /** Asked of a guest only; a signed-in donor already has both on file. */
    public string $name = '';

    public string $phone = '';

    public ?string $notice = null;

    /** T-262 — where this donor reads the receipt for what they just gave. */
    public ?string $receiptUrl = null;

    /** T-123 — an image or a PDF of the transfer, optional. */
    public $receipt = null;

    public ?string $error = null;

    /** Shown once, under the confirmation, in the association's own words. */
    public bool $thanks = false;

    /**
     * T-386 — الدفعُ الآنَ بدلَ الحوالةِ ورقمِها.
     *
     * الفاتورةُ تُفتَحُ في هذه اللحظةِ بالذات لا قبلَها: عمرُها عشرُ دقائقَ من
     * لحظةِ فتحِها، فمتبرعٌ فتحَ الصفحةَ وتردّدَ ثلثَ ساعةٍ ثمَّ ضغطَ لا يجدُ
     * فاتورةً ماتتْ وهو ينظرُ إليها.
     *
     * ولا رقمَ حوالةٍ يُطلَبُ هنا ولا صورةَ إيصال: المصرفُ نفسُه هو من سيقولُ
     * إنّ المالَ وصل، وطلبُ دليلٍ من المتبرعِ على ما سيُثبتُه المصرفُ عبثٌ
     * يُسقِطُ متبرعين.
     */
    public function payWithShamCash()
    {
        $this->error = $this->notice = null;
        $this->thanks = false;

        if (! ShamCashPayment::openTo(auth()->user())) {
            $this->error = __('sanabel.donation.shamcash_closed');

            return null;
        }

        // T-396 — «موقَّع» معناه الآنَ أنّ الحسابَ يُعطي باسمِه، لا أنّ له صفّاً سلفاً.
        $signedIn = (bool) auth()->user()?->givesAsThemselves();

        $this->validate(array_filter([
            'amount' => ['required', 'integer', 'min:1', 'max:'.Donation::maxAmount()],
            'name' => $signedIn ? null : ['required', 'string', 'min:3', 'max:191'],
            'phone' => $signedIn ? null : ['nullable', 'string', IdentityFormat::phoneRule()],
        ]), attributes: [
            'amount' => __('sanabel.donation.amount'),
            'name' => __('sanabel.donation.donor'),
            'phone' => __('sanabel.donor.phone'),
        ]);

        // T-498 — والفاتورةُ على الإجماليّ: التبرعُ وما أضافه المتبرعُ إليه.
        $extras = $this->donationExtras((int) $this->amount);

        // نفسُ الحدِّ ونفسُ المفتاح: البابُ واحدٌ وإن تعدّدَ الزرّ.
        if (RateLimiter::tooManyAttempts($key = 'donate:'.request()->ip(), 10)) {
            $this->error = __('sanabel.donation.too_many');

            return null;
        }

        RateLimiter::hit($key, 3600);

        $donor = $signedIn ? auth()->user()->donorAccount() : $this->guestDonor();

        try {
            $bill = app(ShamCashPayment::class)->start(
                [
                    'donor_id' => $donor->id,
                    'amount' => $this->amount,
                    'route' => 'platform',
                    'campaign_id' => $this->carriedCampaign($this->campaignId)?->getKey(),
                    'beneficiary_id' => $this->carriedCase($this->beneficiaryId)?->getKey(),
                ] + $extras,
                route('shamcash.callback'),
                route('pay.shamcash.return'),
                __('sanabel.donation.shamcash_note'),
            );
        } catch (Throwable $e) {
            report($e);
            $this->error = __('sanabel.donation.shamcash_unavailable');

            return null;
        }

        if (blank($bill->payment_url)) {
            // فاتورةٌ بلا رابطٍ: إمّا رُفِضتْ وإمّا ماتَ الردُّ في الطريق.
            // التسويةُ تتولّى أمرَها، والمتبرعُ لا يُترَكُ أمامَ صفحةٍ صامتة.
            $this->error = __('sanabel.donation.shamcash_unavailable');

            return null;
        }

        return redirect()->away($bill->payment_url);
    }

    public function record(): void
    {
        $this->error = $this->notice = null;
        $this->thanks = false;

        // T-396 — «موقَّع» معناه الآنَ أنّ الحسابَ يُعطي باسمِه، لا أنّ له صفّاً سلفاً.
        $signedIn = (bool) auth()->user()?->givesAsThemselves();

        $this->validate(array_filter([
            'amount' => ['required', 'integer', 'min:1', 'max:'.Donation::maxAmount()],
            'transactionRef' => ['required', 'string', 'max:191'],
            'name' => $signedIn ? null : ['required', 'string', 'min:3', 'max:191'],
            // T-121 asked for a length here too; T-339 replaced it with a
            // rule that carries a country, because without one a Syrian 079…
            // and a Jordanian 079… were one donor with both their gifts.
            'phone' => $signedIn ? null : ['nullable', 'string', IdentityFormat::phoneRule()],
            // T-123 — the slip for the transfer, image or PDF.
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,heic,pdf', 'max:8192'],
        ]), attributes: [
            'amount' => __('sanabel.donation.amount'),
            'transactionRef' => __('sanabel.donation.transaction_ref'),
            'name' => __('sanabel.donation.donor'),
            'phone' => __('sanabel.donor.phone'),
            'receipt' => __('sanabel.donation.receipt_upload'),
        ]);

        // T-498 — the fees and the share, worked out here from what was ticked.
        $extras = $this->donationExtras((int) $this->amount);

        /*
         | The page is open to anybody, so the one thing worth limiting is how
         | fast the queue can be filled. Not a security control — the
         | verification is — but a verifier reading a hundred invented
         | references is a verifier not reading the real ones.
         */
        if (RateLimiter::tooManyAttempts($key = 'donate:'.request()->ip(), 10)) {
            $this->error = __('sanabel.donation.too_many');

            return;
        }

        RateLimiter::hit($key, 3600);

        // T-485 — a code typed on the form wins over any link.
        if (! $this->useAmbassadorCode()) {
            return;
        }

        $donor = $signedIn ? auth()->user()->donorAccount() : $this->guestDonor();

        try {
            // No basket, so the service marks it general on its own. Passing
            // the designation here as well would be a second place for the
            // same decision to be made differently.
            $donation = app(PaymentGateway::class)->record([
                'donor_id' => $donor->id,
                'amount' => $this->amount,
                'transaction_ref' => $this->transactionRef,
                'route' => 'platform',
                // T-367 — and the campaign the button named, so verification
                // allocates it there instead of leaving it general.
                'campaign_id' => $this->carriedCampaign($this->campaignId)?->getKey(),
                // T-370 — or the file it named.
                'beneficiary_id' => $this->carriedCase($this->beneficiaryId)?->getKey(),
            ] + $extras);
        } catch (DuplicateTransactionRef $e) {
            $this->error = $e->getMessage();

            return;
        }

        /*
         | T-123 — the slip, against the donation it belongs to. There may be
         | no account behind it: a guest's gift is still their own transfer,
         | and the row records what was uploaded without naming a person who
         | was never asked to sign in.
         */
        if ($this->receipt instanceof TemporaryUploadedFile) {
            try {
                $media = app(MediaService::class)
                    ->store($this->receipt, $donation, 'receipt', auth()->user());

                $donation->forceFill(['receipt_media_id' => $media->getKey()])->save();
            } catch (\RuntimeException $e) {
                // The money has already moved; the picture is not worth
                // losing the record of it over.
                $this->error = $e->getMessage();
            }
        }

        $this->amount = null;
        $this->transactionRef = '';
        $this->receipt = null;
        $this->resetDonationExtras();
        $this->notice = __('sanabel.public.transfer_recorded');
        // T-262 — the receipt, at the moment of giving and not a day later.
        $this->receiptUrl = route('donation.receipt', ['token' => $donation->receipt_token]);
        $this->thanks = true;
    }

    /**
     * The donor record behind a signed-out gift.
     *
     * Matched on the telephone number where one is given, so a donor who
     * gives every month is one row rather than twelve. Without a number
     * there is nothing to match on and a new row is the honest answer: two
     * people are called أبو محمد.
     */
    private function guestDonor(): Donor
    {
        $phone = (string) IdentityFormat::guestMsisdn($this->phone);

        if ($phone === '') {
            return Donor::create(['name_ar' => trim($this->name)]);
        }

        $hash = Donor::hashPhone($phone);

        return Donor::firstOrCreate(
            ['phone_hash' => $hash],
            ['name_ar' => trim($this->name), 'phone_encrypted' => $phone],
        );
    }

    /**
     * What the address names, if it is something a visitor may give to.
     *
     * A campaign that has closed, filled or was never published — and a family
     * whose months are all answered — is simply not carried: the page still
     * takes the donation, as general money, and says nothing about a
     * destination the money would not reach.
     */
    public function mount(): void
    {
        // T-461 — the box opens on Syria's code; a donor may still change it.
        $this->phone = IdentityFormat::defaultDialPrefix();

        $campaign = $this->carriedCampaign((int) request()->query('campaign'));

        $this->campaignId = $campaign?->getKey();

        $case = $this->carriedCase(null, (string) request()->query('case'));

        $this->beneficiaryId = $case?->getKey();

        /*
         | T-405 — «ماعم يظهر, مبلغ التبرع مثلا اللي يحتاج, يتبرع بمبلغ اقل
         | وينتقل لحاله ثانيه», 12 December, filmed.
         |
         | The card said «المتبقي: ١٢٠٠٠٠». The button beside it brought a
         | visitor here, and here the page named the file and its month and
         | then asked for a figure it had just stopped showing — an empty box
         | and nothing to measure it against. A donor who had read the
         | remainder one screen earlier was being asked to remember it.
         |
         | A signed-in donor never had this: `AddToBasket` has offered the
         | remainder in the box since T-78. So the hole was the guest's
         | alone, which is the one reader who cannot look it up again.
         |
         | The box is filled, not fixed. «يتبرع بمبلغ اقل» is the same
         | sentence, and lowering the number is all it takes; «وينتقل لحاله
         | ثانيه» is the browse link that already follows the thanks.
         */
        if ($case) {
            $this->amount = $this->offerFor($case);
        }

        /*
         | T-411 — and the فزعة by the same reading. Its card says «المتبقي»
         | and its page said the name and then asked for a figure, which is
         | the hole T-405 closed for a family. The campaign comes second
         | because the page's own heading reads the campaign first, so a
         | donor who somehow carried both is answered about the one they are
         | being told about.
         */
        if ($campaign) {
            $this->amount = $this->offerForCampaign($campaign);
        }
    }

    /**
     * What the box offers for a carried فزعة: the goal less what has been
     * collected, which is the figure its own card calls «المتبقي».
     *
     * Reservations are deliberately not subtracted: the card does not
     * subtract them either, and a box that disagreed with the card a donor
     * read one screen earlier is the defect this is closing. Overshoot is
     * what the mandatory surplus policy is for.
     *
     * Null for a door that stands open with no goal (T-263) — there is no
     * remainder to offer — and null once nothing is left.
     */
    private function offerForCampaign(Campaign $campaign): ?int
    {
        if ($campaign->isOpenEnded()) {
            return null;
        }

        $outstanding = (int) $campaign->goal_amount - $campaign->collectedAmount();

        return $outstanding > 0 ? $outstanding : null;
    }

    /**
     * What the box offers for a carried file: the stage being funded now, and
     * the whole remaining month where no stage is set.
     *
     * The same two lines `AddToBasket` has read since T-78, so the guest's
     * box and the donor's box cannot disagree about one family. Null where
     * there is nothing left to ask for, which leaves the box empty rather
     * than offering a zero.
     */
    private function offerFor(Beneficiary $case): ?int
    {
        $coverage = app(CoverageService::class);
        $month = $coverage->fundableMonth($case);

        if (! $month) {
            return null;
        }

        $stage = $coverage->targetRemaining($case, month: $month);
        $offer = $stage > 0 ? $stage : $coverage->remainingNeed($case, month: $month);

        return $offer > 0 ? $offer : null;
    }

    /**
     * The campaign a visitor may give to, or null.
     *
     * Used both on the way in, from the address, and again on the way out,
     * from the property — because a property travels to the browser and back,
     * so what returns is the donor's to edit. One rule, read twice.
     */
    private function carriedCampaign(?int $id): ?Campaign
    {
        if (! $id || $id <= 0) {
            return null;
        }

        $campaign = Campaign::query()
            ->where('is_published', true)
            ->where('status', 'active')
            ->find($id);

        return $campaign && $campaign->acceptsPledges() ? $campaign : null;
    }

    /**
     * The file a visitor may give to, by id or by file number, or null.
     *
     * Published only, and only while it has an open month that is still short:
     * a page that promised a bar would move has to be able to move it.
     *
     * T-429 — public and static so the door in front of this page asks the
     * same question: a family's region opens a piloted door only when this
     * page would actually carry that family.
     */
    public static function carriedCase(?int $id, string $fileNumber = ''): ?Beneficiary
    {
        $fileNumber = trim($fileNumber);

        if (! $id && $fileNumber === '') {
            return null;
        }

        $case = Beneficiary::published()
            ->when($id, fn ($q) => $q->whereKey($id))
            ->when($fileNumber !== '', fn ($q) => $q->where('file_number', $fileNumber))
            ->first();

        if (! $case) {
            return null;
        }

        $coverage = app(CoverageService::class);
        $month = $coverage->fundableMonth($case);

        return $month && $coverage->remainingNeed($case, month: $month) > 0 ? $case : null;
    }

    public function render()
    {
        $case = $this->carriedCase($this->beneficiaryId);
        $campaign = $this->campaignId ? Campaign::find($this->campaignId) : null;

        return view('livewire.general-donation', [
            'campaign' => $campaign,
            /*
             | Rule 2 — a family on a donor's screen is a masked family, from
             | the one resource that is allowed to put it there, even for the
             | single line that says where this money is going.
             */
            'case' => $case
                ? (new MaskedCaseResource($case, month: app(CoverageService::class)->fundableMonth($case)))->resolve()
                : null,
            /*
             | T-405 — the figure the box was filled with, said in words above
             | it. Read from the same method that filled it rather than worked
             | out again in the view, so the sentence and the box cannot drift
             | apart by a stage.
             */
            'offer' => $case ? $this->offerFor($case) : null,
            /*
             | T-411 — the فزعة's remainder, read from the method that filled
             | the box rather than worked out again in the view.
             */
            'campaignOffer' => $campaign ? $this->offerForCampaign($campaign) : null,
            'transferWallet' => app(TransferRouting::class)->wallet(),
            'signedIn' => (bool) auth()->user()?->givesAsThemselves(),
            // T-386 — زرُّ الدفعِ الفوريّ, لمن فُتِحَ له وحدَه.
            'shamCashOpen' => ShamCashPayment::openTo(auth()->user()),
            // T-498 — the two options and the breakdown for the amount typed.
            'extras' => $this->donationExtrasView((int) $this->amount),
        ])->layout('layouts.app');
    }
}
