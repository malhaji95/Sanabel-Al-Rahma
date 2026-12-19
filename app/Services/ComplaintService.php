<?php

namespace App\Services;

use App\Models\Beneficiary;
use App\Models\Complaint;
use App\Models\Delegation;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * T-257 — the contact desk, as the association drew it on 5 November.
 *
 * One place where a ticket is opened, whoever opens it: a visitor with no
 * account, a donor who is signed in, or the family portal when a household
 * disputes a transfer. Before this there were two of them and they wrote
 * different words into the same columns.
 *
 * Three rules the page itself states and this enforces:
 *
 *   · «يجب أن يفرض الخادم فصلًا في الصلاحيات يمنع الدعم العام من قراءة
 *     محتوى البلاغ أو مرفقاته» — so confidentiality is a column and a
 *     query, not a hidden field on a screen;
 *   · the reference is issued when the row is written and not when a
 *     button is pressed, which is their own answer to «متى أحصل على رقم
 *     التذكرة؟»;
 *   · following a ticket needs the reference AND the contact it was
 *     opened with. Their page says a one-time code belongs here in
 *     production; until the association has a way to send one, the second
 *     factor is the contact itself, and the attempt is rate-limited where
 *     it is made.
 */
class ComplaintService
{
    /**
     * Opens a ticket.
     *
     * @param  array<string, mixed>  $data
     */
    public function file(array $data, ?UploadedFile $attachment = null, ?User $actor = null, ?Beneficiary $family = null): Complaint
    {
        $subject = trim((string) ($data['subject_ar'] ?? ''));
        $body = trim((string) ($data['body_ar'] ?? ''));
        $category = (string) ($data['category'] ?? 'other');

        if ($subject === '' || $body === '') {
            throw new RuntimeException(__('sanabel.complaints.subject_and_body_required'));
        }

        if (! in_array($category, Complaint::CATEGORIES, true)) {
            throw new RuntimeException(__('sanabel.complaints.unknown_category'));
        }

        [$office, $against] = $this->against((string) ($data['against_office'] ?? ''));

        $phone = trim((string) ($data['reporter_phone'] ?? ''));
        $email = trim((string) ($data['reporter_email'] ?? ''));

        // Somebody has to be reachable, or the ticket is a note nobody can
        // answer. A signed-in reporter is reachable through their account.
        if (! $actor && $phone === '' && $email === '') {
            throw new RuntimeException(__('sanabel.complaints.contact_required'));
        }

        /*
         | T-499 — and the ticket keeps the account's contact, so the follow-up
         | door finds it: following asks the reference and a contact the
         | ticket holds, and a signed-in reporter who typed none had given it
         | nothing to match. Its address, else its phone (a household's file
         | phone when the account has none).
         */
        if ($actor && $phone === '' && $email === '') {
            $email = trim((string) $actor->email);

            if ($email === '') {
                $phone = trim((string) app(NotificationService::class)->phoneOf($actor));
            }
        }

        return DB::transaction(function () use ($data, $subject, $body, $category, $phone, $email, $attachment, $actor, $family, $office, $against) {
            $complaint = Complaint::create([
                'reference_no' => $this->issueReference(),
                'submitted_by' => $actor?->getKey(),
                'subject_ar' => $subject,
                'body_ar' => $body,
                'category' => $category,
                'against_office' => $office,
                'against_user_id' => $against,
                'status' => 'new',
                'reporter_name_ar' => filled($data['reporter_name_ar'] ?? null)
                    ? trim((string) $data['reporter_name_ar'])
                    : $actor?->name,
                'reporter_phone_encrypted' => $phone !== '' ? $phone : null,
                'reporter_phone_hash' => $phone !== '' ? Complaint::hashContact($phone) : null,
                'reporter_email' => $email !== '' ? $email : null,
                'reporter_role' => $data['reporter_role'] ?? null,
            ]);

            if ($attachment) {
                /*
                 | The same path a family's documents take: sniffed, size
                 | limited, and written to a private disk that is only ever
                 | served through a short-lived signed URL. Their page asked
                 | for exactly this and it was already built.
                 */
                $media = app(MediaService::class)->store($attachment, $complaint, 'complaint', $actor);

                // T-499 — part of the filing, so the reporter's own columns
                // take it before they are closed.
                Complaint::asSystem(fn () => $complaint->forceFill(['attachment_media_id' => $media->getKey()])->save());
            }

            $this->acknowledge($complaint, $actor, $family);

            return $complaint->refresh();
        });
    }

