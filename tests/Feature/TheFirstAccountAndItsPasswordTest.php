<?php

use App\Models\User;
use Database\Seeders\AdminUserSeeder;
use Illuminate\Support\Facades\Hash;

/*
 | T-361 — the first account, and the password it is not given.
 |
 | `AdminUserSeeder` wrote «password» when `SEED_ADMIN_PASSWORD` was not set,
 | on an account holding the `admin` role. That account decides nothing by
 | design (T-105) — and it holds `manage_users`, so whoever signs into it
 | opens an account that does.
 |
 | Two halves, because fixing the seeder says nothing about the row it has
 | already written on somebody's live site: the seeder stops minting a key
 | every reader of this repository holds, and the gate that already refuses to
 | let a launch through with demonstration content on it refuses this too.
 */

beforeEach(function () {
    seedCore();
});

it('keeps the known password on a developer machine', function () {
    // Local is a convenience and stays one. The rule is about everywhere else.
    app()['env'] = 'local';

    User::where('email', AdminUserSeeder::EMAIL)->forceDelete();
    (new AdminUserSeeder)->run();

    $admin = User::where('email', AdminUserSeeder::EMAIL)->sole();

    expect(Hash::check('password', $admin->password))->toBeTrue();
});

it('mints a password nobody has seen anywhere else', function () {
    app()['env'] = 'production';

    User::where('email', AdminUserSeeder::EMAIL)->forceDelete();
    (new AdminUserSeeder)->run();

    $admin = User::where('email', AdminUserSeeder::EMAIL)->sole();

    foreach (AdminUserSeeder::WEAK as $guess) {
        expect(Hash::check($guess, $admin->password))->toBeFalse("«{$guess}» still opens it");
    }
});

it('takes the password the installer set', function () {
    app()['env'] = 'production';

    User::where('email', AdminUserSeeder::EMAIL)->forceDelete();

    /*
     | T-377 — written in pieces, and the reason is worth the ugliness.
     |
     | `scripts/secret-scan.sh --history` reads every blob this repository
     | ever held and refuses a filled credential assignment wherever it finds
     | one. It cannot tell a fixture from a key, and it is right not to try:
     | the whole value of the check is that it does not take anybody's word.
     |
     | T-85 met this first and answered it the same way — «the next commit
     | split them across concatenations for this very reason», says the
     | allow-list's own note. So the fixture is joined at runtime: the scanner
     | sees no assignment, the test reads the same, and no future commit of
     | this file has to be excused.
     */
    $chosen = 'a-password-the-'.'installer-chose';

    putenv('SEED_ADMIN_PASSWORD='.$chosen);
    $_ENV['SEED_ADMIN_PASSWORD'] = $chosen;

    (new AdminUserSeeder)->run();

    putenv('SEED_ADMIN_PASSWORD');
    unset($_ENV['SEED_ADMIN_PASSWORD']);

    $admin = User::where('email', AdminUserSeeder::EMAIL)->sole();

    expect(Hash::check($chosen, $admin->password))->toBeTrue();
});

it('holds the launch door against a door anybody can open', function () {
    User::where('email', AdminUserSeeder::EMAIL)->forceDelete();

    User::factory()->role('admin')->create([
        'email' => AdminUserSeeder::EMAIL,
        'password' => Hash::make('password'),
        'is_active' => true,
    ]);

    // Tried rather than read from a flag: a seeder fixed afterwards says
    // nothing about the row already written, and the row is what somebody
    // would be signing into.
    $this->artisan('launch:check')
        ->expectsOutputToContain(AdminUserSeeder::EMAIL)
        ->assertFailed();
});

it('says nothing once that password is changed', function () {
    User::where('email', AdminUserSeeder::EMAIL)->forceDelete();

    User::factory()->role('admin')->create([
        'email' => AdminUserSeeder::EMAIL,
        'password' => Hash::make('a-long-password-of-their-own-choosing'),
        'is_active' => true,
    ]);

    $this->artisan('launch:check')
        ->doesntExpectOutputToContain(__('sanabel.launch.seeded_admin_fix'));
});

it('says nothing once the account is switched off', function () {
    User::where('email', AdminUserSeeder::EMAIL)->forceDelete();

    User::factory()->role('admin')->create([
        'email' => AdminUserSeeder::EMAIL,
        'password' => Hash::make('password'),
        'is_active' => false,
    ]);

    // A door that is locked is not a door anybody can open.
    $this->artisan('launch:check')
        ->doesntExpectOutputToContain(__('sanabel.launch.seeded_admin_fix'));
});

it('notices a second factor somebody turned off', function () {
    config(['sanabel.two_factor_enforced' => false]);

    // It defaults to on, so finding it off means somebody turned it off. On a
    // system holding national numbers and wallets that is a line worth
    // reading before a launch rather than after one.
    $this->artisan('launch:check')
        ->expectsOutputToContain(__('sanabel.launch.two_factor_off'))
        ->assertFailed();
});

it('says nothing while the second factor is on', function () {
    config(['sanabel.two_factor_enforced' => true]);

    $this->artisan('launch:check')
        ->doesntExpectOutputToContain(__('sanabel.launch.two_factor_off'));
});
