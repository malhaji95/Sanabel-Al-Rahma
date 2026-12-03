<?php

/*
 | T-341 — «تحقق من عدم وجود اي عيوب بالنظام», 3 December, and this was the
 | class of defect the check turned up.
 |
 | Thirteen views asked for a colour by a name nothing defined. CSS does not
 | complain: the declaration is simply dropped, so the text inherits whatever
 | was above it and the tinted block loses its tint. The receipt a donor
 | downloads and the gift card they send were two of the thirteen.
 |
 | Eight of them carried a fallback — `var(--surface-muted, rgba(0,0,0,.03))`
 | — which rendered, and rendered wrong: a fixed black wash is right on a white
 | card and paints black on black in the dark scheme.
 |
 | Nothing in the suite could have caught it, so this is the thing that does:
 | every custom property a view reads is defined somewhere a browser will look.
 */

/** Set on the element itself, by the component that owns it. */
const SET_INLINE = ['--logo-h', '--logo-h-lg'];

/** Filament ships these, as "R G B" triplets, and owns the panel's stylesheet. */
const OWNED_BY_FILAMENT = '/^--(gray|primary|danger|success|warning|info)-\d{2,3}$/';

function definedGlobally(): array
{
    $defined = [];

    foreach (array_merge(
        [resource_path('css/app.css')],
        glob(resource_path('views/layouts/*.blade.php')),
    ) as $file) {
        preg_match_all('/(--[a-z0-9-]+)\s*:/', (string) file_get_contents($file), $m);
        $defined = array_merge($defined, $m[1]);
    }

    return array_unique($defined);
}

it('never asks a browser for a colour nobody defined', function () {
    $global = definedGlobally();
    $offences = [];

    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path()));

    foreach ($files as $file) {
        if (! $file->isFile() || ! in_array($file->getExtension(), ['php', 'css', 'js'], true)) {
            continue;
        }

        $body = (string) file_get_contents($file->getPathname());

        // A var() with a fallback always paints something, so it is not this
        // test's business — the fallback's own correctness is.
        preg_match_all('/var\((--[a-z0-9-]+)\s*\)/', $body, $used);

        preg_match_all('/(--[a-z0-9-]+)\s*:/', $body, $own);

        foreach (array_unique($used[1]) as $name) {
            if (in_array($name, $own[1], true)
                || in_array($name, $global, true)
                || in_array($name, SET_INLINE, true)
                || preg_match(OWNED_BY_FILAMENT, $name)) {
                continue;
            }

            $offences[] = str_replace(resource_path().'/', '', $file->getPathname()).'  ->  '.$name;
        }
    }

    expect($offences)->toBe([], "a colour nobody defines:\n".implode("\n", $offences));
});

it('never washes a surface in a colour that ignores the dark scheme', function () {
    /*
     | The eight fallbacks this task removed. `rgba(0,0,0,…)` behind content is
     | a tint on a white card and a black square on a dark one; `--page` is the
     | recessed surface on both.
     */
    $offences = [];

    // Recursed, not globbed: PHP's `**` matches one level and would have
    // walked past most of the views this is here to watch.
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views')));

    foreach ($files as $file) {
        if (! $file->isFile() || $file->getExtension() !== 'php') {
            continue;
        }

        if (preg_match('/background(-color)?:\s*rgba\(0,\s*0,\s*0/', (string) file_get_contents($file->getPathname()))) {
            $offences[] = str_replace(resource_path().'/', '', $file->getPathname());
        }
    }

    expect($offences)->toBe([]);
});