    /**
     * T-257 — the reference a ticket is filed under, issued when the row is
     * written. T-499 — the panel's own create form takes it from here too,
     * rather than composing one of its own.
     */
    public function issueReference(): string
    {
        return Complaint::nextReference();
    }

    /**
     * T-499 — «الشكوى بحق» as the reporter chose it, and the one person it
     * names: [against_office, against_user_id]. Nothing chosen is stored as
     * nothing; the filings that never ask (an ambassador's objection, a
     * family's dispute of a transfer) pass «none» themselves.
     *
     * @return array{0:?string, 1:?int}
     */
    public function against(string $office): array
    {
        $office = trim($office);

        if ($office === '') {
            return [null, null];
        }

        if (! in_array($office, Complaint::AGAINST_OFFICES, true)) {
            throw new RuntimeException(__('sanabel.complaints.unknown_office'));
        }

        return [$office, $this->holderOf($office)];
    }

    /*
     | T-497 — the office the reporter named, as the one person who holds it
     | today. Not a guess: an office nobody active holds, or several do, names
     | nobody. T-499 — the office itself is the wall (Complaint::isAbout), so
     | naming nobody no longer lets the complaint reach its holders.
     */
    public function holderOf(string $office): ?int
    {
        if (! in_array($office, Complaint::OVERSIGHT_OFFICES, true)) {
            return null;
        }

        $holders = User::query()
            ->where('is_active', true)
            ->whereHas('role', fn ($q) => $q->where('key', $office))
            ->limit(2)
            ->pluck('id');

        return $holders->count() === 1 ? (int) $holders->first() : null;
    }

    /**
     * T-481 — `complaint_received` to whoever filed it: the family's own
     * complaint to the family (by SMS to its file when it has no active
     * account), any other to the account that filed it. A visitor with no
     * account reads the reference on the page that took the complaint.
     * The message carries the reference and nothing else (rule 10).
     */
    private function acknowledge(Complaint $complaint, ?User $actor, ?Beneficiary $family): void
    {
        $payload = ['reference_no' => $complaint->reference_no];
        $notifications = app(NotificationService::class);

        if ($family) {
            $notifications->toFamily($family, 'complaint_received', $payload, 'complaint:'.$complaint->getKey());
        } elseif ($actor) {
            $notifications->send($actor->getKey(), 'complaint_received', $payload);
        }
    }

    /**
     * Finds a ticket for somebody following it: the reference, and the
     * contact it was opened with. Either one alone finds nothing.
     */
    public function track(string $reference, string $contact): ?Complaint
    {
        $reference = mb_strtoupper(trim($reference));
        $contact = trim($contact);

        if ($reference === '' || $contact === '') {
            return null;
        }

        return Complaint::query()
            ->where('reference_no', $reference)
            ->where(fn ($q) => $q
                ->where('reporter_phone_hash', Complaint::hashContact($contact))
                ->orWhereRaw('lower(reporter_email) = ?', [mb_strtolower($contact)]))
            ->first();
    }

