<?php

use App\Filament\Pages\ManageSettings;
use App\Models\Campaign;
use App\Models\Setting;
use Database\Seeders\HomePageSeeder;
use Database\Seeders\PrivacyPolicySeeder;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
 | T-431 — «أقترح الحركة التلقائية الهادئة كل 5–7 ثوانٍ، مع إمكانية السحب
 | اليدوي، وتوقف الحركة عند التفاعل مع البطاقة، وإمكانية تعطيل الحركة ا…».
 | The campaigns band on the home page moves by itself, gently, stops while a
 | reader holds it, slides by hand, and the association can switch the motion
 | off and set its pace from the settings screen.
 */

beforeEach(function () {
    seedCore();
    regionWithRates();
    (new PrivacyPolicySeeder)->run();
    (new HomePageSeeder)->run();
});

function publishCampaigns(int $count): array
{
    return collect(range(1, $count))
        ->map(fn (int $i) => Campaign::factory()->create([
            'title_ar' => "فزعة {$i} للاختبار",
            'surplus_policy_text_ar' => 'يُردّ الفائض إلى صندوق الجمعية.',
            'is_published' => true,
            'status' => 'active',
        ])->title_ar)
        ->all();
}

/** The band alone, so the hero carousel's own timer is not counted. */
function campaignsBand(): string
{
    $html = test()->get('/')->assertOk()->getContent();

    expect($html)->toContain('id="campaigns"');

    return Str::before(Str::after($html, 'id="campaigns"'), '</section>');
}

function campaignsSettingsScreen()
{
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    return Livewire::actingAs(userWithRole('admin'))->test(ManageSettings::class);
}

it('moves the campaigns by itself every six seconds out of the box', function () {
    publishCampaigns(6);

    $band = campaignsBand();

    expect($band)->toContain('ms: 6000')
        ->toContain('setInterval')
        ->toContain('prefers-reduced-motion: reduce')
        ->toContain('aria-roledescription="carousel"')
        ->toContain(__('sanabel.public.campaigns_carousel'));
});

it('stops while a reader holds it, and goes on after', function () {
    publishCampaigns(6);

    expect(campaignsBand())
        ->toContain('x-on:pointerenter="enter($event)"')
        ->toContain('x-on:pointerleave="leave($event)"')
        ->toContain('x-on:focusin="stop()"')
        ->toContain('x-on:focusout="$el.contains($event.relatedTarget) || start()"')
        ->toContain('x-on:touchstart.passive="stop()"')
        ->toContain('x-on:touchend="start()"');
});

it('follows the interval the association sets', function () {
    publishCampaigns(6);
    Setting::put('campaigns_autoplay_seconds', 9);

    expect(campaignsBand())->toContain('ms: 9000')->not->toContain('ms: 6000');
});

it('stands still when the switch is off, and still slides by hand', function () {
    $titles = publishCampaigns(6);
    Setting::put('campaigns_autoplay', false);

    $band = campaignsBand();

    expect($band)->toContain('ms: 0,')
        ->toContain('overflow-x-auto')
        ->toContain('snap-x')
        ->toContain('x-on:pointerdown="down($event)"');

    foreach ($titles as $title) {
        expect($band)->toContain($title);
    }
});

it('carries up to eight campaigns in the band', function () {
    $titles = publishCampaigns(9);

    $band = campaignsBand();

    foreach (array_slice($titles, 1) as $title) {
        expect($band)->toContain($title);
    }

    expect($band)->not->toContain($titles[0]);
});

it('refuses an interval outside three to fifteen seconds', function () {
    foreach ([2, 16] as $seconds) {
        campaignsSettingsScreen()
            ->fillForm(['campaigns_autoplay_seconds' => $seconds])
            ->call('save')
            ->assertHasFormErrors(['campaigns_autoplay_seconds']);
    }

    foreach ([3, 15] as $seconds) {
        campaignsSettingsScreen()
            ->fillForm(['campaigns_autoplay_seconds' => $seconds])
            ->call('save')
            ->assertHasNoFormErrors();

        Setting::forgetLoaded();

        expect((int) Setting::value('campaigns_autoplay_seconds'))->toBe($seconds);
    }
});

