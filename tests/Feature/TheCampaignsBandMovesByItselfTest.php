<?php

use App\Filament\Pages\ManageSettings;
use App\Models\Campaign;
use App\Models\Setting;
use Database\Seeders\HomePageSeeder;
use Database\Seeders\PrivacyPolicySeeder;
use Filament\Facades\Filament;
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
        ->toContain('x-on:mouseenter="stop()"')
        ->toContain('x-on:mouseleave="start()"')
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
