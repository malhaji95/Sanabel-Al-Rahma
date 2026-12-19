<?php

namespace Database\Seeders;

use App\Models\Permission;
use App\Models\Role;
use App\Services\PermissionService;
use Illuminate\Database\Seeder;

/**
 * docs/04-permissions.md, plus the two launch roles the phases document names
 * separately: basic finance and content/media. Roles are data, so adding one
 * is an insert, not a rewrite.
 */
class RoleAndPermissionSeeder extends Seeder
{
    /**
     * role key => [permission key => scope]. Mirrors the matrix in docs/04-permissions.md.
     *
     * T-443 — read through matrix() below, because two things apply it: this
     * seeder on a fresh database, and `sanabel:permissions-add-missing` on a
     * live one. One copy, so the two cannot disagree.
     */
    private const MATRIX = [
        'beneficiary' => [
            'view_full_case' => 'own',
            'publish_job_profile' => 'own',
            'file_complaint' => 'own',
        ],
        'delegate' => [
            'create_case' => 'all', 'edit_draft' => 'own', 'upload_media' => 'all',
            'record_visit' => 'area', 'recommend' => 'area', 'view_full_case' => 'area',
            'search_by_national_id' => 'area', 'request_change' => 'area',
            // No confirm_delivery: the association decided on 4 Oct 2026 that a
            // delegate verifies and studies, and touches no money — not the
            // transfer, and not the receipt that closes a case.
            'publish_job_profile' => 'area',
            'file_complaint' => 'own', 'view_reports' => 'own',
            // T-433 — the files they studied, or that wait on them.
            'view_medical_details' => 'own', 'edit_medical_details' => 'own',
            // T-442 — the family's activation link, for files in their village.
            'issue_family_activation' => 'area',
        ],
        'area_supervisor' => [
            'create_case' => 'area', 'edit_draft' => 'area', 'upload_media' => 'area',
            'record_visit' => 'area', 'recommend' => 'area', 'view_full_case' => 'area',
            'search_by_national_id' => 'area', 'request_change' => 'area',
            'confirm_delivery' => 'area', 'file_complaint' => 'own', 'view_reports' => 'area',
            /*
             | T-250 — «مشرف المنطقة بيراجع الدراسة وبيقدم توصيته», 4
             | November. Its own key rather than `recommend`, which the
             | delegate holds too: the association named the supervisor for
             | this step, and a key everybody in the field holds would have
             | put the screen in the delegate's panel as well.
             */
            'recommend_graduation' => 'area',
            // T-433 — the files they reviewed, or that wait on them.
            'view_medical_details' => 'own', 'edit_medical_details' => 'own',
        ],
        'case_officer' => [
            'confirm_disbursement' => 'all',
            'create_case' => 'all', 'edit_draft' => 'all', 'upload_media' => 'all',
            'recommend' => 'all', 'view_full_case' => 'all', 'search_by_national_id' => 'all',
            'request_change' => 'all', 'confirm_delivery' => 'all', 'publish_job_profile' => 'all',
            // T-145 — the health path's cards, which no account held.
            'issue_referral' => 'all',
            'file_complaint' => 'own', 'view_reports' => 'all',
            // T-433 — «ضمن نطاق اختصاصهم»: every file the officer may open.
            'view_medical_details' => 'area', 'edit_medical_details' => 'area',
        ],
        // A partner association stands in for the delegate on the files it
        // raises: it enters the data and signs the field step off itself, and
        // the area supervisor then reviews it like any other file. So it holds
        // `recommend`, scoped to its own cases — never to anyone else's.
        'association' => [
            'create_case' => 'own', 'edit_draft' => 'own', 'upload_media' => 'own',
            'view_full_case' => 'own', 'search_by_national_id' => 'own', 'request_change' => 'own',
            'recommend' => 'own', 'confirm_delivery' => 'own', 'publish_job_profile' => 'own',
            'file_complaint' => 'own', 'view_reports' => 'own',
            // T-448 — the medical boxes of the files it registers, while they
            // are still being typed (MedicalAccess::ENTRY_STATUSES). No read
            // key: anybody else's file stays closed to it.
            'edit_medical_details' => 'own',
        ],
        'donor' => [
            'donate' => 'own', 'view_masked_case' => 'all', 'browse_job_market' => 'all',
            'file_complaint' => 'own', 'view_reports' => 'own',
        ],
        'service_provider' => [
            'manage_own_offers' => 'own', 'verify_referral' => 'own', 'confirm_delivery' => 'own',
            'file_complaint' => 'own', 'view_reports' => 'own',
        ],
        /*
         | 16 Oct 2026 — «نحتاج مدير النظام فقط صلاحيات تجهيز النظام فقط».
         |
         | It used to hold every key in the matrix, on the reading that a
         | technical account needs to be able to unstick anything. The
         | association corrected that: preparing the system and deciding
         | inside it are two different jobs, and the account that can grant
         | itself a permission must not be an account whose permissions
         | decide anything.
         |
         | So the row is written out, and PermissionService refuses the rest
         | in code as well — because the one key this role does keep is the
         | key that edits rows like this one.
         |
         | The two anonymisation keys stay by their own decision of 12
         | October: a switch that is closed by default, and a second person
         | to carry it out.
         */
        'admin' => [
            'manage_users' => 'all', 'edit_config' => 'all',
            // T-472 — it starts a stopped account again and stops none, and
            // the campaigns T-457 gave it on 14 December are taken back.
            'reactivate_account' => 'all',
            'request_anonymise' => 'all', 'execute_anonymise' => 'all',
            'view_full_case' => 'all', 'view_masked_case' => 'all',
            'search_by_national_id' => 'all', 'browse_job_market' => 'all', 'view_reports' => 'all',
        ],
        // Money only. Verifying a transfer needs the file number and the
        // amount, never the family behind it, so this role reads the masked
        // case and never the full one.
        'finance' => [
            'reconcile_disbursement' => 'all',
            'verify_payment' => 'all', 'view_masked_case' => 'all',
            'view_reports' => 'all', 'file_complaint' => 'own',
            // T-436 — item 24, the impact report: finance.
            'view_impact_report' => 'all',
        ],
        // Publishes news, pages and banners. Deliberately has no
        // view_full_case and no upload_media: managing content must not open
        // a family's documents.
        'content_manager' => [
            'manage_cms' => 'all', 'view_masked_case' => 'all',
            'file_complaint' => 'own',
        ],
        // Hard rule 1 — the board of trustees is read-only. It holds read
        // permissions only, and PermissionService denies every write key
        // regardless of what is stored. (The association confirmed on 6 Oct
        // that there is no separate board of directors: the trustees are the
        // board, and they look without touching.)
        'council' => [
            'view_full_case' => 'all', 'view_masked_case' => 'all',
            'search_by_national_id' => 'all', 'browse_job_market' => 'all', 'view_reports' => 'all',
            // T-436 — item 24, the impact report: the board.
            'view_impact_report' => 'all',
        ],

        /*
         | The structure the association set out on 5 and 6 October. Roles are
         | rows, so this block is data: what each one may do, and nothing about
         | how the screens are built.
         */

        // The highest account there is. Separate from `admin`, which stays the
        // technical account and is still barred from opening a family file.
        'board_director' => 'all',

        /*
         | 13 Oct 2026 — «مدير مجلس الأمناء ونائبه كامل البيانات»: the deputy
         | reads everything the chairman reads, under his own name.
         |
         | T-473 — 15 December: «تكون صلاحيات نائب رئيس مجلس الأمناء مماثلة
         | لصلاحيات رئيس مجلس الأمناء ضمن تفويض … مع إمكانية منحه صلاحيات
         | إضافية محددة بموجب تفويض». So he no longer holds the chairman's
         | writes of his own: his row is the chairman's read keys, and every
         | write he uses comes from an open delegation (App\Models\Delegation).
         | Not is_read_only, which would refuse the delegated writes as well.
         */
        'deputy_board_director' => [
            'view_full_case' => 'all', 'view_masked_case' => 'all',
            'search_by_national_id' => 'all', 'browse_job_market' => 'all', 'view_reports' => 'all',
            // T-499 — not the confidential reports: «ما بيوصلوا إلا للجنة
            // الرقابة والتدقيق ولرئيس مجلس الأمناء». He reads and handles them
            // under a delegation, as he uses the chairman's other keys.
            'view_impact_report' => 'all',
            // T-487 — the volunteer directory the chairman reads.
            'view_volunteers' => 'all',
        ],

        // The administrative sign-off at the end of the path. Reads widely,
        // approves, and touches neither the data entry nor the execution.
        'executive_director' => [
            'approve_case' => 'all', 'approve_change' => 'all', 'suspend_graduate' => 'all',
            'view_full_case' => 'all', 'view_masked_case' => 'all', 'search_by_national_id' => 'all',
            'handle_complaint' => 'all', 'manage_campaigns' => 'all', 'approve_content' => 'all',
            'approve_disbursement' => 'all',
            /*
             | T-257 gave this office both confidential keys. T-499 — 19
             | December, after a report on the executive director reached him:
             | «البلاغ السري والملاحظة الرقابية ما بيوصلوا إلا للجنة الرقابة
             | والتدقيق ولرئيس مجلس الأمناء، وما بيشوفهن المدير التنفيذي ولا
             | نائبه». Neither key is here, and PermissionService::ONLY_HELD_BY
             | refuses them to this office whatever a later edit says.
             */
            // T-145 — the health path: the cards and the askings before them.
            'issue_referral' => 'all',
            /*
             | T-105 — mass distributions and the allocation of general money
             | to families. Both were the administrator's screens, and both
             | are decisions about who gets paid what, so the instruction of
             | 16 October took them off that account. Nobody held the key but
             | the chairman, which would have left two working screens with
             | one person in the building able to open them.
             |
             | Placed here because every other operational approval already
             | is: the file, the change, the campaign, the payment. If the
             | association would rather the treasurer ran the distributions,
             | it is this line that moves.
             */
            'manage_distribution' => 'all',
            'file_complaint' => 'own', 'view_reports' => 'all',
            // 12 Oct 2026 — anonymisation is theirs and the chairman's, nobody
            // else's. The chairman holds every key, so this is the other half
            // of the pair, and the two-person rule makes them each other's.
            'request_anonymise' => 'all', 'execute_anonymise' => 'all',
            /*
             | 13 Oct 2026 — «مع امكانية تحديد الصلاحيات واظهار البيانات من قبل
             | المدير التنفيذي». The settings screen is where «إظهار البيانات»
             | is decided: the funding share, and the switches for what a donor
             | sees.
             |
             | It also repairs a contradiction of our own making. T-75 put the
             | administrator's anonymisation door in the hands of the two
             | directors and their deputies — and the page itself was open to
             | `edit_config` alone, so the account that holds the key could not
             | reach the lock. Found by the training capture, which opened the
             | screen as the director and was answered 403.
             */
            'edit_config' => 'all',
            'waive_conflict' => 'all',
            // T-432 — a question for the sharia committee is put by the two
            // directors, their deputies, and the chairman (who holds it
            // through 'all'; his deputy under a delegation, T-473).
            'refer_to_sharia' => 'all',
            // T-436 — item 24, the impact report: the director, his deputy,
            // the board and finance. The chairman holds it through 'all',
            // his deputy through his own row of reads.
            'view_impact_report' => 'all',
            // T-450 — stopping an account from an unusual-behaviour alert.
            // T-472 — and on every other path: the chairman (through 'all'),
            // this role and its deputy, nobody else
            // (PermissionService::ONLY_HELD_BY).
            'suspend_account' => 'all',
            // T-488 — «معتمد ثالث يقرر» on an ambassador's points; the
            // chairman and his deputy hold it through 'all'.
            'approve_ambassador_correction' => 'all',
            // T-487 — «المدير المختص» when the volunteer path's manager is absent (ت04).
            // T-493 — ت04 names the executive director «عند غياب مدير المسار أو
            // تجاوز سقف تفويضه», so the stand-in keeps deciding the volunteers
            // and approves with the manager.
            'decide_volunteering' => 'all',
            'approve_volunteering' => 'all',
        ],

        // Same powers, own account, own name on every action. The time-bounded
        // delegation the association asked about is phase two; today a deputy
        // simply holds the role.
        'deputy_executive_director' => [
            'approve_case' => 'all', 'approve_change' => 'all', 'suspend_graduate' => 'all',
            'view_full_case' => 'all', 'view_masked_case' => 'all', 'search_by_national_id' => 'all',
            'handle_complaint' => 'all', 'manage_campaigns' => 'all', 'approve_content' => 'all',
            'approve_disbursement' => 'all', 'manage_distribution' => 'all',
            // T-488 — the third hand on an ambassador's points.
            'approve_ambassador_correction' => 'all',
            // T-499 — and neither confidential key, as the director (above).
            'file_complaint' => 'own', 'view_reports' => 'all',
            // 13 Oct 2026 — the authorised became four: both directors and
            // both deputies.
            'request_anonymise' => 'all', 'execute_anonymise' => 'all',
            // And the deputy holds the same key to the settings screen, for
            // the same reason: a deputy is an account, not a shared login.
            'edit_config' => 'all',
            'waive_conflict' => 'all',
            // T-432
            'refer_to_sharia' => 'all',
            // T-436
            'view_impact_report' => 'all',
            // T-450
            'suspend_account' => 'all',
            // T-487, T-493
            'decide_volunteering' => 'all',
            'approve_volunteering' => 'all',
        ],

        'deputy_area_supervisor' => [
            'create_case' => 'area', 'edit_draft' => 'area', 'upload_media' => 'area',
            'record_visit' => 'area', 'recommend' => 'area', 'view_full_case' => 'area',
            'search_by_national_id' => 'area', 'request_change' => 'area',
            'confirm_delivery' => 'area', 'file_complaint' => 'own', 'view_reports' => 'area',
            // T-250 — the deputy holds the role, so the deputy holds the step.
            'recommend_graduation' => 'area',
            // T-433 — and the medical details of the files they reviewed.
            'view_medical_details' => 'own', 'edit_medical_details' => 'own',
        ],

        // Money out: raises the disbursement and executes it once approved.
        // Reads the masked case only — paying a family needs the file number
        // and the amount, never the household behind them.
        'treasurer' => [
            'raise_disbursement_order' => 'all', 'execute_disbursement' => 'all',
            'verify_payment' => 'all', 'view_masked_case' => 'all',
            'view_reports' => 'all', 'file_complaint' => 'own',
        ],

        // Oversight: sees everything, changes nothing. is_read_only below is
        // what enforces that, so no stored grant can make this role write.
        /*
         | T-305 — «عدم إتاحة تجاوز المنع إلا بصلاحية مستقلة». `waive_conflict`
         | مفتاحٌ قائم بذاته لا يأتي مع الاعتماد: من يعتمد الملفّات ليس بذلك
         | وحده مخوَّلًا برفع مانعٍ عن نفسه أو عن غيره. ومن يرفعه لا يكون هو
         | الممنوع, والسبب مكتوب, والأمر كلّه في سجلّ التدقيق حيث تقرؤه
         | لجنة الرقابة.
         */
        'oversight_director' => [
            'view_full_case' => 'all', 'view_masked_case' => 'all',
            'search_by_national_id' => 'all', 'view_reports' => 'all',
            /*
             | T-257 — the oversight committee reads the confidential
             | reports, because they are the reason that path exists.
             |
             | T-499 — and handles them, with the chairman and nobody else:
             | «ما بيوصلوا إلا للجنة الرقابة والتدقيق ولرئيس مجلس الأمناء …
             | والمعالج بيغير الحالة ويكتب المعالجة بس». The one write this
             | read-only role holds (PermissionService::READ_ONLY_MAY_HOLD).
             */
            'read_confidential_complaint' => 'all',
            'handle_confidential_complaint' => 'all',
        ],

        /*
         | T-312 — «هو هذا الشخص الي عنده شاشة الي يقدر يتابعه الكل ويوجه الكل
         | إلى اكمال حالات المتوقفة عنده بدون ما يقوم بي اي تعديل», 20 November.
         |
         | The same keys as the oversight director, less one: the confidential
         | complaints are the oversight committee's to read, and following up
         | a stalled file is not that. So the screen he was described by —
         | «متابعة الاعتمادات», which shows every held file by whose desk it
         | waits on and for how long — opens to him because it asks for
         | `view_reports` and nothing else, and `is_read_only` below refuses
         | him every write, whatever a later matrix edit might grant.
         */
        'operations_officer' => [
            'view_full_case' => 'all', 'view_masked_case' => 'all',
            'search_by_national_id' => 'all', 'view_reports' => 'all',
            // T-487 — he follows the volunteer path as he follows the files,
            // and writes nothing in it (decision of 20 November).
            'view_volunteers' => 'all',
        ],

        // Enters and completes, never approves.
        'data_officer' => [
            'edit_draft' => 'all', 'upload_media' => 'all', 'view_full_case' => 'all',
            'search_by_national_id' => 'all', 'request_change' => 'all',
            'file_complaint' => 'own', 'view_reports' => 'own',
            // T-448 — as the association: its own files, while being typed.
            'edit_medical_details' => 'own',
        ],

        // Checks the entry: completeness, duplicates, sending a file back.
        /*
         | T-143 — «صفحة مسؤول البيانات: لما تجي التبرعات لعنده يقدر يعمل طلب
         | صرف ويطلع لامين الصندوق, ويتم بعدين يطلع عند المدير التنفيذي ويعمل
         | موافقة, ويرجع لامين الصندوق ويعمل التحويل», 28 October.
         |
         | The first step of the money path — «this family is owed this much
         | this month» — was the case officer's and the data manager's. The
         | association put it in this account's hands as well; the four steps
         | after it do not move, and no account holds two of them.
         */
        'data_supervisor' => [
            'confirm_disbursement' => 'all',
            'create_case' => 'all', 'edit_draft' => 'all', 'upload_media' => 'all',
            'merge_duplicates' => 'all', 'view_full_case' => 'all', 'search_by_national_id' => 'all',
            'request_change' => 'all', 'approve_change' => 'all',
            'file_complaint' => 'own', 'view_reports' => 'all',
            // T-442 — «مسؤول البيانات» issues the family's activation link.
            'issue_family_activation' => 'all',
            // T-448 — as the association: its own files, while being typed.
            'edit_medical_details' => 'own',
            // T-487 — «مسؤول البيانات يراجع التكرار والمهارات والأدلة
            // والساعات» (ت04): the phone, the skills and the hours.
            'review_volunteers' => 'all', 'view_volunteers' => 'all',
        ],

        // Over the data system as a whole, and out of the assessment and the money.
        'data_manager' => [
            'confirm_disbursement' => 'all', 'edit_draft' => 'all', 'merge_duplicates' => 'all', 'view_full_case' => 'all',
            'view_masked_case' => 'all', 'search_by_national_id' => 'all',
            'approve_change' => 'all', 'file_complaint' => 'own', 'view_reports' => 'all',
            // T-448 — as the association: its own files, while being typed.
            'edit_medical_details' => 'own',
        ],

        /*
         | T-432 — item 17. «موافقين على إضافة الأدوار الأربعة … مع عدم منح هذه
         | الأدوار صلاحيات تعديل ملفات الأسر أو تنفيذ العمليات المالية».
         | PermissionService::ROLE_CEILING holds that line in code, so these
         | rows are what each role does and the ceiling is what none of them
         | can be given.
         */

        // Receives a complaint, refers it to an owner, follows it to closed.
        // The confidential keys stay with the few who hold them (T-257).
        'complaints_officer' => [
            'handle_complaint' => 'all',
        ],

        // Reads what is referred to it and records the opinion. The question
        // and the file behind it are not theirs to change.
        'sharia_committee' => [
            'record_sharia_opinion' => 'all',
        ],

        // Reads the audit log and the exceptions report, and hears the
        // security alerts once the association names the role for them. The
        // reads come from those screens' own policies; the role holds no key
        // and is read-only, so nothing it is given later can write.
        'data_protection_officer' => [],

        // One account per provider, created by the administrator. No key and
        // no panel until an integration is named; its keys arrive with it.
        'integration' => [],

        /*
         | T-433 — item 20 names «مدير ومسؤولي المسار الصحي», and neither the
         | matrix nor the spec had them. Each opens a file in full, which is
         | the one key that opens one at all, and reads its medical details.
         | Nothing else: no edit, no referral card, no money.
         */
        'health_path_manager' => [
            'view_full_case' => 'all', 'view_medical_details' => 'area',
        ],
        'health_path_officer' => [
            'view_full_case' => 'all', 'view_medical_details' => 'area',
        ],

        /*
         | T-487 — the two titles ت04 names for the volunteer path, verbatim.
         | Neither opens a family file: an opportunity is a public place, never
         | a household. Both cover the whole governorate.
         |
         | T-493 — the association, 16 December: «يكون قبول ورفض المتطوعين
         | والتشغيل اليومي ومتابعة الحملات والتكليفات من اختصاص مسؤول المسار،
         | بينما مدير المسار يكون دوره إشرافي وتطويري ومتابعة المشاريع
         | والشراكات والاعتمادات ضمن صلاحياته». The officer drafts, runs and
         | decides; the manager reads the whole path and approves: publishing,
         | and closing or cancelling what was published (ت04).
         */
        'volunteer_path_manager' => [
            'approve_volunteering' => 'all', 'view_volunteers' => 'all',
        ],
        'volunteer_path_officer' => [
            'manage_volunteering' => 'all', 'decide_volunteering' => 'all', 'view_volunteers' => 'all',
        ],
    ];

