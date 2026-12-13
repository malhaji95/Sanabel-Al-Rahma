<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * T-441 — «مثل الصورة ولكن نحتاج أعتماد أضافية ولكن بدون تفعيلهم يكون متاح
 * من لوحة التحكم نفعلهم إذا شفناهم لازمين», 13 December.
 *
 * The new defaults in `config('sanabel.setting_defaults')` only speak where no
 * row stands. A database seeded before today holds a row for every old
 * switch, `stat_families` and `stat_bands` among them and both on, and would
 * go on drawing them. So, once, on such a database: the six of the mockup on,
 * the two extras and the priority bands off. These nine keys and no other.
 *
 * A fresh database holds no switch yet and is left alone: its seeder writes
 * the new defaults.
 */
return new class extends Migration
{
    private const OLD = ['stat_families', 'stat_covered', 'stat_bands', 'stat_donated', 'stat_donations'];

    private const LAYOUT = [
        'stat_donated' => true,
        'stat_disbursed' => true,
        'stat_beneficiaries' => true,
        'stat_donations' => true,
        'stat_campaigns' => true,
        'stat_covered' => true,
        'stat_campaigns_completed' => false,
        'stat_families' => false,
        'stat_bands' => false,
    ];

    public function up(): void
    {
        if (! DB::table('settings')->whereIn('key', self::OLD)->exists()) {
            return;
        }

        $now = now();

        // Stored as `Setting::put` stores it: the value JSON-encoded.
        DB::table('settings')->upsert(
            collect(self::LAYOUT)
                ->map(fn (bool $on, string $key) => [
                    'key' => $key,
                    'value_json' => json_encode($on),
                    'created_at' => $now,
                    'updated_at' => $now,
                ])
                ->values()
                ->all(),
            ['key'],
            ['value_json', 'updated_at'],
        );
    }

    public function down(): void
    {
        // A choice of what to show, not a shape: nothing to take back.
    }
};
