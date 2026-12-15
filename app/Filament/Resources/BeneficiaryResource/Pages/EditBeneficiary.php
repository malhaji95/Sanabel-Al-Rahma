<?php

namespace App\Filament\Resources\BeneficiaryResource\Pages;

use App\Filament\Resources\BeneficiaryResource;
use App\Models\Beneficiary;
use App\Models\ChangeRequest;
use App\Services\AuditTrail;
use App\Services\MedicalAccess;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;

class EditBeneficiary extends EditRecord
{
    use Concerns\AttachesCaseDocuments;
    use Concerns\CaseDecisionActions;
    use Concerns\KeepsAHalfFilledStudy;

    protected static string $resource = BeneficiaryResource::class;

    /**
     * T-426 — the edit screen opens the same file the view screen does: the
     * national number, the telephone, the wallet, the whole household. T-360
     * wrote down who opened it to look and not who opened it to edit, which
     * is the door the people who hold a file use most.
     *
     * The same row the view screen writes, once per opening.
     */
    public function mount(int|string $record): void
    {
        parent::mount($record);

        AuditTrail::read($this->record, auth()->user(), [
            'file_number' => $this->record->file_number,
            // T-433 — and whether the diagnosis, the medicines and the doctor
            // were on the page: still one row per opening.
            ...(MedicalAccess::canView(auth()->user(), $this->record) ? ['medical_details' => true] : []),
        ]);
    }

    /**
     * `$hidden` keeps the encrypted columns out of `attributesToArray()`, which
     * is what Filament fills the form from — so the phone and wallet of an
     * existing family arrived at the screen empty, and saving wrote the blanks
     * back over them. They are put back here, by name, so nothing else leaks.
     */
    protected function mutateFormDataBeforeFill(array $data): array
    {
        foreach (['phone_encrypted', 'wallet_encrypted', 'national_id_encrypted', 'spouse_national_id_encrypted'] as $column) {
            $data[$column] = $this->record->{$column};
        }

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $data = $this->pullDocuments($data);

        if (isset($data['national_id_encrypted'])) {
            $data['national_id_hash'] = Beneficiary::hashNationalId((string) $data['national_id_encrypted']);
        }

        // T-301 — the applicant carries the same two flags a member does.
        $data = BeneficiaryResource::deriveApplicantFlags($data);

        return $data;
    }

    /*
     | T-331 — every «التالي» writes what has been typed.
     |
     | Only while the study is unfinished. A file whose form was completed is
     | edited the way it always was: nothing saves behind the delegate's back,
     | and nothing marks a live file half-filled.
     */
    public function keepStudySoFar(int $reachedStep): void
    {
        if (! $this->record->isIncompleteDraft()) {
            return;
        }

        if ($this->refusesToDropMedicalRows()) {
            return;
        }

        $data = $this->mutateFormDataBeforeSave($this->form->getRawState());

        $this->record->forceFill($this->studyColumns($data))->save();
        $this->record->forceFill(['draft_step' => $reachedStep])->save();

        // The repeaters — members, incomes, debts, assets — are relationships,
        // and this is the pass that writes them.
        $this->form->model($this->record)->saveRelationships();

        $this->storeDocuments();
        $this->applyGates();
    }

    /**
     * T-448 — the screen offers no way to remove a health record, or a member
     * who carries an illness, to a hand that may not change them; a request
     * that removes one anyway is refused whole, before any row is written.
     */
    protected function beforeSave(): void
    {
        if ($this->refusesToDropMedicalRows()) {
            $this->halt(shouldRollbackDatabaseTransaction: true);
        }
    }

    /*
     | T-484 — the proof of care handed over with the answer is filed before
     | the row that names the caretaker, so the model's guard on a live file
     | finds it there. Every other paper still waits for afterSave.
     */
    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (isset($this->pendingDocuments['guardianship_proof'])) {
            $rest = array_diff_key($this->pendingDocuments, ['guardianship_proof' => true]);
            $this->pendingDocuments = array_intersect_key($this->pendingDocuments, ['guardianship_proof' => true]);
            $this->storeDocuments();
            $this->pendingDocuments = $rest;
        }

        // A proof the store turned away (a wrong file type) leaves the switch
        // without its paper: said on the screen, not as a server error.
        if (($data['applicant_capacity'] ?? null) === 'minors_caretaker'
            && $record->applicant_capacity !== 'minors_caretaker'
            && in_array($record->status, ChangeRequest::LIVE_STATUSES, true)
            && ! $record->hasGuardianshipProof()) {
            Notification::make()->title(__('sanabel.cases.caretaker_proof_before_change'))->danger()->send();
            $this->halt(shouldRollbackDatabaseTransaction: true);
        }

        return parent::handleRecordUpdate($record, $data);
    }

    private function refusesToDropMedicalRows(): bool
    {
        if (! BeneficiaryResource::dropsHeldMedicalRows($this)) {
            return false;
        }

        Notification::make()->title(__('sanabel.health.rows_held'))->danger()->send();

        return true;
    }

    protected function afterSave(): void
    {
        // T-152 — the papers handed over while the form was being filled.
        $this->storeDocuments();
        $this->applyGates();

        /*
         | T-331 — pressing «حفظ» is the delegate saying the study is done,
         | whatever step they were standing on. The marker comes off, and the
         | file stops being counted among the half-filled.
         */
        if ($this->record->isIncompleteDraft()) {
            $this->record->forceFill(['draft_step' => null])->save();
        }
    }

    protected function getHeaderActions(): array
    {
        return $this->caseDecisionActions();
    }
}