    /*
     | T-433 — the keys an 'all' role does not pick up by being 'all'. The
     | chairman and his deputy read the file in full (13 October), and item
     | 20, later and particular, names who reads its medical details; they
     | are not among them. Break glass still opens it, with a written reason.
     */
    private const NOT_GRANTED_BY_ALL = [
        'view_medical_details', 'edit_medical_details',
        // T-442 — item 15 names the delegate and «مسؤول البيانات», nobody else.
        'issue_family_activation',
        // T-487 — ت04 names «مسؤول البيانات» for this check, nobody else.
        'review_volunteers',
    ];

    /** Roles that may look but never write, whatever the matrix says. */
    private const READ_ONLY = ['council', 'oversight_director', 'operations_officer', 'data_protection_officer'];

    public function run(): void
    {
        foreach (PermissionService::permissionKeys() as $key) {
            /*
             | T-145 — updateOrCreate, not firstOrCreate: a key seeded before
             | its Arabic name existed kept the untranslated placeholder as
             | its name for ever, and the permission matrix printed it.
             */
            Permission::updateOrCreate(['key' => $key], ['name_ar' => __('sanabel.permissions.keys.'.$key, [], 'ar')]);
        }

        $permissions = Permission::pluck('id', 'key');

        foreach (self::matrix($permissions->keys()->all()) as $roleKey => $grants) {
            $role = Role::updateOrCreate(['key' => $roleKey], self::roleAttributes($roleKey));

            $role->permissions()->sync(
                collect($grants)->mapWithKeys(fn ($scope, $key) => [$permissions[$key] => ['scope' => $scope]])->all()
            );
        }
    }

