<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AuditLogResource\Pages;
use App\Models\AuditLog;
use App\Models\Beneficiary;
use App\Models\Complaint;
use App\Models\Role;
use App\Models\User;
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

                if (! $user?->can_('read_confidential_complaint')) {
                    $q->orWhere('is_confidential', true);
                }
            })
            ->select('id');

        return parent::getEloquentQuery()->where(fn (Builder $q) => $q
            ->where('entity_type', '<>', Complaint::class)
            ->orWhereNotIn('entity_id', $closed));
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
                        ->keyLabel(__('sanabel.audit.field'))
                        ->valueLabel(__('sanabel.audit.value')),
                ])
                ->visible(fn (AuditLog $record) => filled($record->before_json)),

            Infolists\Components\Section::make(__('sanabel.audit.after'))
                ->schema([
                    Infolists\Components\KeyValueEntry::make('after_json')
                        ->label('')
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
