<?php

use App\Livewire\GeneralDonation;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\DonationAllocation;
use App\Models\Donor;
use App\Services\DonationService;

use function Pest\Livewire\livewire;

/*
 | T-367 — «تم تسديد دعم للفزعة وتم تأكيدها بس العداد ما تحرك», 5 December.
 |
 | The bar had not moved because the money never reached the campaign. A
 | signed-in donor pledges through the basket and is allocated on
 | verification, and sixteen tests hold that path. A visitor who was not
 | signed in got a different button — «تبرع الآن», pointing at the general
 | donation page — and there the money arrives tied to nothing. The
 | association received the transfer, confirmed it, and the campaign totalled
 | what had been allocated to it, which was nothing.
 |
 | The money was never lost: it sat in the general fund where the association
 | could place it by hand. What was lost was the promise the button made, and
 | that is what is held below.
 */

beforeEach(function () {
    seedCore();
    $this->region = regionWithRates();

    $this->campaign = Campaign::create([
        'beneficiary_id' => publishedCase($this->region)->getKey(),
        'title_ar' => 'حملة التدفئة',
        'body_ar' => 'مازوت لعشرين أسرة',
        'goal_amount' => 100_000,
        'currency' => config('sanabel.currency'),
        'wallet_encrypted' => '0922222222',
        'surplus_policy_text_ar' => 'الفائض يرحل للشهر التالي',
        'status' => 'active',
        'is_published' => true,
    ]);

    $this->treasurer = userWithRole('treasurer');
});

function giveAsAvisitor(?int $campaignId, string $ref = 'TRF-VISITOR'): Donation
{
    $page = livewire(GeneralDonation::class);

    if ($campaignId !== null) {
        $page->set('campaignId', $campaignId);
    }

    $page->set('amount', 40_000)
        ->set('transactionRef', $ref)
        ->set('name', 'محمد جودة')
        ->set('phone', '+963 931 234 567')
        ->call('record')
        ->assertHasNoErrors();

    return Donation::where('transaction_ref', $ref)->sole();
}

it('moves the counter when a visitor gives to the campaign they opened', function () {
    $donation = giveAsAvisitor($this->campaign->getKey());

    // Nothing moves before the association confirms the transfer (rule 5).
    expect($this->campaign->collectedAmount())->toBe(0);

    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect($this->campaign->fresh()->collectedAmount())->toBe(40_000)
        ->and($this->campaign->fresh()->progressPercent())->toBe(40);
});

it('writes one allocation naming the campaign and no family', function () {
    $donation = giveAsAvisitor($this->campaign->getKey());
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    $allocation = DonationAllocation::where('donation_id', $donation->getKey())->sole();

    expect($allocation->campaign_id)->toBe($this->campaign->getKey())
        ->and($allocation->beneficiary_id)->toBeNull()
        ->and($allocation->amount)->toBe(40_000);
});

it('leaves ordinary general giving exactly as it was', function () {
    // Most of this page's traffic names no campaign, and that money is the
    // association's to place at its discretion.
    $donation = giveAsAvisitor(null, 'TRF-GENERAL');
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect(DonationAllocation::where('donation_id', $donation->getKey())->count())->toBe(0)
        ->and($this->campaign->fresh()->collectedAmount())->toBe(0);
});

it('carries the campaign from the address a visitor arrives at', function () {
    $this->get('/donate?campaign='.$this->campaign->getKey())
        ->assertOk()
        ->assertSee($this->campaign->title_ar);
});

it('says where the money is going before the transfer, not after', function () {
    livewire(GeneralDonation::class, ['campaign' => $this->campaign->getKey()])
        ->set('campaignId', $this->campaign->getKey())
        ->assertSee(__('sanabel.donate_to.help'));
});

it('carries no campaign a visitor may not give to', function () {
    $this->campaign->update(['status' => 'closed']);

    // The page still takes the donation, as general money, and says nothing
    // about a campaign the money would not reach.
    $page = livewire(GeneralDonation::class, ['campaign' => $this->campaign->getKey()]);

    expect($page->get('campaignId'))->toBeNull();
});

it('carries no campaign that was never published', function () {
    $this->campaign->update(['is_published' => false]);

    expect(livewire(GeneralDonation::class)->get('campaignId'))->toBeNull();
});

it('takes the money back out of the campaign when the donation is reversed', function () {
    $donation = giveAsAvisitor($this->campaign->getKey());
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect($this->campaign->fresh()->collectedAmount())->toBe(40_000);

    // Rule 5 — a verified donation is never edited; a correction is a linked
    // reversal, and what it reverses stops counting.
    app(DonationService::class)->reverse($donation->fresh(), $this->treasurer->getKey(), 'خطأ في الرقم');

    expect($this->campaign->fresh()->collectedAmount())->toBe(0);
});

it('counts a gift to a campaign once, not twice', function () {
    // A donation is not counted twice for being described twice.
    $donation = giveAsAvisitor($this->campaign->getKey(), 'TRF-ONCE');
    app(DonationService::class)->verify($donation, $this->treasurer->getKey());

    expect(DonationAllocation::where('donation_id', $donation->getKey())->count())->toBe(1);
});

/*
 | T-369 — and the line under the button, which has three readers.
 |
 | «حسابي هو حساب مدير انا عملته», 5 December. An administrator is not a
 | donor and holds no donor row, so the card showed them the visitor's branch
 | — correctly, because a pledge holds money against a goal and has to be
 | somebody's. What was not correct was the sentence: «سجّل الدخول», read by
 | somebody who was signed in, says the system does not know who they are.
 */

it('invites a visitor to sign in', function () {
    $html = $this->get('/campaigns')->assertOk()->getContent();

    expect($html)->toContain(__('sanabel.public.pledge_needs_account'));
});

it('gives a signed-in staff account the pledge form, same as a donor', function () {
    /*
     | T-369 سألَ: ماذا يُقالُ لحسابٍ موقَّعٍ لا يحملُ صفَّ متبرع؟ وأجابَ
     | بسطرٍ يُطمئنُه. وT-399 أسقطَ السؤالَ: صارَ يُعطي باسمِه متلَ غيرِه,
     | فيرى الصندوقَ لا سطراً عنه.
     */
    $html = $this->actingAs(userWithRole('admin'))
        ->get('/campaigns')->assertOk()->getContent();

    expect($html)->toContain('pledge-to-campaign')
        ->and($html)->not->toContain(__('sanabel.public.pledge_needs_account'));
});

it('offers a household neither the form nor a way to give', function () {
    // T-220 — «حساب عيلة وبدها تتبرع؟ هاد الخيار مرفوض وغير ممكن».
    $html = $this->actingAs(userWithRole('beneficiary'))
        ->get('/campaigns')->assertOk()->getContent();

    // «تبرع الآن» في الشريط العلويّ لكلِّ قارئ, فالمسؤولُ عنه الرابطُ الحاملُ
    // للحملةِ لا الكلمة.
    expect($html)->not->toContain('pledge-to-campaign')
        ->and($html)->not->toContain('donate?campaign=');
});

it('still gives a donor the pledge form rather than either line', function () {
    $donor = userWithRole('donor');
    Donor::create(['user_id' => $donor->getKey(), 'name_ar' => 'متبرع', 'email' => 'd@example.test']);

    $html = $this->actingAs($donor)->get('/campaigns')->assertOk()->getContent();

    expect($html)->not->toContain(__('sanabel.public.pledge_needs_account'))
        ->and($html)->not->toContain(__('sanabel.public.donation_is_tracked'));
});
