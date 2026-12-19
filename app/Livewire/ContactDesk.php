<?php

namespace App\Livewire;

use App\Models\Complaint;
use App\Models\Page;
use App\Models\Setting;
use App\Services\ComplaintService;
use App\Services\IdentityFormat;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Component;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;
use Livewire\WithFileUploads;

/**
 * T-258 — «تواصل معنا», the desk their mock-up of 5 November drew.
 *
 * Three doors on one screen, as they drew them: open a ticket, follow one,
 * or send a confidential report. T-257 built what sits under this; the
 * screen is the half a visitor touches.
 *
 * What their page says and this keeps:
 *
 *   · «متى أحصل على رقم التذكرة؟ … يظهر رقم حقيقي بعد حفظ الطلب على
 *     الخادم، وليس بمجرد النقر على زر الإرسال» — so the reference is read
 *     off the row that was written, never composed here;
 *   · the confidential path warns before it is used, and the warning is
 *     theirs word for word;
 *   · following a ticket shows its state and nothing of the desk: no
 *     internal note, no owner, no attachment, nothing of an inquiry.
 *
 * The official channels are settings, and an empty one is not drawn —
 * «يُضاف بعد الاعتماد الرسمي — لن نعرض رقمًا افتراضيًا» is their own
 * instruction and the reason this screen can ship before they have
 * decided on an address.
 */
class ContactDesk extends Component
{
    use WithFileUploads;

    public string $door = 'new';

    // The ticket.
    public string $name = '';

    public string $phone = '';

    public string $email = '';

    public string $role = '';

    public string $category = '';

    public string $subject = '';

    public string $body = '';

    /**
     * T-497 — «المشكو منه». T-499 — «الشكوى بحق», one of
     * Complaint::AGAINST_OFFICES, «لا أحد محدد» unless the reporter picks.
     */
    public string $against = 'none';

    public $attachment = null;

    public bool $consent = false;

    // What comes back.
    public ?string $reference = null;

    public ?string $error = null;

    /** Following a ticket. */
    public string $trackReference = '';

    public string $trackContact = '';

    /** @var array<string, mixed>|null */
    public ?array $tracked = null;

    /** T-319 — what the reporter writes when they say they were not served. */
    public string $appealReason = '';

    public function mount(?string $door = null): void
    {
        if (in_array($door, ['new', 'track', 'secret'], true)) {
            $this->openDoor($door);
        }
    }

    public function openDoor(string $door): void
    {
        $this->door = in_array($door, ['new', 'track', 'secret'], true) ? $door : 'new';
        $this->error = null;
        // T-497 — the confirmation stands in place of the form; another door
        // is another request.
        $this->reference = null;

        // The confidential door is the same form with its kind already
        // chosen, which is how their own mock-up behaves.
        if ($this->door === 'secret') {
            $this->category = Complaint::CONFIDENTIAL_CATEGORY;
        }
    }

    public function file(): void
    {
        $this->error = $this->reference = null;

        $this->validate([
            'name' => ['required', 'string', 'min:2', 'max:90'],
            'phone' => ['nullable', 'string', 'digits:'.IdentityFormat::PHONE_DIGITS],
            'email' => ['nullable', 'email', 'max:160'],
            'role' => ['required', 'string'],
            'category' => ['required', 'string'],
            'against' => ['required', 'in:'.implode(',', Complaint::AGAINST_OFFICES)],
            'subject' => ['required', 'string', 'min:4', 'max:120'],
            'body' => ['required', 'string', 'min:10', 'max:4000'],
            'attachment' => ['nullable', 'file', 'mimes:jpg,jpeg,png,webp,pdf', 'max:5120'],
            'consent' => ['accepted'],
        ], attributes: [
            'name' => __('sanabel.contact.name'),
            'phone' => __('sanabel.contact.phone'),
            'email' => __('sanabel.contact.email'),
            'role' => __('sanabel.contact.role'),
            'category' => __('sanabel.contact.kind'),
            'against' => __('sanabel.complaint.against_office'),
            'subject' => __('sanabel.contact.subject'),
            'body' => __('sanabel.contact.body'),
            'attachment' => __('sanabel.contact.attachment'),
            'consent' => __('sanabel.contact.consent_label'),
        ]);

        // The page is open to anybody, so the one thing worth limiting is
        // how fast the desk can be filled with tickets nobody wrote.
        if (RateLimiter::tooManyAttempts($key = 'contact:'.request()->ip(), 6)) {
            $this->error = __('sanabel.contact.too_many');

            return;
        }

        RateLimiter::hit($key, 3600);

        try {
            $ticket = app(ComplaintService::class)->file([
                'subject_ar' => $this->subject,
                'body_ar' => $this->body,
                'category' => $this->category,
                'reporter_name_ar' => $this->name,
                'reporter_phone' => $this->phone,
                'reporter_email' => $this->email,
                'reporter_role' => $this->role,
                'against_office' => $this->against,
            ], $this->attachment instanceof TemporaryUploadedFile ? $this->attachment : null,
                auth()->user());
        } catch (\RuntimeException $e) {
            $this->error = $e->getMessage();

            return;
        }

        // Read off the row that was written, never composed here.
        $this->reference = $ticket->reference_no;

        /*
         | T-497 — «لا يوجد عند رفع المشتكي رقم الشكوى». The number was drawn
         | above a form still full of the reporter's name and number, easy to
         | read past. The confirmation now replaces the form, and the follow-up
         | door opens already holding the two things it asks for.
         */
        $this->trackReference = $ticket->reference_no;
        /*
         | T-499 — a signed-in reporter who typed no contact follows the ticket
         | with the account's, which the ticket now keeps (ComplaintService::file).
         */
        $this->trackContact = $this->phone !== '' ? $this->phone
            : ($this->email !== '' ? $this->email : $this->storedContact($ticket));

        $this->reset(['subject', 'body', 'attachment', 'consent', 'against']);
    }

