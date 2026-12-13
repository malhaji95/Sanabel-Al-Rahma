<?php

namespace App\Filament\Pages;

use App\Models\Region;
use App\Models\Role;
use App\Models\Setting;
use App\Models\User;
use App\Payments\ShamCash\ShamCashPayment;
use App\Services\AnonymiseService;
use App\Services\Features;
use App\Services\SocialLinks;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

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
    ];

    /** T-431 — settings that take a range rather than "any number": [min, max]. */
    private const RANGES = [
        'campaigns_autoplay_seconds' => [3, 15],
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
     */
    public static function maySwitch(string $key): bool
    {
        $user = auth()->user();

        if ($key === AnonymiseService::ADMIN_SWITCH) {
            return (bool) $user?->hasRole(...AnonymiseService::AUTHORISED_ROLES);
        }

        return (bool) $user?->can_('edit_config');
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
            ],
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
            ->filter(fn ($default) => is_int($default))
            ->map(fn ($default, $key) => Forms\Components\TextInput::make($key)
                ->label(__('sanabel.settings.keys.'.$key))
                ->numeric()
                ->minValue(self::RANGES[$key][0] ?? (in_array($key, self::AT_LEAST_ONE, true) ? 1 : null))
                ->maxValue(self::RANGES[$key][1] ?? null)
                ->required())
            ->values()
            ->all();

        /*
         | T-75 — the switches. The administrator's door is one of them, and it
         | is shown only to the accounts that themselves hold the authority:
         | a door the administrator can open for himself is not a door.
         */
        $switches = collect(config('sanabel.setting_defaults'))
            ->filter(fn ($default) => is_bool($default))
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
            ->schema(array_merge($numeric, $switches, $doors, [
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
}
