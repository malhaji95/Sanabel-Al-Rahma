<?php

/*
 | T-348 — the rules the association fixed on 3 December for a telephone
 | carried into a village.
 |
 | The queue itself lives in IndexedDB behind the browser's own cryptography,
 | and none of that exists in PHP: `scripts/field-queue-check.cjs` drives a
 | real browser and proves the behaviour, exactly as
 | `scripts/basket-race-check.php` proves what the suite cannot hold.
 |
 | What belongs here is the other half — that the numbers the application obeys
 | are the association's numbers, and that they reach the device. Code that
 | works perfectly to the wrong limit is code that works perfectly and is
 | wrong.
 */

beforeEach(function () {
    seedCore();
});

it('holds the association’s numbers and not somebody’s guess', function () {
    expect(config('sanabel.field.unsent_families'))->toBe(25)
        ->and(config('sanabel.field.warn_at'))->toBe(20)
        ->and(config('sanabel.field.keep_unsent_days'))->toBe(7);

    // The warning has to come before the refusal, or it is not a warning.
    expect(config('sanabel.field.warn_at'))
        ->toBeLessThan(config('sanabel.field.unsent_families'));
});

it('sends those numbers to the device, so the application holds no second copy', function () {
    $delegate = userWithRole('delegate', ['region_id' => regionWithRates()->id]);

    $limits = $this->actingAs($delegate, 'sanctum')
        ->getJson('/api/field/form')
        ->assertOk()
        ->json('limits');

    // The whole list, so a number added here is a number somebody decided to
    // let a telephone obey.
    expect($limits)->toBe([
        'unsent_families' => 25,
        'warn_at' => 20,
        'keep_unsent_days' => 7,
        // T-354 — the papers photographed in the house.
        'attachments_per_family' => 6,
        // T-400 — ثلاثةُ أضعافِ ما كان, ومعه ما يُصغّرُ به الجهازُ الصورة.
        'attachment_max_bytes' => 6 * 1024 * 1024,
        'attachment_long_edge' => 1600,
        'attachment_quality' => 0.72,
        // T-410 — الأوراقُ تخرجُ على أيِّ شبكة: الثمنُ زالَ بعدَ T-400, وبوّابةُ
        // الواي فاي لم تكنْ تعملُ أصلاً على آيفون.
        'attachments_wifi_only' => false,
    ]);
});

it('lets the association change them without a deploy', function () {
    // Region names, reference amounts and weights are data (rule 5), and so is
    // what a telephone may hold: a delegate on a worse connection is an
    // environment variable, not a release.
    withEnv([
        'SANABEL_FIELD_UNSENT' => '40',
        'SANABEL_FIELD_KEEP_DAYS' => '3',
    ], function () {
        // Read from the file rather than from `config()`: the container
        // resolved its copy when the application booted, and the claim here is
        // that the file asks the environment at all.
        $fresh = require base_path('config/sanabel.php');

        expect((int) $fresh['field']['unsent_families'])->toBe(40)
            ->and((int) $fresh['field']['keep_unsent_days'])->toBe(3);
    });
});

it('ships the field application with the page that needs it', function () {
    $delegate = userWithRole('delegate', ['region_id' => regionWithRates()->id]);

    $html = $this->actingAs($delegate)->get('/field')->assertOk()->getContent();

    // Without the module there is no queue, no sealing and no wipe on signing
    // out — the page would look right and hold nothing.
    // Vite rewrites the name, so the built asset is what the page must carry.
    expect($html)->toMatch('#/build/assets/field-[A-Za-z0-9_-]+\.js#');
});

/*
 | T-350 — the renderer, and the one thing about it that only the live site
 | would have caught.
 */

it('asks for a referrer on the one request that needs it', function () {
    $delegate = userWithRole('delegate', ['region_id' => regionWithRates()->id]);

    $html = $this->actingAs($delegate)->get('/field')->assertOk()->getContent();

    /*
     | This application sends `Referrer-Policy: no-referrer` on every response,
     | so a browser attaches no `Referer` to anything — and Sanctum decides a
     | request comes from our own front end by reading `Referer` or `Origin`.
     | A browser sends `Origin` on a POST and not on a same-origin GET, so the
     | queue's POST authenticates and this GET answered 401 for ever.
     |
     | Only on the live site: the suite calls the route directly, where no
     | header policy applies, and every test of it passed throughout.
     */
    expect($html)->toContain("referrerPolicy: 'same-origin'");
});

it('still refuses to leak a referrer to anybody else', function () {
    $delegate = userWithRole('delegate', ['region_id' => regionWithRates()->id]);

    // The document's policy is untouched; one request asks for an exception
    // to itself.
    $this->actingAs($delegate)->get('/field')
        ->assertHeader('Referrer-Policy', 'no-referrer');
});

it('draws the file from the schema and names no field itself', function () {
    $delegate = userWithRole('delegate', ['region_id' => regionWithRates()->id]);

    $html = $this->actingAs($delegate)->get('/field')->assertOk()->getContent();

    expect($html)->toContain('data-testid="family-form"');

    /*
     | The renderer walks the schema. If a field name ever appears in the
     | markup, somebody has started writing the study out by hand, and the
     | copy that drifts is the one a delegate holds in a village.
     */
    $partial = file_get_contents(resource_path('views/field/_family-form.blade.php'));

    foreach (['first_name', 'national_id_encrypted', 'monthly_rent', 'severity_band'] as $field) {
        expect($partial)->not->toContain("'{$field}'");
    }
});
