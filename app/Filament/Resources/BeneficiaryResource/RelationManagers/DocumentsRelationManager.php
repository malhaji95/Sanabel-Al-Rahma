<?php

namespace App\Filament\Resources\BeneficiaryResource\RelationManagers;

use App\Models\Media;
use App\Services\MediaService;
use App\Services\MedicalAccess;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The family's own papers on the family's own file: the identity document,
 * the lease, a medical report, a debt paper.
 *
 * The store was built in the first weeks and nothing ever attached anything
 * to a household through it, which the association found during the
 * walkthrough. Nothing here changes how the store works: the file goes to
 * the private disk and is reached only through a link that expires in
 * minutes, and no donor ever sees one.
 */
class DocumentsRelationManager extends RelationManager
{
    protected static string $relationship = 'documents';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('sanabel.document.plural');
    }

    /*
     | T-166 — found while photographing the file for the report: the empty
     | table read «لا توجد media». Filament names an empty table after the
     | model behind it, and the model is `Media`, so an Arabic screen was
     | printing an English class name. The heading is the association's own
     | word for the thing, and §5 of CLAUDE.md says a hardcoded string is a
     | bug — an untranslated one doubly so.
     */
    public static function getModelLabel(): ?string
    {
        return __('sanabel.document.singular');
    }

    public static function getPluralModelLabel(): ?string
    {
        return __('sanabel.document.plural');
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->latest('id'))
            ->columns([
                Tables\Columns\TextColumn::make('kind')
                    ->label(__('sanabel.document.kind'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.document.kinds.'.$state) === 'sanabel.document.kinds.'.$state
                        ? $state
                        : __('sanabel.document.kinds.'.$state)),
                Tables\Columns\TextColumn::make('mime')->label(__('sanabel.document.type'))->toggleable(),
                // T-58 — a paper that has not cleared its checks is visible on
                // the list and cannot be opened.
                Tables\Columns\TextColumn::make('scan_status')
                    ->label(__('sanabel.document.scan_status'))
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        Media::CLEAN => 'success',
                        Media::REJECTED => 'danger',
                        default => 'warning',
                    })
                    ->formatStateUsing(fn (string $state) => __('sanabel.document.scan_statuses.'.$state)),
                Tables\Columns\TextColumn::make('size_bytes')
                    ->label(__('sanabel.document.size'))
                    ->formatStateUsing(fn (?int $state) => $state ? number_format($state / 1024).' KB' : '—'),
                Tables\Columns\TextColumn::make('uploader.name')
                    ->label(__('sanabel.document.uploaded_by'))->placeholder('—'),
                Tables\Columns\TextColumn::make('created_at')
                    ->label(__('sanabel.document.uploaded_at'))->dateTime('Y-m-d H:i'),

                // T-357 — ت-٣. Drawn only when it is true, because a column
                // that says «no» on every row teaches people to stop reading
                // it.
                Tables\Columns\TextColumn::make('legal_hold_at')
                    ->label(__('sanabel.document.legal_hold'))
                    ->badge()->color('danger')
                    ->state(fn (Media $record) => $record->isUnderLegalHold()
                        ? __('sanabel.document.held_since', ['date' => $record->legal_hold_at->format('Y-m-d')])
                        : null)
                    ->tooltip(fn (Media $record) => $record->legal_hold_reason_ar)
                    ->placeholder('—'),
            ])
            ->headerActions([
                Tables\Actions\Action::make('upload')
                    ->label(__('sanabel.document.upload'))
                    ->icon('heroicon-o-arrow-up-tray')
                    ->visible(fn () => auth()->user()?->can_('upload_media'))
                    ->form([
                        Forms\Components\Select::make('kind')
                            ->label(__('sanabel.document.kind'))
                            ->options(collect(Media::FAMILY_KINDS)
                                ->mapWithKeys(fn (string $k) => [$k => __('sanabel.document.kinds.'.$k)])
                                ->all())
                            ->required(),

                        // Held on the local disk only for the moment it takes
                        // the service to move it to the private one.
                        Forms\Components\FileUpload::make('file')
                            ->label(__('sanabel.document.file'))
                            ->required()
                            ->maxSize(8192)
                            ->storeFiles(false)
                            ->helperText(__('sanabel.document.file_help')),
                    ])
                    ->action(function (array $data) {
                        try {
                            app(MediaService::class)->store(
                                $data['file'],
                                $this->getOwnerRecord(),
                                $data['kind'],
                                auth()->user(),
                            );
                        } catch (\RuntimeException $e) {
                            // The type and size gate speaks Arabic; show what
                            // it said rather than a 500.
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('sanabel.document.uploaded'))->success()->send();
                    }),
            ])
            ->actions([
                Tables\Actions\Action::make('open')
                    ->label(__('sanabel.document.open'))
                    ->icon('heroicon-o-eye')
                    // T-433 — a medical paper opens only for a reader of
                    // the medical details; its row still says it exists.
                    ->visible(fn (Media $record) => $record->isServable()
                        && ($record->kind !== MedicalAccess::MEDIA_KIND
                            || MedicalAccess::canView(auth()->user(), $this->getOwnerRecord())))
                    // T-426 — through a door that writes the opening down;
                    // the store's own link is made there, not when the table
                    // is drawn.
                    ->url(fn (Media $record) => route('family.document', $record))
                    ->openUrlInNewTab(),

                // T-477 — the same door, handing the paper over as a file,
                // and written down as a download rather than a reading.
                Tables\Actions\Action::make('download')
                    ->label(__('sanabel.document.download'))
                    ->icon('heroicon-o-arrow-down-tray')
                    ->visible(fn (Media $record) => $record->isServable()
                        && ($record->kind !== MedicalAccess::MEDIA_KIND
                            || MedicalAccess::canView(auth()->user(), $this->getOwnerRecord())))
                    ->url(fn (Media $record) => route('family.document', ['media' => $record, 'download' => 1])),

                /*
                 | T-357 — ت-٣: the hold, and letting it go.
                 |
                 | Two actions rather than one toggle: placing a hold and
                 | releasing it are different decisions taken months apart,
                 | and only the first asks for a reason.
                 */
                Tables\Actions\Action::make('legal_hold')
                    ->label(__('sanabel.document.hold'))
                    ->icon('heroicon-o-scale')
                    ->color('danger')
                    ->visible(fn (Media $record) => ! $record->isUnderLegalHold()
                        && auth()->user()?->can('legalHold', $record))
                    ->form([
                        Forms\Components\Textarea::make('reason_ar')
                            ->label(__('sanabel.document.hold_reason'))
                            ->helperText(__('sanabel.document.hold_reason_help'))
                            ->required()->minLength(10)->rows(3),
                    ])
                    ->action(function (Media $record, array $data) {
                        $record->placeLegalHold(auth()->user(), $data['reason_ar']);

                        Notification::make()->title(__('sanabel.document.hold_placed'))->success()->send();
                    }),

                Tables\Actions\Action::make('release_legal_hold')
                    ->label(__('sanabel.document.release_hold'))
                    ->icon('heroicon-o-lock-open')
                    ->requiresConfirmation()
                    ->visible(fn (Media $record) => $record->isUnderLegalHold()
                        && auth()->user()?->can('legalHold', $record))
                    ->action(function (Media $record) {
                        $record->releaseLegalHold(auth()->user());

                        Notification::make()->title(__('sanabel.document.hold_released'))->success()->send();
                    }),

                // Rule 3 — archived, never erased. And not even archived while
                // the law is holding it (T-357).
                Tables\Actions\DeleteAction::make()
                    ->label(__('sanabel.document.archive'))
                    ->visible(fn (Media $record) => ! $record->isUnderLegalHold()
                        && auth()->user()?->can_('upload_media')),
            ])
            ->emptyStateHeading(__('sanabel.document.none'))
            ->emptyStateDescription(__('sanabel.document.none_help'))
            ->paginated([10, 25, 50]);
    }
}
