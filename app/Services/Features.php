<?php

namespace App\Services;

use App\Models\Region;
use App\Models\Setting;

/**
 * T-355 — the doors the association can close without a release.
 *
 * A flag is a settings row, which is how every other operational decision in
 * this system is held: data rather than code, audited by rule 4, and moved
 * from the panel. What is here is the two questions the rest of the
 * application asks — is this door open, and may this link be drawn — so that
 * neither is answered twice in two places.
 *
 * The second question is the one that matters. Hiding a heading is not
 * closing a door: a link to «الهدايا» lives in a hundred WhatsApp messages
 * and in whatever a donor bookmarked. So the flag closes the route, and every
 * row of content pointing into it stops being drawn by the same rule.
 */
class Features
{
    /*
     | T-428 — «يمكن تشغيل ميزة في منطقة تجريبية دون فتحها لكل المحافظة.»
     |
     | A door is open to everybody, shut, or open only in a list of pilot
     | regions and whatever lies beneath them. It is still the one settings
     | row it always was: `true`, `false`, or the list of region ids. So a row
     | written before this reads exactly as it did, and moving a door is still
     | one audited write. The three words below are only how the screen and
     | the callers talk about it; they are never stored.
     */
    public const ALL = 'all';

    public const OFF = 'off';

    public const REGIONS = 'regions';

    /**
     * T-429 — each piloted door's reach (its pilot regions and everything
     * beneath them), walked once per request rather than on every check.
     * Emptied with the settings it was read from (`Setting::forgetLoaded`).
     *
     * @var array<string,array<int,int>>
     */
    private static array $reach = [];

    public static function forget(): void
    {
        self::$reach = [];
    }

    /** The settings key a flag is stored under. */
    public static function key(string $feature): string
    {
        return 'feature_'.$feature;
    }

    /** Which of the three a door is in, read from what is stored. */
    public static function mode(string $feature): string
    {
        $stored = self::stored($feature);

        if (is_array($stored)) {
            return self::REGIONS;
        }

        return $stored ? self::ALL : self::OFF;
    }

    /** The pilot regions a door is open in, or none. */
    public static function regions(string $feature): array
    {
        $stored = self::stored($feature);

        return is_array($stored) ? array_map('intval', $stored) : [];
    }

    /** The one place a door's state is written. */
    public static function put(string $feature, string $mode, array $regions = []): void
    {
        Setting::put(self::key($feature), match ($mode) {
            self::OFF => false,
            self::REGIONS => array_values(array_unique(array_map('intval', $regions))),
            default => true,
        });
    }

    /**
     * Whether a door is open.
     *
     * A name nobody declared is open: a flag that does not exist must not be
     * able to close a page by being misspelt in a route file.
     *
     * T-428 — a door open in pilot regions is open where the place asked
     * about is a pilot region or lies beneath one. The place is the one the
     * caller hands in — a family's region, when the page has a family in
     * hand — and otherwise the acting account's own. With no place at all,
     * a guest on a page with no family, the door reads as shut: a pilot is
     * not opened to everybody by default.
     */
    public static function enabled(string $feature, ?int $regionId = null): bool
    {
        $declared = (array) config('sanabel.features', []);

        if (! array_key_exists($feature, $declared)) {
            return true;
        }

        $mode = self::mode($feature);

        if ($mode !== self::REGIONS) {
            return $mode === self::ALL;
        }

        $subject = $regionId ?? auth()->user()?->region_id;

        if ($subject === null) {
            return false;
        }

        return in_array((int) $subject, self::reach($feature), true);
    }

    /** Every region a piloted door is open in, walked once per request. */
    private static function reach(string $feature): array
    {
        return self::$reach[$feature] ??= array_values(array_unique(array_merge(
            [],
            ...array_map(fn (int $pilot) => Region::descendantIds($pilot), self::regions($feature)),
        )));
    }

    private static function stored(string $feature): mixed
    {
        return Setting::value(
            self::key($feature),
            config("sanabel.features.$feature.default", true),
        );
    }

    /** Every declared flag and its state, for the screen that moves them. */
    public static function all(): array
    {
        $state = [];

        foreach (array_keys((array) config('sanabel.features', [])) as $feature) {
            $state[$feature] = self::enabled($feature);
        }

        return $state;
    }

    /**
     * Whether a link may be drawn.
     *
     * The links are rows the association writes, so this reads the path out
     * of whatever they put in: `/gift`, `gift`, `/gift/card/x`, and a full
     * URL back to our own site all point at the same door. Anything that
     * points somewhere else is not ours to hide.
     */
    public static function allows(?string $link): bool
    {
        return self::closedDoor($link) === null;
    }

    /**
     * T-478 — the closed door a link leads through, or null. What `allows`
     * reads, and what a page behind the catch-all route asks of its own
     * address, since no `feature:` middleware stands in front of it.
     */
    public static function closedDoor(?string $link): ?string
    {
        if ($link === null || $link === '') {
            return null;
        }

        /*
         | A row may hold a full address, and a full address may belong to
         | somebody else. Another site's `/gift` is not our door, and hiding
         | a link to it because we closed ours would be a bug nobody could
         | explain.
         */
        $host = parse_url($link, PHP_URL_HOST);

        if ($host !== null && $host !== parse_url((string) config('app.url'), PHP_URL_HOST)) {
            return null;
        }

        $path = trim((string) parse_url($link, PHP_URL_PATH), '/');

        if ($path === '') {
            return null;
        }

        $first = explode('/', $path)[0];

        foreach ((array) config('sanabel.features', []) as $feature => $declared) {
            if (self::enabled($feature)) {
                continue;
            }

            foreach ((array) ($declared['paths'] ?? []) as $owned) {
                if ($first === trim($owned, '/')) {
                    return $feature;
                }
            }
        }

        return null;
    }

    /**
     * Filters a collection of content rows down to the ones a reader may
     * follow. Used by the bar, the footer and every band of the front page.
     *
     * @template T of \Illuminate\Support\Collection
     *
     * @param  T  $rows
     * @return T
     */
    public static function drawable($rows)
    {
        return $rows->filter(fn ($row) => self::allows($row->link ?? null)
            /*
             | T-430 — and a row of the bar may name the door it follows,
             | for a link that does not live under that door's path: «أطلق
             | فزعتك» on an anchor of the home page still goes when فزعة does.
             */
            && (blank($row->feature_flag ?? null) || self::enabled($row->feature_flag))
        )->values();
    }
}
