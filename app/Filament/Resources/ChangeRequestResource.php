<?php

namespace App\Filament\Resources;

use App\Filament\Resources\ChangeRequestResource\Pages;
use App\Models\ChangeRequest;
use App\Models\Scopes\RegionScope;
use App\Services\CaseService;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/** T-13 — post-approval edits go through review. A material field forces a recompute. */
class ChangeRequestResource extends Resource
{
    protected static ?string $model = ChangeRequest::class;

    protected static ?string $navigationIcon = 'heroicon-o-pencil-square';

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.assessment');
    }

    public static function getModelLabel(): string
    {
        return __('sanabel.change_request.singular');
    }

    public static function getPluralModelLabel(): string
    {
        return __('sanabel.change_request.plural');
    }

    public static function getNavigationBadge(): ?string
    {
        $pending = static::getModel()::where('status', 'pending')->count();

        return $pending > 0 ? (string) $pending : null;
    }

    public static function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\TextInput::make('entity_type')->label(__('sanabel.change_request.entity'))->disabled(),
            Forms\Components\TextInput::make('entity_id')->label(__('sanabel.change_request.entity_id'))->disabled(),
            Forms\Components\KeyValue::make('old_json')->label(__('sanabel.change_request.before'))->disabled()->columnSpanFull(),
            Forms\Components\KeyValue::make('payload_json')->label(__('sanabel.change_request.after'))->disabled()->columnSpanFull(),
            Forms\Components\Textarea::make('reason_ar')->label(__('sanabel.actions.reason'))->disabled()->columnSpanFull(),
        ])->columns(2);
    }

    /**
     * T-209 — only requests about files this account may open.
     *
     * «المندوب يبحث فقط ضمن الملفات المسموح له بالاطلاع عليها في منطقته …
     * والبحث لازم يطبق الصلاحيات على مستوى البيانات نفسها, وليس فقط إخفاء
     * النتائج من الشاشة», 1 November.
     *
     * So it is the query and not the column: a delegate who types a file
     * number from another area gets no row to read, rather than a row with
     * its file number hidden.
     *
     * Asked through the household rather than by joining the region table,
     * because the household already carries the rule — one definition of
     * «my region», which cannot drift from the one on the file itself.
     *
     * And asked only of the accounts that rule binds. For everybody else
     * the query is returned untouched, so a request about a file that has
     * since been closed and soft-deleted is still there for the people
     * whose job is to read it (rule 3).
     */
    public static function getEloquentQuery(): Builder
    {
        $user = auth()->user();

        // T-414 — a limited account with no region is still limited: it
        // reaches its files through the family's region, and has none.
        if (! RegionScope::limits($user)) {
            return parent::getEloquentQuery();
        }

        return parent::getEloquentQuery()->whereHas('beneficiary');
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                Tables\Columns\TextColumn::make('entity_type')
                    ->label(__('sanabel.change_request.entity'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.change_request_entity.'.class_basename($state))),
                Tables\Columns\TextColumn::make('beneficiary.file_number')
                    ->label(__('sanabel.beneficiary.file_number'))
                    ->searchable(),
                Tables\Columns\TextColumn::make('entity_id')->label(__('sanabel.change_request.entity_id')),
                Tables\Columns\IconColumn::make('is_material')->label(__('sanabel.change_request.is_material'))->boolean(),
                Tables\Columns\TextColumn::make('requester.name')->label(__('sanabel.change_request.requested_by')),
                Tables\Columns\TextColumn::make('status')
                    ->label(__('sanabel.beneficiary.status'))
                    ->formatStateUsing(fn (string $state) => __('sanabel.change_request_status.'.$state))
                    ->badge(),
                Tables\Columns\TextColumn::make('created_at')->label(__('sanabel.change_request.requested_at'))->dateTime(),
            ])
            ->filters([
                Tables\Filters\SelectFilter::make('status')
                    ->label(__('sanabel.beneficiary.status'))
                    ->options(__('sanabel.change_request_status'))
                    ->default('pending'),
            ])
            ->actions([
                Tables\Actions\Action::make('approve')
                    ->label(__('sanabel.actions.approve'))
                    ->icon('heroicon-o-check-circle')->color('success')
                    ->visible(fn (ChangeRequest $record) => $record->status === 'pending'
                        && auth()->user()->can_('approve_change'))
                    ->requiresConfirmation()
                    ->action(function (ChangeRequest $record) {
                        // T-482 — a refusal is a sentence to read, not a crash.
                        try {
                            app(CaseService::class)->approveChange($record, auth()->user());
                        } catch (\RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('sanabel.actions.approved'))->success()->send();
                    }),

                Tables\Actions\Action::make('reject')
                    ->label(__('sanabel.actions.reject'))
                    ->icon('heroicon-o-x-circle')->color('danger')
                    ->visible(fn (ChangeRequest $record) => $record->status === 'pending'
                        && auth()->user()->can_('approve_change'))
                    ->form([Forms\Components\Textarea::make('note_ar')->label(__('sanabel.actions.reason'))->required()])
                    ->action(function (ChangeRequest $record, array $data) {
                        app(CaseService::class)->rejectChange($record, auth()->user(), $data['note_ar']);

                        Notification::make()->title(__('sanabel.actions.rejected'))->danger()->send();
                    }),

                Tables\Actions\ViewAction::make(),
            ])
            ->defaultSort('id', 'desc');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListChangeRequests::route('/'),
            'view' => Pages\ViewChangeRequest::route('/{record}'),
        ];
    }
}
