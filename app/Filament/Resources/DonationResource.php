<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DonationResource\Pages;
use App\Models\Campaign;
use App\Models\Donation;
use App\Models\DonationRefund;
use App\Models\Fund;
use App\Payments\PaymentGateway;
use App\Services\DonationRefundService;
use App\Services\DonationService;
use App\Services\GeneralMoneyService;
use App\Services\MediaService;
use App\Services\Money;
use App\Services\TransferCost;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;

/**
 * T-20 and T-21 — the verification queue.
 * A verified donation is never edited here; a correction creates a reversal.
 */
class DonationResource extends Resource
{
    protected static ?string $model = Donation::class;

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.money');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.donation.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.donation.plural');
    }

    /** The badge is the queue depth — the number a verifier actually acts on. */
    public static function getNavigationBadge(): ?string
    {
        $pending = static::getModel()::where('status', 'pending')->count();

        return $pending > 0 ? (string) $pending : null;
    }

    /**
     * T-143 — «ومسؤول البيانات يظهر عنده فقط المقيدة, بينما التبرعات العامة
     * لصندوق سنابل يوصل لامين الصندوق», 28 October.
     *
     * An account that raises payment requests reads the money that names
     * files, because that is the money it turns into payments. The
     * association's general fund is not its business: that is allocated by
     * the treasurer, from «توزيع المال العام», and an account that cannot
     * allocate it has no reason to read it.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        // T-307 — the file column reads these; eager-loaded so a page of
        // twenty-five transfers stays two queries rather than fifty.
        $query->with('allocations.beneficiary');

        // T-476 — and what the Sharia hold reads on every row
        // (GeneralMoneyService::held()), for the same reason.
        $query->with(['donor', 'gifts']);

        if ($user?->can_('verify_payment') || $user?->isAdmin() || $user?->hasRole('council')) {
            return $query;
        }

        if ($user?->can_('confirm_disbursement')) {
            return $query->where('designation', 'earmarked');
        }

        return $query;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            /*
             | T-449 — «متبرع غير معروف» is written by two hands from a bank
             | statement line (T-435), never picked here by one. A donation
             | that already carries it still shows its name.
             */
            Forms\Components\Select::make('donor_id')
                ->relationship('donor', 'name_ar', fn (Builder $query, ?Donation $record) => $query
                    ->where(fn (Builder $q) => $q->where('is_unknown', false)
                        ->when($record?->donor_id, fn (Builder $q, $id) => $q->orWhere('donors.id', $id))))
                // T-451 — on the edit screen too; a donation that already
                // carries the unknown donor keeps it.
                ->rule(fn (?Donation $record) => Rule::exists('donors', 'id')->where(fn ($q) => $q
                    ->where(fn ($q) => $q->where('is_unknown', false)
                        ->when($record?->donor_id, fn ($q, $id) => $q->orWhere('id', $id)))))
                ->label(__('sanabel.donation.donor'))
                ->searchable()->preload()->required(),

            /*
             | T-142 — «وموضوع تعديل المبالغ ليش في تعديل؟», 28 October.
             |
             | Because a transfer is read off a bank statement by a person,
             | and a person mistypes. The window is the one rule 5 leaves
             | open: before verification, a pending row may be corrected.
             | After it, nothing on this screen opens — the policy refuses the
             | edit — and a correction is a reversal with its own linked row.
             | The screen says so where the figure is typed.
             */
            Forms\Components\TextInput::make('amount')
                ->label(__('sanabel.donation.amount'))
                // T-498 — the same ceiling as every donor's form.
                ->numeric()->integer()->minValue(1)->maxValue(Donation::maxAmount())->required()
                ->helperText(__('sanabel.donation.amount_edit_help'))
                ->suffix(Money::short()),

            /*
             | T-498 — the fees and the share the donor added, each a figure of
             | its own beside the amount above, which is the donation alone.
             | Worked out on the donor's form, and corrected here exactly as
             | the amount is: while the row is pending, under the same policy
             | (a verified row opens no edit at all, rule 5). Lowering one to
             | what actually arrived is how a statement line that is short of
             | the total is made to match.
             */
            Forms\Components\TextInput::make('fee_cover_amount')
                ->label(__('sanabel.donation.fee_cover_amount'))
                ->numeric()->integer()->minValue(0)->maxValue(Donation::maxAmount())
                ->default(0)->required()
                ->helperText(__('sanabel.donation.extra_edit_help'))
                ->suffix(Money::short()),

            Forms\Components\TextInput::make('sustain_amount')
                ->label(__('sanabel.donation.sustain_amount'))
                ->numeric()->integer()->minValue(0)->maxValue(Donation::maxAmount())
                ->default(0)->required()
                ->helperText(__('sanabel.donation.extra_edit_help'))
                ->suffix(Money::short()),

            // The total the transfer must match, as last saved.
            Forms\Components\Placeholder::make('extras_display')
                ->label(__('sanabel.donation.total_paid'))
                ->helperText(__('sanabel.donation.extras_help'))
                ->visible(fn (?Donation $record) => $record && ($record->fee_cover_amount > 0 || $record->sustain_amount > 0))
                ->content(fn (?Donation $record) => $record ? number_format($record->totalPaid()) : null),

            Forms\Components\TextInput::make('transaction_ref')
                ->label(__('sanabel.donation.transaction_ref'))
                ->required()
                ->unique(ignoreRecord: true)
                ->validationMessages(['unique' => __('sanabel.donations.duplicate_ref')]),

            Forms\Components\Select::make('fund_id')
                ->label(__('sanabel.donation.fund'))
                ->helperText(__('sanabel.donation.fund_help'))
                ->options(fn () => Fund::pluck('name_ar', 'id'))
                ->default(fn () => Fund::byKey(Fund::OPERATIONAL)->id)
                ->required(),

            /*
             | T-142 — «وما المقصود بتبرع مباشر او عبر المنصة؟», 28 October.
             | Where the association learned of the transfer, and nothing
             | about who gave it or what it is for: «عبر المنصة» is a row the
             | donor created on the site themselves, «مباشر» is money that
             | reached the association outside it — a counter, a wallet, a
             | bank statement — and was entered here by its staff.
             */
            Forms\Components\Select::make('route')
                ->label(__('sanabel.donation.route'))
                ->helperText(__('sanabel.donation.route_help'))
                ->options(__('sanabel.donation_route'))
                ->default('platform')->required(),

            /*
             | Derived, never typed: money that arrives with a basket behind it
             | is earmarked for the files in that basket, and money entered by
             | hand is general until the association allocates it from
             | «توزيع المال العام». Shown because the treasurer asked what
             | decides it.
             */
            Forms\Components\Placeholder::make('designation_display')
                ->label(__('sanabel.designation.label'))
                ->helperText(__('sanabel.donation.designation_help'))
                ->content(fn (?Donation $record) => __('sanabel.designation.'.($record?->designation ?? 'general'))),

            Forms\Components\TextInput::make('receipt_media_id')
                ->label(__('sanabel.donation.receipt'))
                ->numeric(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                // T-203 — the platform's own number, which is what the desk
                // quotes to a donor on the telephone. The bank's is beside it.
                Tables\Columns\TextColumn::make('reference_no')
                    ->label(__('sanabel.donation.reference_no'))
                    ->searchable()->copyable()->sortable(),
                Tables\Columns\TextColumn::make('transaction_ref')->label(__('sanabel.donation.transaction_ref'))->searchable()->copyable(),
                Tables\Columns\TextColumn::make('donor.name_ar')->label(__('sanabel.donation.donor'))->searchable(),
                Tables\Columns\TextColumn::make('amount')->label(__('sanabel.donation.amount'))->numeric()->sortable(),
                // T-498 — what the donor added, each apart, and what arrived in all.
                Tables\Columns\TextColumn::make('fee_cover_amount')->label(__('sanabel.donation.fee_cover_amount'))->numeric()->toggleable(),
                Tables\Columns\TextColumn::make('sustain_amount')->label(__('sanabel.donation.sustain_amount'))->numeric()->toggleable(),
                Tables\Columns\TextColumn::make('total_paid')
                    ->label(__('sanabel.donation.total_paid'))
                    ->state(fn (Donation $record) => $record->totalPaid())
                    ->numeric()
                    ->toggleable(),
                Tables\Columns\TextColumn::make('designation')
                    ->label(__('sanabel.designation.label'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.designation.'.$state))
                    ->badge()
                    ->color(fn (string $state) => $state === 'general' ? 'warning' : 'success'),
                /*
                 | T-307 — «لازم يكون موجود رقم الطلب, ورقم الملف», 28 October.
                 |
                 | The platform's own number was on the row and the file was
                 | not, although an earmarked gift names its files in its
                 | allocations: the treasurer could see that money was tied to
                 | a household without seeing which. General money has no file
                 | yet by design, so its cell says so rather than sitting
                 | blank — «لم يُخصَّص بعد» is a state, not a gap.
                 |
                 | T-370 — with one exception now. A visitor who gives from a
                 | family's own page sends general money with that file named,
                 | and verification allocates it there: the row reads «عام»,
                 | because that is the fund it sits in and any surplus over
                 | the family's month stays placeable, and this cell names the
                 | file all the same. The two are not in disagreement.
                 */
                Tables\Columns\TextColumn::make('allocations.beneficiary.file_number')
                    ->label(__('sanabel.donation.files'))
                    ->badge()
                    ->color('gray')
                    ->listWithLineBreaks()
                    ->limitList(3)
                    ->expandableLimitedList()
                    ->placeholder(__('sanabel.donation.files_none')),
                Tables\Columns\TextColumn::make('fund.name_ar')->label(__('sanabel.donation.fund')),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.beneficiary.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.donations.'.$state))
                    ->color(fn (string $state) => match ($state) {
                        'verified' => 'success',
                        'rejected' => 'danger',
                        'reversed' => 'warning',
                        default => 'gray',
                    }),
                Tables\Columns\TextColumn::make('created_at')->label(__('sanabel.donation.received_at'))->dateTime()->sortable(),
                Tables\Columns\TextColumn::make('verified_at')->label(__('sanabel.donation.verified_at'))->dateTime(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('sanabel.beneficiary.status'))
                    ->options([
                        'pending' => __('sanabel.donations.pending'),
                        'verified' => __('sanabel.donations.verified'),
                        'rejected' => __('sanabel.donations.rejected'),
                        'reversed' => __('sanabel.donations.reversed'),
                    ])
                    ->default('pending'),
                Tables\Filters\SelectFilter::make('designation')
                    ->label(__('sanabel.designation.label'))
                    ->options(fn () => [
                        'earmarked' => __('sanabel.designation.earmarked'),
                        'general' => __('sanabel.designation.general'),
                    ]),
                Tables\Filters\SelectFilter::make('fund_id')
                    ->label(__('sanabel.donation.fund'))
                    ->options(fn () => Fund::pluck('name_ar', 'id')),
            ])
            ->actions([
                // The other half of the trail: the donor uploaded a deposit
                // slip, and this is the record of the transfer the association
                // made onward. It is shown to the donor, so the caption warns
                // against a screenshot carrying a recipient's name or wallet —
                // rule 2 stands, image or not.
                Tables\Actions\Action::make('transferRecord')
                    ->label(__('sanabel.donation.attach_transfer_record'))
                    ->icon('heroicon-o-paper-clip')
                    ->color('gray')
                    ->visible(fn (Donation $record) => $record->status === 'verified'
                        && auth()->user()->can_('verify_payment'))
                    ->form([
                        Forms\Components\FileUpload::make('file')
                            ->label(__('sanabel.donation.transfer_record'))
                            ->helperText(__('sanabel.donation.transfer_record_help'))
                            // T-275 — the same raster list. This one reaches
                            // MediaService, whose own list would refuse an
                            // SVG anyway; the point is not to offer the
                            // treasurer a file the next step will reject.
                            ->image()
                            ->acceptedFileTypes(config('sanabel.media.artwork_types'))
                            ->storeFiles(false)
                            ->required(),
                    ])
                    ->action(function (Donation $record, array $data) {
                        try {
                            $media = app(MediaService::class)
                                ->store($data['file'], $record, 'transfer_record', auth()->user());
                        } catch (\RuntimeException $e) {
                            // T-58 — the type and size gate speaks Arabic.
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        $record->forceFill(['transfer_record_media_id' => $media->getKey()])->save();

                        Notification::make()->title(__('sanabel.donation.transfer_record_saved'))->success()->send();
                    }),

                Tables\Actions\Action::make('verify')
                    ->label(__('sanabel.actions.verify'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (Donation $record) => auth()->user()->can('verify', $record))
                    ->requiresConfirmation()
                    ->action(function (Donation $record) {
                        app(PaymentGateway::class)->verify($record, auth()->id());

                        Notification::make()->title(__('sanabel.actions.verified'))->success()->send();
                    }),

                Tables\Actions\Action::make('reject')
                    ->label(__('sanabel.actions.reject'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (Donation $record) => auth()->user()->can('reject', $record))
                    ->form([
                        Forms\Components\Textarea::make('reason')->label(__('sanabel.actions.reason'))->required(),
                    ])
                    ->action(function (Donation $record, array $data) {
                        app(PaymentGateway::class)->reject($record, auth()->id(), $data['reason']);

                        Notification::make()->title(__('sanabel.donations.rejected'))->danger()->send();
                    }),

                // Rule 5 — the only way to correct verified money.
                Tables\Actions\Action::make('reverse')
                    ->label(__('sanabel.actions.reverse'))
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('warning')
                    ->visible(fn (Donation $record) => auth()->user()->can('reverse', $record))
                    ->form([
                        Forms\Components\Textarea::make('reason')->label(__('sanabel.actions.reason'))->required(),
                    ])
                    ->action(function (Donation $record, array $data) {
                        app(DonationService::class)->reverse($record, auth()->id(), $data['reason']);

                        Notification::make()->title(__('sanabel.actions.reversed'))->warning()->send();
                    }),

                /*
                 | T-434 — «يرد مبلغ الخطأ. او عند الغاء. ويتحمل المتبرع رسوم
                 | إعادة المبلغ. ويبقى بالصندوق العام ألا اذا طلب المتبرع رده.»
                 |
                 | The first of three hands. The donor asked; this writes the
                 | request down with its figures frozen. Review and execution
                 | are on «ردّ المبالغ للمتبرعين», by two other people.
                 */
                Tables\Actions\Action::make('prepareRefund')
                    ->label(__('sanabel.refund.actions.prepare'))
                    ->icon('heroicon-o-arrow-uturn-down')
                    ->color('warning')
                    ->visible(fn (Donation $record) => (auth()->user()?->can('prepare', DonationRefund::class) ?? false)
                        && app(DonationRefundService::class)->mayPrepare($record))
                    ->form(fn (Donation $record) => [
                        Forms\Components\Placeholder::make('unspent')
                            ->label(__('sanabel.refund.fields.unspent'))
                            ->content(number_format(app(DonationRefundService::class)->unspent($record))
                                .' '.Money::short($record->currency)),

                        Forms\Components\Select::make('reason')
                            ->label(__('sanabel.refund.fields.reason'))
                            ->options(__('sanabel.refund.reasons'))
                            ->required(),

                        Forms\Components\DatePicker::make('requested_on')
                            ->label(__('sanabel.refund.fields.requested_on'))
                            ->default(now()->toDateString())
                            ->maxDate(now()->toDateString())
                            ->minDate($record->verified_at?->toDateString())
                            ->required(),

                        Forms\Components\TextInput::make('gross')
                            ->label(__('sanabel.refund.fields.gross'))
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(app(DonationRefundService::class)->unspent($record))
                            ->default(app(DonationRefundService::class)->unspent($record))
                            ->suffix(Money::short($record->currency))
                            ->live(onBlur: true)
                            ->required(),

                        // T-449 — only a channel with a fee rule: a typed one
                        // that matched none charged the donor no fee.
                        Forms\Components\Select::make('channel')
                            ->label(__('sanabel.refund.fields.channel'))
                            ->options(fn () => DonationRefundService::channels())
                            ->live()
                            ->required(),

                        Forms\Components\TextInput::make('wallet')
                            ->label(__('sanabel.refund.fields.wallet'))
                            ->default($record->donor?->wallet_encrypted)
                            ->required(),

                        Forms\Components\Textarea::make('note_ar')
                            ->label(__('sanabel.refund.fields.note')),

                        // What the donor receives, the fee being theirs.
                        Forms\Components\Placeholder::make('fee_and_net')
                            ->label(__('sanabel.refund.fields.net'))
                            ->content(function (Forms\Get $get) {
                                $gross = max(0, (int) $get('gross'));
                                $fee = app(TransferCost::class)->fee($gross, (string) $get('channel'), now());

                                return __('sanabel.refund.fee_and_net', [
                                    'fee' => number_format($fee),
                                    'net' => number_format($gross - $fee),
                                ]);
                            }),
                    ])
                    ->action(function (Donation $record, array $data) {
                        try {
                            app(DonationRefundService::class)->prepare($record, auth()->user(), [
                                'reason' => $data['reason'],
                                'requested_on' => $data['requested_on'],
                                'gross' => (int) $data['gross'],
                                'channel' => $data['channel'],
                                'wallet' => $data['wallet'],
                                'note_ar' => $data['note_ar'] ?? null,
                            ]);
                        } catch (\RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('sanabel.refund.actions.prepared'))->success()->send();
                    }),

                /*
                 | T-371 — where money already in hand reaches the campaign it
                 | was given for.
                 |
                 | «ما انا يلي اتبرعت وصلني رسالة منهم انهم اتبرعوا لحملة بس
                 | عداد الحملة ما تحدث», 5 December. T-367 fixed the path for
                 | every gift after it and could do nothing for that transfer,
                 | which the association had received and confirmed. It is
                 | here, beside the row itself, because this is the screen the
                 | treasurer is already on when they look the transfer up.
                 |
                 | «توزيع المال العام» places general money on a family and
                 | will go on doing exactly that; a campaign is the other
                 | destination the same money has, and it needs no month.
                 */
                Tables\Actions\Action::make('placeOnCampaign')
                    ->label(__('sanabel.general.place_on_campaign'))
                    ->icon('heroicon-o-megaphone')
                    ->color('info')
                    ->visible(fn (Donation $record) => (auth()->user()?->can_('manage_distribution') ?? false)
                        // T-434 — general money, or a finished campaign's
                        // surplus released to the general fund.
                        && $record->status === 'verified'
                        // T-476 — or held, and offered on its own campaign only.
                        && (app(GeneralMoneyService::class)->placeable($record)
                            || (app(GeneralMoneyService::class)->placeableAsBuilt($record)
                                && app(GeneralMoneyService::class)->ownCampaign($record)))
                        && $record->reversal_of_id === null
                        && app(GeneralMoneyService::class)->remaining($record) > 0)
                    ->form(fn (Donation $record) => [
                        // What is actually left of this transfer, so nobody
                        // types a figure the row cannot carry.
                        Forms\Components\Placeholder::make('left')
                            ->label(__('sanabel.general.remaining'))
                            ->content(number_format(app(GeneralMoneyService::class)->remaining($record))
                                .' '.Money::short($record->currency)),

                        Forms\Components\Select::make('campaign_id')
                            ->label(__('sanabel.general.to_campaign'))
                            ->options(fn () => Campaign::query()
                                ->where('is_published', true)
                                ->whereIn('status', GeneralMoneyService::PLACEABLE_CAMPAIGN_STATUSES)
                                // T-476 — held money goes only to the campaign its donor named.
                                ->when(app(GeneralMoneyService::class)->held($record),
                                    fn ($q) => $q->whereKey($record->campaign_id))
                                ->orderByDesc('id')
                                ->pluck('title_ar', 'id'))
                            ->helperText(app(GeneralMoneyService::class)->held($record)
                                ? __('sanabel.general.own_campaign_only') : null)
                            ->searchable()
                            ->required(),

                        Forms\Components\TextInput::make('amount')
                            ->label(__('sanabel.general.amount'))
                            ->numeric()
                            ->minValue(1)
                            ->default(app(GeneralMoneyService::class)->remaining($record))
                            ->suffix(Money::short($record->currency))
                            ->required(),
                    ])
                    ->action(function (Donation $record, array $data) {
                        try {
                            app(GeneralMoneyService::class)->allocateToCampaign(
                                $record,
                                Campaign::findOrFail($data['campaign_id']),
                                (int) $data['amount'],
                            );
                        } catch (\RuntimeException|\InvalidArgumentException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('sanabel.general.placed_on_campaign'))->success()->send();
                    }),

                Tables\Actions\EditAction::make()
                    ->visible(fn (Donation $record) => auth()->user()->can('update', $record)),
            ])
            ->bulkActions([
                /*
                 | T-142 — «ممكن عنده كشف حساب وعم يراجعهم: حوالة, حوالة,
                 | وبعدها بيعطي تأكيد … يعني ممكن يأكد 20 حبة او اكثر»,
                 | 28 October.
                 |
                 | One at a time with a confirmation each is the right shape
                 | for a transfer somebody is deciding about; it is the wrong
                 | shape for a statement of twenty that have already been
                 | matched line by line. So the same verification, over a
                 | selection — and it is the same verification: every row goes
                 | through the gateway and the policy exactly as the single
                 | button does, so nothing is confirmed here that could not be
                 | confirmed there. What the selection holds and the account
                 | may not verify is left alone and counted out loud, rather
                 | than skipped in silence.
                 */
                Tables\Actions\BulkAction::make('verifySelected')
                    ->label(__('sanabel.donation.verify_selected'))
                    ->modalDescription(__('sanabel.donation.verify_selected_help'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn () => auth()->user()?->can_('verify_payment'))
                    ->requiresConfirmation()
                    ->deselectRecordsAfterCompletion()
                    ->action(function (Collection $records) {
                        $verified = 0;
                        $skipped = 0;

                        foreach ($records as $donation) {
                            if (! auth()->user()->can('verify', $donation)) {
                                $skipped++;

                                continue;
                            }

                            app(PaymentGateway::class)->verify($donation, auth()->id());
                            $verified++;
                        }

                        if ($verified === 0) {
                            Notification::make()
                                ->title(__('sanabel.donation.nothing_to_verify'))
                                ->warning()->send();

                            return;
                        }

                        Notification::make()
                            ->title($skipped > 0
                                ? __('sanabel.donation.verified_count_skipped', ['count' => $verified, 'skipped' => $skipped])
                                : __('sanabel.donation.verified_count', ['count' => $verified]))
                            ->success()->send();
                    }),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDonations::route('/'),
            'create' => Pages\CreateDonation::route('/create'),
            'edit' => Pages\EditDonation::route('/{record}/edit'),
        ];
    }
}
