<?php

namespace App\Filament\Pages;

use App\Models\Ambassador;
use App\Services\AmbassadorYear;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Pages\Page;

/**
 * T-488 — «التكريم السنوي» (V4.1 §12): the year's ranking, its awards and
 * who consented to being named, and «إقفال السنة» from 31 January. A closed
 * year is read from its stored rows and never changes.
 */
class AmbassadorRecognition extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-trophy';

    protected static ?string $slug = 'ambassadors-recognition';

    protected static string $view = 'filament.pages.ambassador-recognition';

    public int $year;

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.money');
    }

    public static function getNavigationLabel(): string
    {
        return __('sanabel.ambassador_year.title');
    }

    public function getTitle(): string
    {
        return __('sanabel.ambassador_year.title');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('viewAny', Ambassador::class);
    }

    public function mount(): void
    {
        // In January the year to look at is the one just ended.
        $this->year = now()->month === 1 ? now()->year - 1 : now()->year;
    }

    public function years(): array
    {
        return range(now()->year, 2026);
    }

    public function getRows()
    {
        $codes = Ambassador::withTrashed()->with('user:id,name')->get()->keyBy('id');

        return app(AmbassadorYear::class)->results($this->year)->map(fn (array $row) => $row + [
            'code' => $codes->get($row['ambassador_id'])?->code,
            // A name only where the ambassador consented to recognition.
            'name' => $row['consent'] ? $codes->get($row['ambassador_id'])?->user?->name : null,
        ]);
    }

    public function isClosed(): bool
    {
        return app(AmbassadorYear::class)->isClosed($this->year);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('close_year')
                ->label(__('sanabel.ambassador_year.close'))
                ->icon('heroicon-o-lock-closed')
                ->requiresConfirmation()
                ->modalDescription(fn () => __('sanabel.ambassador_year.close_help', ['year' => $this->year]))
                ->visible(fn () => ! $this->isClosed() && ! auth()->user()?->isReadOnly()
                    && auth()->user()?->can_('approve_ambassador_correction'))
                ->action(function () {
                    try {
                        $count = app(AmbassadorYear::class)->close($this->year, auth()->user());
                    } catch (\RuntimeException $e) {
                        Notification::make()->title($e->getMessage())->danger()->send();

                        return;
                    }

                    Notification::make()->title(__('sanabel.ambassador_year.closed', ['count' => $count]))->success()->send();
                }),
        ];
    }
}
