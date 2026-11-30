<?php

namespace App\Filament\Resources\BeneficiaryResource\Pages;

use App\Filament\Resources\BeneficiaryResource;
use App\Models\Beneficiary;
use App\Services\DuplicateService;
use Filament\Resources\Pages\CreateRecord;

class CreateBeneficiary extends CreateRecord
{
    use Concerns\AttachesCaseDocuments;
    use Concerns\KeepsAHalfFilledStudy;

    protected static string $resource = BeneficiaryResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $data = $this->pullDocuments($data);
        $data['national_id_hash'] = Beneficiary::hashNationalId((string) $data['national_id_encrypted']);
        $data['source'] = auth()->user()->hasRole('association') ? 'association' : 'delegate';
        $data['status'] ??= 'draft';

        // T-301 — the applicant carries the same two flags a member does.
        $data = BeneficiaryResource::deriveApplicantFlags($data);

        return $data;
    }

    /*
     | T-331 — the file is born the moment the first step validates.
     |
     | Every column the database refuses to be without — the number, the
     | national id and its hash, the three names and the region — is on that
     | step, so there is nothing to invent and nothing left blank. From here
     | the delegate is editing a saved record, and the wizard carries on where
     | it was.
     */
    public function keepStudySoFar(int $reachedStep): void
    {
        // Two taps on «التالي» before the redirect lands would otherwise open
        // the family twice.
        if ($this->record !== null) {
            return;
        }

        $data = $this->mutateFormDataBeforeCreate($this->form->getRawState());

        $record = Beneficiary::create($this->studyColumns($data));
        $record->forceFill(['draft_step' => $reachedStep])->save();
        $this->record = $record;

        // Asked here rather than at the end: a family already on file is
        // worth knowing about while the delegate is still in the house.
        app(DuplicateService::class)->flagIfSuspicious($record);

        $this->redirect(EditBeneficiary::getUrl(['record' => $record]));
    }

    protected function afterCreate(): void
    {
        // Similar phone or wallet raises a review flag — never an auto-merge.
        app(DuplicateService::class)->flagIfSuspicious($this->record);

        // T-152 — the papers handed over while the form was being filled.
        $this->storeDocuments();
        $this->applyGates();
    }
}
