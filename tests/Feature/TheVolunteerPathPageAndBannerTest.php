<?php

/*
 | T-494 — the association, 16 December: «ورح نرسل لكم بنر المسار التطوعي
 | لإضافته على الصفحة الرئيسية بنفس ترتيب المسار الصحي، وتكون الصفحة الداخلية
 | شاملة للتسجيل والفرص التطوعية والحملات والمبادرات المتاحة للتبرع، ودعم
 | المسار بشكل عام، والدورات والإنجازات وقياس الأثر، بالربط مع المنظومة نفسها».
 */

use App\Filament\Pages\ManageSettings;
use App\Filament\Resources\CampaignResource\Pages\EditCampaign;
use App\Filament\Resources\ContentCardResource;
use App\Filament\Resources\ContentCardResource\Pages\CreateContentCard;
use App\Models\Campaign;
use App\Models\ContentCard;
use App\Models\Page;
use App\Models\Region;
use App\Models\Setting;
use App\Models\Volunteer;
use App\Models\VolunteerOpportunity;
use App\Services\Features;
use App\Services\VolunteerOpportunities;
use App\Services\VolunteerRegistration;
use Database\Seeders\HomePageSeeder;
use Database\Seeders\PrivacyPolicySeeder;
use Filament\Facades\Filament;
use Illuminate\Database\QueryException;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    $this->village = placeIn(Region::factory()->governorate()->create(), 'village');
    $this->page = Page::where('slug', 'volunteer')->sole();
    // As the association will have it once it launches the page's words.
    $this->page->update(['is_preparing' => false]);
});

function t494Banner(): ContentCard
{
    return ContentCard::where('block', 'volunteer_banner')->sole();
}

function t494Campaign(array $attributes): Campaign
{
    return Campaign::factory()->create($attributes + ['surplus_policy_text_ar' => 'يُنقل الفائض إلى الصندوق العام.']);
}

function t494Opportunity(Region $village, array $attributes): VolunteerOpportunity
{
    return VolunteerOpportunity::create(array_merge([
        'title_ar' => 'فرصة',
        'region_id' => $village->getKey(),
        'place_ar' => 'مدرسة القرية',
        'starts_at' => now()->addDays(3)->setTime(9, 0),
        'ends_at' => now()->addDays(3)->setTime(12, 0),
        'seats' => 3,
        'status' => 'draft',
    ], $attributes));
}

function t494Volunteer(Region $village, string $name, string $phone): Volunteer
{
    $volunteer = app(VolunteerRegistration::class)->register(null, [
        'name' => $name,
        'email' => 'v'.fake()->unique()->numberBetween(1, 999999).'@example.test',
        'password' => 'secret-pass-1',
        'password_confirmation' => 'secret-pass-1',
        'phone' => $phone,
        'region_id' => $village->getKey(),
        'birth_year' => now()->year - 30,
        'skills' => ['سباكة'],
        'consent' => true,
    ]);
    app(VolunteerRegistration::class)->verifyPhoneByCall($volunteer, userWithRole('data_supervisor'), 'تم');
    app(VolunteerRegistration::class)->accept($volunteer->fresh(), userWithRole('volunteer_path_officer'));

    return $volunteer->fresh();
}

it('keeps the home band hidden until its picture is set, then draws it right after the health path', function () {
    (new PrivacyPolicySeeder)->run();
    (new HomePageSeeder)->run();

    $card = t494Banner();

    expect($card->is_published)->toBeTrue()
        ->and($card->link)->toBe('/volunteer')
        ->and($card->image)->toBeNull();

    expect($this->get('/')->assertOk()->getContent())->not->toContain('data-testid="volunteer-banner"');

    $card->update(['image' => 'images/banners/sharia.webp']);

    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('data-testid="volunteer-banner"')
        ->toContain(asset('images/banners/sharia.webp'))
        ->toContain('href="/volunteer"')
        ->and(strpos($html, 'id="health"'))->toBeLessThan(strpos($html, 'id="volunteer"'))
        ->and(strpos($html, 'id="volunteer"'))->toBeLessThan(strpos($html, 'id="kifaya"'));
});

it('shows the band with the door shut, leading to the page, and offers joining only once it opens', function () {
    t494Banner()->update(['image' => 'images/banners/sharia.webp']);

    expect(Features::enabled('volunteering'))->toBeFalse();

    $this->get('/')->assertOk()
        ->assertSee('data-testid="volunteer-banner"', false)
        ->assertDontSee(route('volunteer.join'));

    Features::put('volunteering', Features::ALL);

    $this->get('/')->assertSee(route('volunteer.join'));
});

