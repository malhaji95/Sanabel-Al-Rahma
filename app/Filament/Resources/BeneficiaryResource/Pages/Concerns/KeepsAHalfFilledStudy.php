<?php

namespace App\Filament\Resources\BeneficiaryResource\Pages\Concerns;

use App\Models\Beneficiary;
use Illuminate\Support\Arr;

/*
 | T-331 — «لازم عند الانتقال من مراحل يكون في حفظ بشكل دائم بين المراحل ولو
 | كمسودة … لأنه الفريق حالياً بعيد», 30 November.
 |
 | The study is eleven steps and it lived in the browser's memory. The back
 | button, a refresh, a locked phone or a dropped connection took the whole
 | visit with it, and the delegate started over in the family's house.
 |
 | So every «التالي» now writes what has been typed so far. The first step
 | carries every column the database insists on, so that is where the file is
 | born; from then on the delegate is editing a real record and each step
 | saves over it.
 |
 | Two things this deliberately does not do. It does not validate the steps
 | ahead — a half-filled study is half-filled by definition, and refusing to
 | save it because step seven is empty would be the bug all over again. And
 | it does not touch a file whose form was already finished: an ordinary edit
 | behaves exactly as it did, and nothing marks a live file incomplete.
 */
trait KeepsAHalfFilledStudy
{
    /**
     * The step the delegate is moving on to, counted from one.
     *
     * Called by the wizard itself, after that step has validated and before
     * the next is drawn.
     */
    abstract public function keepStudySoFar(int $reachedStep): void;

    /**
     * The form as typed, with no validation of what has not been reached.
     *
     * Only columns the model will take: the raw state also carries the
     * repeaters and the upload fields, and those are saved by Filament's own
     * relationship pass, not by filling them onto the record.
     *
     * And only the ones that were answered. Filament's ordinary save runs the
     * state through the fields, which drop what the account may not set; the
     * raw state does not, so an untouched `zakat_category` arrives as null and
     * would reach the model as a change — and the channel is the management's
     * signature, refused to anybody else (T-73). Dropping the unanswered keys
     * also keeps an autosave from writing emptiness over a step the delegate
     * has not come back to yet.
     *
     * The cost, stated plainly: emptying a field is not carried by an
     * autosave. «حفظ» still writes it, because that save runs through the
     * fields in the ordinary way.
     */
    protected function studyColumns(array $state): array
    {
        return Arr::whereNotNull(Arr::only($state, (new Beneficiary)->getFillable()));
    }
}
