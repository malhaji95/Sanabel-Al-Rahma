<?php

namespace App\Filament\Resources\AmbassadorPointResource\Pages;

use App\Filament\Resources\AmbassadorPointResource;
use App\Models\AmbassadorPoint;
use App\Services\AuditTrail;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListAmbassadorPoints extends ListRecords
{
    protected static string $resource = AmbassadorPointResource::class;

    public const COLUMNS = ['id', 'ambassador_code', 'donor_id', 'source', 'period', 'points', 'status', 'reason', 'settles_at', 'approved_at', 'created_at'];

    protected function getHeaderActions(): array
    {
        return [
            // «التصدير» — what the screen shows, filtered, with no name in it.
            Actions\Action::make('export')
                ->label(__('sanabel.ambassador_ledger.export'))
                ->icon('heroicon-o-arrow-down-tray')
                ->action(fn () => $this->export()),
        ];
    }

    public function export(): StreamedResponse
    {
        $query = $this->getFilteredTableQuery()->reorder()->with('ambassador');
        $headers = array_map(fn (string $c) => __('sanabel.ambassador_ledger.csv.'.$c), self::COLUMNS);

        $user = auth()->user();

        return response()->streamDownload(function () use ($query, $headers, $user) {
            $handle = fopen('php://output', 'w');
            fwrite($handle, "\xEF\xBB\xBF");
            fputcsv($handle, $headers, ',', '"', '');

            $count = 0;

            foreach ($query->lazyById(500) as $point) {
                $count++;
                /** @var AmbassadorPoint $point */
                fputcsv($handle, [
                    $point->id, $point->ambassador?->code, $point->donor_id, $point->source, $point->period,
                    $point->points, $point->status, $point->reason,
                    $point->settles_at?->format('Y-m-d H:i'), $point->approved_at?->format('Y-m-d H:i'),
                    $point->created_at?->format('Y-m-d H:i'),
                ], ',', '"', '');
            }

            fclose($handle);

            // An export is written down, as every export of this system is.
            AuditTrail::exported(AmbassadorPoint::class, $user, ['source' => 'ambassador_points', 'rows' => $count]);
        }, 'ambassador-points-'.now()->format('Ymd-His').'.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }
}
