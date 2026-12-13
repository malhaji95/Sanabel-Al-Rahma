<?php

namespace App\Filament\Resources\ComplaintResource\RelationManagers;

use App\Models\CorrectiveAction;
use App\Models\Region;
use App\Models\Scopes\RegionScope;
use App\Models\User;
use Filament\Forms;
use Filament\Forms\Form;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * T-427 — «إجراءات تصحيحية».
 *
 * What a complaint's decision leaves for somebody to do, by when, and whether
 * it was done. Read and written by whoever may act on the ticket and nobody
 * else: the same rule as the ticket itself (ComplaintPolicy::update), so the
 * person a ticket is about never sees it, and a confidential ticket's list
 * needs the confidential key. Nothing here deletes a row.
 */
class CorrectiveActionsRelationManager extends RelationManager
{
    protected static string $relationship = 'correctiveActions';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('sanabel.corrective_action.plural');
    }

    public static function canViewForRecord(Model $ownerRecord, string $pageClass): bool
    {
        return (bool) auth()->user()?->can('update', $ownerRecord);
    }

    protected function canCreate(): bool
    {
        return (bool) auth()->user()?->can('update', $this->getOwnerRecord());
    }

    protected function canEdit(Model $record): bool
    {
        return (bool) auth()->user()?->can('update', $this->getOwnerRecord());
    }

    protected function canDelete(Model $record): bool
    {
        return false;
    }

    protected function canDeleteAny(): bool
    {
        return false;
    }

    public function form(Form $form): Form
    {
        return $form->schema([
            Forms\Components\Textarea::make('description_ar')
                ->label(__('sanabel.corrective_action.description'))
                ->required()
                ->columnSpanFull(),

            // T-429 — staff only, looked up as typed: a donor or a family
            // owes the association no corrective action, and the whole user
            // table is not sent to the browser to pick one name from.
            Forms\Components\Select::make('owner_id')
                ->label(__('sanabel.corrective_action.owner'))
                ->searchable()
                ->getSearchResultsUsing(fn (string $search) => self::staff()
                    ->where('name', 'ilike', '%'.addcslashes($search, '\\%_').'%')
                    ->orderBy('name')
                    ->limit(50)
                    ->pluck('name', 'id')
                    ->all())
                ->getOptionLabelUsing(fn ($value) => User::whereKey($value)->value('name'))
                ->in(fn () => self::staff()->pluck('id')->all())
                ->required(),

            Forms\Components\DatePicker::make('due_on')
                ->label(__('sanabel.corrective_action.due_on'))
                ->required(),
        ]);
    }

    /*
     | T-429 — everybody who works here: any role but a donor's or a family's.
     | Second round: not a provider or a partner association either, who owe
     | the association no corrective action, nor a closed account, and a
     | reader held to a region picks from the people of that region only
     | (AppNotificationResource reads the same way).
     */
    private static function staff(): Builder
    {
        $query = User::query()
            ->where('is_active', true)
            ->whereHas('role', fn (Builder $q) => $q->whereNotIn('key', ['donor', 'beneficiary', 'service_provider', 'association']));

        $user = auth()->user();

        if (! RegionScope::limits($user)) {
            return $query;
        }

        if (! $user->region_id) {
            return $query->whereRaw('1 = 0');
        }

        return $query->whereIn('region_id', Region::descendantIds($user->region_id));
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel(__('sanabel.corrective_action.singular'))
            ->pluralModelLabel(__('sanabel.corrective_action.plural'))
            ->columns([
                Tables\Columns\TextColumn::make('description_ar')
                    ->label(__('sanabel.corrective_action.description'))
                    ->wrap(),
                Tables\Columns\TextColumn::make('owner.name')
                    ->label(__('sanabel.corrective_action.owner')),
                Tables\Columns\TextColumn::make('due_on')
                    ->label(__('sanabel.corrective_action.due_on'))
                    ->date(),
                Tables\Columns\TextColumn::make('done_at')
                    ->label(__('sanabel.corrective_action.done_at'))
                    ->dateTime(),
            ])
            ->headerActions([Tables\Actions\CreateAction::make()])
            ->actions([
                Tables\Actions\EditAction::make(),
                Tables\Actions\Action::make('mark_done')
                    ->label(__('sanabel.corrective_action.mark_done'))
                    ->icon('heroicon-o-check-circle')
                    ->requiresConfirmation()
                    ->visible(fn (CorrectiveAction $record) => $record->done_at === null && $this->canEdit($record))
                    ->action(fn (CorrectiveAction $record) => $record->forceFill(['done_at' => now()])->save()),
            ]);
    }
}
