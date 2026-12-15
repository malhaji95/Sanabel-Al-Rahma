<?php

use App\Models\Donation;
use App\Models\Donor;
use App\Models\User;
use Database\Seeders\HomePageSeeder;
use Illuminate\Support\Facades\Hash;

/*
 | T-337 — «احتاج ان يتم اتاحة انشاء حساب للمتبرع من الواجهة بحيث يقدر يسجل
 | دخول عليه ويتابع تبرعاته حاليا يوجد فقط خيار تسجيل الدخول بدون تسجيل حساب
 | جديد», 2 December.
 */

beforeEach(function () {
    seedCore();
    $this->seed(HomePageSeeder::class);

    $this->form = [
        'name' => 'عدنان الحوراني',
        'email' => 'adnan@example.test',
        'phone' => '0931234567',
        'password' => 'كلمةمرورطويلة1',
        'password_confirmation' => 'كلمةمرورطويلة1',
    ];
});

it('makes a donor account and signs them in on it', function () {
    $this->post('/register', $this->form)->assertRedirect(route('donor.portal'));

    $user = User::query()->where('email', 'adnan@example.test')->sole();

    expect($user->role->key)->toBe('donor')
        ->and($user->is_active)->toBeTrue()
        ->and($user->donor)->not->toBeNull()
        ->and($user->donor->name_ar)->toBe('عدنان الحوراني');

    $this->assertAuthenticatedAs($user);

    // The password is stored hashed and once: the model's cast does not hash a
    // hash again, and a plain string here would let anybody in with the hash.
    expect($user->password)->not->toBe('كلمةمرورطويلة1')
        ->and(Hash::check('كلمةمرورطويلة1', $user->password))->toBeTrue();
});

it('gives them back the giving they did as a guest', function () {
    // The row T-108 makes for a visitor who leaves a telephone number.
    $guest = Donor::create([
        'name_ar' => 'عدنان',
        'phone_encrypted' => '0931234567',
        'phone_hash' => Donor::hashPhone('0931234567'),
    ]);

    $this->post('/register', $this->form)->assertRedirect(route('donor.portal'));

    $user = User::query()->where('email', 'adnan@example.test')->sole();

    expect($guest->refresh()->user_id)->toBe($user->id)
        ->and($user->donor->id)->toBe($guest->id)
        // One row, not two: the point of matching on the number at all.
        ->and(Donor::query()->where('phone_hash', Donor::hashPhone('0931234567'))->count())->toBe(1);
});

it('refuses a number that already belongs to an account', function () {
    $other = userWithRole('donor', ['email' => 'other@example.test']);
    Donor::create([
        'user_id' => $other->id,
        'name_ar' => 'صاحب الرقم',
        'phone_hash' => Donor::hashPhone('0931234567'),
    ]);

    $this->post('/register', $this->form)
        ->assertSessionHasErrors('phone');

    // And nothing of the attempt survives: no account, no row.
    expect(User::query()->where('email', 'adnan@example.test')->exists())->toBeFalse();
    $this->assertGuest();
});

it('refuses an address already in use, and says so', function () {
    userWithRole('donor', ['email' => 'adnan@example.test']);

    $this->post('/register', $this->form)->assertSessionHasErrors('email');

    $this->assertGuest();
});

it('refuses a password that is not confirmed, or too short', function () {
    $this->post('/register', [...$this->form, 'password_confirmation' => 'شيء آخر'])
        ->assertSessionHasErrors('password');

    $this->post('/register', [...$this->form, 'password' => 'قصيرة', 'password_confirmation' => 'قصيرة'])
        ->assertSessionHasErrors('password');

    expect(User::query()->where('email', 'adnan@example.test')->exists())->toBeFalse();
});

it('asks for ten digits and nothing shorter', function () {
    $this->post('/register', [...$this->form, 'phone' => '09312'])
        ->assertSessionHasErrors('phone');

    expect(Donor::query()->count())->toBe(0);
});

/*
 | T-464 — the phone field opens on «+963 ». A box left on the code alone is an
 | empty box: refused as a required field left empty, not kept as a donor
 | keyed on «963» that refuses everybody after them as «already taken».
 */
it('refuses a box holding nothing but the country code as an empty phone', function () {
    $this->post('/register', [...$this->form, 'phone' => '+963 '])
        ->assertSessionHasErrors(['phone' => __('validation.required', ['attribute' => 'phone'])]);

    expect(User::query()->where('email', 'adnan@example.test')->exists())->toBeFalse()
        ->and(Donor::query()->count())->toBe(0);
    $this->assertGuest();

    $this->post('/register', [...$this->form, 'phone' => '+963 997365303'])
        ->assertSessionHasNoErrors()
        ->assertRedirect(route('donor.portal'));

    expect(User::query()->where('email', 'adnan@example.test')->sole()->donor->phone_hash)
        ->toBe(Donor::hashPhone('963997365303'));
});

it('offers the two pages to each other, and says the reason it refused', function () {
    $this->get('/register')->assertOk()
        ->assertSee(__('sanabel.auth.register_title'))
        ->assertSee(route('login'))
        ->assertSee(__('sanabel.auth.phone_help'));

    $this->get('/login')->assertOk()->assertSee(route('register'));

    // T-335's rule reaches the login form too: the reason is read at the top.
    $this->post('/login', ['email' => 'nobody@example.test', 'password' => 'خطأ'])
        ->assertSessionHasErrors('email');

    $this->followingRedirects()
        ->post('/login', ['email' => 'nobody@example.test', 'password' => 'خطأ'])
        ->assertSee(__('sanabel.auth.failed'));
});

it('keeps a registered donor out of the panels', function () {
    $this->post('/register', $this->form);

    $user = User::query()->where('email', 'adnan@example.test')->sole();

    // A public form that creates accounts must not be a door into the panel.
    $this->actingAs($user)->get('/admin')->assertForbidden();
});

it('shows the donations on the portal the moment the account exists', function () {
    $guest = Donor::create([
        'name_ar' => 'عدنان',
        'phone_hash' => Donor::hashPhone('0931234567'),
    ]);

    $donation = Donation::factory()->create([
        'donor_id' => $guest->id,
        'status' => 'verified',
    ]);

    $this->post('/register', $this->form);

    $user = User::query()->where('email', 'adnan@example.test')->sole();

    $this->actingAs($user)->get(route('donor.portal'))
        ->assertOk()
        ->assertSee($donation->transaction_ref);
});
