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

    expect($limits)->toBe([
        'unsent_families' => 25,
        'warn_at' => 20,
        'keep_unsent_days' => 7,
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
