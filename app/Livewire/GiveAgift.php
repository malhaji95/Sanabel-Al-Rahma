<?php

namespace App\Livewire;

use App\Exceptions\DuplicateTransactionRef;
use App\Livewire\Concerns\CarriesAmbassadorCode;
use App\Livewire\Concerns\OffersDonationExtras;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Donor;
use App\Models\GiftCard;
use App\Payments\PaymentGateway;
use App\Services\CallingCodes;
use App\Services\GiftService;
use App\Services\IdentityFormat;
use App\Services\MediaService;
use App\Services\MtnSms;
use App\Services\TransferRouting;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * T-242 — the page a donor fills in to give a gift.
 *
 * The other half of T-241, and the half the association actually watched:
 * their ten steps on one screen, in their order. General or for a project,
 * a design out of theirs, the two names, the number with its country key,
 * a ready amount or one typed, the amount shown or hidden, another card if
 * they want one, now or at an hour — and then the transfer, which is the
 * same transfer every other donation on this platform is.
 *
 * It is `GeneralDonation` with cards on it, deliberately: the money path
 * has one shape and a second one would eventually disagree with it. A
 * guest may give, because T-108 settled that a gift given without signing
 * in still belongs to somebody.
 *
 * The cards are not issued here. The finance desk verifies the transfer
 * first (T-241, requirement 9) and the donor is told the moment it is.
 */
class GiveAgift extends Component
{
    use CarriesAmbassadorCode;
    use OffersDonationExtras;
    use WithFileUploads;

    /** One row per card. «إمكانية إضافة أكثر من بطاقة إهداء ضمن العملية نفسها». */
    public array $cards = [];

    public string $transactionRef = '';

    /** Asked of a guest only; a signed-in donor has both on file already. */
    public string $name = '';

    public string $phone = '';

    public $receipt = null;

    public ?string $notice = null;

    /** T-262 — where this donor reads the receipt for what they just gave. */
    public ?string $receiptUrl = null;

    public ?string $error = null;

    public bool $thanks = false;

    public function mount(): void
    {
        $this->cards = [$this->blankCard()];

        // T-461 — the box opens on Syria's code; a donor may still change it.
        $this->phone = IdentityFormat::defaultDialPrefix();
    }

    private function blankCard(): array
    {
        return [
            'kind' => 'general',
            'campaign_id' => null,
            'gift_card_id' => GiftCard::published()->value('id'),
            // T-264 — the design's own colour until the giver switches.
            'card_variant' => 'a',
            'giver_name_ar' => '',
            'recipient_name_ar' => '',
            'recipient_country_code' => config('sanabel.gift_default_country_code'),
            'recipient_phone' => '',
            'amount' => null,
            'show_amount' => true,
            // T-469 — off unless the giver ticks it.
            'sms_to_recipient' => false,
            'schedule' => false,
            'send_at' => null,
        ];
    }

    /*
     | T-264 — changing the design forgets the colour chosen for the old one.
     |
     | Without this, a giver who picks the second colour of one phrase and
     | then changes their mind about the phrase is left on «b» of a design
     | that may have no second colour at all. The service refuses it anyway,
     | but the picture on their screen would be the wrong one meanwhile.
     */
    public function updated(string $property): void
    {
        if (preg_match('/^cards\.(\d+)\.gift_card_id$/', $property, $m)) {
            $this->cards[(int) $m[1]]['card_variant'] = 'a';
        }

        /*
         | T-381 — «عند التبديل بين النوعين، يتم تحديث البطاقات تلقائياً
         | وإلغاء الاختيار السابق», 8 December.
         |
         | A card chosen under one kind may not be offered under the other,
         | and leaving its id behind means a giver who switched is still
         | holding a design they can no longer see. The project goes with it:
         | `rows()` already refuses to carry one on a general gift, but a
         | screen should not keep showing a choice it will drop.
         */
        if (preg_match('/^cards\.(\d+)\.kind$/', $property, $m)) {
            $i = (int) $m[1];

            $this->cards[$i]['gift_card_id'] = null;
            $this->cards[$i]['card_variant'] = 'a';

            if (($this->cards[$i]['kind'] ?? 'general') !== 'project') {
                $this->cards[$i]['campaign_id'] = null;
            }
        }
    }

    public function addCard(): void
    {
        $this->cards[] = $this->blankCard();
    }

    public function removeCard(int $index): void
    {
        // Never down to nothing: a gift with no card is not a gift.
        if (count($this->cards) <= 1) {
            return;
        }

        unset($this->cards[$index]);
        $this->cards = array_values($this->cards);
    }

