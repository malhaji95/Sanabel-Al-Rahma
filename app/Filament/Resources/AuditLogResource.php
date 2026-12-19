<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AuditLogResource\Pages;
use App\Models\Assessment;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\Complaint;
use App\Models\CorrectiveAction;
use App\Models\HealthRecord;
use App\Models\HouseholdMember;
use App\Models\Media;
use App\Models\NeedAddition;
use App\Models\ReferralRequest;
use App\Models\Role;
use App\Models\User;
use App\Services\MedicalAccess;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Infolists;
use Filament\Infolists\Infolist;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * The audit log, read.
 *
 * Rule 4 has written this table since the first week: who, what, on which
 * record, before and after, and when. Until now there was no screen to read
 * it from, which the association noticed during the walkthrough.
 *
 * Nothing here writes. The model refuses an update or a delete, and the
 * policy refuses both again.
 */
class AuditLogResource extends Resource
{
    protected static ?string $model = AuditLog::class;

    protected static ?string $navigationIcon = 'heroicon-o-clipboard-document-list';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.system');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.audit.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.audit.plural');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    /*
     | T-422 — the log keeps a complaint's text before and after every change,
     | so it was a second door into complaints the complaints screen keeps
     | shut (T-416, T-417): an overseer read a confidential report without its
     | key, and the person a ticket is about read what was written of them.
     |
     | Those rows are left out for that reader, not blanked: the log is the
     | only place the first decision on a ticket survives an appeal, and
     | redacting it would lose that for the readers entitled to it.
     */
    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        $closed = Complaint::withTrashed()
            ->where(function (Builder $q) use ($user) {
                $q->where('against_user_id', $user?->getKey() ?? 0);

                // T-499 — and every ticket against the office the reader holds.
                if (in_array($user?->role?->key, Complaint::OVERSIGHT_OFFICES, true)) {
                    $q->orWhere('against_office', $user->role->key);
                }

                if (! $user?->can_('read_confidential_complaint')) {
                    $q->orWhere('is_confidential', true);
                }
            })
            ->select('id');

        /*
         | T-499 — and the rows of what hangs off such a ticket: the
         | reporter's attachment (stored, read, downloaded) and the corrective
         | actions its decision left. Each names the ticket it belongs to.
         */
        $attachments = Media::withTrashed()->where('owner_type', Complaint::class)->whereIn('owner_id', $closed)->select('id');
        $actions = CorrectiveAction::query()->whereIn('complaint_id', $closed)->select('id');

        return parent::getEloquentQuery()
            ->where(fn (Builder $q) => $q
                ->where('entity_type', '<>', Complaint::class)
                ->orWhereNotIn('entity_id', $closed))
            ->whereNot(fn (Builder $q) => $q->where('entity_type', Media::class)->whereIn('entity_id', $attachments))
            ->whereNot(fn (Builder $q) => $q->where('entity_type', CorrectiveAction::class)->whereIn('entity_id', $actions));
    }

    /*
     | T-429 — «حماية هوية المبلغ». T-427 took the reporter's name and address
     | out of a complaint's audit rows, but a signed-in reporter is still named
     | by the row itself: its actor on the filing and on the appeal, and
     | submitted_by / created_by in its payload. A reader who may not act on
     | the ticket (ComplaintPolicy::update) — the council, the oversight desk —
     | sees neither. Display only: the stored row is never rewritten.
     */
    public static function hidesReporter(AuditLog $row): bool
    {
        if (! in_array($row->entity_type, [Complaint::class, Media::class], true)) {
            return false;
        }

        $type = $row->entity_type;
        $id = $row->entity_id;
        $userId = auth()->id();

        // T-429 — asked once per record and reader on a page: a page of one
        // ticket's rows would otherwise load the ticket for every row and cell.
        return once(function () use ($type, $id, $userId) {
            $user = $userId === null ? null : auth()->user();

            /*
             | T-429 — the reporter's attachment is written by the same hand
             | that filed the ticket, so its own «created» row names them as
             | plainly as the ticket's does.
             */
            if ($type === Media::class) {
                $media = Media::withTrashed()->find($id);

                if (! $media || $media->owner_type !== Complaint::class) {
                    return false;
                }

                $id = $media->owner_id;
            }

            $complaint = Complaint::withTrashed()->find($id);

            return ! ($user && $complaint && $user->can('update', $complaint));
        });
    }

    /*
     | T-429 — a row masked on the screen still answered «who did this?» to a
     | reader who filtered or searched the log by a person: the donor picked in
     | the actor filter brought back their own ticket's rows, naming them as
     | its reporter by the filter alone. A reader who does not handle
     | complaints at all gets no complaint row, nor its attachment's, from a
     | question about a person. The log read without one is unchanged.
     */
    public static function withoutComplaintsForPersonQuery(Builder $query): Builder
    {
        $user = auth()->user();

        $ordinary = (bool) $user?->can_('handle_complaint');
        $confidential = (bool) $user?->can_('handle_confidential_complaint');

        if ($ordinary && $confidential) {
            return $query;
        }

        // A desk that handles complaints but not confidential ones is still
        // shown the reporter of a confidential ticket masked, so the same
        // question about a person must not name them either. T-499 — and the
        // oversight committee, which handles only the confidential ones, the
        // other way round.
        $closed = match (true) {
            $ordinary => Complaint::withTrashed()->withoutGlobalScopes()->where('is_confidential', true)->select('id'),
            $confidential => Complaint::withTrashed()->withoutGlobalScopes()->where('is_confidential', false)->select('id'),
            default => Complaint::withTrashed()->withoutGlobalScopes()->select('id'),
        };

        $attachments = Media::withTrashed()->where('owner_type', Complaint::class)->whereIn('owner_id', $closed)->select('id');

        return $query
            ->where(fn (Builder $q) => $q->whereNull('entity_type')->orWhere('entity_type', '<>', Complaint::class)->orWhereNotIn('entity_id', $closed))
            ->whereNot(fn (Builder $q) => $q->where('entity_type', Media::class)->whereIn('entity_id', $attachments));
    }

    public static function shownActor(AuditLog $row): ?string
    {
        return static::hidesReporter($row) ? __('sanabel.audit.reporter_hidden') : $row->actor?->name;
    }

    public static function shownPayload(AuditLog $row, ?array $payload): ?array
    {
        if ($payload === null) {
            return $payload;
        }

        if (static::hidesReporter($row)) {
            foreach (['submitted_by', 'created_by', 'uploaded_by'] as $key) {
                if (array_key_exists($key, $payload)) {
                    $payload[$key] = __('sanabel.audit.reporter_hidden');
                }
            }
        }

        $medical = match ($row->entity_type) {
            HealthRecord::class => MedicalAccess::HEALTH_DETAIL,
            HouseholdMember::class => MedicalAccess::MEMBER_DETAIL,
            // T-448 — what a household wrote asking for the health path, and
            // the reason on a medical need addition, are medical details too.
            ReferralRequest::class => ['specialty_ar', 'note_ar'],
            NeedAddition::class => in_array('medical', [
                $payload['kind'] ?? null,
                NeedAddition::withTrashed()->whereKey($row->entity_id)->value('kind'),
            ], true) ? ['reason_ar'] : [],
            default => [],
        };

        // T-452 — a study freezes each need addition, its reason included, in
        // snapshot_json (rule 8), and the study's audit row carries that
        // snapshot whole. The reason of a medical addition is hidden there
        // too from a reader who may not see the file's medical details.
        if ($row->entity_type === Assessment::class && array_key_exists('snapshot_json', $payload)) {
            $snapshot = $payload['snapshot_json'];
            $decoded = is_string($snapshot) ? json_decode($snapshot, true) : $snapshot;

            if (is_array($decoded) && ! empty($decoded['need_additions']) && static::hidesMedical($row)) {
                foreach ($decoded['need_additions'] as $i => $addition) {
                    if (is_array($addition) && ($addition['kind'] ?? null) === 'medical' && array_key_exists('reason_ar', $addition)) {
                        $decoded['need_additions'][$i]['reason_ar'] = __('sanabel.audit.medical_hidden');
                    }
                }

                $payload['snapshot_json'] = is_string($snapshot)
                    ? json_encode($decoded, JSON_UNESCAPED_UNICODE)
                    : $decoded;
            }
        }

        if ($medical !== [] && static::hidesMedical($row)) {
            foreach ($medical as $key) {
                if (array_key_exists($key, $payload)) {
                    $payload[$key] = __('sanabel.audit.medical_hidden');
                }
            }
        }

        return $payload;
    }

    /**
     * T-450 — the before/after view prints each value as text, and an array
     * (a setting that holds a list, a map of grants) broke it. The export
     * keeps the payload whole: it writes it out as JSON already.
     */
    public static function shownPayloadAsText(AuditLog $row, ?array $payload): ?array
    {
        $payload = static::shownPayload($row, $payload);

        if ($payload === null) {
            return null;
        }

        // T-473 — a field named in Arabic where the entity has the names
        // (sanabel.audit.fields), its column name otherwise.
        $labels = __('sanabel.audit.fields.'.class_basename((string) $row->entity_type));
        $shown = [];

        foreach ($payload as $key => $value) {
            $label = is_array($labels) && isset($labels[$key]) ? $labels[$key] : $key;
            $shown[$label] = is_array($value) ? json_encode($value, JSON_UNESCAPED_UNICODE) : $value;
        }

        return $shown;
    }

    /*
     | T-433 — «مع فصل صلاحيات الاطلاع ... وتوثيقها ضمن السجل الرقابي». The
     | log keeps a health record's before and after in full, so the log was a
     | second door to the diagnosis, the medicines and the doctor. A reader
     | who may not see them on the file does not see them here either.
     | Display only: the stored row is never rewritten.
     */
    public static function hidesMedical(AuditLog $row): bool
    {
        $type = $row->entity_type;
        $id = $row->entity_id;
        $userId = auth()->id();

        // Asked once per record and reader, as hidesReporter is.
        return once(function () use ($type, $id, $userId) {
            $user = $userId === null ? null : auth()->user();

            $fileId = $type::withTrashed()->withoutGlobalScopes()->whereKey($id)->value('beneficiary_id');
            $file = $fileId ? Beneficiary::withTrashed()->withoutGlobalScopes()->find($fileId) : null;

            return ! ($file && MedicalAccess::canView($user, $file));
        });
    }

    /** T-426 — the file a number names, archived or not. */
    public static function fileNumbered(string $number): ?Beneficiary
    {
        return Beneficiary::withTrashed()->where('file_number', trim($number))->first();
    }

    /** @return array<string,string> role key => Arabic name, read once. */
    public static function roleNames(): array
    {
        static $names = null;

        return $names ??= Role::query()->pluck('name_ar', 'key')->all();
    }

    /** `App\Models\Beneficiary` reads as nothing to anyone but us. */
    public static function entityLabel(?string $class): string
    {
        $key = 'sanabel.audit.entities.'.class_basename((string) $class);

        return __($key) === $key ? class_basename((string) $class) : __($key);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('sanabel.audit.when'))->dateTime('Y-m-d H:i')->sortable(),
                Tables\Columns\TextColumn::make('actor.name')
                    ->label(__('sanabel.audit.actor'))
                    ->state(fn (AuditLog $record) => static::shownActor($record))
                    ->placeholder(__('sanabel.audit.system'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('actor_role')
                    ->label(__('sanabel.user.role'))
                    ->badge()
                    // Roles are rows, so their Arabic names come from the table
                    // rather than a second list that would drift from it.
                    ->formatStateUsing(fn (?string $state) => static::roleNames()[$state] ?? $state ?? '—'),
                Tables\Columns\TextColumn::make('action')
                    ->label(__('sanabel.audit.action'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.audit.actions.'.$state) === 'sanabel.audit.actions.'.$state
                        ? $state
                        : __('sanabel.audit.actions.'.$state))
                    ->color(fn (string $state) => match ($state) {
                        'created' => 'success',
                        'deleted' => 'danger',
                        'restored' => 'warning',
                        default => 'info',
                    }),
                Tables\Columns\TextColumn::make('entity_type')
                    ->label(__('sanabel.audit.entity'))
                    ->formatStateUsing(fn (?string $state) => static::entityLabel($state)),
                Tables\Columns\TextColumn::make('entity_id')
                    ->label(__('sanabel.audit.entity_id')),
                // T-426 — so an auditor can pick up an act's id and ask for
                // every row it wrote.
                Tables\Columns\TextColumn::make('request_id')
                    ->label(__('sanabel.audit.request_id'))
                    ->copyable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('action')
                    ->label(__('sanabel.audit.action'))
                    ->options([
                        'created' => __('sanabel.audit.actions.created'),
                        'updated' => __('sanabel.audit.actions.updated'),
                        'deleted' => __('sanabel.audit.actions.deleted'),
                        'restored' => __('sanabel.audit.actions.restored'),
                        // T-317 — the first read on this log, and the one an
                        // auditor will want to single out: a hundred lookups
                        // in a morning is the shape of somebody fishing.
                        'read_by_national_id' => __('sanabel.audit.actions.read_by_national_id'),
                        // T-426 — a file or a paper opened, and a file taken out.
                        'read' => __('sanabel.audit.actions.read'),
                        'exported' => __('sanabel.audit.actions.exported'),
                        // T-477 — a sensitive paper put in, and one handed out.
                        'uploaded' => __('sanabel.audit.actions.uploaded'),
                        'downloaded' => __('sanabel.audit.actions.downloaded'),
                        // T-432 — the risk flags (T-424) as a list: the file
                        // and the reasons, without opening the family file.
                        'risk_flag_raised' => __('sanabel.audit.actions.risk_flag_raised'),
                        'risk_flag_closed' => __('sanabel.audit.actions.risk_flag_closed'),
                        // T-450 — what the unusual-behaviour alert counts, and
                        // the stop made from one.
                        'national_id_checked' => __('sanabel.audit.actions.national_id_checked'),
                        'account_suspended' => __('sanabel.audit.actions.account_suspended'),
                        // T-472 — the stop made from the accounts list.
                        'account_switched_off' => __('sanabel.audit.actions.account_switched_off'),
                    ]),

                /*
                 | T-426 — «تسلسل كامل لملف أو عملية».
                 |
                 | A file by its number, with every part of it and its own
                 | papers (AuditLog::scopeOfFile); an act by the id every row
                 | it wrote shares. Archived files included: their story is
                 | the one most often asked for.
                 */
                Tables\Filters\Filter::make('file')
                    ->form([TextInput::make('file_number')->label(__('sanabel.audit.file_number'))])
                    ->query(function (Builder $query, array $data) {
                        $number = trim((string) ($data['file_number'] ?? ''));

                        if ($number === '') {
                            return $query;
                        }

                        $file = static::fileNumbered($number);

                        return $file ? $query->ofFile($file) : $query->whereRaw('1 = 0');
                    }),

                Tables\Filters\Filter::make('request_id')
                    ->form([TextInput::make('request_id')->label(__('sanabel.audit.request_id'))])
                    ->query(fn (Builder $query, array $data) => $query
                        ->when(trim((string) ($data['request_id'] ?? '')), fn ($q, $id) => $q->where('request_id', $id))),

                Tables\Filters\SelectFilter::make('entity_type')
                    ->label(__('sanabel.audit.entity'))
                    ->options(fn () => AuditLog::query()
                        ->distinct()
                        ->pluck('entity_type')
                        ->mapWithKeys(fn (?string $c) => [$c => static::entityLabel($c)])
                        ->all()),

                Tables\Filters\SelectFilter::make('actor_id')
                    ->label(__('sanabel.audit.actor'))
                    ->options(fn () => User::query()->pluck('name', 'id')->all())
                    ->searchable(),

                Tables\Filters\Filter::make('when')
                    ->form([
                        DatePicker::make('from')->label(__('sanabel.audit.from')),
                        DatePicker::make('until')->label(__('sanabel.audit.until')),
                    ])
                    ->query(fn ($query, array $data) => $query
                        ->when($data['from'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '>=', $d))
                        ->when($data['until'] ?? null, fn ($q, $d) => $q->whereDate('created_at', '<=', $d))),
            ])
            ->actions([Tables\Actions\ViewAction::make()->label(__('sanabel.audit.before_after'))])
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100]);
    }

    public static function infolist(Infolist $infolist): Infolist
    {
        return $infolist->schema([
            Infolists\Components\Section::make(__('sanabel.audit.before'))
                ->schema([
                    Infolists\Components\KeyValueEntry::make('before_json')
                        ->label('')
                        ->state(fn (AuditLog $record) => static::shownPayloadAsText($record, $record->before_json))
                        ->keyLabel(__('sanabel.audit.field'))
                        ->valueLabel(__('sanabel.audit.value')),
                ])
                ->visible(fn (AuditLog $record) => filled($record->before_json)),

            Infolists\Components\Section::make(__('sanabel.audit.after'))
                ->schema([
                    Infolists\Components\KeyValueEntry::make('after_json')
                        ->label('')
                        ->state(fn (AuditLog $record) => static::shownPayloadAsText($record, $record->after_json))
                        ->keyLabel(__('sanabel.audit.field'))
                        ->valueLabel(__('sanabel.audit.value')),
                ])
                ->visible(fn (AuditLog $record) => filled($record->after_json)),
        ]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListAuditLogs::route('/')];
    }
}