it('offers joining on the band only while the volunteer page is not «قيد التجهيز»', function () {
    t494Banner()->update(['image' => 'images/banners/sharia.webp']);
    Features::put('volunteering', Features::ALL);
    $this->page->update(['is_preparing' => true]);

    $this->get('/')->assertOk()
        ->assertSee('data-testid="volunteer-banner"', false)
        ->assertDontSee(route('volunteer.join'));

    $this->page->update(['is_preparing' => false]);

    $this->get('/')->assertOk()->assertSee(route('volunteer.join'));
});

it('lets the content manager edit the band: picture, title and link', function () {
    $this->actingAs(userWithRole('content_manager'));

    expect(ContentCardResource::canEdit(t494Banner()))->toBeTrue()
        ->and(ContentCardResource::getEloquentQuery()->where('block', 'volunteer_banner')->exists())->toBeTrue()
        ->and(__('sanabel.content_card.blocks.volunteer_banner'))->not->toBe('sanabel.content_card.blocks.volunteer_banner');

    // The band is drawn the page's full width: the hero banners' size, not a square card's.
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $helpFor = fn (string $block) => Livewire::test(CreateContentCard::class)
        ->fillForm(['block' => $block])
        ->instance()->form->getComponent('data.image')?->getHelperText();

    expect($helpFor('volunteer_banner'))->toBe(__('sanabel.content_card.image_help_wide'))
        ->toContain('١٦٠٠×٦٤٠')
        ->and($helpFor('feature'))->toBe(__('sanabel.content_card.image_help'));
});

it('says the registration is closed while the door is shut, and sends to the form once it opens', function () {
    $this->get('/volunteer')->assertOk()
        ->assertSee(__('sanabel.volunteer_path.register_closed'))
        ->assertDontSee('data-testid="volunteer-register-button"', false)
        ->assertDontSee(route('volunteer.join'));

    Features::put('volunteering', Features::ALL);

    $this->get('/volunteer')->assertOk()
        ->assertDontSee(__('sanabel.volunteer_path.register_closed'))
        ->assertSee('data-testid="volunteer-register-button"', false)
        ->assertSee(route('volunteer.join'))
        ->assertSee(route('volunteer.opportunities'));
});

it('lists only the published opportunities yet to start, with public fields and no names', function () {
    Features::put('volunteering', Features::ALL);
    $published = t494Opportunity($this->village, ['title_ar' => 'ترميم الصفوف', 'place_ar' => 'مدرسة الحي']);
    app(VolunteerOpportunities::class)->publish($published, userWithRole('volunteer_path_manager'));
    t494Opportunity($this->village, ['title_ar' => 'مسودة لم تُنشر']);
    t494Opportunity($this->village, ['title_ar' => 'فرصة ملغاة', 'status' => 'cancelled']);
    t494Opportunity($this->village, ['title_ar' => 'فرصة مضت', 'status' => 'published',
        'starts_at' => now()->subDays(3), 'ends_at' => now()->subDays(3)->addHours(2)]);

    $volunteer = t494Volunteer($this->village, 'سامر المتطوع', '0933123456');
    app(VolunteerOpportunities::class)->accept(
        app(VolunteerOpportunities::class)->apply($volunteer, $published->fresh()),
        userWithRole('volunteer_path_officer'),
    );

    $this->get('/volunteer')->assertOk()
        ->assertSee('ترميم الصفوف')
        ->assertSee('مدرسة الحي')
        ->assertSee(__('sanabel.volunteer_opportunity.seats_left', ['count' => 2]))
        ->assertDontSee('مسودة لم تُنشر')
        ->assertDontSee('فرصة ملغاة')
        ->assertDontSee('فرصة مضت')
        ->assertDontSee('سامر المتطوع')
        ->assertDontSee('933123456');
});