    /** Whether any card on the page is waiting for an hour. */
    public function hasAschedule(): bool
    {
        return collect($this->cards)->contains(fn ($card) => (bool) ($card['schedule'] ?? false));
    }

    /** What the donor is being asked to transfer: the cards added up. */
    public function getTotalProperty(): int
    {
        return (int) collect($this->cards)->sum(fn ($card) => max(0, (int) ($card['amount'] ?? 0)));
    }

    public function record(): void
    {
        $this->error = $this->notice = null;
        $this->receiptUrl = null;
        $this->thanks = false;

        // T-396 — يُعطي باسمِه, فلا يُسألُ عن اسمِه.
        $signedIn = (bool) auth()->user()?->givesAsThemselves();

        $this->validate(array_filter([
            'cards' => ['required', 'array', 'min:1'],
            'cards.*.gift_card_id' => ['required', 'integer'],
            'cards.*.card_variant' => ['nullable', 'in:a,b'],
            'cards.*.giver_name_ar' => ['required', 'string', 'min:2', 'max:191'],
            'cards.*.recipient_name_ar' => ['required', 'string', 'min:2', 'max:191'],
            'cards.*.recipient_country_code' => ['required', 'string', 'max:8'],
            'cards.*.recipient_phone' => ['required', 'string', 'min:6', 'max:20'],
            'cards.*.amount' => ['required', 'integer', 'min:1', 'max:'.Donation::maxAmount()],
            'cards.*.campaign_id' => ['nullable', 'integer'],
            'cards.*.send_at' => ['nullable', 'date'],
            'transactionRef' => ['required', 'string', 'max:191'],
            'name' => $signedIn ? null : ['required', 'string', 'min:3', 'max:191'],
            // T-339 — the donor's own number, carrying its country.
            'phone' => $signedIn ? null : ['nullable', 'string', IdentityFormat::phoneRule()],
            'receipt' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,heic,pdf', 'max:8192'],
        ]), attributes: [
            'cards.*.gift_card_id' => __('sanabel.gift.card'),
            'cards.*.giver_name_ar' => __('sanabel.gift.giver'),
            'cards.*.recipient_name_ar' => __('sanabel.gift.recipient'),
            'cards.*.recipient_country_code' => __('sanabel.gift.country_code'),
            'cards.*.recipient_phone' => __('sanabel.gift.phone'),
            'cards.*.amount' => __('sanabel.gift.amount'),
            'cards.*.send_at' => __('sanabel.gift.send_at'),
            'transactionRef' => __('sanabel.donation.transaction_ref'),
            'name' => __('sanabel.donation.donor'),
            'phone' => __('sanabel.donor.phone'),
            'receipt' => __('sanabel.donation.receipt_upload'),
        ]);

        /*
         | T-244 — «إذا المتبرع هو اللي بيرسل البطاقة من هاتفه، شو بيصير لما
         | يوصل موعد الإهداء؟ هل بيوصل له تذكير؟», 4 November.
         |
         | Yes: the card is issued at its hour and the donor is told the
         | moment it is. But the telling goes to an account — in-app and
         | email are the only channels this system has — and a guest has
         | none, so a guest who scheduled a card would be promised a
         | reminder that had nowhere to arrive.
         |
         | So scheduling asks for an account and giving does not. A gift
         | sent now needs no reminder: the donor is standing on the page.
         */
        if (! $signedIn && $this->hasAschedule()) {
            $this->error = __('sanabel.gift.schedule_needs_account');

            return;
        }

        /*
         | T-469 — the card by SMS to the recipient reaches a Syrian mobile
         | and nothing else (MTN's gateway, T-438). A giver who ticked it for
         | another number is told so here, before the transfer is recorded,
         | rather than finding out that nothing was sent.
         */
        foreach ($this->cards as $i => $card) {
            if ($this->smsToRecipient($card)
                && ! GiftService::recipientTakesSms($card['recipient_country_code'] ?? '', $card['recipient_phone'] ?? '')) {
                $this->addError("cards.$i.sms_to_recipient", __('sanabel.gift.sms_syrian_only'));

                return;
            }
        }

        // T-498 — the cards together are one donation, held to the same
        // ceiling as each card, so the total and its extras stay an integer.
        if ($this->total > Donation::maxAmount()) {
            $this->error = __('sanabel.extras.amount_too_large', ['max' => number_format(Donation::maxAmount())]);

            return;
        }

        // T-498 — the fees and the share, beside the cards' total and not in it.
        $extras = $this->donationExtras($this->total);

        // The same limit the general page carries, for the same reason: a
        // verifier reading invented references is not reading the real ones.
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
            $donation = app(PaymentGateway::class)->record([
                'donor_id' => $donor->id,
                'amount' => $this->total,
                'transaction_ref' => $this->transactionRef,
                'route' => 'platform',
            ] + $extras);
        } catch (DuplicateTransactionRef $e) {
            $this->error = $e->getMessage();

            return;
        }

