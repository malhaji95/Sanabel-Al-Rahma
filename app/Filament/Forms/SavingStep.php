<?php

namespace App\Filament\Forms;

use Filament\Forms\Components\Wizard\Step;

/*
 | T-331 — a wizard step that writes what was typed before handing over.
 |
 | The first attempt at this hung the save on `afterValidation()`, and that
 | method does not add a callback — it replaces the one already there. The
 | consents page has had one since T-131, refusing to hand over until the
 | family has answered both questions, and attaching the save silently threw
 | that guard away. The suite caught it; a delegate would have found it by
 | walking past a page that is there to stop them.
 |
 | So the save sits under the guard rather than over it: the step's own
 | callback runs first, exactly as it was written, and a step that halts the
 | move halts the save with it. Nothing is saved behind a refusal.
 */
class SavingStep extends Step
{
    protected ?int $savesAtStep = null;

    /** The step being moved on to, which is what the record remembers. */
    public function savesAtStep(int $step): static
    {
        $this->savesAtStep = $step;

        return $this;
    }

    public function callAfterValidation(): void
    {
        parent::callAfterValidation();

        if ($this->savesAtStep === null) {
            return;
        }

        $livewire = $this->getLivewire();

        // The read-only screen has no such method, and is not asked.
        if (method_exists($livewire, 'keepStudySoFar')) {
            $livewire->keepStudySoFar($this->savesAtStep);
        }
    }
}
