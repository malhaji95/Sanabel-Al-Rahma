<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AmbassadorPointCorrectionResource\Pages;
use App\Models\Ambassador;
use App\Models\AmbassadorPointCorrection;
use App\Services\AmbassadorCorrections;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;

/**
 * T-488 — «تصحيحات النقاط»: the three hands of V4.1 §13 on one screen.
 *
 * Requested by the path's desk, verified by finance, decided by the
 * executive director or the deputy — three different people, each step a
 * button that appears only to the hand whose turn it is. What an approved
 * correction changes is written by the engine as a difference; this screen
 * never touches the ledger.
 */
class AmbassadorPointCorrectionResource extends Resource
{
    protected static ?string $model = AmbassadorPointCorrection::class;

    protected static ?string $navigationIcon = 'heroicon-o-scale';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.money');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.ambassador_corrections.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.ambassador_corrections.plural');
    }

    public static function form(Form $form): Form
    {
        $ambassadors = fn () => Ambassador::query()->orderBy('code')->pluck('code', 'id')->all();

        return $form->schema([
            Forms\Components\Select::make('kind')
                ->label(__('sanabel.ambassador_corrections.kind'))
                ->options(__('sanabel.ambassador_corrections.kinds'))
                ->required()->live(),

            Forms\Components\TextInput::make('donation_id')
                ->label(__('sanabel.ambassador_corrections.donation'))
                ->helperText(__('sanabel.ambassador_corrections.donation_help'))
                ->numeric()->integer()
                ->visible(fn (Forms\Get $get) => $get('kind') === AmbassadorPointCorrection::ATTRIBUTION)
                ->required(fn (Forms\Get $get) => $get('kind') === AmbassadorPointCorrection::ATTRIBUTION),

            Forms\Components\Select::make('to_ambassador_id')
                ->label(__('sanabel.ambassador_corrections.to_ambassador'))
                ->helperText(__('sanabel.ambassador_corrections.to_ambassador_help'))
                ->options($ambassadors)->searchable()
                ->visible(fn (Forms\Get $get) => $get('kind') === AmbassadorPointCorrection::ATTRIBUTION),

            Forms\Components\Select::make('ambassador_id')
                ->label(__('sanabel.ambassador.singular'))
                ->options($ambassadors)->searchable()
                ->visible(fn (Forms\Get $get) => $get('kind') === AmbassadorPointCorrection::POINTS)
                ->required(fn (Forms\Get $get) => $get('kind') === AmbassadorPointCorrection::POINTS),

            Forms\Components\TextInput::make('donor_id')
                ->label(__('sanabel.ambassador_ledger.donor'))
                ->numeric()->integer()
                ->visible(fn (Forms\Get $get) => $get('kind') === AmbassadorPointCorrection::POINTS)
                ->required(fn (Forms\Get $get) => $get('kind') === AmbassadorPointCorrection::POINTS),

            Forms\Components\TextInput::make('period')
                ->label(__('sanabel.ambassador_ledger.period'))->placeholder('2026-12')
                ->regex('/^\d{4}-\d{2}$/')
                ->visible(fn (Forms\Get $get) => $get('kind') === AmbassadorPointCorrection::POINTS)
                ->required(fn (Forms\Get $get) => $get('kind') === AmbassadorPointCorrection::POINTS),

            Forms\Components\TextInput::make('points')
                ->label(__('sanabel.ambassador_corrections.points'))
                ->helperText(__('sanabel.ambassador_corrections.points_help'))
                ->numeric()->integer()
                ->visible(fn (Forms\Get $get) => $get('kind') === AmbassadorPointCorrection::POINTS)
                ->required(fn (Forms\Get $get) => $get('kind') === AmbassadorPointCorrection::POINTS),

            Forms\Components\Textarea::make('reason_ar')
                ->label(__('sanabel.ambassador_corrections.reason'))
                ->required()->minLength(5)->rows(3)->columnSpanFull(),
        ])->columns(2);
    }

    public static function table(Table $table): Table
    {
        $decide = fn (bool $approve) => function (AmbassadorPointCorrection $record, array $data) use ($approve) {
            try {
                app(AmbassadorCorrections::class)->decide($record, auth()->user(), $approve, $data['note'] ?? null);
            } catch (\RuntimeException $e) {
                Notification::make()->title($e->getMessage())->danger()->send();

                return;
            }

            Notification::make()->title(__('sanabel.ambassador_corrections.'.($approve ? 'approved' : 'rejected')))->success()->send();
        };

        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('id')->label('#'),
                Tables\Columns\TextColumn::make('kind')->label(__('sanabel.ambassador_corrections.kind'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.ambassador_corrections.kinds.'.$state)),
                Tables\Columns\TextColumn::make('ambassador.code')->label(__('sanabel.ambassador.code'))->extraAttributes(['dir' => 'ltr']),
                Tables\Columns\TextColumn::make('donation_id')->label(__('sanabel.ambassador_corrections.donation'))->placeholder('—'),
                Tables\Columns\TextColumn::make('reason_ar')->label(__('sanabel.ambassador_corrections.reason'))->limit(40)->wrap(),
                Tables\Columns\TextColumn::make('status')->label(__('sanabel.ambassador.status'))->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.ambassador_corrections.statuses.'.$state)),
                Tables\Columns\TextColumn::make('created_at')->label(__('sanabel.ambassador_ledger.created_at'))->dateTime('Y-m-d'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')->label(__('sanabel.ambassador.status'))
                    ->options(__('sanabel.ambassador_corrections.statuses')),
            ])
            ->actions([
                Tables\Actions\Action::make('verify')
                    ->label(__('sanabel.ambassador_corrections.verify'))
                    ->icon('heroicon-o-check')
                    ->requiresConfirmation()
                    ->visible(fn (AmbassadorPointCorrection $r) => auth()->user()?->can('verify', $r))
                    ->action(function (AmbassadorPointCorrection $record) {
                        try {
                            app(AmbassadorCorrections::class)->verify($record, auth()->user());
                        } catch (\RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('sanabel.ambassador_corrections.verified'))->success()->send();
                    }),

                Tables\Actions\Action::make('approve')
                    ->label(__('sanabel.ambassador_corrections.approve'))
                    ->icon('heroicon-o-check-badge')->color('success')
                    ->visible(fn (AmbassadorPointCorrection $r) => auth()->user()?->can('decide', $r))
                    ->form([Forms\Components\Textarea::make('note')->label(__('sanabel.ambassador_corrections.note'))->rows(2)])
                    ->action($decide(true)),

                Tables\Actions\Action::make('reject')
                    ->label(__('sanabel.ambassador_corrections.reject'))
                    ->icon('heroicon-o-x-mark')->color('danger')
                    ->visible(fn (AmbassadorPointCorrection $r) => auth()->user()?->can('decide', $r))
                    ->form([Forms\Components\Textarea::make('note')->label(__('sanabel.ambassador_corrections.note'))->required()->minLength(5)->rows(2)])
                    ->action($decide(false)),
            ])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListAmbassadorPointCorrections::route('/'),
            'create' => Pages\CreateAmbassadorPointCorrection::route('/create'),
        ];
    }
}
