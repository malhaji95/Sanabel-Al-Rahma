<?php

namespace Database\Seeders;

use App\Models\Region;
use App\Models\Role;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * T-361 — the first account, and the password it is not given.
 *
 * This seeder wrote `password` when `SEED_ADMIN_PASSWORD` was not set, on an
 * account holding the `admin` role. That account decides nothing by design
 * (T-105) — and it holds `manage_users`, so whoever signs into it opens an
 * account that does.
 *
 * On a developer's machine a known password is a convenience and stays one.
 * Anywhere else it is a key every reader of this repository is holding, so
 * one is generated instead and printed once: the only copy is on the screen
 * of whoever ran the installer, which is where the first password of a system
 * belongs.
 */
class AdminUserSeeder extends Seeder
{
    public const EMAIL = 'admin@sanabel.local';

    /** What this seeder used to write, and what an installer might type. */
    public const WEAK = ['password', 'secret', '12345678', 'admin', 'Password1'];

    public function run(): void
    {
        $region = Region::where('type', 'governorate')->first();

        $given = (string) env('SEED_ADMIN_PASSWORD', '');
        $local = app()->environment('local', 'testing');

        /*
         | Local keeps the old convenience. Everywhere else: what the
         | installer set, or a password nobody has seen before.
         */
        $password = match (true) {
            $given !== '' => $given,
            $local => 'password',
            default => Str::password(24),
        };

        $user = User::firstOrCreate(
            ['email' => self::EMAIL],
            [
                'name' => 'مدير النظام',
                'password' => Hash::make($password),
                'role_id' => Role::where('key', 'admin')->value('id'),
                'region_id' => $region?->id,
                'is_active' => true,
            ],
        );

        // Only when this run created it: a second seeding must not print a
        // password that is no longer the one in use.
        if ($user->wasRecentlyCreated && $given === '' && ! $local) {
            $this->command?->warn(__('sanabel.launch.seeded_admin_password', [
                'email' => self::EMAIL,
                'password' => $password,
            ]));
        }
    }
}
