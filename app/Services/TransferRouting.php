<?php

namespace App\Services;

use App\Models\Setting;

/**
 * One destination, settled on 29 Sep 2026: Sanabel Al-Wafa's own Sham Cash
 * wallet. Every transfer lands there — the donor either names the file the
 * money answers for, or leaves it general — and Sanabel Al-Wafa moves it on
 * to the family, the hospital, the creditor, or wherever the need is.
 *
 * There is nothing per family and nothing per partner to resolve, so this is
 * one lookup rather than a routing table.
 */
class TransferRouting
{
    /** Read once per request; a page may ask for it in more than one place. */
    private ?array $wallet = null;

    /**
     * The wallet a donor transfers to, or null until the association enters
     * one — in which case the screens say so rather than showing a blank.
     *
     * T-332 — شام كاش gives a wallet two identifiers: the long one the app
     * and the code are read by, and a sixteen-digit account number a person
     * types into a transfer by hand. The association asked for both, because
     * a donor at a counter has no code to photograph.
     *
     * @return array{wallet:string,holder:string,account:?string}|null
     */
    public function wallet(): ?array
    {
        $stored = $this->wallet ??= (array) Setting::value('platform_wallet', []);
        $number = trim((string) ($stored['number'] ?? ''));

        if ($number === '') {
            return null;
        }

        return [
            'wallet' => $number,
            'holder' => trim((string) ($stored['holder'] ?? '')) ?: config('brand.name'),
            // Optional: the association may have only the one identifier.
            'account' => trim((string) ($stored['account'] ?? '')) ?: null,
        ];
    }
}
