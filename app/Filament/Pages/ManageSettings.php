<?php

namespace App\Filament\Pages;

use App\Models\AuditLog;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\Region;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Payments\ShamCash\ShamCashPayment;
use App\Services\AnonymiseService;
use App\Services\DonationExtras;
use App\Services\DonationRefundService;
use App\Services\Features;
use App\Services\GeneralMoneyService;
use App\Services\MtnSms;
use App\Services\SocialLinks;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Support\Facades\Lang;

/**
 * Every operational default from docs/07-decisions.md lives in one table so it
 * changes without a deploy. This is the screen that changes it.
 */
class ManageSettings extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static string $view = 'filament.pages.manage-settings';

    public ?array $data = [];

    /** T-429, third round — the notice-sending settings that mean nothing at zero. */
    private const AT_LEAST_ONE = [
        'notification_retry_max_attempts',
        'notification_retry_backoff_minutes',
        'notification_send_lease_minutes',
        // T-436 — a threshold of zero would print every small count.
        'impact_report_min_cell',
        // T-442 — a link good for no days, or closed before its first try.
        'family_activation_days',
        'family_activation_max_attempts',
        // T-485 — the unit A is divided by, and the windows of the points.
        'ambassador_unit',
        'ambassador_referral_days',
        'ambassador_instalment_months',
        // T-486 — a sunbula of no points would be a division by nothing.
        'ambassador_sunbula_points',
        // T-488 — the index divides by each target.
        'ambassador_index_financial_target',
        'ambassador_index_new_target',
        'ambassador_index_months_target',
        'ambassador_index_returning_target',
        // T-487 — a phone code good for no minutes, or closed before its first try.
        'volunteer_code_minutes',
        'volunteer_code_attempts',
    ];

    /**
     * T-431 — settings that take a range rather than "any number": [min, max].
     * T-447 — public, so the page that reads one clamps it to the same range.
     */
    public const RANGES = [
        'campaigns_autoplay_seconds' => [3, 15],
        // T-466 — the association's thirty days is a ceiling, not a default.
        'conflict_waiver_max_days' => [1, 30],
    ];

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.system');
    }

    public static function getNavigationLabel(): string
    {
        return __('sanabel.settings.title');
    }

    public function getTitle(): string
    {
        return __('sanabel.settings.title');
    }

    public static function canAccess(): bool
    {
        return auth()->user()?->can_('edit_config') ?? false;
    }

    /**
     * Who may move a switch. The administrator's own door belongs to the
     * accounts the association named as authorised, so the administrator
     * cannot open it for himself; the rest of the switches follow
     * `edit_config` like every other setting.
     *
     * T-473 — the chairman's deputy moves that door only while he acts as the
     * chairman, under a delegation of every key: a delegation of
     * `edit_config` alone opens the screen and not this switch.
     */
    public static function maySwitch(string $key): bool
    {
        $user = auth()->user();

        // T-476 — the Sharia hold is the association's to lift, as the
        // anonymisation door is, and never the technical account's. T-473 —
        // the chairman's deputy only under a delegation of every key.
        if (in_array($key, [AnonymiseService::ADMIN_SWITCH, GeneralMoneyService::SHARIA_HOLD], true)) {
            return $user !== null && AnonymiseService::holdsAnAuthorisedOffice($user);
        }

        return (bool) $user?->can_('edit_config');
    }

    /** T-494 — where the volunteer path's support money goes. */
    public static function mayChooseSupportCampaign(): bool
    {
        return (bool) auth()->user()?->can_('manage_campaigns');
    }

    public function mount(): void
    {
        $wallet = Setting::value('platform_wallet', []);

        $this->form->fill(array_merge(
            collect(config('sanabel.setting_defaults'))
                ->mapWithKeys(fn ($default, $key) => [$key => Setting::value($key, $default)])
                ->all(),
            [
                'platform_wallet_number' => $wallet['number'] ?? null,
                'platform_wallet_holder' => $wallet['holder'] ?? null,
                'platform_wallet_account' => $wallet['account'] ?? null,
                // T-494 — not a number of `setting_defaults`: a campaign, or none.
                'volunteer_support_campaign_id' => ((int) Setting::value('volunteer_support_campaign_id')) ?: null,
                // T-498 — the channel the fee is read from, and the four texts.
                DonationExtras::FEE_CHANNEL => DonationExtras::channel(),
            ],
            collect(DonationExtras::TEXTS)
                ->mapWithKeys(fn (string $key) => [$key => (string) Setting::value($key, '')])
                ->all(),
            // T-355 — the doors, read through the same service the routes ask.
            // T-428 — as one of three, with the pilot regions beside it.
            collect(array_keys(Features::all()))
                ->mapWithKeys(fn (string $feature) => [
                    'feature_'.$feature => Features::mode($feature),
                    'feature_'.$feature.'_regions' => Features::regions($feature),
                ])
                ->all(),
        ));
    }

    public function form(Forms\Form $form): Forms\Form
    {
        // Every numeric default draws itself. The routing settings are a mode
        // and two wallet fields, so they are written out rather than generated.
        $numeric = collect(config('sanabel.setting_defaults'))
            // T-498 — the share's ceiling is drawn in the donation options' section.
            ->filter(fn ($default, $key) => is_int($default) && ! in_array($key, DonationExtras::NUMBERS, true))
            ->map(fn ($default, $key) => Forms\Components\TextInput::make($key)
                ->label(__('sanabel.settings.keys.'.$key))
                // T-466 — the sentence under a number, where one is written.
                ->helperText(Lang::has('sanabel.settings.help.'.$key) ? __('sanabel.settings.help.'.$key) : null)
                ->numeric()
                ->minValue(self::RANGES[$key][0] ?? (in_array($key, self::AT_LEAST_ONE, true) ? 1 : null))
                ->maxValue(self::RANGES[$key][1] ?? null)
                // T-447 — a range is whole numbers: «4.5» seconds is refused
                // here rather than cut to 4 where it is read. Only a range:
                // `integer(false)` would take `numeric` off every other field.
                ->when(isset(self::RANGES[$key]), fn (Forms\Components\TextInput $input) => $input->integer())
                ->required())
            ->values()
            ->all();

        /*
         | T-75 — the switches. The administrator's door is one of them, and it
         | is shown only to the accounts that themselves hold the authority:
         | a door the administrator can open for himself is not a door.
         */
        $switches = collect(config('sanabel.setting_defaults'))
            // T-438 — the SMS switch is drawn in its own section below.
            // T-498 — and the donation options' three in theirs.
            ->filter(fn ($default, $key) => is_bool($default) && $key !== 'sms_enabled'
                && ! in_array($key, DonationExtras::SWITCHES, true))
            ->map(fn ($default, $key) => Forms\Components\Toggle::make($key)
                ->label(__('sanabel.settings.keys.'.$key))
                ->helperText(__('sanabel.settings.help.'.$key))
                ->visible(fn () => self::maySwitch($key))
                ->dehydrated(fn () => self::maySwitch($key)))
            ->values()
            ->all();

        /*
         | T-355 — the doors. A section of their own, because closing one is
         | not the same kind of act as changing a number: it takes a path off
         | the site for everybody, including whoever follows a link somebody
         | forwarded last year.
         |
         | T-428 — a door is no longer only open or shut: it can open in a few
         | pilot regions first. So each is a choice of three, and the regions
         | are asked for only when the third is chosen, and then required — a
         | pilot with no region named would be a door shut by another name.
         */
        $pilotRegions = fn () => Region::orderBy('name_ar')->pluck('name_ar', 'id')->all();

        $doors = [
            Forms\Components\Section::make(__('sanabel.features.title'))
                ->description(__('sanabel.features.help'))
                ->schema(collect(array_keys(Features::all()))
                    ->flatMap(fn (string $feature) => [
                        Forms\Components\Select::make('feature_'.$feature)
                            ->label(__('sanabel.features.'.$feature))
                            ->options([
                                Features::ALL => __('sanabel.features.modes.all'),
                                Features::OFF => __('sanabel.features.modes.off'),
                                Features::REGIONS => __('sanabel.features.modes.regions'),
                            ])
                            ->required()
                            ->live(),
                        Forms\Components\Select::make('feature_'.$feature.'_regions')
                            ->label(__('sanabel.features.regions'))
                            ->helperText(__('sanabel.features.regions_help'))
                            ->multiple()
                            ->searchable()
                            ->options($pilotRegions)
                            ->visible(fn (Forms\Get $get) => $get('feature_'.$feature) === Features::REGIONS)
                            ->required(fn (Forms\Get $get) => $get('feature_'.$feature) === Features::REGIONS),
                    ])
                    ->all())
                ->collapsed(),
        ];

        return $form
            ->schema(array_merge($numeric, $switches, $doors, [$this->smsSection(), $this->extrasSection()], [
                Forms\Components\TextInput::make('platform_wallet_number')
                    ->label(__('sanabel.settings.keys.platform_wallet_number')),

                Forms\Components\TextInput::make('platform_wallet_holder')
                    ->label(__('sanabel.settings.keys.platform_wallet_holder')),

                /*
                 | T-332 — the number a donor types by hand, beside the one
                 | the code carries. Left empty it is simply not drawn.
                 */
                Forms\Components\TextInput::make('platform_wallet_account')
                    ->label(__('sanabel.settings.keys.platform_wallet_account'))
                    ->helperText(__('sanabel.settings.help.platform_wallet_account')),

                /*
                 | T-251 — what the gift card prints under the association's
                 | own name. Empty until they verify the one and adopt the
                 | other, and an empty field is simply not drawn.
                 */
                Forms\Components\TextInput::make('association_legal_name')
                    ->label(__('sanabel.settings.keys.association_legal_name'))
                    ->helperText(__('sanabel.settings.help.association_legal_name')),

                Forms\Components\TextInput::make('association_licence_no')
                    ->label(__('sanabel.settings.keys.association_licence_no'))
                    ->helperText(__('sanabel.settings.help.association_licence_no')),

                // T-439 — the decision's date, printed in the footer's licence line.
                Forms\Components\TextInput::make('association_licence_date')
                    ->label(__('sanabel.settings.keys.association_licence_date'))
                    ->helperText(__('sanabel.settings.help.association_licence_date')),

                Forms\Components\TextInput::make('association_website')
                    ->label(__('sanabel.settings.keys.association_website'))
                    ->helperText(__('sanabel.settings.help.association_website'))
                    ->url(),

                // T-258 — the contact page's own channels.
                Forms\Components\TextInput::make('association_email')
                    ->label(__('sanabel.settings.keys.association_email'))
                    ->helperText(__('sanabel.settings.help.association_channels'))
                    ->email(),

                Forms\Components\TextInput::make('association_phone')
                    ->label(__('sanabel.settings.keys.association_phone'))
                    ->helperText(__('sanabel.settings.help.association_channels')),

                Forms\Components\TextInput::make('association_social')
                    ->label(__('sanabel.settings.keys.association_social'))
                    ->helperText(__('sanabel.settings.help.association_channels')),

                /*
                 | T-408 — «كذالك أضافة باقي المنصات مشان بس نعمل حساب يتم
                 | أضافتهم يكونو جاهزين ضمن النظام من داخل مو خارجي»,
                 | 12 December.
                 |
                 | One box per platform the identity has an icon for, all of
                 | them here whether an account exists or not: the day one
                 | does, it is a line typed on this screen and the circle
                 | appears in the footer. An empty box draws nothing.
                 */
                ...collect(SocialLinks::PLATFORMS)
                    ->map(fn (string $platform) => Forms\Components\TextInput::make('social_'.$platform)
                        ->label(__('sanabel.social.'.$platform))
                        ->helperText(__('sanabel.settings.help.social_links'))
                        ->url())
                    ->all(),

                /*
                 | T-95 — OPS-03. Who hears a security alert. Roles rather than
                 | addresses: an address in a settings row is a copy that goes
                 | stale the day someone leaves, and a role follows whoever
                 | holds it. Empty means nothing is sent, and the helper text
                 | says so rather than leaving it to be discovered.
                 */
                /*
                 | T-106 — the heading over the family's story. Four wordings
                 | the association offered on 16 October and chose none of,
                 | so the choice is theirs to make and remake here.
                 */
                Forms\Components\Select::make('story_title')
                    ->label(__('sanabel.settings.keys.story_title'))
                    ->helperText(__('sanabel.settings.help.story_title'))
                    ->options(__('sanabel.masked.story_titles'))
                    ->selectablePlaceholder(false),

                /*
                 | T-356 — the roles that may open a break-glass grant. Empty
                 | means nobody can, which is the honest state until the
                 | association says otherwise.
                 */
                Forms\Components\Select::make('break_glass_roles')
                    ->label(__('sanabel.settings.keys.break_glass_roles'))
                    ->helperText(__('sanabel.settings.help.break_glass_roles'))
                    ->multiple()
                    ->options(fn () => Role::orderBy('id')->pluck('name_ar', 'key'))
                    ->columnSpanFull(),

                Forms\Components\Select::make('security_alert_roles')
                    ->label(__('sanabel.settings.keys.security_alert_roles'))
                    ->helperText(__('sanabel.settings.help.security_alert_roles'))
                    ->multiple()
                    ->options(fn () => Role::orderBy('id')->pluck('name_ar', 'key'))
                    ->columnSpanFull(),

                /*
                 | T-384 — من يرى زرَّ الدفعِ عبرَ شام كاش ما دامَ تحتَ التجربة.
                 | قائمةٌ فارغةٌ تعني «للجميع»، فهي الحالُ يومَ يُفتَحُ الدفع.
                 */
                Forms\Components\Select::make(ShamCashPayment::TESTERS)
                    ->label(__('sanabel.settings.keys.shamcash_testers'))
                    ->helperText(__('sanabel.settings.help.shamcash_testers'))
                    ->multiple()
                    ->searchable()
                    ->options(fn () => User::orderBy('name')->pluck('name', 'id'))
                    ->columnSpanFull(),

                /*
                 | T-239 — the association's own reasons for reopening a file.
                 | Typed here rather than by us, because a list of reasons is
                 | the association's vocabulary and the record is only
                 | countable while the list is closed.
                 */
                /*
                 | T-240 — who hears that a task went past its window, and
                 | who hears about it above them. Two lists of roles, so the
                 | day they create «مدير عمليات» it is a line on this screen.
                 */
                Forms\Components\Select::make('data_task_alert_roles')
                    ->label(__('sanabel.settings.keys.data_task_alert_roles'))
                    ->helperText(__('sanabel.settings.help.data_task_alert_roles'))
                    ->multiple()
                    ->options(fn () => Role::orderBy('id')->pluck('name_ar', 'key'))
                    ->columnSpanFull(),

                Forms\Components\Select::make('data_task_escalation_roles')
                    ->label(__('sanabel.settings.keys.data_task_escalation_roles'))
                    ->helperText(__('sanabel.settings.help.data_task_escalation_roles'))
                    ->multiple()
                    ->options(fn () => Role::orderBy('id')->pluck('name_ar', 'key'))
                    ->columnSpanFull(),

                Forms\Components\Select::make('weekend_days')
                    ->label(__('sanabel.settings.keys.weekend_days'))
                    ->helperText(__('sanabel.settings.help.weekend_days'))
                    ->multiple()
                    ->options(__('sanabel.weekdays'))
                    ->columnSpanFull(),

                Forms\Components\TagsInput::make('reopen_reasons')
                    ->label(__('sanabel.settings.keys.reopen_reasons'))
                    ->helperText(__('sanabel.settings.help.reopen_reasons'))
                    ->columnSpanFull(),

                /*
                 | T-487 — the volunteer's skills, in the association's own
                 | words, and which of them are sensitive (ت17). Lists, like
                 | the reasons above.
                 */
                ...collect(['volunteer_skills', 'volunteer_sensitive_skills'])
                    ->map(fn (string $key) => Forms\Components\TagsInput::make($key)
                        ->label(__('sanabel.settings.keys.'.$key))
                        ->helperText(__('sanabel.settings.help.'.$key))
                        ->columnSpanFull())
                    ->all(),

                /*
                 | T-494 — «ودعم المسار بشكل عام»: the campaign the volunteer
                 | page's support button opens. Only a published campaign; no
                 | new kind of money, the campaign's own flow takes it. Where
                 | the money goes is the campaigns' holders' choice
                 | (`manage_campaigns`): the technical account, which opens
                 | this screen, neither sees nor moves it.
                 */
                Forms\Components\Select::make('volunteer_support_campaign_id')
                    ->visible(fn () => self::mayChooseSupportCampaign())
                    ->dehydrated(fn () => self::mayChooseSupportCampaign())
                    ->label(__('sanabel.settings.keys.volunteer_support_campaign_id'))
                    ->helperText(__('sanabel.settings.help.volunteer_support_campaign_id'))
                    ->options(fn () => Campaign::query()->where('is_published', true)->orderByDesc('id')
                        ->get(['id', 'reference_no', 'title_ar'])
                        ->mapWithKeys(fn (Campaign $c) => [$c->id => trim(($c->reference_no ? $c->reference_no.' — ' : '').$c->title_ar)])
                        ->all())
                    ->searchable()
                    ->columnSpanFull(),
            ]))
            ->columns(2)
            ->statePath('data');
    }

    public function save(): void
    {
        abort_unless(auth()->user()->can_('edit_config'), 403);

        $state = $this->form->getState();

        Setting::put('platform_wallet', [
            'number' => filled($state['platform_wallet_number'] ?? null)
                ? trim((string) $state['platform_wallet_number'])
                : null,
            'holder' => filled($state['platform_wallet_holder'] ?? null)
                ? trim((string) $state['platform_wallet_holder'])
                : null,
            'account' => filled($state['platform_wallet_account'] ?? null)
                ? trim((string) $state['platform_wallet_account'])
                : null,
        ]);

        Setting::put('security_alert_roles', array_values(array_filter(
            (array) ($state['security_alert_roles'] ?? [])
        )));

        Setting::put(ShamCashPayment::TESTERS, array_values(array_filter(array_map(
            'intval', (array) ($state[ShamCashPayment::TESTERS] ?? [])
        ))));

        Setting::put('reopen_reasons', array_values(array_filter(array_map(
            fn ($reason) => trim((string) $reason),
            (array) ($state['reopen_reasons'] ?? [])
        ))));

        // T-498 — the suggested shares, whole and positive, once each.
        Setting::put(DonationExtras::SUSTAIN_AMOUNTS, array_values(array_unique(array_filter(array_map(
            'intval', (array) ($state[DonationExtras::SUSTAIN_AMOUNTS] ?? [])
        ), fn (int $amount) => $amount > 0))));
        unset($state[DonationExtras::SUSTAIN_AMOUNTS]);

        // A channel with a fee rule in force, or the one already stored.
        $channel = trim((string) ($state[DonationExtras::FEE_CHANNEL] ?? ''));
        Setting::put(DonationExtras::FEE_CHANNEL, array_key_exists($channel, DonationRefundService::channels()) ? $channel : DonationExtras::channel());
        unset($state[DonationExtras::FEE_CHANNEL]);

        foreach (DonationExtras::TEXTS as $key) {
            Setting::put($key, trim((string) ($state[$key] ?? '')));
            unset($state[$key]);
        }

        // T-487 — the two skill lists, trimmed, as the reasons are.
        foreach (['volunteer_skills', 'volunteer_sensitive_skills'] as $key) {
            Setting::put($key, array_values(array_unique(array_filter(array_map(
                fn ($skill) => trim((string) $skill),
                (array) ($state[$key] ?? [])
            )))));
            unset($state[$key]);
        }

        // T-251 — two free-text strings, trimmed and stored as typed.
        foreach ([
            'association_legal_name', 'association_licence_no', 'association_licence_date', 'association_website',
            'association_email', 'association_phone', 'association_social',
            // T-408 — one row per platform, saved as typed and trimmed.
            ...array_map(fn (string $platform) => 'social_'.$platform, SocialLinks::PLATFORMS),
        ] as $key) {
            Setting::put($key, trim((string) ($state[$key] ?? '')));
            unset($state[$key]);
        }

        // T-240 — the two audiences and the association's own week. Stored
        // as they came, and held to the keys the screen offered.
        foreach (['data_task_alert_roles', 'data_task_escalation_roles', 'weekend_days', 'break_glass_roles'] as $key) {
            Setting::put($key, array_values(array_filter((array) ($state[$key] ?? []))));
            unset($state[$key]);
        }

        // T-494 — a published campaign, or 0 for none (the row holds no null).
        // Without `manage_campaigns` the stored choice is left as it is.
        if (self::mayChooseSupportCampaign()) {
            $support = (int) ($state['volunteer_support_campaign_id'] ?? 0);
            Setting::put('volunteer_support_campaign_id', $support > 0 && Campaign::whereKey($support)->where('is_published', true)->exists() ? $support : 0);
        }
        unset($state['volunteer_support_campaign_id']);

        unset(
            $state['platform_wallet_number'], $state['platform_wallet_holder'],
            $state['security_alert_roles'], $state['reopen_reasons'],
            $state[ShamCashPayment::TESTERS],
        );

        /*
         | T-355 — the doors, before the loop below, which reads its keys out
         | of `setting_defaults` and would not know what to make of these.
         | Each is an ordinary settings row, so rule 4 records who closed it.
         | T-428 — written through the service, which alone knows how a
         | pilot is stored.
         */
        foreach (array_keys(Features::all()) as $feature) {
            Features::put(
                $feature,
                (string) ($state['feature_'.$feature] ?? Features::ALL),
                (array) ($state['feature_'.$feature.'_regions'] ?? []),
            );
            unset($state['feature_'.$feature], $state['feature_'.$feature.'_regions']);
        }

        $defaults = config('sanabel.setting_defaults');

        foreach ($state as $key => $value) {
            if (is_bool($defaults[$key] ?? null)) {
                abort_unless(self::maySwitch($key), 403);

                Setting::put($key, (bool) $value);

                continue;
            }

            /*
             | T-106 — a setting that is a word rather than a number. The
             | loop below used to cast everything that was not a switch to an
             | integer, which would have stored the story's heading as 0. The
             | value is held to the list it was offered from, so a hand-made
             | request cannot write a key that has no translation behind it.
             */
            if (is_string($defaults[$key] ?? null)) {
                $allowed = array_keys(__('sanabel.masked.story_titles'));

                Setting::put($key, in_array($value, $allowed, true) ? $value : $defaults[$key]);

                continue;
            }

            Setting::put($key, (int) $value);
        }

        Notification::make()->title(__('sanabel.settings.saved'))->success()->send();
    }

    /**
     * T-498 — «من لوحة التحكم نحتاج: إمكانية تفعيل وإيقاف كل خيار بشكل مستقل؛
     * تحديد أجور الدفع والتحويل بحسب مزود الخدمة، كنسبة أو مبلغ ثابت؛ تحديد
     * مبالغ الاستدامة المقترحة وتعديلها؛ التحكم بالعناوين والنصوص التوضيحية».
     *
     * The percentage or fixed fee itself is the channel's row on «رسوم
     * القنوات» (T-346); this names which channel the donation forms read.
     */
    private function extrasSection(): Forms\Components\Section
    {
        $text = fn (string $key, string $default) => Forms\Components\TextInput::make($key)
            ->label(__('sanabel.settings.keys.'.$key))
            ->placeholder(__('sanabel.extras.'.$default))
            ->helperText(__('sanabel.settings.help.donation_extras_texts'))
            ->maxLength(191);

        return Forms\Components\Section::make(__('sanabel.settings.extras_section'))
            ->description(__('sanabel.settings.extras_section_help'))
            ->schema([
                ...collect(DonationExtras::SWITCHES)
                    ->map(fn (string $key) => Forms\Components\Toggle::make($key)
                        ->label(__('sanabel.settings.keys.'.$key))
                        ->helperText(__('sanabel.settings.help.'.$key)))
                    ->all(),

                Forms\Components\Select::make(DonationExtras::FEE_CHANNEL)
                    ->label(__('sanabel.settings.keys.'.DonationExtras::FEE_CHANNEL))
                    ->helperText(__('sanabel.settings.help.'.DonationExtras::FEE_CHANNEL))
                    ->options(fn () => DonationRefundService::channels()),

                Forms\Components\TagsInput::make(DonationExtras::SUSTAIN_AMOUNTS)
                    ->label(__('sanabel.settings.keys.'.DonationExtras::SUSTAIN_AMOUNTS))
                    ->helperText(__('sanabel.settings.help.'.DonationExtras::SUSTAIN_AMOUNTS))
                    ->formatStateUsing(fn ($state) => array_map('strval', (array) $state)),

                // T-498 — the most a share may be; never above a donation's own ceiling.
                Forms\Components\TextInput::make(DonationExtras::SUSTAIN_MAX)
                    ->label(__('sanabel.settings.keys.'.DonationExtras::SUSTAIN_MAX))
                    ->helperText(__('sanabel.settings.help.'.DonationExtras::SUSTAIN_MAX))
                    ->numeric()->integer()
                    ->minValue(1)
                    ->maxValue(Donation::maxAmount())
                    ->required(),

                $text(DonationExtras::TEXTS['fee_title'], 'fee_title'),
                $text(DonationExtras::TEXTS['fee_help'], 'fee_help'),
                $text(DonationExtras::TEXTS['sustain_title'], 'sustain_title'),
                $text(DonationExtras::TEXTS['sustain_help'], 'sustain_help'),
            ])
            ->columns(2)
            ->columnSpanFull()
            ->collapsed();
    }

    /**
     * T-438 — SMS through MTN Syria: the switch, the notices that may go by
     * SMS, and a test send that shows the operator exactly what the gateway
     * answered, because nobody has seen its replies yet.
     */
    private function smsSection(): Forms\Components\Section
    {
        return Forms\Components\Section::make(__('sanabel.sms.title'))
            ->description(fn () => MtnSms::configured()
                ? __('sanabel.sms.help')
                : __('sanabel.sms.not_configured'))
            ->schema([
                Forms\Components\Toggle::make('sms_enabled')
                    ->label(__('sanabel.settings.keys.sms_enabled'))
                    ->helperText(__('sanabel.settings.help.sms_enabled')),

                Forms\Components\Actions::make([
                    Forms\Components\Actions\Action::make('smsTest')
                        ->label(__('sanabel.sms.test'))
                        ->icon('heroicon-o-paper-airplane')
                        ->visible(fn () => auth()->user()?->can_('edit_config') ?? false)
                        ->form([
                            Forms\Components\TextInput::make('number')
                                ->label(__('sanabel.sms.test_number'))
                                ->helperText(__('sanabel.sms.test_number_help'))
                                ->tel()
                                ->required(),
                        ])
                        ->action(fn (array $data) => $this->sendSmsTest((string) $data['number'])),
                ]),
            ])
            ->columns(1)
            ->columnSpanFull();
    }

    /**
     * One short Arabic text to the number typed, and the gateway's answer on
     * screen. The audit line says a test was sent, by whom and what came
     * back — never to which number (rule 10), and never the reply's text.
     */
    protected function sendSmsTest(string $typed): void
    {
        abort_unless(auth()->user()?->can_('edit_config'), 403);

        if (! MtnSms::configured()) {
            Notification::make()->title(__('sanabel.sms.not_configured'))->danger()->send();

            return;
        }

        $number = MtnSms::number($typed);

        if ($number === null) {
            Notification::make()->title(__('sanabel.sms.bad_number'))->danger()->send();

            return;
        }

        $result = app(MtnSms::class)->send($number, __('sanabel.sms.test_text'));

        $actor = auth()->user();

        AuditLog::create([
            'actor_id' => $actor->getKey(),
            'actor_role' => $actor->role?->key,
            'action' => 'sms_test_sent',
            'entity_type' => Setting::class,
            'entity_id' => null,
            'before_json' => null,
            'after_json' => [
                'sent' => $result['sent'],
                'http_status' => $result['status'],
                'error' => $result['error'],
            ],
        ]);

        // Escaped here: the body is drawn as HTML, and the operator needs to
        // read the reply as it came, tags and all.
        Notification::make()
            ->title($result['sent'] ? __('sanabel.sms.test_sent') : __('sanabel.sms.test_failed'))
            ->body(e(__('sanabel.sms.test_result', [
                'status' => $result['status'] ?? '—',
                'error' => $result['error'] ?? '—',
                'reply' => $result['reply'] === '' ? '—' : $result['reply'],
            ])))
            ->status($result['sent'] ? 'success' : 'danger')
            ->persistent()
            ->send();
    }
}
