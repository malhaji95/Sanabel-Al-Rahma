<?php

namespace App\Filament\Resources;

use App\Filament\Resources\AmbassadorPointResource\Pages;
use App\Models\Ambassador;
use App\Models\AmbassadorPoint;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * T-488 — «سجل النقاط», read-only (V4.1 interface ج, «المطابقة / سجل التدقيق /
 * التصدير»). Every line as the engine wrote it, filtered by ambassador,
 * status, source and period, exported with the donor's number and never a
 * name. Nothing here edits or deletes a line.
 */
class AmbassadorPointResource extends Resource
{
    protected static ?string $model = AmbassadorPoint::class;

    protected static ?string $navigationIcon = 'heroicon-o-list-bullet';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.money');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.ambassador_ledger.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.ambassador_ledger.plural');
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('id', 'desc')
            ->columns([
                Tables\Columns\TextColumn::make('id')->label('#'),
                Tables\Columns\TextColumn::make('ambassador.code')->label(__('sanabel.ambassador.code'))
                    ->extraAttributes(['dir' => 'ltr']),
                // The donor's number only: a name is not this screen's.
                Tables\Columns\TextColumn::make('donor_id')->label(__('sanabel.ambassador_ledger.donor')),
                Tables\Columns\TextColumn::make('source')->label(__('sanabel.ambassador_points.source'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.ambassador_points.sources.'.$state)),
                Tables\Columns\TextColumn::make('period')->label(__('sanabel.ambassador_ledger.period'))
                    ->extraAttributes(['dir' => 'ltr']),
                Tables\Columns\TextColumn::make('points')->label(__('sanabel.ambassador_points.points')),
                Tables\Columns\TextColumn::make('status')->label(__('sanabel.ambassador.status'))->badge()
                    ->formatStateUsing(fn (string $state) => __('sanabel.ambassador_points.'.$state)),
                Tables\Columns\TextColumn::make('reason')->label(__('sanabel.ambassador_ledger.reason'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.ambassador_ledger.reasons.'.$state)),
                Tables\Columns\TextColumn::make('settles_at')->label(__('sanabel.ambassador_ledger.settles_at'))->dateTime('Y-m-d'),
                Tables\Columns\TextColumn::make('created_at')->label(__('sanabel.ambassador_ledger.created_at'))->dateTime('Y-m-d H:i'),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('ambassador_id')->label(__('sanabel.ambassador.singular'))
                    ->options(fn () => Ambassador::query()->orderBy('code')->pluck('code', 'id')->all()),
                Tables\Filters\SelectFilter::make('status')->label(__('sanabel.ambassador.status'))
                    ->options(['pending' => __('sanabel.ambassador_points.pending'), 'approved' => __('sanabel.ambassador_points.approved')]),
                Tables\Filters\SelectFilter::make('source')->label(__('sanabel.ambassador_points.source'))
                    ->options(__('sanabel.ambassador_points.sources')),
                Tables\Filters\Filter::make('period')
                    ->form([TextInput::make('period')->label(__('sanabel.ambassador_ledger.period'))->placeholder('2026-12')])
                    ->query(fn (Builder $query, array $data) => $query->when(
                        filled($data['period'] ?? null),
                        fn (Builder $q) => $q->where('period', 'like', trim((string) $data['period']).'%'),
                    )),
            ])
            ->actions([])
            ->bulkActions([]);
    }

    public static function getPages(): array
    {
        return ['index' => Pages\ListAmbassadorPoints::route('/')];
    }
}
