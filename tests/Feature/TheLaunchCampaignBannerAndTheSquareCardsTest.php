<?php

/*
 | T-495 — the association, 16 December: «بنر المسار التطوعي وأطلق حملتك
 | سيكون مثل المسار الصحي … وكذالك سفير سنابل وبراعم سنابل سيكونو مثل بنر
 | الهداية. بي نفس المقاس».
 */

use App\Filament\Resources\ContentCardResource\Pages\CreateContentCard;
use App\Models\ContentCard;
use App\Services\Features;
use Database\Seeders\HomePageSeeder;
use Database\Seeders\PrivacyPolicySeeder;
use Filament\Facades\Filament;
use Livewire\Livewire;

beforeEach(function () {
    seedCore();
    (new PrivacyPolicySeeder)->run();
    (new HomePageSeeder)->run();
});

function t495LaunchBanner(): ContentCard
{
    return ContentCard::where('block', 'launch_campaign_banner')->sole();
}

function t495Square(string $link): ContentCard
{
    return ContentCard::where('block', 'feature')->where('link', $link)->sole();
}

/** The «أطلق حملتك» band, from its opening tag to its close. */
function t495Section(string $html): string
{
    $start = strpos($html, 'id="launch-campaign"');

    return substr($html, $start, strpos($html, '</section>', $start) - $start);
}

it('keeps «أطلق حملتك» hidden until its picture is set, then draws it after the volunteer band with «اعرف أكثر» alone', function () {
    $card = t495LaunchBanner();

    expect($card->title_ar)->toBe('أطلق حملتك')
        ->and($card->body_ar)->not->toBeEmpty()
        ->and($card->link)->toBe('/launch-campaign')
        ->and($card->is_published)->toBeTrue()
        ->and($card->image)->toBeNull();

    expect($this->get('/')->assertOk()->getContent())->not->toContain('data-testid="launch-campaign-banner"');

    ContentCard::where('block', 'volunteer_banner')->sole()->update(['image' => 'images/banners/sharia.webp']);
    $card->update(['image' => 'images/home/medical.webp']);

    $html = $this->get('/')->assertOk()->getContent();
    $band = t495Section($html);

    expect($html)->toContain('data-testid="launch-campaign-banner"')
        ->and(strpos($html, 'id="volunteer"'))->toBeLessThan(strpos($html, 'id="launch-campaign"'))
        ->and(strpos($html, 'id="launch-campaign"'))->toBeLessThan(strpos($html, 'id="kifaya"'));

    expect($band)->toContain('أطلق حملتك')
        ->toContain($card->body_ar)
        ->toContain(asset('images/home/medical.webp'))
        ->toContain('href="/launch-campaign"')
        ->toContain(__('sanabel.public.launch_campaign_more'))
        ->and(substr_count($band, 'class="btn-'))->toBe(1);

    expect(__('sanabel.public.launch_campaign_more'))->toBe('اعرف أكثر');

    $this->get('/launch-campaign')->assertOk();
});

it('takes «أطلق حملتك» off the page when the campaigns door closes, wherever the row points', function () {
    t495LaunchBanner()->update(['image' => 'images/home/medical.webp', 'link' => '/about']);

    $this->get('/')->assertOk()->assertSee('data-testid="launch-campaign-banner"', false);

    Features::put('campaigns', Features::OFF);

    $this->get('/')->assertOk()->assertDontSee('data-testid="launch-campaign-banner"', false);

    t495LaunchBanner()->update(['link' => '/launch-campaign']);

    $this->get('/')->assertOk()->assertDontSee('data-testid="launch-campaign-banner"', false);
});