it('lists no opportunity while the volunteering door is shut, and says they appear once it opens', function () {
    $published = t494Opportunity($this->village, ['title_ar' => 'ترميم الصفوف']);
    app(VolunteerOpportunities::class)->publish($published, userWithRole('volunteer_path_manager'));

    expect(Features::enabled('volunteering'))->toBeFalse();

    $this->get('/volunteer')->assertOk()
        ->assertSee(__('sanabel.volunteer_path.opportunities_title'))
        ->assertSee(__('sanabel.volunteer_path.opportunities_closed'))
        ->assertDontSee('ترميم الصفوف')
        ->assertDontSee('data-testid="volunteer-opportunity"', false);

    Features::put('volunteering', Features::ALL);

    $this->get('/volunteer')->assertOk()
        ->assertSee('ترميم الصفوف')
        ->assertDontSee(__('sanabel.volunteer_path.opportunities_closed'));
});

it('lists only the path\'s published active campaigns as their cards', function () {
    $ours = t494Campaign(['title_ar' => 'حملة ترميم مدرسة', 'path' => 'volunteer', 'is_published' => true]);
    t494Campaign(['title_ar' => 'حملة عامة أخرى', 'is_published' => true]);
    t494Campaign(['title_ar' => 'حملة مسار غير منشورة', 'path' => 'volunteer', 'is_published' => false]);
    t494Campaign(['title_ar' => 'حملة مسار منجزة', 'path' => 'volunteer', 'is_published' => true, 'status' => 'completed']);

    $this->get('/volunteer')->assertOk()
        ->assertSee('حملة ترميم مدرسة')
        ->assertSee(route('campaign.public', $ours))
        ->assertDontSee('حملة عامة أخرى')
        ->assertDontSee('حملة مسار غير منشورة')
        ->assertDontSee('حملة مسار منجزة');

    // A campaign belongs to the path from its own form, and to no other.
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $other = Campaign::where('title_ar', 'حملة عامة أخرى')->sole();

    Livewire::actingAs(userWithRole('executive_director'))
        ->test(EditCampaign::class, ['record' => $other->getKey()])
        ->fillForm(['path' => 'volunteer'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($other->fresh()->path)->toBe('volunteer')
        ->and(fn () => $other->forceFill(['path' => 'health'])->saveQuietly())->toThrow(QueryException::class);
});

it('shows the support button only once the association names a published campaign for it', function () {
    $support = t494Campaign(['title_ar' => 'دعم المسار التطوعي', 'is_published' => true]);

    $this->get('/volunteer')->assertOk()->assertDontSee('data-testid="volunteer-support-button"', false);

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();

    Livewire::actingAs(userWithRole('executive_director'))
        ->test(ManageSettings::class)
        ->fillForm(['volunteer_support_campaign_id' => $support->getKey()])
        ->call('save')
        ->assertHasNoFormErrors();

    Setting::forgetLoaded();

    expect((int) Setting::value('volunteer_support_campaign_id'))->toBe($support->getKey());

    $this->get('/volunteer')->assertOk()
        ->assertSee('data-testid="volunteer-support-button"', false)
        ->assertSee(route('campaign.public', $support));

    // An unpublished campaign is no support button.
    $support->update(['is_published' => false]);

    $this->get('/volunteer')->assertDontSee('data-testid="volunteer-support-button"', false);
});

it('leaves where the support money goes to the holders of manage_campaigns, and the technical account keeps what is stored', function () {
    $support = t494Campaign(['title_ar' => 'دعم المسار التطوعي', 'is_published' => true]);
    $other = t494Campaign(['title_ar' => 'حملة أخرى', 'is_published' => true]);
    Setting::put('volunteer_support_campaign_id', $support->getKey());

    Filament::setCurrentPanel(Filament::getPanel('admin'));
    passTwoFactor();
    $admin = userWithRole('admin');

    expect($admin->can_('edit_config'))->toBeTrue()
        ->and($admin->can_('manage_campaigns'))->toBeFalse();

    Livewire::actingAs($admin)
        ->test(ManageSettings::class)
        ->assertFormFieldIsHidden('volunteer_support_campaign_id')
        ->set('data.volunteer_support_campaign_id', $other->getKey())
        ->call('save')
        ->assertHasNoFormErrors();

    Setting::forgetLoaded();

    expect((int) Setting::value('volunteer_support_campaign_id'))->toBe($support->getKey());

    // Clearing it is a choice of where the money goes too.
    Livewire::actingAs($admin)
        ->test(ManageSettings::class)
        ->set('data.volunteer_support_campaign_id', null)
        ->call('save')
        ->assertHasNoFormErrors();

    Setting::forgetLoaded();

    expect((int) Setting::value('volunteer_support_campaign_id'))->toBe($support->getKey());
});

it('counts the achievements from the system, totals only and no names', function () {
    $volunteer = t494Volunteer($this->village, 'ليلى المتطوعة', '0933123456');
    t494Volunteer($this->village, 'باسل المتطوع', '0944123456');
    // Pending, not accepted: not counted.
    app(VolunteerRegistration::class)->register(null, [
        'name' => 'منتظر القبول', 'email' => 'p@example.test', 'password' => 'secret-pass-1',
        'password_confirmation' => 'secret-pass-1', 'phone' => '0955123456',
        'region_id' => $this->village->getKey(), 'birth_year' => now()->year - 30, 'skills' => ['سباكة'], 'consent' => true,
    ]);

    $done = t494Opportunity($this->village, ['title_ar' => 'فرصة منجزة']);
    app(VolunteerOpportunities::class)->publish($done, userWithRole('volunteer_path_manager'));
    $application = app(VolunteerOpportunities::class)->apply($volunteer, $done->fresh());
    app(VolunteerOpportunities::class)->accept($application, userWithRole('volunteer_path_officer'));
    t494Opportunity($this->village, ['title_ar' => 'ملغاة مضت', 'status' => 'cancelled',
        'starts_at' => now()->subDays(5), 'ends_at' => now()->subDays(5)->addHour()]);

    $this->travelTo($done->ends_at->copy()->addHour());

    $hours = app(VolunteerOpportunities::class)->recordHours($application->fresh(), userWithRole('volunteer_path_officer'),
        $done->starts_at, $done->starts_at->copy()->addMinutes(150));
    app(VolunteerOpportunities::class)->reviewHours($hours, userWithRole('data_supervisor'), true);

    t494Campaign(['path' => 'volunteer', 'status' => 'funded', 'is_published' => true]);
    t494Campaign(['path' => 'volunteer', 'status' => 'completed', 'is_published' => true]);
    t494Campaign(['path' => 'volunteer', 'status' => 'active', 'is_published' => true]);
    t494Campaign(['status' => 'completed', 'is_published' => true]);
    // Funded, but never published: not one of the page's campaigns.
    t494Campaign(['path' => 'volunteer', 'status' => 'funded', 'is_published' => false]);

    $html = $this->get('/volunteer')->assertOk()->getContent();

    expect($html)->toMatch('/data-testid="volunteer-impact-volunteers">\s*<p[^>]*>\s*2\s*</')
        ->toMatch('/data-testid="volunteer-impact-hours">\s*<p[^>]*>\s*2\.5\s*</')
        ->toMatch('/data-testid="volunteer-impact-opportunities">\s*<p[^>]*>\s*1\s*</')
        ->toMatch('/data-testid="volunteer-impact-campaigns">\s*<p[^>]*>\s*2\s*</')
        ->not->toContain('ليلى المتطوعة')
        ->not->toContain('باسل المتطوع')
        ->not->toContain('منتظر القبول');
});

it('keeps «قيد التجهيز» working: the notice and the words, and no action button', function () {
    Features::put('volunteering', Features::ALL);
    $support = t494Campaign(['is_published' => true]);
    Setting::put('volunteer_support_campaign_id', $support->getKey());
    $this->page->update(['is_preparing' => true, 'body_ar' => 'نص الجمعية عن المسار.']);

    $this->get('/volunteer')->assertOk()
        ->assertSee('data-testid="page-preparing"', false)
        ->assertSee('نص الجمعية عن المسار.')
        ->assertSee(__('sanabel.volunteer_path.opportunities_title'))
        ->assertDontSee('data-testid="volunteer-register-button"', false)
        ->assertDontSee('data-testid="volunteer-support-button"', false)
        ->assertDontSee(route('volunteer.join'));
});

it('carries a «الدورات» section the content manager writes, and every part of the page in order', function () {
    $html = $this->get('/volunteer')->assertOk()->getContent();

    expect($html)->toContain('id="courses"')
        ->toContain('الدورات')
        ->toContain('dir="rtl"');

    $order = array_map(fn (string $id) => strpos($html, 'id="'.$id.'"'), ['register', 'opportunities', 'campaigns', 'courses', 'impact']);

    expect($order)->not->toContain(false)
        ->and($order)->toBe(collect($order)->sort()->values()->all());

    // Only this page: another intro page carries none of it.
    expect($this->get('/baraem')->getContent())->not->toContain('data-testid="volunteer-impact"');
});