    /*
     | T-319 — phase two, item 3: «استئناف».
     |
     | A complaint could be opened, followed and settled, and a settlement was
     | the end of the road. The only way back was a second complaint about the
     | same thing, which arrives as a fresh ticket carrying none of the first
     | one's history — so the desk reading it cannot see that this is the
     | second time of asking.
     |
     | An appeal keeps the reference and the history, reopens the ticket, and
     | takes it off the desk that settled it. That last part is «محقّق
     | مستقلّ»: an appeal says the first answer was wrong, and the same hand
     | reviewing its own answer is not a review.
     */
    public function appeal(Complaint $complaint, string $reason): Complaint
    {
        if (! $complaint->mayBeAppealed()) {
            throw new RuntimeException(__(
                $complaint->appealed_at
                    ? 'sanabel.complaints.appeal_already_heard'
                    : 'sanabel.complaints.appeal_not_settled'
            ));
        }

        $reason = trim($reason);

        if ($reason === '') {
            throw new RuntimeException(__('sanabel.complaints.appeal_reason_required'));
        }

        return DB::transaction(function () use ($complaint, $reason) {
            $complaint->forceFill([
                'appealed_at' => now(),
                'appeal_reason_ar' => $reason,
                // Remembered before it is cleared, so the ticket can refuse to
                // come back to the same desk.
                'appealed_from_owner_id' => $complaint->owner_id ?? $complaint->decidedBy(),
                'owner_id' => null,
                // Back to the front of the queue rather than to «assigned»:
                // nobody holds it yet, and that is the point.
                'status' => 'new',
                /*
                 | T-421 — and its clock starts again. The escalation skips a
                 | ticket already chased, so an appeal on one that had been
                 | chased once was never chased again however long it sat.
                 */
                'alerted_at' => null,
                /*
                 | T-429 — and the answer appealed against leaves the ticket.
                 | Left in place, it was the text a second «resolved» was
                 | saved with by whoever pressed it. It is not lost: this
                 | save's audit row holds it as «before», and the decision
                 | history on the ticket still shows it.
                 */
                'resolution_ar' => null,
            ])->save();

            return $complaint->refresh();
        });
    }

    /** What a ticket's own reporter is allowed to read back about it. */
    public function publicView(Complaint $complaint): array
    {
        return [
            'reference_no' => $complaint->reference_no,
            'status' => $complaint->status,
            'status_label' => __('sanabel.complaint_status.'.$complaint->status),
            'subject_ar' => $complaint->subject_ar,
            'created_at' => $complaint->created_at,
            'is_open' => in_array($complaint->status, Complaint::OPEN_STATUSES, true),
            // T-319 — whether this reporter may still say «you did not do me
            // justice», and whether they already have.
            'may_appeal' => $complaint->mayBeAppealed(),
            'appealed_at' => $complaint->appealed_at,
            // T-497 — «آخر تحديث» on the reporter's own list. T-499 — the
            // day the status last moved, not the day anything was saved: the
            // morning's chase or an owner's note is not news to them.
            'status_changed_at' => $complaint->status_changed_at ?? $complaint->created_at,
            // Never: the internal note, the owner's name, who it is about,
            // the attachment, or anything of an investigation. Their own
            // page says so and it is the whole point of a public view.
        ];
    }

    /*
     | T-497 — «يجب أن تظهر وتبقى لديه في حسابه من أجل مراجعة الشكوى». The
     | tickets a signed-in reporter filed, read back through publicView and
     | nothing else: no note, no owner, nobody it is about. Read-only; an
     | appeal is made on the contact desk, with the reference and contact.
     */
    /** @return Collection<int, array<string, mixed>> */
    public function filedBy(User $user): Collection
    {
        return Complaint::query()
            ->where('submitted_by', $user->getKey())
            ->latest('id')
            ->take(50)
            ->get()
            ->map(fn (Complaint $complaint) => $this->publicView($complaint));
    }