it('asks for the health path banner\'s size on both wide bands, and a square on the square cards', function () {
    $this->actingAs(userWithRole('content_manager'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    $helpFor = fn (string $block) => Livewire::test(CreateContentCard::class)
        ->fillForm(['block' => $block])
        ->instance()->form->getComponent('data.image')?->getHelperText();

    expect(__('sanabel.content_card.image_help_wide'))->toContain('١٦٠٠×٦٤٠')->toContain('٥:٢')
        ->and(__('sanabel.content_card.image_help'))->toContain('١٠٠٠×١٠٠٠');

    expect($helpFor('launch_campaign_banner'))->toBe(__('sanabel.content_card.image_help_wide'))
        ->and($helpFor('volunteer_banner'))->toBe(__('sanabel.content_card.image_help_wide'))
        ->and($helpFor('feature'))->toBe(__('sanabel.content_card.image_help'));

    expect(__('sanabel.content_card.blocks.launch_campaign_banner'))
        ->not->toBe('sanabel.content_card.blocks.launch_campaign_banner');
});

it('seeds the ambassador and Baraem squares hidden and pictureless, after the gift', function () {
    $gift = ContentCard::where('block', 'feature')->where('title_ar', 'هدية')->sole();
    $ambassador = t495Square('/ambassador');
    $baraem = t495Square('/baraem');

    expect($ambassador->title_ar)->toBe('سفير سنابل الوفاء')
        ->and($baraem->title_ar)->toBe('براعم سنابل الوفاء');

    foreach ([$ambassador, $baraem] as $card) {
        expect($card->is_published)->toBeFalse()
            ->and($card->image)->toBeNull()
            ->and($card->sort_order)->toBeGreaterThan($gift->sort_order);
    }

    expect($ambassador->sort_order)->toBeLessThan($baraem->sort_order);

    // Hidden: neither a picture nor the coloured stand-in a pictureless card draws.
    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->not->toContain('alt="سفير سنابل الوفاء')
        ->not->toContain('alt="براعم سنابل الوفاء')
        ->and(substr_count($html, 'aspect-square w-full'))->toBe(2);

    // Published without a picture, a square draws its coloured stand-in:
    // which is why the two wait unpublished.
    $ambassador->update(['is_published' => true]);

    expect(substr_count($this->get('/')->getContent(), 'flex aspect-square w-full'))->toBe(1);

    // Picture uploaded and published: four squares, two to a row.
    $ambassador->update(['image' => 'images/home/medical.webp']);
    $baraem->update(['image' => 'images/home/home-repair.webp', 'is_published' => true]);

    $html = $this->get('/')->assertOk()->getContent();

    expect(substr_count($html, 'aspect-square w-full object-cover'))->toBe(4)
        ->and(substr_count($html, 'flex aspect-square w-full'))->toBe(0)
        ->and($html)->toContain('grid grid-cols-2 gap-3')
        ->toContain(asset('images/home/medical.webp'))
        ->toContain(asset('images/home/home-repair.webp'))
        ->toContain('alt="سفير سنابل الوفاء — ')
        ->and(strpos($html, 'alt="هدية'))->toBeLessThan(strpos($html, 'alt="سفير سنابل الوفاء'))
        ->and(strpos($html, 'alt="سفير سنابل الوفاء'))->toBeLessThan(strpos($html, 'alt="براعم سنابل الوفاء'));
});

it('lets the content manager add a square card from the panel, drawn beside the others', function () {
    $this->actingAs(userWithRole('content_manager'));
    Filament::setCurrentPanel(Filament::getPanel('admin'));

    Livewire::test(CreateContentCard::class)
        ->fillForm([
            'block' => 'feature',
            'title_ar' => 'بطاقة مربعة ثالثة',
            'link' => '/about',
            'is_published' => true,
            'sort_order' => 9,
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    expect(ContentCard::where('block', 'feature')->where('title_ar', 'بطاقة مربعة ثالثة')->sole()->is_published)->toBeTrue();

    $this->get('/')->assertOk()->assertSee('بطاقة مربعة ثالثة');
});

it('seeds once: run again, it adds nothing and leaves a deleted row deleted', function () {
    $migration = require database_path('migrations/2026_12_16_120000_the_launch_campaign_banner_and_the_two_square_cards.php');

    t495Square('/ambassador')->delete();
    t495LaunchBanner()->update(['title_ar' => 'أطلق حملتك الآن']);

    $migration->up();
    $migration->up();

    expect(ContentCard::withTrashed()->where('block', 'launch_campaign_banner')->count())->toBe(1)
        ->and(t495LaunchBanner()->title_ar)->toBe('أطلق حملتك الآن')
        ->and(ContentCard::withTrashed()->where('block', 'feature')->where('link', '/ambassador')->count())->toBe(1)
        ->and(ContentCard::where('block', 'feature')->where('link', '/ambassador')->exists())->toBeFalse()
        ->and(ContentCard::withTrashed()->where('block', 'feature')->where('link', '/baraem')->count())->toBe(1);
});
