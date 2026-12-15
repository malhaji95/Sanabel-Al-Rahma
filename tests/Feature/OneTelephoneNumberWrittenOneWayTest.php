<?php

use App\Livewire\GeneralDonation;
use App\Models\Donor;
use App\Models\GiftCard;
use App\Models\User;
use App\Services\CallingCodes;
use App\Services\IdentityFormat;
use Database\Seeders\HomePageSeeder;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;

/*
 | T-339 — «رقم الجوال لازم يكون فيه مفتاح الدولة والرقم حتى ما يصير تعارض»,
 | 3 December.
 |
 | The donation forms took ten local digits and nothing else, so two donors in
 | two countries who happen to share ten digits were one row with both their
 | gifts on it. The number now carries its country everywhere it is read.
 */

beforeEach(function () {
    seedCore();
    $this->seed(HomePageSeeder::class);
});

it('writes one number one way, however it was typed', function () {
    $spellings = [
        '0931234567',
        '+963 931 234 567',
        '00963931234567',
        '963931234567',
        '٠٩٣١٢٣٤٥٦٧',
    ];

    foreach ($spellings as $typed) {
        expect(IdentityFormat::msisdn($typed))->toBe('963931234567', "spelling: {$typed}");
    }
});

it('keeps two countries apart on the same ten digits', function () {
    // The defect itself: both of these used to hash the same.
    expect(Donor::hashPhone('0791234567'))
        ->not->toBe(Donor::hashPhone('+962 79 123 4567'));

    // And the Syrian reading of it is what the bare local number means here.
    expect(Donor::hashPhone('0791234567'))->toBe(Donor::hashPhone('+963791234567'));
});

it('reads the longest country code, not the first that fits', function () {
    /*
     | No two codes in `config/countries.php` nest today — every +1 country is
     | written +1 there. But that file is data the association edits, and the
     | day somebody writes Trinidad as +1868 the rule has to already be right,
     | because reading +1 off a Trinidadian number makes it American.
     |
     | So the rule is shown against a list that does nest, and the shipped
     | list is checked for what it actually holds.
     */
    config(['countries' => ['US' => '+1', 'TT' => '+1868', 'SY' => '+963']]);

    $stub = new CallingCodes;

    expect($stub->dialOf('18687654321'))->toBe('1868')
        ->and($stub->dialOf('12125551234'))->toBe('1');
});

it('places a number against the list the association ships', function () {
    $codes = app(CallingCodes::class);

    expect($codes->dialOf('963931234567'))->toBe('963')
        ->and($codes->dialOf('962791234567'))->toBe('962')
        // No country dials 0, so a number that begins with one was never
        // written in full and is refused rather than guessed at.
        ->and($codes->dialOf('00000000'))->toBeNull();
});

it('re-hashes the rows that were written under the old rule', function () {
    // A row exactly as T-108 would have left it: hashed from bare digits.
    $old = Donor::create(['name_ar' => 'متبرع قديم', 'phone_encrypted' => '0931234567']);

    DB::table('donors')->where('id', $old->id)->update([
        'phone_hash' => hash_hmac('sha256', '0931234567', (string) config('app.key')),
    ]);

    expect($old->fresh()->phone_hash)->not->toBe(Donor::hashPhone('0931234567'));

    // RefreshDatabase has already recorded this migration, so `migrate` would
    // skip it. The class is what is under test; it is run directly.
    (require base_path('database/migrations/2026_12_03_000000_one_telephone_number_written_one_way.php'))->up();

    // Which is the whole point: the donor can now be found by their number.
    expect($old->fresh()->phone_hash)->toBe(Donor::hashPhone('+963 931 234 567'));
});

it('finds the guest row when a donor registers with the code written out', function () {
    $guest = Donor::create([
        'name_ar' => 'عدنان',
        'phone_encrypted' => '0931234567',
        'phone_hash' => Donor::hashPhone('0931234567'),
    ]);

    $this->post('/register', [
        'name' => 'عدنان الحوراني',
        'email' => 'adnan@example.test',
        // Typed in full this time, which is what the new field asks for.
        'phone' => '+963 931 234 567',
        'password' => 'كلمةمرورطويلة1',
        'password_confirmation' => 'كلمةمرورطويلة1',
    ])->assertRedirect(route('donor.portal'));

    $user = User::query()->where('email', 'adnan@example.test')->sole();

    expect($guest->refresh()->user_id)->toBe($user->id)
        ->and(Donor::query()->count())->toBe(1);
});

it('refuses a number with no country anybody knows', function () {
    $this->post('/register', [
        'name' => 'عدنان',
        'email' => 'adnan@example.test',
        'phone' => '+000 12 345 678',
        'password' => 'كلمةمرورطويلة1',
        'password_confirmation' => 'كلمةمرورطويلة1',
    ])->assertSessionHasErrors('phone');

    $this->post('/register', [
        'name' => 'عدنان',
        'email' => 'adnan@example.test',
        'phone' => '0931',
        'password' => 'كلمةمرورطويلة1',
        'password_confirmation' => 'كلمةمرورطويلة1',
    ])->assertSessionHasErrors('phone');

    expect(User::query()->where('email', 'adnan@example.test')->exists())->toBeFalse();
});

it('takes a foreign number on the donation form, and keeps it its own row', function () {
    Livewire::test(GeneralDonation::class)
        ->set('name', 'متبرع من عمّان')
        ->set('phone', '+962 79 123 4567')
        ->set('amount', 50000)
        ->set('transactionRef', 'JO-'.uniqid())
        ->call('record')
        ->assertHasNoErrors('phone');

    Livewire::test(GeneralDonation::class)
        ->set('name', 'متبرع من درعا')
        ->set('phone', '0791234567')
        ->set('amount', 50000)
        ->set('transactionRef', 'SY-'.uniqid())
        ->call('record')
        ->assertHasNoErrors('phone');

    // Two people, two rows. Before T-339 this was one row with both gifts.
    expect(Donor::query()->count())->toBe(2);
});

it('offers the country list beside every number the donor types', function () {
    $this->get('/register')->assertOk()->assertSee('role="listbox"', false);
    $this->get('/donate')->assertOk()->assertSee('role="listbox"', false);
    // The gift page draws nothing to choose from until the association has
    // published a design, and says so instead.
    GiftCard::factory()->create(['name_ar' => 'تصميم العيد']);

    $this->get('/gift')->assertOk()->assertSee('role="listbox"', false);
});

it('puts the one door in on the bar, under the name the association gave it', function () {
    // T-430 — the bar's «تسجيل الدخول» row, which took the place of T-339's
    // «تسجيل دخول/حساب جديد» on 13 December; the door behind it is the same.
    $html = $this->get('/')->assertOk()->getContent();
    $from = (int) strpos($html, 'data-testid="nav-bar"');
    $bar = substr($html, $from, (int) strpos($html, 'data-testid="drawer-nav"') - $from);

    expect($bar)->toContain('href="'.route('login').'"')
        ->and($bar)->toContain('تسجيل الدخول');
});

it('shows an example without a country code, since the field writes one itself', function () {
    /*
     | T-393 — الحقلُ يكتبُ «‎+963» داخلَ نفسِه عندَ أوّلِ لمسة (T-368), فمثالٌ
     | يحملُ مفتاحاً ثانياً فوقَ مفتاحٍ مكتوبٍ أصلاً يُقرأُ كأنّه جزءٌ من الرقمِ
     | المطلوب.
     */
    $drawn = Blade::render('<x-phone-field name="phone" />');

    expect($drawn)->toContain('placeholder="931 234 567"')
        ->and($drawn)->not->toContain('placeholder="+');
});
