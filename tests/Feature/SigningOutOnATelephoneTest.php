<?php

use Database\Seeders\HomePageSeeder;

/*
 | T-336 — «انا مسجل دخول على الموبايل كمدير من الواجهة كيف اقدر اسجل خروج؟»,
 | 2 December.
 |
 | He could not. T-327 moved the account menu behind `sm:` and left the note
 | that the account is reached from the bottom bar's «حسابي» — but that row
 | leads to the donor page, and the only button on the public site that ends a
 | session lives inside the menu that was hidden. The same component holds the
 | «تسجيل الدخول» button, so a telephone had no way in either.
 |
 | This test is the record of both rows, so the drawer cannot lose them again.
 */

beforeEach(function () {
    seedCore();
    $this->seed(HomePageSeeder::class);
});

it('puts a way out in the drawer for somebody who is signed in', function () {
    $this->actingAs(userWithRole('executive_director'));

    $html = $this->get('/')->assertOk()->getContent();

    $drawer = strpos($html, 'data-testid="drawer-account"');
    expect($drawer)->not->toBeFalse('the drawer carries no account section');

    // The form is inside that section and not merely somewhere on the page:
    // the hidden account menu has one of its own, further up.
    $section = substr($html, $drawer);
    expect($section)->toContain(route('logout'))
        ->and($section)->toContain(__('sanabel.public.logout_full'));
});

it('puts a way in for a visitor who is not', function () {
    $html = $this->get('/')->assertOk()->getContent();

    $section = substr($html, (int) strpos($html, 'data-testid="drawer-account"'));

    expect($section)->toContain(route('login'))
        ->and($section)->toContain(__('sanabel.public.login'))
        // A guest is offered no way out of a session they do not have.
        ->and(substr_count($html, 'action="'.route('logout').'"'))->toBe(0);
});

it('shows the drawer rows only where the bar cannot', function () {
    $this->actingAs(userWithRole('executive_director'));

    $html = $this->get('/')->assertOk()->getContent();
    $section = substr($html, (int) strpos($html, 'data-testid="drawer-account"'));

    // `sm:hidden` on the section, the same fence the scheme switch sits behind
    // since T-328: from `sm` upwards the bar carries the account menu itself,
    // and two ways out on one screen is one too many.
    // The class sits on the same tag, just before the marker.
    $at = (int) strpos($html, 'data-testid="drawer-account"');
    expect(substr($html, $at - 200, 200))->toContain('sm:hidden');

    // Which leaves exactly two on the document: the bar's and the drawer's.
    expect(substr_count($html, 'action="'.route('logout').'"'))->toBe(2);
});

it('names the account whose session it would end', function () {
    $user = userWithRole('executive_director', ['name' => 'سلمى الحوراني']);
    $this->actingAs($user);

    $html = $this->get('/')->assertOk()->getContent();
    $section = substr($html, (int) strpos($html, 'data-testid="drawer-account"'));

    // A borrowed telephone shows whose account is open before it is closed,
    // which is what T-137 asked of the menu in the bar.
    expect($section)->toContain('سلمى الحوراني');
});
