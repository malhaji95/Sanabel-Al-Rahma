<?php

namespace App\Services;

use App\Models\Setting;

/**
 * T-408 — the association's own accounts, as rows rather than as markup.
 *
 * «نحتاج علامتهم وعند الضغط عليهم يذهب إلى هناك … كذالك أضافة باقي المنصات
 * مشان بس نعمل حساب يتم أضافتهم يكونو جاهزين ضمن النظام من داخل مو خارجي»,
 * 12 December.
 *
 * The footer carried no circles until today, and the reason was written into
 * it: «nothing in this system holds the association's own accounts, and five
 * icons leading nowhere are worse than none». Both halves of that are
 * answered here — the addresses are rows the association types, and a row
 * they have not typed draws nothing at all.
 *
 * The list is the platforms the identity ships an icon for. A platform with
 * no icon is not on it: an unnamed circle is the thing the footer was
 * refusing.
 */
class SocialLinks
{
    /** @var list<string> */
    public const PLATFORMS = ['facebook', 'instagram', 'x', 'youtube', 'whatsapp', 'snapchat'];

    /**
     * The accounts that exist, in the order above.
     *
     * @return list<array{platform: string, url: string}>
     */
    public static function drawable(): array
    {
        $links = [];

        foreach (self::PLATFORMS as $platform) {
            $url = trim((string) Setting::value(
                'social_'.$platform,
                config('sanabel.setting_defaults.social_'.$platform, '')
            ));

            /*
             | Only an address a browser will follow. A row typed as a handle
             | rather than an address would otherwise be hung on the page as a
             | link to a path on this site, which is a broken circle wearing
             | the association's name.
             */
            if ($url === '' || ! preg_match('#^https?://#i', $url)) {
                continue;
            }

            $links[] = ['platform' => $platform, 'url' => $url];
        }

        return $links;
    }
}