    /** T-499 — the contact the ticket keeps, as the follow-up door asks it. */
    private function storedContact(Complaint $ticket): string
    {
        if (filled($ticket->reporter_email)) {
            return (string) $ticket->reporter_email;
        }

        try {
            return (string) $ticket->reporter_phone_encrypted;
        } catch (\Throwable) {
            return '';
        }
    }

    /** T-497 — the form again, for another request. */
    public function another(): void
    {
        $this->reference = $this->error = null;
    }

    /** T-497 — where a signed-in reporter finds «شكاواي». */
    public function myComplaintsUrl(): ?string
    {
        $user = auth()->user();

        if (! $user) {
            return null;
        }

        return ($user->isFamily() ? route('family.portal') : route('donor.portal')).'#my-complaints';
    }

    public function track(): void
    {
        $this->error = null;
        $this->tracked = null;

        // Looking a ticket up is being on that door, wherever the call came
        // from: a result drawn on a screen showing the other form is a
        // result nobody sees.
        $this->door = 'track';

        if (RateLimiter::tooManyAttempts($key = 'contact-track:'.request()->ip(), 10)) {
            $this->error = __('sanabel.contact.too_many');

            return;
        }

        RateLimiter::hit($key, 900);

        $ticket = app(ComplaintService::class)->track($this->trackReference, $this->trackContact);

        if (! $ticket) {
            // The same answer for a reference that does not exist and one
            // whose contact does not match, so this page cannot be used to
            // discover which references are real.
            $this->error = __('sanabel.contact.not_found');

            return;
        }

        $this->tracked = app(ComplaintService::class)->publicView($ticket);
    }

    /*
     | T-319 — «استئناف», phase two, item 3.
     |
     | A settlement was the end of the road for the person who complained.
     | Their only way back was a second complaint about the same thing, which
     | reaches the desk as a fresh ticket carrying none of the first one's
     | history.
     |
     | The appeal is made from this page because this is the page a reporter
     | with no account has: they hold the reference and the contact it was
     | opened with, and nothing else. The same two are checked again here —
     | the ticket on the screen is not proof that the person at the keyboard
     | is its reporter.
     */
    public function appeal(): void
    {
        $this->error = null;
        $this->door = 'track';

        if (RateLimiter::tooManyAttempts($key = 'contact-appeal:'.request()->ip(), 5)) {
            $this->error = __('sanabel.contact.too_many');

            return;
        }

        RateLimiter::hit($key, 900);

        $ticket = app(ComplaintService::class)->track($this->trackReference, $this->trackContact);

        if (! $ticket) {
            $this->error = __('sanabel.contact.not_found');

            return;
        }

        try {
            app(ComplaintService::class)->appeal($ticket, $this->appealReason);
        } catch (\RuntimeException $e) {
            $this->error = $e->getMessage();
            $this->tracked = app(ComplaintService::class)->publicView($ticket->refresh());

            return;
        }

        $this->appealReason = '';
        $this->reference = $ticket->reference_no;
        $this->tracked = app(ComplaintService::class)->publicView($ticket->refresh());
    }

    /** The association's own channels. An empty one is not drawn. */
    public function channels(): array
    {
        return collect(['association_email', 'association_phone', 'association_social'])
            ->mapWithKeys(fn (string $key) => [$key => trim((string) Setting::value(
                $key, config('sanabel.setting_defaults.'.$key)
            ))])
            ->filter(fn (string $value) => $value !== '')
            ->all();
    }

    public function render()
    {
        return view('livewire.contact-desk', [
            // T-486 — an ambassador's objection is filed from their own page.
            'categories' => array_diff_key(__('sanabel.complaint_category'), [Complaint::AMBASSADOR_POINTS_CATEGORY => true]),
            'roles' => __('sanabel.complaint_role'),
            'offices' => collect(Complaint::AGAINST_OFFICES)
                ->mapWithKeys(fn (string $office) => [$office => __('sanabel.complaint_against.'.$office)])
                ->all(),
            'channels' => $this->channels(),
            // T-122 — the words under the desk are rows the association edits.
            'page' => Page::where('slug', 'contact')->where('is_published', true)->first(),
        ])->layout('layouts.app');
    }
}