/*
 | T-447 — the review of T-431. The motion itself is checked in a browser;
 | these hold the markup that carries it.
 */

it('does not restart while another reason to hold still remains', function () {
    publishCampaigns(6);

    $band = campaignsBand();

    // One refusal for every reason: the mouse over it, or focus inside it.
    expect($band)->toMatch('/start\(\)\s*\{\s*this\.stop\(\)\s*if \(! this\.ms \|\| this\.hover \|\| this\.\$root\.contains\(document\.activeElement\)\) return/')
        // Hover is a mouse's only, so a tap cannot hold it for good.
        ->toMatch("/enter\\(e\\) \\{\\s*if \\(e\\.pointerType !== 'mouse'\\) return\\s*this\\.hover = true/")
        ->toMatch("/leave\\(e\\) \\{\\s*if \\(e\\.pointerType !== 'mouse'\\) return\\s*this\\.hover = false/")
        ->not->toContain('x-on:mouseenter')
        ->not->toContain('x-on:mouseleave');
});

it('lets the next click through after a drag let go outside the band, and selects no text while dragging', function () {
    publishCampaigns(6);

    $band = campaignsBand();

    expect($band)
        // Cleared on every press, a finger's included, before anything else.
        ->toMatch("/down\\(e\\) \\{\\s*this\\.moved = false\\s*if \\(e\\.pointerType !== 'mouse'\\) return/")
        // And after a release, once the click it raises has been taken.
        ->toMatch('/up\\(\\) \\{[^}]*setTimeout\\(\\(\\) => \\{ this\\.moved = false \\}\\)/')
        ->toContain("x-bind:class=\"{ 'select-none': drag }\"");
});

it('holds a stored interval to three to fifteen seconds', function () {
    publishCampaigns(6);

    foreach ([0 => 3000, 1 => 3000, 2 => 3000, 3 => 3000, 15 => 15000, 16 => 15000, 600 => 15000, -5 => 3000] as $seconds => $ms) {
        Setting::put('campaigns_autoplay_seconds', $seconds);
        Setting::forgetLoaded();

        expect(campaignsBand())->toContain("ms: {$ms},");
    }

    Setting::put('campaigns_autoplay', false);
    Setting::forgetLoaded();

    expect(campaignsBand())->toContain('ms: 0,');
});

it('refuses a fraction of a second for the interval', function () {
    campaignsSettingsScreen()
        ->fillForm(['campaigns_autoplay_seconds' => '4.5'])
        ->call('save')
        ->assertHasFormErrors(['campaigns_autoplay_seconds' => 'integer']);
});

it('keeps every other number on the settings screen a number field', function () {
    $fields = collect(campaignsSettingsScreen()->instance()->form->getFlatComponents())
        ->filter(fn ($c) => $c instanceof TextInput)
        ->keyBy(fn ($c) => $c->getName());

    expect($fields['campaigns_autoplay_seconds']->isNumeric())->toBeTrue()
        ->and($fields['break_glass_max_hours']->isNumeric())->toBeTrue()
        ->and($fields['refund_request_days']->isNumeric())->toBeTrue();
});

/*
 | T-467 — «بنر الفزعة صغير وجدا … يصبح حد ادنى بي حجم أبواب العطاء», 15
 | December. Two to a phone drew their banner 131×55 under door pictures of
 | 171×96. One to a phone with the next showing, two from md, three from lg —
 | measured in a browser to keep every banner at least a door picture's size.
 */

it('draws one campaign to a phone with the next showing, two from a tablet and three on a desktop', function () {
    publishCampaigns(4);

    $band = campaignsBand();

    expect($band)->toContain('shrink-0 snap-start basis-[85%] md:basis-[calc((100%_-_1rem)/2)] lg:basis-[calc((100%_-_2rem)/3)]')
        ->not->toContain('basis-[calc((100%_-_0.75rem)/2)]')
        ->not->toContain('lg:basis-[calc((100%_-_3rem)/4)]');
});
