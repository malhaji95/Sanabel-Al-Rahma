<?php

/*
 | T-329 — «هل متأكد هي الرسالة عم تظهر؟», 29 November.
 |
 | It was not. The field app has been installable since T-14, but nothing in it
 | ever said so, and no browser can be relied on to say so either: Safari never
 | offers, and Chrome decides for itself. A delegate could carry the phone for
 | weeks and never learn the app can live on the home screen — and the app only
 | works offline once it has been opened with a network at least once.
 |
 | The sign-in page was the second half of it. The manifest claimed `/field` as
 | its scope, and /login sits outside that, so an installed app dropped out of
 | its own window the moment a session expired.
 */

it('asks the delegate to install the app, and says how on a phone that never offers', function () {
    seedCore();
    $delegate = userWithRole('delegate');

    $page = $this->actingAs($delegate)->get(route('field'));

    $page->assertOk()
        ->assertSee('data-testid="install-card"', false)
        ->assertSee(__('sanabel.field.install_title'))
        ->assertSee(__('sanabel.field.install_now'))
        // iOS offers no prompt at all, so the two steps are written out.
        ->assertSee(__('sanabel.field.install_ios_help'))
        ->assertSee(__('sanabel.field.install_later'));
});

it('keeps signing in inside the installed app', function () {
    $this->get(route('field.manifest'))
        ->assertOk()
        ->assertHeader('content-type', 'application/manifest+json');

    $manifest = json_decode(file_get_contents(public_path('field-manifest.json')), true);

    // /login is not under /field: a narrower scope drops the delegate out of
    // the app window at the one moment they are most likely to give up.
    expect($manifest['scope'])->toBe('/')
        ->and($manifest['start_url'])->toBe('/field')
        ->and($manifest['display'])->toBe('standalone');

    $sizes = collect($manifest['icons'])->pluck('sizes')->unique()->values()->all();

    // Below both of these a browser refuses to call the app installable.
    expect($sizes)->toContain('192x192')->toContain('512x512');
});
