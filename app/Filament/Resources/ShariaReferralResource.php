<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ShariaReferralResource\Pages;
use App\Models\Beneficiary;
use App\Models\Campaign;
use App\Models\Complaint;
use App\Models\ShariaReferral;
use App\Models\User;
use App\Policies\ShariaReferralPolicy;
use Filament\Actions\Action as PageAction;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * T-432 — «اللجنة الشرعية: الاطلاع على المسائل المحالة إليها وتوثيق الرأي
 * والقرارات الشرعية».
 *
 * The questions put to the committee and its answers. The directors put
 * them; the committee reads them and writes the answer, once. A linked
 * record is shown by its reference alone and is never a link from here.
 */
class ShariaReferralResource extends Resource
{
    protected static ?string $model = ShariaReferral::class;

    protected static ?string $navigationIcon = 'heroicon-o-scale';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.modules');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.sharia_referral.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.sharia_referral.plural');
    }

    /** What is waiting for the committee, shown to the committee. */
    public static function getNavigationBadge(): ?string
    {
        if (! auth()->user()?->hasRole(...ShariaReferralPolicy::OPINION_ROLES)) {
            return null;
        }

        $open = ShariaReferral::query()->where('status', 'open')->count();

        return $open > 0 ? (string) $open : null;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('subject_ar')
                ->label(__('sanabel.sharia_referral.subject'))
                ->required()->maxLength(255),

            Forms\Components\Textarea::make('body_ar')
                ->label(__('sanabel.sharia_referral.body'))
                ->required()->rows(6),

            Forms\Components\Select::make('linked_kind')
                ->label(__('sanabel.sharia_referral.linked_kind'))
                ->options(collect(ShariaReferral::LINKABLE)
                    ->mapWithKeys(fn (string $kind) => [$kind => __('sanabel.sharia_referral.linked_kinds.'.$kind)])
                    ->all())
                ->live()
                ->afterStateUpdated(fn (Forms\Set $set) => $set('linked_id', null))
                ->dehydrated(),

            Forms\Components\Select::make('linked_id')
                ->label(__('sanabel.sharia_referral.linked'))
                ->visible(fn (Forms\Get $get) => filled($get('linked_kind')))
                ->required(fn (Forms\Get $get) => filled($get('linked_kind')))
                ->searchable()
                ->getSearchResultsUsing(fn (string $search, Forms\Get $get) => static::linkOptions((string) $get('linked_kind'), $search))
                ->getOptionLabelUsing(fn ($value, Forms\Get $get) => static::linkOptions((string) $get('linked_kind'), null, (int) $value)[$value] ?? null),
        ])->columns(1);
    }

    /**
     * The records the referrer may link, by reference, a few at a time.
     *
     * Only what the referrer may open themself, and never a confidential
     * complaint (its walls know nothing of this table).
     *
     * @return array<int,string>
     */
    public static function linkOptions(string $kind, ?string $search, ?int $id = null): array
    {
        /** @var User|null $user */
        $user = auth()->user();

        if (! $user) {
            return [];
        }

        $term = trim((string) $search);

        $rows = match ($kind) {
            'beneficiary' => Beneficiary::query()
                ->whereNotNull('file_number')
                ->when($id, fn (Builder $q) => $q->whereKey($id))
                ->when($term !== '', fn (Builder $q) => $q->where('file_number', 'ilike', '%'.$term.'%'))
                ->limit(20)->get()
                ->filter(fn (Beneficiary $b) => $user->can('view', $b))
                ->mapWithKeys(fn (Beneficiary $b) => [$b->getKey() => (string) $b->file_number]),
            'campaign' => Campaign::query()
                ->when($id, fn (Builder $q) => $q->whereKey($id))
                ->when($term !== '', fn (Builder $q) => $q->where(fn (Builder $w) => $w
                    ->where('reference_no', 'ilike', '%'.$term.'%')
                    ->orWhere('title_ar', 'ilike', '%'.$term.'%')))
                ->limit(20)->get()
                ->filter(fn (Campaign $c) => $user->can('view', $c))
                ->mapWithKeys(fn (Campaign $c) => [$c->getKey() => trim($c->reference_no.' — '.$c->title_ar, ' —')]),
            'complaint' => Complaint::query()
                ->readableBy($user)->notAbout($user)
                ->where('is_confidential', false)
                ->when($id, fn (Builder $q) => $q->whereKey($id))
                ->when($term !== '', fn (Builder $q) => $q->where('reference_no', 'ilike', '%'.$term.'%'))
                ->limit(20)->get()
                ->filter(fn (Complaint $c) => $user->can('view', $c))
                ->mapWithKeys(fn (Complaint $c) => [$c->getKey() => (string) $c->reference_no]),
            default => collect(),
        };

        return $rows->all();
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['referrer', 'opinionBy', 'linked']))
            ->defaultSort('created_at', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('subject_ar')
                    ->label(__('sanabel.sharia_referral.subject'))->wrap()->searchable(),

                Tables\Columns\TextColumn::make('linked')
                    ->label(__('sanabel.sharia_referral.linked'))
                    ->state(fn (ShariaReferral $r) => $r->linkedReference()),

                Tables\Columns\TextColumn::make('referrer.name')
                    ->label(__('sanabel.sharia_referral.referred_by')),

                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.sharia_referral.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.sharia_referral.statuses.'.$state))
                    ->color(fn (string $state) => $state === 'open' ? 'warning' : 'success'),

                Tables\Columns\TextColumn::make('opinionBy.name')
                    ->label(__('sanabel.sharia_referral.opinion_by')),

                Tables\Columns\TextColumn::make('opined_at')
                    ->label(__('sanabel.sharia_referral.opined_at'))->dateTime('Y-m-d H:i'),

                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('sanabel.sharia_referral.referred_at'))->dateTime('Y-m-d H:i')->sortable(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('sanabel.sharia_referral.status'))
                    ->options([
                        'open' => __('sanabel.sharia_referral.statuses.open'),
                        'answered' => __('sanabel.sharia_referral.statuses.answered'),
                    ]),
            ])
            ->actions([
                Tables\Actions\ViewAction::make(),
                static::opinionAction(Tables\Actions\Action::make('record_opinion')),
            ])
            ->paginated([25, 50, 100]);
    }

    /** The one write on this screen, the same on the list and on the page. */
    public static function opinionAction(Tables\Actions\Action|PageAction $action): Tables\Actions\Action|PageAction
    {
        return $action
            ->label(__('sanabel.sharia_referral.record_opinion'))
            ->icon('heroicon-o-pencil-square')
            ->visible(fn (ShariaReferral $record) => (bool) auth()->user()?->can('opine', $record))
            ->form([
                Forms\Components\Textarea::make('opinion_ar')
                    ->label(__('sanabel.sharia_referral.opinion'))
                    ->required()->rows(6),
            ])
            ->action(function (ShariaReferral $record, array $data) {
                try {
                    $record->recordOpinion(auth()->user(), (string) ($data['opinion_ar'] ?? ''));
                } catch (\RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title(__('sanabel.sharia_referral.recorded'))->success()->send();
            });
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\TextEntry::make('subject_ar')
                ->label(__('sanabel.sharia_referral.subject')),
            Infolists\Components\TextEntry::make('body_ar')
                ->label(__('sanabel.sharia_referral.body'))
                ->columnSpanFull(),
            // Text only, never ->url(): the committee reads the reference and
            // the question, not the family behind the number.
            Infolists\Components\TextEntry::make('linked_reference')
                ->label(__('sanabel.sharia_referral.linked'))
                ->state(fn (ShariaReferral $r) => $r->linkedReference())
                ->helperText(__('sanabel.sharia_referral.linked_note')),
            Infolists\Components\TextEntry::make('referrer.name')
                ->label(__('sanabel.sharia_referral.referred_by')),
            Infolists\Components\TextEntry::make('created_at')
                ->label(__('sanabel.sharia_referral.referred_at'))->dateTime('Y-m-d H:i'),
            Infolists\Components\TextEntry::make('status')
                ->label(__('sanabel.sharia_referral.status'))
                ->badge()
                ->formatStateUsing(fn (string $state) => __('sanabel.sharia_referral.statuses.'.$state)),
            Infolists\Components\TextEntry::make('opinion_ar')
                ->label(__('sanabel.sharia_referral.opinion'))
                ->placeholder('—')
                ->columnSpanFull(),
            Infolists\Components\TextEntry::make('opinionBy.name')
                ->label(__('sanabel.sharia_referral.opinion_by'))
                ->placeholder('—'),
            Infolists\Components\TextEntry::make('opined_at')
                ->label(__('sanabel.sharia_referral.opined_at'))
                ->dateTime('Y-m-d H:i')
                ->placeholder('—'),
        ])->columns(2);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListShariaReferrals::route('/'),
            'create' => Pages\CreateShariaReferral::route('/create'),
            'view' => Pages\ViewShariaReferral::route('/{record}'),
        ];
    }
}