        try {
            app(GiftService::class)->attach($donation, $this->rows());
        } catch (\RuntimeException $e) {
            // The cards are the point of the page, so a transfer that could
            // not carry them is not left sitting in the verifier's queue
            // pretending to be an ordinary donation.
            $donation->delete();
            $this->error = $e->getMessage();

            return;
        }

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

        $this->cards = [$this->blankCard()];
        $this->transactionRef = '';
        $this->receipt = null;
        $this->resetDonationExtras();
        // T-469 — a signed-out giver is told only what will reach them: the
        // link by SMS to a Syrian mobile while the gateway and (T-480) the
        // `gift_card_ready` template are on, else nothing.
        $this->notice = __(match (true) {
            auth()->check() => 'sanabel.gift.recorded',
            GiftService::guestGiverSms() && MtnSms::number((string) IdentityFormat::guestMsisdn($this->phone)) !== null => 'sanabel.gift.recorded_guest_sms',
            default => 'sanabel.gift.recorded_guest',
        });
        // T-262 — a gift is a donation too, and its giver gets the same receipt.
        $this->receiptUrl = route('donation.receipt', ['token' => $donation->receipt_token]);
        $this->thanks = true;
    }

    /** The rows as the service wants them, with the choices resolved. */
    private function rows(): array
    {
        return collect($this->cards)->map(fn (array $card) => [
            'gift_card_id' => $card['gift_card_id'],
            'card_variant' => $card['card_variant'] ?? 'a',
            // «إهداء عام أو إهداء مخصص لمشروع» — the project is read only
            // where they chose a project, so a campaign left behind by a
            // change of mind is not earmarked by accident.
            'campaign_id' => ($card['kind'] ?? 'general') === 'project' ? $card['campaign_id'] : null,
            'giver_name_ar' => $card['giver_name_ar'],
            'recipient_name_ar' => $card['recipient_name_ar'],
            'recipient_country_code' => $card['recipient_country_code'],
            'recipient_phone' => $card['recipient_phone'],
            'show_amount' => (bool) ($card['show_amount'] ?? true),
            'sms_to_recipient' => $this->smsToRecipient($card),
            'amount' => (int) $card['amount'],
            'send_at' => ($card['schedule'] ?? false) ? ($card['send_at'] ?: null) : null,
        ])->all();
    }

    /**
     * T-469 — ticked, and offered: with the gateway off the choice is not on
     * the page, nor (T-480) with the card's SMS template switched off.
     */
    private function smsToRecipient(array $card): bool
    {
        return (bool) ($card['sms_to_recipient'] ?? false) && GiftService::recipientSms();
    }

    /** The donor record behind a signed-out gift (T-108). */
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

    /*
     | T-334 — «لازم يكون في خيار معاينة بعد كتابة معلومات البطاقة».
     |
     | Which card is being looked at, or null. Held on the server rather than
     | drawn in the browser because the names are bound with a deferred
     | `wire:model`: a preview assembled in javascript would show whatever was
     | typed last time, and a preview that lags is worse than none. Any
     | Livewire action carries the current state with it, so by the time this
     | runs the names are the ones on the screen.
     */
    public ?int $previewCard = null;

    public function previewFilled(int $index): void
    {
        $this->previewCard = isset($this->cards[$index]) ? $index : null;
    }

    public function closePreview(): void
    {
        $this->previewCard = null;
    }

    public function render()
    {
        return view('livewire.give-a-gift', [
            'designs' => GiftCard::published()->get(),
            'projects' => Campaign::where('is_published', true)
                ->orderByDesc('id')->pluck('title_ar', 'id'),
            'amounts' => GiftService::amounts(),
            'transferWallet' => app(TransferRouting::class)->wallet(),
            // T-334 — every country, named in Arabic and sorted as Arabic.
            'callingCodes' => app(CallingCodes::class)->all(),
            // T-469 — whether the card can be sent to its recipient by SMS,
            // and (T-480) whether a giver with no account is sent its link.
            'recipientSmsOn' => GiftService::recipientSms(),
            'guestSmsOn' => GiftService::guestGiverSms(),
            // T-498 — the two options and the breakdown for the cards' total.
            'extras' => $this->donationExtrasView($this->total),
        ])->layout('layouts.app');
    }
}
