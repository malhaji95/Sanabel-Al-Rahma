<?php

use App\Filament\Pages\ManageSettings;
use App\Models\AuditLog;
use App\Models\Region;
use App\Models\Setting;
use App\Services\Features;
use Filament\Facades\Filament;
use Livewire\Livewire;

/*
 | T-428 — «إدارة الإعدادات والإصدارات وFeature Flags … وFeature Flags لتفعيل
 | الوحدات حسب المنطقة.»
 |
 | Acceptance: «يمكن تشغيل ميزة في منطقة تجريبية دون فتحها لكل المحافظة.»
 |
 | A door is open for everybody, shut, or open only in a few pilot regions
 | and whatever lies beneath them. The place asked about is the family's when
 | the page has a family in hand, and otherwise the account's own; with no
 | place at all, a pilot door reads as shut.
 */

beforeEach(function () {
    seedCore();

    $this->gov = regionWithRates();
    $this->pilot = Region::factory()->create(['parent_id' => $this->gov->id, 'type' => 'area']);
    $this->other = Region::factory()->create(['parent_id' => $this->gov->id, 'type' => 'area']);
    $this->v1 = Region::factory()->village()->create(['parent_id' => $this->pilot->id]);
    $this->v2 = Region::factory()->village()->create(['parent_id' => $this->other->id]);
});

function pilotDoor(string $feature, array $regions): void
{
    Features::put($feature, Features::REGIONS, $regions);
    Setting::forgetLoaded();
}

function settingsScreen()
{
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    return Livewire::actingAs(userWithRole('admin'))->test(ManageSettings::class);
}

it('opens a door in the pilot area and beneath it, and nowhere else in the governorate', function () {
    pilotDoor('campaigns', [$this->pilot->id]);

    expect(Features::enabled('campaigns', $this->pilot->id))->toBeTrue()
        ->and(Features::enabled('campaigns', $this->v1->id))->toBeTrue()
        ->and(Features::enabled('campaigns', $this->v2->id))->toBeFalse()
        ->and(Features::enabled('campaigns', $this->other->id))->toBeFalse()
        ->and(Features::enabled('campaigns', $this->gov->id))->toBeFalse();

    $this->actingAs(userWithRole('delegate', ['region_id' => $this->v1->id]))
        ->get('/campaigns')
        ->assertOk();

    $this->flushSession();

    $this->actingAs(userWithRole('delegate', ['region_id' => $this->v2->id]))
        ->get('/campaigns')
        ->assertStatus(503);
});

it('reads a pilot door as shut where there is no region at all', function () {
    pilotDoor('campaigns', [$this->pilot->id]);

    $this->get('/campaigns')->assertStatus(503);

    $this->actingAs(userWithRole('admin'));

    expect(Features::enabled('campaigns'))->toBeFalse();
});

it("opens the case page by the family's region for a visitor", function () {
    pilotDoor('general_donation', [$this->pilot->id]);

    $in = publishedCase($this->gov, attributes: ['region_id' => $this->v1->id]);
    $out = publishedCase($this->gov, attributes: ['region_id' => $this->v2->id]);

    $this->get(route('opportunity', $in->file_number))
        ->assertOk()
        ->assertSee(route('donate.general', ['case' => $in->file_number]), false);

    $this->get(route('opportunity', $out->file_number))
        ->assertOk()
        ->assertDontSee(route('donate.general', ['case' => $out->file_number]), false);

    $this->get('/donate?case='.$in->file_number)->assertOk();
    $this->get('/donate?case='.$out->file_number)->assertStatus(503);
});

it('keeps a door that is on or off for everybody exactly as it was', function () {
    Setting::put(Features::key('gift'), false);
    Setting::forgetLoaded();

    expect(Features::enabled('gift', $this->v1->id))->toBeFalse()
        ->and(Features::mode('gift'))->toBe(Features::OFF);
    $this->get('/gift')->assertStatus(503);

    Setting::put(Features::key('gift'), true);
    Setting::forgetLoaded();

    expect(Features::enabled('gift', $this->v1->id))->toBeTrue()
        ->and(Features::enabled('gift'))->toBeTrue()
        ->and(Features::mode('gift'))->toBe(Features::ALL);
    $this->get('/gift')->assertOk();
});

it('lets an admin pick the pilot regions on the settings screen, and writes down who did', function () {
    settingsScreen()
        ->fillForm([
            'feature_campaigns' => Features::REGIONS,
            'feature_campaigns_regions' => [$this->pilot->id],
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    Setting::forgetLoaded();

    $row = Setting::where('key', 'feature_campaigns')->firstOrFail();

    expect(Setting::value('feature_campaigns'))->toBe([$this->pilot->id])
        ->and(Features::mode('campaigns'))->toBe(Features::REGIONS)
        ->and(AuditLog::where('entity_type', Setting::class)->where('entity_id', $row->getKey())->exists())->toBeTrue();

    settingsScreen()
        ->fillForm(['feature_campaigns' => Features::OFF])
        ->call('save')
        ->assertHasNoFormErrors();

    Setting::forgetLoaded();

    expect(Setting::value('feature_campaigns'))->toBeFalse();
});

it('refuses a pilot with no region named', function () {
    $before = Setting::value('feature_campaigns');

    settingsScreen()
        ->fillForm([
            'feature_campaigns' => Features::REGIONS,
            'feature_campaigns_regions' => [],
        ])
        ->call('save')
        ->assertHasFormErrors(['feature_campaigns_regions' => 'required']);

    Setting::forgetLoaded();

    expect(Setting::value('feature_campaigns'))->toBe($before);
});

it('shows a stored pilot back on the screen as it was saved', function () {
    pilotDoor('gift', [$this->pilot->id]);

    settingsScreen()->assertFormSet([
        'feature_gift' => Features::REGIONS,
        'feature_gift_regions' => [$this->pilot->id],
    ]);
});
