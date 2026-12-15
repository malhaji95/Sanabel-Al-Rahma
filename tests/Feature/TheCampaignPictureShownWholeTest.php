<?php

use App\Models\Campaign;

/*
 | T-463 — «تم رفع صورة الفزعة بنجاح، ولكن ... الصورة تظهر مقصوصة سواء
 | بالصفحة الرئيسية أو داخل تفاصيل الفزعة», 15 December. Their pictures are
 | 1200×500 banners with words on them, and the card drew every one at a fixed
 | 160px height with object-cover, which cut the words off at the sides. The
 | frame is now 12:5 and the picture is contained in it, on all three pages.
 */

beforeEach(function () {
    seedCore();
});

/** The <img> tag that draws the given picture, so the assertion is on it alone. */
function campaignImgTag(string $html, string $path): string
{
    preg_match('/<img[^>]*'.preg_quote($path, '/').'[^>]*>/s', $html, $match);

    return $match[0] ?? '';
}

it('draws the campaign picture whole in a 12:5 frame on the home band, the list and its own page', function () {
    $campaign = Campaign::factory()->create([
        'beneficiary_id' => null,
        'title_ar' => 'فزعة الشتاء',
        'goal_amount' => 100_000,
        'status' => 'active',
        'is_published' => true,
        'surplus_policy_text_ar' => 'يوجه الفائض لحملة مماثلة.',
        'image' => 'campaigns/banner-1200x500.png',
    ]);

    foreach ([route('home'), route('campaigns.public'), route('campaign.public', $campaign)] as $url) {
        $img = campaignImgTag($this->get($url)->assertOk()->getContent(), 'campaigns/banner-1200x500.png');

        expect($img)->not->toBe('', $url)
            ->and($img)->toContain('aspect-[12/5]')
            ->and($img)->toContain('object-contain')
            ->and($img)->toContain('width="1200" height="500"')
            ->and($img)->not->toContain('object-cover')
            ->and($img)->not->toContain('h-40');
    }
});

/*
 | T-467 — on the front page the banner runs to the card's edges, as the
 | doors' pictures do; the list and the campaign's own page keep the frame.
 */
it('runs the banner to the card edges on the home band only', function () {
    $campaign = Campaign::factory()->create([
        'beneficiary_id' => null,
        'title_ar' => 'فزعة الشتاء',
        'goal_amount' => 100_000,
        'status' => 'active',
        'is_published' => true,
        'surplus_policy_text_ar' => 'يوجه الفائض لحملة مماثلة.',
        'image' => 'campaigns/banner-1200x500.png',
    ]);

    $home = campaignImgTag($this->get(route('home'))->assertOk()->getContent(), 'campaigns/banner-1200x500.png');

    expect($home)->toContain('-mx-5 -mt-5 w-[calc(100%_+_2.5rem)] max-w-none')
        ->and($home)->not->toContain('rounded-xl');

    foreach ([route('campaigns.public'), route('campaign.public', $campaign)] as $url) {
        $img = campaignImgTag($this->get($url)->assertOk()->getContent(), 'campaigns/banner-1200x500.png');

        expect($img)->toContain('w-full rounded-xl')
            ->and($img)->not->toContain('-mx-5');
    }
});
