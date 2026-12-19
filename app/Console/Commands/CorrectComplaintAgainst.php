<?php

namespace App\Console\Commands;

use App\Models\Complaint;
use App\Services\ComplaintService;
use Illuminate\Console\Command;

/**
 * T-499 — «الشكوى رقم CMP-26-00002 الموجودة حاليا منحولها للرقابة بعد
 * التحديث», the association's promise of 19 December.
 *
 * A ticket filed before «الشكوى بحق» existed says nothing of whom it is
 * against, so no wall knows to keep it from them. This writes the office on
 * it as a system correction, the one write the reporter's own columns take
 * after filing (Complaint::asSystem): the office, and the one active holder
 * of it when there is exactly one. A ticket against the executive director or
 * his deputy then goes to oversight (Complaint::goesToOversight), and an owner
 * who may no longer handle it is released, so nobody it is about holds it; a
 * held ticket so released goes back to new, so a held ticket still names its
 * holder (T-427, ComplaintService::releaseIfBarred).
 *
 * The audit row is the model's own (Auditable), before and after, with the
 * system as its actor. Run twice, the second run changes nothing. It prints
 * the reference and what happened, and no name, number or id (rule 10).
 */
class CorrectComplaintAgainst extends Command
{
    protected $signature = 'sanabel:complaint-against
        {reference : The ticket reference, e.g. CMP-26-00002}
        {office : One of none, executive_director, deputy_executive_director, staff, delegate, other}';

    protected $description = 'Record whom an existing complaint is against (a system correction), routing it to oversight when it is against the executive director or his deputy';

    public function handle(ComplaintService $service): int
    {
        $office = trim((string) $this->argument('office'));
        $reference = mb_strtoupper(trim((string) $this->argument('reference')));

        if (! in_array($office, Complaint::AGAINST_OFFICES, true)) {
            $this->error(__('sanabel.complaints.unknown_office'));

            return self::FAILURE;
        }

        $complaint = Complaint::withTrashed()->where('reference_no', $reference)->first();

        if (! $complaint) {
            $this->error(__('sanabel.complaints.correction_not_found', ['reference' => $reference]));

            return self::FAILURE;
        }

        $holder = $service->holderOf($office);

        $result = Complaint::asSystem(function () use ($complaint, $service, $office, $holder) {
            $complaint->against_office = $office;

            if ($holder !== null) {
                $complaint->against_user_id = $holder;
            }

            $confidential = $complaint->is_confidential || Complaint::goesToOversight($complaint->category, $office);

            // Read from the row as it now stands: the office just written routes it.
            $wasHeld = in_array($complaint->status, Complaint::HELD_STATUSES, true);
            $released = $service->releaseIfBarred($complaint);

            $routed = $confidential && ! $complaint->is_confidential;

            if (! $complaint->isDirty() && ! $routed) {
                return null;
            }

            $complaint->save();

            return [
                'named' => $complaint->wasChanged('against_user_id'),
                'released' => $released,
                'reopened' => $released && $wasHeld,
            ];
        });

        if ($result === null) {
            $this->info(__('sanabel.complaints.correction_unchanged', [
                'reference' => $complaint->reference_no,
                'office' => __('sanabel.complaint_against.'.$office),
            ]));

            return self::SUCCESS;
        }

        $this->info(__('sanabel.complaints.correction_done', [
            'reference' => $complaint->reference_no,
            'office' => __('sanabel.complaint_against.'.$office),
            'routed' => $complaint->is_confidential
                ? __('sanabel.complaints.correction_routed')
                : __('sanabel.complaints.correction_not_routed'),
            'named' => $result['named']
                ? __('sanabel.complaints.correction_named')
                : __('sanabel.complaints.correction_not_named'),
            'owner' => match (true) {
                $result['reopened'] => __('sanabel.complaints.correction_owner_released_to_new'),
                $result['released'] => __('sanabel.complaints.correction_owner_released'),
                default => __('sanabel.complaints.correction_owner_kept'),
            },
        ]));

        return self::SUCCESS;
    }
}
