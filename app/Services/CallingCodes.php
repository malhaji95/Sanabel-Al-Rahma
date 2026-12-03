<?php

namespace App\Services;

use Collator;

/*
 | T-334 — the calling codes a donor picks the recipient's number from.
 |
 | The codes are data (config/countries.php); the names come from intl, in
 | Arabic, so nothing here is a list of names to misspell. Sorted with
 | Arabic collation rather than byte order, because «الأردن» before «إيران»
 | is only true to a reader, not to strcmp.
 */
class CallingCodes
{
    /** @var array<int,array{iso:string,name:string,dial:string}>|null */
    private ?array $list = null;

    /**
     * Every country, sorted by its Arabic name.
     *
     * @return array<int,array{iso:string,name:string,dial:string}>
     */
    public function all(): array
    {
        if ($this->list !== null) {
            return $this->list;
        }

        $rows = [];

        foreach (config('countries', []) as $iso => $dial) {
            $name = \Locale::getDisplayRegion('-'.$iso, 'ar');

            // A region intl cannot name is not offered: a bare code in a list
            // of names tells a donor nothing.
            if ($name === '' || $name === $iso) {
                continue;
            }

            $rows[] = ['iso' => $iso, 'name' => $name, 'dial' => $dial];
        }

        if (class_exists(Collator::class)) {
            $collator = new Collator('ar');
            usort($rows, fn (array $a, array $b) => $collator->compare($a['name'], $b['name']));
        } else {
            usort($rows, fn (array $a, array $b) => strcmp($a['name'], $b['name']));
        }

        return $this->list = $rows;
    }

    /**
     * The calling code an international number begins with, longest first.
     *
     * T-339 — longest first because the codes nest: +1 is the United States
     * and +1868 is Trinidad, and reading +1 off a Trinidadian number would
     * make it an American one. Sorting the candidates by length and taking
     * the first is the whole rule.
     *
     * @param  string  $digits  digits only, no plus
     */
    public function dialOf(string $digits): ?string
    {
        $candidates = [];

        foreach ($this->all() as $row) {
            $bare = ltrim($row['dial'], '+');

            if ($bare !== '' && str_starts_with($digits, $bare)) {
                $candidates[] = $bare;
            }
        }

        if ($candidates === []) {
            return null;
        }

        usort($candidates, fn (string $a, string $b) => strlen($b) <=> strlen($a));

        return $candidates[0];
    }

    /**
     * The name to show beside a chosen code, when one country owns it.
     *
     * +1 is twenty-five countries and +963 is one. Naming a shared code after
     * whichever country happens to sort first would be a guess printed as a
     * fact, so a shared code is shown as a code and nothing more.
     */
    public function soleCountryFor(string $dial): ?string
    {
        $owners = array_values(array_filter(
            $this->all(),
            fn (array $row) => $row['dial'] === $dial,
        ));

        return count($owners) === 1 ? $owners[0]['name'] : null;
    }
}
