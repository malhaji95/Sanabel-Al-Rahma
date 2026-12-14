<?php

namespace App\Filament\Pages;

use App\Models\DonationImport;
use App\Models\DonationImportRow;
use App\Services\AccountantStatement;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Livewire\WithPagination;

/**
 * T-322 — phase two, item 10: «استيراد ملفّات المحاسب».
 *
 * Upload, read, and only then believe. The page shows every line's verdict
 * before anything is approved, because «معاينة قبل الإدخال» is the whole point
 * of the item: a reconciliation nobody read is a reconciliation nobody checked.
 */
class AccountantStatements extends Page
{
    use WithPagination;

    protected static ?string $navigationIcon = 'heroicon-o-document-check';

    protected static string $view = 'filament.pages.accountant-statements';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.money');
    }

    public function getTitle(): string
    {
        return __('sanabel.statement.plural');
    }

    public static function getNavigationLabel(): string
    {
        return __('sanabel.statement.plural');
    }

    /**
     * Whoever verifies a transfer by hand is whoever may do it by the
     * statement: this screen writes nothing a verifier could not write
     * one at a time on the donations queue.
     */
    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can_('verify_payment');
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('upload')
                ->label(__('sanabel.statement.upload'))
                ->icon('heroicon-o-arrow-up-tray')
                ->form([
                    Forms\Components\FileUpload::make('file')
                        ->label(__('sanabel.statement.file'))
                        ->helperText(__('sanabel.statement.file_help'))
                        ->acceptedFileTypes(['text/csv', 'text/plain', 'application/vnd.ms-excel'])
                        ->storeFiles(false)
                        ->required(),
                ])
                ->action(function (array $data) {
                    try {
                        $import = app(AccountantStatement::class)
                            ->stage($data['file'], auth()->user());
                    } catch (\RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()
                        ->title(__('sanabel.statement.staged', [
                            'count' => $import->rows()->count(),
                            'ready' => $import->rows()->where('outcome', AccountantStatement::READY)->count(),
                        ]))
                        ->success()
                        ->send();
                }),
        ];
    }

    /**
     * The statements, newest first, with their rows for the preview.
     *
     * T-449 — a page at a time, and a statement holding a line that waits
     * for a second hand (T-435) first: under the old twenty newest such a
     * line, and the only button that approves it, fell off the screen.
     */
    public function statements()
    {
        return DonationImport::with([
            'rows' => fn ($q) => $q->orderBy('row_no'),
            'rows.unknownProposer',
            'rows.unknownApprover',
            'uploader',
            'approver',
        ])
            ->withExists(['rows as awaits_second_hand' => fn ($q) => $q->where('outcome', DonationImportRow::UNKNOWN_PROPOSED)])
            ->orderByDesc('awaits_second_hand')
            ->latest('id')
            ->paginate(20);
    }

    /**
     * T-435 — the first hand: a line no donation answers to, proposed as a
     * general donation from the unknown donor, with a written reason.
     */
    public function proposeUnknownAction(): Action
    {
        return Action::make('proposeUnknown')
            ->label(__('sanabel.statement.unknown.propose'))
            ->size('sm')
            ->modalDescription(__('sanabel.statement.unknown.propose_help'))
            ->form([
                Forms\Components\Textarea::make('reason')
                    ->label(__('sanabel.statement.unknown.reason'))
                    ->required(),
            ])
            ->action(function (array $data, array $arguments) {
                try {
                    app(AccountantStatement::class)->proposeUnknown(
                        DonationImportRow::findOrFail($arguments['row']),
                        auth()->user(),
                        (string) $data['reason'],
                    );
                } catch (\RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->send();

                    return;
                }

                Notification::make()->title(__('sanabel.statement.unknown.proposed'))->success()->send();
            });
    }

    /**
     * T-435 — the second hand, never the first: the line becomes a verified
     * general donation from the unknown donor.
     */
    public function approveUnknownAction(): Action
    {
        return Action::make('approveUnknown')
            ->label(__('sanabel.statement.unknown.approve'))
            ->size('sm')
            ->requiresConfirmation()
            ->modalDescription(__('sanabel.statement.unknown.approve_help'))
            ->visible(fn (array $arguments) => (int) (DonationImportRow::find($arguments['row'] ?? null)?->unknown_proposed_by)
                !== (int) auth()->id())
            ->action(function (array $arguments) {
                try {
                    $donation = app(AccountantStatement::class)->approveUnknown(
                        DonationImportRow::findOrFail($arguments['row']),
                        auth()->user(),
                    );
                } catch (\RuntimeException $e) {
                    Notification::make()->title($e->getMessage())->danger()->persistent()->send();

                    return;
                }

                Notification::make()
                    ->title(__('sanabel.statement.unknown.approved', ['ref' => $donation->reference_no]))
                    ->success()
                    ->send();
            });
    }

    public function approve(int $id): void
    {
        $import = DonationImport::findOrFail($id);

        try {
            $verified = app(AccountantStatement::class)->approve($import, auth()->user());
        } catch (\RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()
            ->title(__('sanabel.statement.approved', ['count' => $verified]))
            ->success()
            ->send();
    }

    public function discard(int $id, string $reason = ''): void
    {
        $import = DonationImport::findOrFail($id);

        try {
            app(AccountantStatement::class)->discard($import, auth()->user(), $reason);
        } catch (\RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title(__('sanabel.statement.discarded'))->success()->send();
    }
}
