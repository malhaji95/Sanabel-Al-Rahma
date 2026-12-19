<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ComplaintResource\Pages;
use App\Filament\Resources\ComplaintResource\RelationManagers;
use App\Models\Complaint;
use App\Models\User;
use App\Services\ComplaintService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** T-33 — reference number, category, owner, status, resolution. Nothing more. */
class ComplaintResource extends Resource
{
    protected static ?string $model = Complaint::class;

    protected static ?string $navigationIcon = 'heroicon-o-chat-bubble-left-ellipsis';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.modules');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.complaint.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.complaint.plural');
    }

    /**
     * T-134 — «مشرف المنطقة ما الشكاوي التي تظهر عنده … حتى المندوب كذلك؟»,
     * 28 October.
     *
     * Every one of them, as it turned out. The screen opens for whoever may
     * act on what is on it (T-115), and `file_complaint` is held by a
     * delegate, an area supervisor, a partner association and a donor — so
     * the list showed all of them every complaint in the association,
     * including the ones families filed about their own payments.
     *
     * Handling a complaint is `handle_complaint`, which belongs to the
     * executive director and the oversight committee. An account that only
     * files one sees the ones it filed, and the ones filed from its own
     * portal account, and nothing else. The board of trustees and the
     * chairman oversee, so they read them all as before.
     */
    /**
     * Who sees which tickets.
     *
     * T-257 — «يجب أن يفرض الخادم فصلًا في الصلاحيات يمنع الدعم العام من
     * قراءة محتوى البلاغ أو مرفقاته», 5 November. The confidential filter
     * is applied last and to every branch, the administrator's included:
     * a desk that may not open a report does not get the row at all, so
     * there is nothing to count, nothing to search and nothing to read in
     * a screenshot.
     */
    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $user = auth()->user();

        if (! ($user?->can_('handle_complaint')
            || $user?->isAdmin()
            || $user?->hasRole('council', 'board_director', 'deputy_board_director'))) {
            $query->where(fn (Builder $mine) => $mine
                ->where('created_by', $user?->getKey())
                ->orWhere('submitted_by', $user?->getKey()));
        }

        // T-416 — and never a ticket about the person reading it.
        return $query->readableBy($user)->notAbout($user);
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('reference_no')
                ->label(__('sanabel.complaint.reference_no'))
                ->disabled()->dehydrated()
                ->default(fn () => 'C-'.now()->format('ymd').'-'.str_pad((string) random_int(1, 9999), 4, '0', STR_PAD_LEFT)),

            Forms\Components\TextInput::make('subject_ar')->label(__('sanabel.complaint.subject'))->required(),
            Forms\Components\Select::make('category')->label(__('sanabel.complaint.category'))->options(__('sanabel.complaint_category'))->required(),

            // T-427 — «Triage»: set by the desk that takes the ticket in; the
            // escalation window reads it (ComplaintEscalation::dueWorkingDays).
            Forms\Components\Select::make('priority')
                ->label(__('sanabel.complaint.priority'))
                ->options(__('sanabel.complaint_priority'))
                ->in(array_keys(__('sanabel.complaint_priority')))
                ->default('normal')->required(),

            Forms\Components\Textarea::make('body_ar')->label(__('sanabel.complaint.body'))->columnSpanFull(),

            /*
             | T-497 — «لم تصل الشكوى؟ تدخل ما عم تلاقي أي بيانات للمشتكي».
             | Stored since T-257 and drawn nowhere. Read-only, and only for
             | the desk that may act on this ticket: the edit page already
             | asks ComplaintPolicy::update, which needs the confidential
             | handling key for a report and refuses the person it is about;
             | asked again here so no later page shows them by accident.
             */
            Forms\Components\Section::make(__('sanabel.complaint.reporter'))
                ->schema(fn (?Complaint $record) => $record === null ? [] : collect(
                    app(ComplaintService::class)->reporterDetails($record)
                )->map(fn (?string $value, string $key) => Forms\Components\Placeholder::make('reporter_'.$key)
                    ->label(__('sanabel.complaint.reporter_'.$key))
                    ->content(filled($value) ? $value : __('sanabel.complaint.not_given'))
                    ->extraAttributes(in_array($key, ['phone', 'email'], true) ? ['dir' => 'ltr', 'class' => 'tabular'] : [])
                )->values()->all())
                ->columns(2)
                ->visible(fn (?Complaint $record) => $record !== null && (bool) auth()->user()?->can('update', $record))
                ->columnSpanFull(),

            Forms\Components\Select::make('against_user_id')
                ->label(__('sanabel.complaint.against'))
                ->options(fn () => User::pluck('name', 'id'))
                ->searchable()->live(),

            // Rule 14 — the subject of a complaint is never offered as its owner.
            Forms\Components\Select::make('owner_id')
                ->label(__('sanabel.complaint.owner'))
                ->options(fn (Forms\Get $get) => User::when(
                    $get('against_user_id'),
                    fn ($q, $id) => $q->whereKeyNot($id)
                )->pluck('name', 'id'))
                ->searchable()
                // T-427 — a ticket somebody is holding names who.
                ->required(fn (Forms\Get $get, ?Complaint $record) => in_array($get('status'), Complaint::HELD_STATUSES, true)
                    // T-429 — and an appealed ticket is decided by somebody named.
                    || ($record?->appealed_at !== null && in_array($get('status'), Complaint::DECIDED_STATUSES, true))),

            /*
             | T-427 — only the statuses this ticket may move to from where it
             | is (Complaint::TRANSITIONS). The model refuses any other move,
             | whatever wrote it. A new ticket offers them all: the intake
             | desk may file one already answered, with its answer.
             */
            Forms\Components\Select::make('status')
                ->label(__('sanabel.beneficiary.status'))
                ->options(fn (?Complaint $record) => collect($record?->reachableStatuses() ?? Complaint::STATUSES)
                    ->mapWithKeys(fn (string $status) => [$status => __('sanabel.complaint_status.'.$status)])
                    ->all())
                ->in(fn (?Complaint $record) => $record?->reachableStatuses() ?? Complaint::STATUSES)
                ->live()
                ->required(),

            // T-427 — a decision carries its words.
            Forms\Components\Textarea::make('resolution_ar')
                ->label(__('sanabel.complaint.resolution'))
                ->required(fn (Forms\Get $get) => in_array($get('status'), Complaint::DECIDED_STATUSES, true))
                ->columnSpanFull(),

            // T-427 — «كل قرار واستئناف موثق»: every answer and appeal, who and when.
            Forms\Components\Section::make(__('sanabel.complaint.decisions'))
                ->schema([
                    Forms\Components\ViewField::make('decision_history')
                        ->hiddenLabel()
                        ->view('filament.forms.complaint-decisions')
                        ->dehydrated(false)
                        ->columnSpanFull(),
                ])
                ->hiddenOn('create')
                ->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('reference_no')->label(__('sanabel.complaint.reference_no'))->searchable()->copyable(),
                Tables\Columns\TextColumn::make('subject_ar')->label(__('sanabel.complaint.subject'))->searchable(),
                Tables\Columns\TextColumn::make('category')
                    ->label(__('sanabel.complaint.category'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.complaint_category.'.$state))
                    ->badge(),
                Tables\Columns\TextColumn::make('priority')
                    ->label(__('sanabel.complaint.priority'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.complaint_priority.'.$state))
                    ->color(fn (string $state) => $state === 'urgent' ? 'danger' : 'gray')
                    ->badge(),
                Tables\Columns\TextColumn::make('owner.name')->label(__('sanabel.complaint.owner')),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.beneficiary.status'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.complaint_status.'.$state))
                    ->badge(),
                Tables\Columns\TextColumn::make('created_at')->label(__('sanabel.complaint.created_at'))->dateTime(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('sanabel.beneficiary.status'))
                    ->options(__('sanabel.complaint_status')),
                Tables\Filters\SelectFilter::make('priority')
                    ->label(__('sanabel.complaint.priority'))
                    ->options(__('sanabel.complaint_priority')),
            ])
            ->actions([Tables\Actions\EditAction::make()])
            ->defaultSort('id', 'desc');
    }

    public static function getRelations(): array
    {
        return [RelationManagers\CorrectiveActionsRelationManager::class];
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListComplaints::route('/'),
            'create' => Pages\CreateComplaint::route('/create'),
            'edit' => Pages\EditComplaint::route('/{record}/edit'),
        ];
    }
}
