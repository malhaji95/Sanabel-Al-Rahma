<?php

namespace App\Console\Commands;

use App\Models\Beneficiary;
use App\Models\HouseholdMember;
use App\Models\Scopes\RegionScope;
use Illuminate\Console\Command;

/**
 * T-484 — the people who already sit in two live files.
 *
 * From T-484 a person is written on one live file at a time, and the check
 * reads the file being saved: two files that already share a number keep it
 * until one of them is next saved, approved or reopened, which then refuses.
 * This lists them once, so the management can resolve them before the desk
 * meets them one refusal at a time.
 *
 * Each line is a group of files holding the same identity number — as an
 * applicant or as a member — and how many files that is. File numbers only:
 * no name, no number, no hash, so the list can be read aloud in a meeting
 * and nothing here is personal data (rule 10). Reads only; changes nothing.
 */
class SharedMembers extends Command
{
    protected $signature = 'sanabel:shared-members';

    protected $description = 'List the live files that share a person (file numbers and counts only)';

    public function handle(): int
    {
        $live = fn ($q) => $q->withoutGlobalScope(RegionScope::class)->whereNotIn('status', Beneficiary::FREES_ITS_PEOPLE);

        // Who holds each number: the applicants, then the members, both on
        // live files that are not in the bin.
        $held = $live(Beneficiary::query())
            ->whereNotNull('national_id_hash')
            ->get(['id', 'national_id_hash'])
            ->map(fn ($file) => ['hash' => $file->national_id_hash, 'file' => $file->id])
            ->concat(
                HouseholdMember::query()
                    ->whereNotNull('national_id_hash')
                    ->whereHas('beneficiary', $live)
                    ->get(['beneficiary_id', 'national_id_hash'])
                    ->map(fn ($member) => ['hash' => $member->national_id_hash, 'file' => $member->beneficiary_id]),
            );

        $numbers = $live(Beneficiary::query())->pluck('file_number', 'id');

        $groups = $held
            ->groupBy('hash')
            ->map(fn ($rows) => $rows->pluck('file')->unique()->sort()->values())
            ->filter(fn ($files) => $files->count() >= 2)
            ->map(fn ($files) => $files->map(fn ($id) => $numbers[$id])->sort()->values())
            ->sortBy(fn ($files) => $files->first())
            ->values();

        if ($groups->isEmpty()) {
            $this->info(__('sanabel.shared_members.none'));

            return self::SUCCESS;
        }

        $this->table(
            [__('sanabel.shared_members.files'), __('sanabel.shared_members.count')],
            $groups->map(fn ($files) => [$files->implode('، '), $files->count()])->all(),
        );

        $this->info(__('sanabel.shared_members.total', ['count' => $groups->count()]));

        return self::SUCCESS;
    }
}