    /**
     * T-443 — the matrix as it is applied: role key => [permission key => scope],
     * with an 'all' role expanded over the keys given, less NOT_GRANTED_BY_ALL.
     *
     * @param  array<int,string>  $permissionKeys  the keys that exist
     * @return array<string,array<string,string>>
     */
    public static function matrix(array $permissionKeys): array
    {
        $resolved = [];

        foreach (self::MATRIX as $roleKey => $grants) {
            $resolved[$roleKey] = $grants === 'all'
                ? array_fill_keys(array_values(array_diff($permissionKeys, self::NOT_GRANTED_BY_ALL)), 'all')
                : $grants;

            // T-472 — a key held by named roles only is not picked up by
            // being 'all': the chairman's deputy stops no account, and the
            // chairman starts none again.
            $resolved[$roleKey] = array_filter(
                $resolved[$roleKey],
                fn (string $key) => ! PermissionService::ceilingRefuses($roleKey, $key),
                ARRAY_FILTER_USE_KEY,
            );
        }

        return $resolved;
    }

    /** T-443 — the columns a role row is created with. */
    public static function roleAttributes(string $roleKey): array
    {
        // T-432 — the names live in lang/ar, copied there verbatim.
        return ['name_ar' => __('sanabel.role_names.'.$roleKey, [], 'ar'), 'is_read_only' => in_array($roleKey, self::READ_ONLY, true)];
    }
}
