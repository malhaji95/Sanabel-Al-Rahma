<?php

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\ContentCard;
use App\Models\Setting;
use App\Services\Features;
use Database\Seeders\HomePageSeeder;

/*
 | T-355 — the doors the association can close without a release.
 |
 | What a flag has to be, and what it is easy to build instead: a switch that
 | hides a heading. That is not a closed door. A link to «الهدايا» lives in a
 | hundred forwarded WhatsApp messages, in whatever a donor bookmarked, and in
 | whatever a search engine kept — and none of those ask the bar whether the
 | heading is still there.
 |
 | So the rule held below is one rule in two halves: the route answers, and
 | every row or button pointing into it stops being drawn. A heading must not
 | outlive its page, and a page must not outlive its heading.
 */

beforeEach(function () {
    seedCore();
    (new HomePageSeeder)->run();
});

function closeDoor(string $feature): void
{
    Setting::put(Features::key($feature), false);
    Setting::forgetLoaded();
}

it('opens every door out of the box but the one shut on purpose', function () {
    /*
     | T-383 — «shamcash» هي الاستثناءُ الوحيد, والقائمةُ هنا مكتوبةٌ كاملةً
     | حتى يسقطَ هذا الاختبارُ في وجهِ بابٍ جديدٍ يُولَدُ مغلقاً دونَ أن ينتبهَ
     | أحدٌ إلى أنّه كذلك.
     */
    expect(Features::all())->toBe([
        'gift' => true,
        'campaigns' => true,
        'sponsorships' => true,
        'general_donation' => true,
        'donor_registration' => true,
        'shamcash' => false,
        // T-487 — the volunteer path, shut until the association launches it.
        'volunteering' => false,
    ]);
});

it('closes the route itself, not only the heading above it', function () {
    $this->get('/gift')->assertOk();

    closeDoor('gift');

    // 503 and not 404: the page exists, the association shut it, and it will
    // open again. `Retry-After` says the same to whatever reads without eyes.
    $this->get('/gift')
        ->assertStatus(503)
        ->assertHeader('Retry-After')
        ->assertSee(__('sanabel.features.closed_title'));
});

it('closes every route that door owns, not just its front page', function () {
    // A real one: route model binding runs before the door does, so a
    // campaign that does not exist would answer 404 and prove nothing.
    $campaign = Campaign::create([
        'beneficiary_id' => familyOf(regionWithRates())->getKey(),
        'title_ar' => 'حملة التدفئة',
        'body_ar' => 'مازوت لعشرين أسرة',
        'goal_amount' => 1_000_000,
        'currency' => config('sanabel.currency'),
        'wallet_encrypted' => '0922222222',
        'surplus_policy_text_ar' => 'الفائض يرحل للشهر التالي',
        'status' => 'published',
        'is_published' => true,
    ]);

    $this->get('/campaigns')->assertOk();
    $this->get('/campaigns/'.$campaign->getKey())->assertOk();

    closeDoor('campaigns');

    $this->get('/campaigns')->assertStatus(503);
    $this->get('/campaigns/'.$campaign->getKey())->assertStatus(503);
});

it('answers a machine in the language a machine reads', function () {
    closeDoor('gift');

    $this->getJson('/gift')
        ->assertStatus(503)
        ->assertJson(['message' => __('sanabel.features.closed_body')]);
});

it('takes the heading off the bar when the door behind it is shut', function () {
    ContentCard::create([
        'block' => 'nav_link', 'title_ar' => 'الهدايا',
        'link' => '/gift', 'is_published' => true, 'sort_order' => 99,
    ]);

    expect($this->get('/')->getContent())->toContain('/gift');

    closeDoor('gift');

    expect($this->get('/')->getContent())->not->toContain('href="/gift"');
});

it('reads the destination out of however the association wrote it', function () {
    closeDoor('gift');

    // The link is a row they type. All four of these are the same door.
    foreach (['/gift', 'gift', '/gift/card/abc', config('app.url').'/gift'] as $written) {
        expect(Features::allows($written))->toBeFalse("«{$written}» should be closed");
    }

    // And these are not.
    foreach (['/cases', '/news', 'https://example.test/gift', null, ''] as $other) {
        expect(Features::allows($other))->toBeTrue("«{$other}» should be open");
    }
});

it('stops drawing the band a closed door fills', function () {
    closeDoor('campaigns');

    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->not->toContain(__('sanabel.public.open_campaigns'));
});

it('leaves signing in open when new accounts are closed', function () {
    closeDoor('donor_registration');

    // A door that stops taking new people is not a door that locks the ones
    // already inside.
    $this->get('/register')->assertStatus(503);
    $this->post('/register', [])->assertStatus(503);
    $this->get('/login')->assertOk();

    expect($this->get('/login')->getContent())->not->toContain('href="'.route('register').'"');
});

it('leaves every other door open when one is shut', function () {
    closeDoor('gift');

    $this->get('/campaigns')->assertOk();
    $this->get('/donate')->assertOk();
    $this->get('/')->assertOk();
});

it('ignores a name nobody declared', function () {
    // A flag misspelt in a route file must not be able to close a page by
    // answering «false» to a question nobody asked.
    expect(Features::enabled('a_door_that_does_not_exist'))->toBeTrue();
});

it('writes down who closed it', function () {
    // Rule 4 — a settings row, so the switch is audited like every other
    // decision the association owns.
    $before = AuditLog::count();

    closeDoor('gift');

    expect(AuditLog::count())->toBeGreaterThan($before);
});

it('opens it again, with nothing lost', function () {
    closeDoor('gift');
    $this->get('/gift')->assertStatus(503);

    Setting::put(Features::key('gift'), true);
    Setting::forgetLoaded();

    $this->get('/gift')->assertOk();
});

it('gives every door a name in Arabic, since the switch screen draws it', function () {
    /*
     | T-388 — بابُ «shamcash» وُلِدَ بلا اسم, فكانتِ الشاشةُ سترسمُ مفتاحَ
     | الترجمةِ نفسَه فوقَ المفتاح. المادةُ ٥: نصٌّ مكتوبٌ في الشيفرةِ عطب,
     | ونصٌّ مفقودٌ أسوأُ منه. والحارسُ هنا عامّ حتى لا يتكرّرَ مع بابٍ قادم.
     */
    foreach (array_keys(Features::all()) as $feature) {
        $key = 'sanabel.features.'.$feature;

        expect(__($key))->not->toBe($key, "البابُ «{$feature}» بلا اسمٍ عربيّ");
    }
});
