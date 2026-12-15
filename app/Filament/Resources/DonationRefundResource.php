<?php

namespace App\Filament\Resources;

use App\Filament\Resources\DonationRefundResource\Pages;
use App\Models\DonationRefund;
use App\Services\AuditTrail;
use App\Services\DonationRefundService;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * T-434 — the refunds a donor asked for, and the second and third hands.
 *
 * Prepared from the donation's own row; reviewed and executed here, each by
 * somebody who did not do the step before. Nothing is created or edited on
 * this screen directly.
 */
class DonationRefundResource extends Resource
{
    protected static ?string $model = DonationRefund::class;

    protected static ?string $navigationIcon = 'heroicon-o-arrow-uturn-down';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.money');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.refund.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.refund.plural');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->with(['donation', 'preparedBy', 'reviewedBy', 'executedBy', 'proof']))
            ->columns([
                Tables\Columns\TextColumn::make('donation.reference_no')
                    ->label(__('sanabel.donation.reference_no'))
                    ->searchable()->copyable(),
                Tables\Columns\TextColumn::make('reason')
                    ->label(__('sanabel.refund.fields.reason'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.refund.reasons.'.$state)),
                Tables\Columns\TextColumn::make('gross_amount')->label(__('sanabel.refund.fields.gross'))->numeric(),
                Tables\Columns\TextColumn::make('fee_amount')->label(__('sanabel.refund.fields.fee'))->numeric(),
                Tables\Columns\TextColumn::make('net_amount')->label(__('sanabel.refund.fields.net'))->numeric(),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.beneficiary.status'))
                    ->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.refund.statuses.'.$state))
                    ->color(fn (string $state) => match ($state) {
                        'executed' => 'success',
                        'approved' => 'info',
                        'rejected' => 'danger',
                        default => 'warning',
                    }),
                Tables\Columns\TextColumn::make('requested_on')->label(__('sanabel.refund.fields.requested_on'))->date()->sortable(),
                Tables\Columns\TextColumn::make('preparedBy.name')->label(__('sanabel.refund.fields.prepared_by')),
                Tables\Columns\TextColumn::make('reviewedBy.name')->label(__('sanabel.refund.fields.reviewed_by')),
                Tables\Columns\TextColumn::make('executedBy.name')->label(__('sanabel.refund.fields.executed_by')),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('sanabel.beneficiary.status'))
                    ->options(__('sanabel.refund.statuses')),
                Tables\Filters\SelectFilter::make('reason')
                    ->label(__('sanabel.refund.fields.reason'))
                    ->options(__('sanabel.refund.reasons')),
            ])
            ->actions([
                Tables\Actions\Action::make('approve')
                    ->label(__('sanabel.refund.actions.approve'))
                    ->icon('heroicon-o-check-circle')
                    ->color('success')
                    ->visible(fn (DonationRefund $record) => auth()->user()->can('approve', $record))
                    ->form([
                        Forms\Components\Textarea::make('note')->label(__('sanabel.refund.fields.review_note')),
                    ])
                    ->action(function (DonationRefund $record, array $data) {
                        static::attempt(
                            fn () => app(DonationRefundService::class)->approve($record, auth()->user(), $data['note'] ?? null),
                            __('sanabel.refund.actions.approved'),
                        );
                    }),

                Tables\Actions\Action::make('reject')
                    ->label(__('sanabel.refund.actions.reject'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (DonationRefund $record) => auth()->user()->can('reject', $record))
                    ->form([
                        Forms\Components\Textarea::make('reason')->label(__('sanabel.actions.reason'))->required(),
                    ])
                    ->action(function (DonationRefund $record, array $data) {
                        static::attempt(
                            fn () => app(DonationRefundService::class)->reject($record, auth()->user(), $data['reason']),
                            __('sanabel.refund.actions.rejected'),
                        );
                    }),

                Tables\Actions\Action::make('execute')
                    ->label(__('sanabel.refund.actions.execute'))
                    ->icon('heroicon-o-paper-airplane')
                    ->color('warning')
                    ->visible(fn (DonationRefund $record) => auth()->user()->can('execute', $record))
                    ->modalDescription(fn (DonationRefund $record) => __('sanabel.refund.execute_help', [
                        'net' => number_format($record->net_amount),
                    ]))
                    ->form(fn (DonationRefund $record) => [
                        /*
                         | T-449 — where the money goes, as the preparer wrote
                         | it, and only to the hand that sends it: the wallet
                         | is decrypted for an account the execute policy lets
                         | through, and the action is drawn for nobody else.
                         */
                        Forms\Components\Placeholder::make('send_channel')
                            ->label(__('sanabel.refund.fields.channel'))
                            ->content(fn () => auth()->user()->can('execute', $record) ? $record->channel : '—'),
                        Forms\Components\Placeholder::make('send_wallet')
                            ->label(__('sanabel.refund.fields.wallet'))
                            ->content(fn () => auth()->user()->can('execute', $record) ? $record->wallet_encrypted : '—'),
                        Forms\Components\TextInput::make('transfer_ref')
                            ->label(__('sanabel.refund.fields.transfer_ref'))
                            ->required(),
                        // The same field a payment's execution takes: MediaService
                        // decides the types, a PDF statement included.
                        Forms\Components\FileUpload::make('proof')
                            ->label(__('sanabel.refund.fields.proof'))
                            ->required()
                            ->maxSize(8192)
                            ->storeFiles(false),
                    ])
                    ->action(function (DonationRefund $record, array $data) {
                        static::attempt(
                            fn () => app(DonationRefundService::class)->execute($record, auth()->user(), $data['transfer_ref'], $data['proof']),
                            __('sanabel.refund.actions.executed'),
                        );
                    }),

                /*
                 | T-449 — the proof the third hand uploaded, opened through a
                 | short-lived link made at the moment it is asked for.
                 */
                Tables\Actions\Action::make('proof')
                    ->label(__('sanabel.refund.actions.proof'))
                    ->icon('heroicon-o-document-magnifying-glass')
                    ->color('gray')
                    ->visible(fn (DonationRefund $record) => $record->status === 'executed'
                        && ($record->proof?->isServable() ?? false)
                        && auth()->user()->can('view', $record))
                    ->action(function (DonationRefund $record) {
                        // T-477 — the link is the store's; it is written down
                        // as it is issued, since the bytes never pass here.
                        $url = $record->proof->signedUrl();

                        AuditTrail::downloaded($record->proof, auth()->user(), [
                            'kind' => $record->proof->kind,
                            'owner_type' => class_basename($record),
                            'owner_id' => $record->getKey(),
                        ]);

                        return redirect()->away($url);
                    }),
            ])
            ->defaultSort('id', 'desc')
            ->paginated([25, 50, 100]);
    }

    private static function attempt(callable $step, string $done): void
    {
        try {
            $step();
        } catch (\RuntimeException $e) {
            Notification::make()->title($e->getMessage())->danger()->send();

            return;
        }

        Notification::make()->title($done)->success()->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListDonationRefunds::route('/'),
        ];
    }
}
