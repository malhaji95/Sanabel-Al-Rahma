<?php

use App\Livewire\AddToBasket;
use App\Models\Donor;

/*
 | T-382 — «عند ادخال التبرع يجب اعطائه تنبيه ان يقوم بالتسجيل من أجل اكمال
 | عملية التبرع», 8 December, filmed on the front page.
 |
 | What the giving box said to an account holding no donor record was «هذا
 | الحساب ليس حساب متبرع». True, and a dead end: it names a state and no way
 | out of it, to somebody who has already typed an amount and pressed the
 | button.
 |
 | And it cannot simply say «سجّل». `/register` sits behind the `guest`
 | middleware, so every account that reaches this line is turned away from it.
 | The way on that actually works is the donation page, which takes anybody
 | and which has carried the file number since T-370 — so the money is still
 | tracked against this family.
 */

beforeEach(function () {
    seedCore();
    $this->case = publishedCase(regionWithRates());
});

/** The giving box as this account sees it, after pressing «إضافة». */
function theBoxFor($user, string $file)
{
    // Signed in before the component is mounted: a late actingAs leaves the
    // box built for nobody.
    return Livewire\Livewire::actingAs($user)
        ->test(AddToBasket::class, ['fileNumber' => $file, 'remaining' => 50_000])
        ->set('amount', 100)
        ->call('add');
}

it('tells an account with no donor record where it can still give', function () {
    $staff = userWithRole('admin');

    theBoxFor($staff, $this->case->file_number)
        ->assertSet('noticeHref', route('donate.general', ['case' => $this->case->file_number]))
        ->assertSee(__('sanabel.public.donate_for_this_file'));
});

it('carries this family to that page, not the general fund', function () {
    // The whole point of offering it: what is given there is still counted
    // against this file.
    $staff = userWithRole('admin');

    $href = theBoxFor($staff, $this->case->file_number)->get('noticeHref');

    expect($href)->toContain('case='.$this->case->file_number);
});

it('does not send them to a door that is shut to them', function () {
    /*
     | `/register` is behind `guest`. A notice telling a signed-in account to
     | register is a notice pointing at a redirect.
     */
    $staff = userWithRole('admin');

    $href = theBoxFor($staff, $this->case->file_number)->get('noticeHref');

    expect($href)->not->toContain('/register');
});

it('offers no way on where the refusal has none', function () {
    // T-220 — a household is refused outright, and there is no other door to
    // show it.
    $family = userWithRole('beneficiary');
    $this->case->forceFill(['user_id' => $family->getKey()])->save();

    theBoxFor($family, $this->case->file_number)
        ->assertSet('noticeHref', null)
        ->assertSee(__('sanabel.public.family_may_not_give'));
});

it('leaves a real donor’s basket exactly as it was', function () {
    $donor = userWithRole('donor');
    Donor::create(['user_id' => $donor->getKey(), 'name_ar' => 'متبرع', 'email' => 'd@example.test']);

    theBoxFor($donor, $this->case->file_number)
        ->assertSet('noticeHref', null)
        ->assertSet('added', true);
});
