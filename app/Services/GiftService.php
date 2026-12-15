<?php

namespace App\Services;

use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Gift;
use App\Models\GiftCard;
use App\Models\NotificationTemplate;
use App\Models\Setting;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * T-241 — «باب الهدايا», 3 November, step for step off the association's
 * own reference.
 *
 * A gift is not a new kind of money. It is a platform donation with one or
 * more cards hanging off it, so rule 1 holds it, the finance desk verifies
 * it like any other transfer, and a gift aimed at a project allocates to
 * that campaign the moment it is verified.
 *
 * What this service owns is the three rules that are the gift's own:
 *
 *   · the cards against a transfer add up to the transfer. A card for a
 *     sum nobody sent is a promise the association did not make;
 *   · a card is issued only after the money is verified (requirement 9),
 *     and not before its hour if the donor chose one (requirement 8);
 *   · the card is read at a private address and shows the amount only
 *     where the donor said to (requirement 6).
 *
 * How the card reaches the recipient in phase one: the donor sends it.
 * WhatsApp and SMS both need an account with an outside provider, approved
 * templates and credit, none of which the association has yet, so the
 * system issues the card at its address and hands the donor a ready
 * message to their own WhatsApp. Everything an automatic channel would
 * need is already on the row — the number, the country key, the hour — so
 * the day they open an account it is a sender beside `issueDue()` and not
 * a rebuild.
 *
 * T-469 — that day came with MTN's gateway (T-438). The giver's notice now
 * carries the card's link; a giver with no account gets it by SMS; and the
 * recipient gets it by SMS where the giver ticked it. WhatsApp from the
 * giver's own phone and the download stay as they were.
 */
class GiftService
{
    public function __construct(private readonly NotificationService $notifications) {}

    /** The ready amounts the screen offers. Data, so the association moves them. */
    public static function amounts(): array
    {
        return array_values(array_filter(array_map(
            fn ($amount) => (int) $amount,
            (array) Setting::value('gift_amounts', config('sanabel.setting_defaults.gift_amounts')),
        ), fn (int $amount) => $amount > 0));
    }

    /**
     * Writes the cards of one transfer.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    public function attach(Donation $donation, array $rows): Collection
    {
        if ($rows === []) {
            throw new \RuntimeException(__('sanabel.gift.no_cards'));
        }

        $total = array_sum(array_map(fn ($row) => (int) ($row['amount'] ?? 0), $rows));

        if ($total !== (int) $donation->amount) {
            throw new \RuntimeException(__('sanabel.gift.cards_do_not_add_up'));
        }

        return DB::transaction(function () use ($donation, $rows) {
            return collect($rows)->map(function (array $row) use ($donation) {
                $card = GiftCard::published()->find($row['gift_card_id'] ?? null);

                if (! $card) {
                    throw new \RuntimeException(__('sanabel.gift.card_not_offered'));
                }

                $campaignId = $row['campaign_id'] ?? null;

                if ($campaignId && ! Campaign::where('is_published', true)->whereKey($campaignId)->exists()) {
                    throw new \RuntimeException(__('sanabel.gift.project_not_offered'));
                }

                $sendAt = filled($row['send_at'] ?? null) ? Carbon::parse($row['send_at']) : null;

                // A card scheduled for a moment already past is a card the
                // donor meant to send now.
                if ($sendAt && $sendAt->isPast()) {
                    $sendAt = null;
                }

                /*
                 | T-264 — the colour the giver chose, kept on the gift.
                 |
                 | Asking the design for its picture at reading time would
                 | give the recipient whichever colour the association has
                 | since made first, months after somebody chose the other.
                 | A design with no second picture only ever has 'a'.
                 */
                $variant = ($row['card_variant'] ?? 'a') === 'b' && $card->hasAlternate() ? 'b' : 'a';

