<?php

namespace App\Services;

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
    /** The settings key a flag is stored under. */
    public static function key(string $feature): string
    {
        return 'feature_'.$feature;
    }

    /**
     * Whether a door is open.
     *
     * A name nobody declared is open: a flag that does not exist must not be
     * able to close a page by being misspelt in a route file.
     */
    public static function enabled(string $feature): bool
    {
        $declared = (array) config('sanabel.features', []);

        if (! array_key_exists($feature, $declared)) {
            return true;
        }

        return (bool) Setting::value(
            self::key($feature),
            $declared[$feature]['default'] ?? true,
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
        if ($link === null || $link === '') {
            return true;
        }

        /*
         | A row may hold a full address, and a full address may belong to
         | somebody else. Another site's `/gift` is not our door, and hiding
         | a link to it because we closed ours would be a bug nobody could
         | explain.
         */
        $host = parse_url($link, PHP_URL_HOST);

        if ($host !== null && $host !== parse_url((string) config('app.url'), PHP_URL_HOST)) {
            return true;
        }

        $path = trim((string) parse_url($link, PHP_URL_PATH), '/');

        if ($path === '') {
            return true;
        }

        $first = explode('/', $path)[0];

        foreach ((array) config('sanabel.features', []) as $feature => $declared) {
            if (self::enabled($feature)) {
                continue;
            }

            foreach ((array) ($declared['paths'] ?? []) as $owned) {
                if ($first === trim($owned, '/')) {
                    return false;
                }
            }
        }

        return true;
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
        return $rows->filter(fn ($row) => self::allows($row->link ?? null))->values();
    }
}
