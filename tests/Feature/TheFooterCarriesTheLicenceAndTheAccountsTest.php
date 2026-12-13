<?php

use App\Models\Setting;

/*
 | T-408 — «حبيبنا نحتاج أضافة أسفل الصفحة: ترخيص سنابل الوفاء» and «نحتاج
 | علامتهم وعند الضغط عليهم يذهب إلى هناك … كذالك أضافة باقي المنصات مشان بس
 | نعمل حساب يتم أضافتهم يكونو جاهزين ضمن النظام من داخل مو خارجي»,
 | 12 December.
 |
 | The footer refused the circles for a reason it wrote down: nothing in the
 | system held the association's own accounts, and an icon leading nowhere is
 | worse than no icon. Both halves are answered — the addresses are rows the
 | association types on the settings screen, and a row they have not typed
 | still draws nothing at all.
 */

beforeEach(function () {
    seedCore();
});

// T-439 — the values sit in <bdi> inside the sentence, so it is read as
// text, the way a person reads it.
it('closes the page with the licence the association was granted', function () {
    $text = strip_tags($this->get('/')->assertOk()->getContent());

    expect($text)
        ->toContain(Setting::value('association_legal_name', config('sanabel.setting_defaults.association_legal_name')))
        ->toContain(__('sanabel.public.licence_line', [
            'name' => config('sanabel.setting_defaults.association_legal_name'),
            'licence' => config('sanabel.setting_defaults.association_licence_no'),
            'date' => config('sanabel.setting_defaults.association_licence_date'),
        ]));
});

it('reads the name and the number from the settings screen, not from the page', function () {
    Setting::put('association_legal_name', 'جمعية أخرى');
    Setting::put('association_licence_no', '999/س');

    $text = strip_tags($this->get('/')->assertOk()->getContent());

    expect($text)->toContain('جمعية أخرى')
        ->toContain(__('sanabel.public.licence_line', [
            'name' => 'جمعية أخرى',
            'licence' => '999/س',
            'date' => config('sanabel.setting_defaults.association_licence_date'),
        ]));
});

it('draws a circle for every account that exists, leading where it says', function () {
    $html = $this->get('/')->assertOk()->getContent();

    foreach (['facebook', 'instagram'] as $platform) {
        $url = config('sanabel.setting_defaults.social_'.$platform);

        expect($url)->not->toBeEmpty()
            ->and($html)->toContain('href="'.$url.'"')
            // Named for a reader who cannot see the circle.
            ->and($html)->toContain(__('sanabel.social.'.$platform));
    }

    // Opened in its own tab, and never handed this page's session on.
    expect($html)->toContain('rel="noopener noreferrer"');
});

it('draws nothing for a platform with no account yet', function () {
    $html = $this->get('/')->assertOk()->getContent();

    foreach (['x', 'youtube', 'whatsapp', 'snapchat'] as $platform) {
        expect(config('sanabel.setting_defaults.social_'.$platform))->toBe('')
            ->and($html)->not->toContain(__('sanabel.social.'.$platform));
    }
});

it('draws a circle the day the association types its address', function () {
    Setting::put('social_youtube', 'https://www.youtube.com/@sanabel');

    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->toContain('https://www.youtube.com/@sanabel')
        ->toContain(__('sanabel.social.youtube'));
});

it('refuses a row that is not an address a browser will follow', function () {
    // A handle rather than an address would otherwise be hung on the page as
    // a link to a path on this site: a broken circle wearing their name.
    Setting::put('social_snapchat', 'sanabelalwafa82');

    $html = $this->get('/')->assertOk()->getContent();

    expect($html)->not->toContain(__('sanabel.social.snapchat'));
});
