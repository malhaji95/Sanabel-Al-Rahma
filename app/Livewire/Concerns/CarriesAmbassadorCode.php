<?php

namespace App\Livewire\Concerns;

use App\Services\AmbassadorAttribution;

/**
 * T-485 — «رمز صريح صالح يختاره المتبرع أولًا» (V4.1 §08).
 *
 * The four forms a donor records a transfer on carry one optional field: an
 * ambassador's code, typed. It wins over any link the visitor opened, for the
 * donation recorded in the same request. A code nobody active holds is
 * refused with a sentence, rather than quietly dropped.
 */
trait CarriesAmbassadorCode
{
    public string $ambassadorCode = '';

    /** False, with the field's error set, when the typed code names nobody. */
    protected function useAmbassadorCode(): bool
    {
        $attribution = app(AmbassadorAttribution::class);

        if (trim($this->ambassadorCode) === '') {
            $attribution->useCode(null);

            return true;
        }

        if ($attribution->validCode($this->ambassadorCode) === null) {
            $this->addError('ambassadorCode', __('sanabel.ambassador_points.code_invalid'));

            return false;
        }

        $attribution->useCode($this->ambassadorCode);

        return true;
    }
}
