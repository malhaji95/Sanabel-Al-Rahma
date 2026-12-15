<?php

namespace App\Filament\Pages;

use App\Models\Ambassador;
use App\Services\AmbassadorKpis;
use Filament\Forms;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Pages\Page;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Lang;

/**
 * T-488 — «لوحة السفراء», interface ج of V4.1. Every card carries its
 * period, its definition and the hour it was read; no card names a donor.
 * Read by whoever opens the register of ambassadors, the overseers among
 * them; nothing on it writes.
 */
class AmbassadorDashboard extends Page implements HasForms
{
    use InteractsWithForms;

    protected static ?string $navigationIcon = 'heroicon-o-chart-bar';

    protected static ?string $slug = 'ambassadors-dashboard';

    protected static string $view = 'filament.pages.ambassador-dashboard';

    public ?array $filters = [];

    public static function getNavigationGroup(): ?string
    {
        return __('sanabel.nav.money');
    }

    public static function getNavigationLabel(): string
    {
        return __('sanabel.ambassador_kpis.title');
    }

    public function getTitle(): string
    {
        return __('sanabel.ambassador_kpis.title');
    }

    public static function canAccess(): bool
    {
        return (bool) auth()->user()?->can('viewAny', Ambassador::class);
    }

    public function mount(): void
    {
        $this->form->fill([
            'from' => now()->startOfYear()->toDateString(),
            'to' => now()->toDateString(),
        ]);
    }

    public function form(Forms\Form $form): Forms\Form
    {
        return $form->statePath('filters')->columns(2)->schema([
            Forms\Components\DatePicker::make('from')->label(__('sanabel.ambassador_kpis.from'))->required()->live(),
            Forms\Components\DatePicker::make('to')->label(__('sanabel.ambassador_kpis.to'))->required()->afterOrEqual('from')->live(),
        ]);
    }

    /** A value's Arabic name; a currency code stays as it is written. */
    public function label(string $key): string
    {
        return Lang::has('sanabel.ambassador_kpis.values.'.$key) ? __('sanabel.ambassador_kpis.values.'.$key) : $key;
    }

    public function getCards(): array
    {
        $from = Carbon::parse($this->filters['from'] ?? now()->startOfYear())->startOfDay();
        $to = Carbon::parse($this->filters['to'] ?? now())->endOfDay();

        if ($to->lessThan($from)) {
            $to = $from->copy()->endOfDay();
        }

        return app(AmbassadorKpis::class)->cards($from, $to);
    }
}