    /*
     | T-499 — who may hold this ticket: «قائمة «المسؤول» بتقتصر على المخولين
     | بمعالجة الشكاوى، وما بتطلع فيها المناديب». Active accounts that hold
     | the key the ticket asks (ComplaintPolicy): `handle_complaint` for an
     | ordinary one, `handle_confidential_complaint` for one that goes to
     | oversight — by their role or an open delegation, never by somebody's
     | break-glass grant — and never anybody it is about. The owner list, its
     | server check and the morning's chase all read this.
     */
    /** @return Collection<int, User> */
    public function handlers(?string $category, ?string $againstOffice, ?int $againstUserId = null): Collection
    {
        $draft = new Complaint;
        $draft->forceFill(['against_office' => $againstOffice, 'against_user_id' => $againstUserId]);

        $key = Complaint::goesToOversight($category, $againstOffice)
            ? 'handle_confidential_complaint'
            : 'handle_complaint';

        $permissions = app(PermissionService::class);

        return User::query()
            ->where('is_active', true)
            ->whereHas('role', fn ($role) => $role->where(fn ($r) => $r
                ->whereHas('permissions', fn ($p) => $p->where('key', $key))
                ->orWhere('key', Delegation::HOLDER_ROLE)))
            ->with('role.permissions')
            ->orderBy('name')
            ->get()
            ->filter(fn (User $user) => $permissions->holds($user, $key) && ! $draft->isAbout($user))
            ->values();
    }

    /**
     * T-499 — the same, for a ticket that exists.
     *
     * @return Collection<int, User>
     */
    public function handlersOf(Complaint $complaint): Collection
    {
        return $this->handlers(
            $complaint->is_confidential ? Complaint::CONFIDENTIAL_CATEGORY : $complaint->category,
            $complaint->against_office,
            $complaint->against_user_id ? (int) $complaint->against_user_id : null,
        );
    }

    /**
     * T-499 — an owner who may no longer handle this ticket (handlersOf, read
     * from the row as it stands, unsaved changes included) is released, and
     * a held ticket goes back to new, so a held ticket still names its holder
     * (T-427). For a system correction: the caller saves it inside
     * Complaint::asSystem, which lets the held status go back to new.
     *
     * @return bool whether the owner was released
     */
    public function releaseIfBarred(Complaint $complaint): bool
    {
        if (! $complaint->owner_id) {
            return false;
        }

        // A decided ticket keeps who decided it: ownership opens nothing
        // (ComplaintPolicy reads keys, never owner_id), and appeal() reads it.
        // Unless that is the very person it is about, which the row refuses.
        if (in_array($complaint->status, Complaint::DECIDED_STATUSES, true)
            && (int) $complaint->owner_id !== (int) $complaint->against_user_id) {
            return false;
        }

        $allowed = array_map('intval', $this->handlersOf($complaint)->modelKeys());

        if (in_array((int) $complaint->owner_id, $allowed, true)) {
            return false;
        }

        $complaint->owner_id = null;

        if (in_array($complaint->status, Complaint::HELD_STATUSES, true)) {
            $complaint->status = 'new';
        }

        return true;
    }

    /*
     | T-497 — «لم تصل الشكوى؟ تدخل ما عم تلاقي أي بيانات للمشتكي». They were
     | written all along (name, phone encrypted, address, capacity) and the
     | panel's form had no field for any of them. For the desk that acts on
     | the ticket only (ComplaintPolicy::update, which asks the confidential
     | handling key of a confidential report). A signed-in reporter who typed
     | no contact is reached through the account: its address, and its phone
     | (a household's file phone when the account has none).
     */
    /** @return array{name:?string, phone:?string, email:?string, role:?string} */
    public function reporterDetails(Complaint $complaint): array
    {
        $account = $complaint->submitted_by ? User::query()->find($complaint->submitted_by) : null;

        try {
            $phone = $complaint->reporter_phone_encrypted;
        } catch (Throwable) {
            $phone = null;
        }

        return [
            'name' => $complaint->reporter_name_ar ?: $account?->name,
            'phone' => filled($phone) ? (string) $phone : ($account ? app(NotificationService::class)->phoneOf($account) : null),
            'email' => $complaint->reporter_email ?: $account?->email,
            'role' => filled($complaint->reporter_role)
                ? __('sanabel.complaint_role.'.$complaint->reporter_role)
                : null,
        ];
    }
}
