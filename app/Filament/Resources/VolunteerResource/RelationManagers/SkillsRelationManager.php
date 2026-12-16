<?php

namespace App\Filament\Resources\VolunteerResource\RelationManagers;

use App\Models\VolunteerSkill;
use App\Services\VolunteerRegistration;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Model;
use RuntimeException;

/**
 * T-487 — ت17: a volunteer's skills, and «مسؤول البيانات» checking each. A
 * sensitive skill is checked with the day its evidence stops being good.
 */
class SkillsRelationManager extends RelationManager
{
    protected static string $relationship = 'skills';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('sanabel.volunteer.skills');
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('skill')
            ->columns([
                Tables\Columns\TextColumn::make('skill')->label(__('sanabel.volunteer.skill')),
                Tables\Columns\TextColumn::make('sensitive')
                    ->label(__('sanabel.volunteer.sensitive'))
                    ->state(fn (VolunteerSkill $s) => in_array($s->skill, VolunteerRegistration::sensitiveSkills(), true) ? __('sanabel.volunteer.sensitive') : null)
                    ->badge()->color('warning')->placeholder('—'),
                Tables\Columns\TextColumn::make('verified_at')->label(__('sanabel.volunteer.verified_at'))->dateTime('Y-m-d H:i')->placeholder('—'),
                Tables\Columns\TextColumn::make('valid_until')->label(__('sanabel.volunteer.valid_until'))->date('Y-m-d')->placeholder('—'),
                Tables\Columns\TextColumn::make('verifiedBy.name')->label(__('sanabel.volunteer.decided_by'))->placeholder('—'),
                Tables\Columns\TextColumn::make('verify_note_ar')->label(__('sanabel.volunteer.verify_note'))->placeholder('—')->wrap(),
            ])
            ->actions([
                Tables\Actions\Action::make('verify')
                    ->label(__('sanabel.volunteer.verify_skill'))
                    ->icon('heroicon-o-check-badge')
                    ->visible(fn (VolunteerSkill $s) => auth()->user()->can('review', $this->getOwnerRecord()))
                    ->form([
                        Forms\Components\DatePicker::make('valid_until')
                            ->label(__('sanabel.volunteer.valid_until'))
                            ->helperText(__('sanabel.volunteer.valid_until_help'))
                            ->minDate(now()->startOfDay()),
                        // T-493 — «التحقق من المؤهلات»: required for a sensitive skill.
                        Forms\Components\Textarea::make('note')
                            ->label(__('sanabel.volunteer.verify_note'))
                            ->helperText(__('sanabel.volunteer.verify_note_help'))
                            ->required(fn ($record) => $record instanceof VolunteerSkill && in_array($record->skill, VolunteerRegistration::sensitiveSkills(), true))
                            ->rows(2),
                    ])
                    ->action(function (VolunteerSkill $s, array $data) {
                        try {
                            app(VolunteerRegistration::class)->verifySkill($s, auth()->user(), $data['valid_until'] ?? null, $data['note'] ?? null);
                        } catch (RuntimeException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();

                            return;
                        }

                        Notification::make()->title(__('sanabel.volunteer.skill_marked'))->success()->send();
                    }),
            ])
            ->paginated([25, 50, 100]);
    }
}