                return Gift::create([
                    'donation_id' => $donation->getKey(),
                    'gift_card_id' => $card->getKey(),
                    'card_variant' => $variant,
                    'campaign_id' => $campaignId,
                    'giver_name_ar' => trim((string) $row['giver_name_ar']),
                    'recipient_name_ar' => trim((string) $row['recipient_name_ar']),
                    'recipient_country_code' => trim((string) $row['recipient_country_code']),
                    'recipient_phone_encrypted' => preg_replace('/\D/', '', (string) $row['recipient_phone']),
                    'show_amount' => (bool) ($row['show_amount'] ?? true),
                    // T-469 — the giver's tick: the card's link to the recipient by SMS.
                    'sms_to_recipient' => (bool) ($row['sms_to_recipient'] ?? false),
                    'amount' => (int) $row['amount'],
                    'currency' => $donation->currency ?? config('sanabel.currency'),
                    'send_at' => $sendAt,
                ]);
            });
        });
    }

    /**
     * Issues every card that is due: its transfer verified, and its hour
     * either unset or past.
     *
     * Called on verification for the cards of that transfer, and once a
     * quarter of an hour by the scheduler for the ones with an hour on them.
     */
    public function issueDue(?Donation $donation = null): int
    {
        $query = Gift::query()
            ->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('send_at')->orWhere('send_at', '<=', now()))
            ->whereHas('donation', fn ($q) => $q->where('status', 'verified'));

        if ($donation) {
            $query->where('donation_id', $donation->getKey());
        }

        $issued = 0;

        foreach ($query->with('donation.donor')->get() as $gift) {
            /*
             | T-469 — the card is taken under a lock and issued only if it is
             | still pending, with its messages in the same transaction: the
             | verification and the scheduler reaching one card together
             | issue it, and send its messages, once. The unique index on
             | (gift_id, template_key, channel) holds the same at the database.
             */
            $taken = DB::transaction(function () use ($gift) {
                $fresh = Gift::query()->whereKey($gift->getKey())->lockForUpdate()->first();

                if (! $fresh || $fresh->status !== 'pending') {
                    return false;
                }

                $fresh->forceFill(['status' => 'issued', 'issued_at' => now()])->save();
                $fresh->setRelation('donation', $gift->donation);

                $this->tell($fresh);

                return true;
            });

            $issued += $taken ? 1 : 0;
        }

        return $issued;
    }

    /**
     * T-469 — who hears that a card was issued, and how.
     *
     * The giver with an account: the notice in-app and by email, carrying
     * the card's link, and by SMS too where its template's SMS box is ticked.
     * The giver with no account: the link by SMS to the number they gave, if
     * it is a Syrian mobile, the gateway is on and the template is on — no
     * account asked for. The recipient: the link by SMS only where the giver
     * ticked it, to a Syrian mobile, with the gateway and its template on.
     * Never before the card is issued, which is never before the transfer is
     * verified.
     *
     * Rule 10 — the payload is the card's address and nothing else; a number
     * is read from where it is kept, encrypted, when the row is sent.
     */
    private function tell(Gift $gift): void
    {
        $payload = ['url' => $this->cardUrl($gift)];
        $donor = $gift->donation?->donor;

        if ($donor?->user_id) {
            $this->notifications->send($donor->user_id, 'gift_card_ready', $payload, giftId: $gift->getKey());
        } elseif (self::guestGiverSms() && $this->notifications->smsNumberForGift($gift, 'gift_card_ready') !== null) {
            $this->notifications->send(null, 'gift_card_ready', $payload, ['sms'], $gift->getKey());
        }

        if (self::recipientSms() && $this->notifications->smsNumberForGift($gift, 'gift_card_to_recipient') !== null) {
            $this->notifications->send(null, 'gift_card_to_recipient', $payload, ['sms'], $gift->getKey());
        }
    }

    /**
     * T-480 — whether a giver with no account is sent the card's link: the
     * gateway on and `gift_card_ready` on, whatever its SMS box says.
     */
    public static function guestGiverSms(): bool
    {
        return MtnSms::enabled() && NotificationTemplate::sendsBySms('gift_card_ready', noAccount: true);
    }

    /** T-480 — whether the card can go to its recipient by SMS: the gateway on and its template sending by SMS. */
    public static function recipientSms(): bool
    {
        return MtnSms::enabled() && NotificationTemplate::sendsBySms('gift_card_to_recipient', noAccount: true);
    }

    /** T-469 — whether a number the giver typed for the recipient can take an SMS. */
    public static function recipientTakesSms(?string $countryCode, ?string $phone): bool
    {
        return MtnSms::number(Gift::dial((string) $countryCode, (string) $phone)) !== null;
    }

    /**
     * Where the card is read.
     *
     * T-469 — also the link every message about the card carries. It is the
     * shortest public address the card has: the host, «/gift/card/» and the
     * 32-letter token that keeps one card's address from being guessed.
     */
    public function cardUrl(Gift $gift): string
    {
        return route('gift.card', ['token' => $gift->token]);
    }

    /**
     * The donor's own WhatsApp, prefilled. No account, no provider, no cost:
     * the message leaves the donor's phone, which is also why the recipient
     * sees it come from somebody they know.
     */
    public function shareLink(Gift $gift): string
    {
        $text = __('sanabel.gift.share_text', [
            'recipient' => $gift->recipient_name_ar,
            'url' => $this->cardUrl($gift),
        ]);

        return 'https://wa.me/'.$gift->dialNumber().'?text='.rawurlencode($text);
    }
}
