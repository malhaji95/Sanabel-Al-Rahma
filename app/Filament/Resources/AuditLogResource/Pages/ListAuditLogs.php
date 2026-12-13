<?php

namespace App\Filament\Resources\AuditLogResource\Pages;

use App\Filament\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Services\AuditTrail;
use Filament\Actions;
use Filament\Resources\Pages\ListRecords;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListAuditLogs extends ListRecords
{
    protected static string $resource = AuditLogResource::class;

    /** The extract's columns, in the table's own names. */
    private const COLUMNS = [
        'id', 'created_at', 'actor_id', 'actor_name', 'actor_role', 'action', 'entity_type', 'entity_id',
        'result', 'reason_ar', 'risk', 'ip', 'user_agent', 'request_id', 'before_json', 'after_json',
    ];

    protected function getHeaderActions(): array
    {
        return [
            Actions\Action::make('export')
                ->label(__('sanabel.audit.export'))
                ->icon('heroicon-o-arrow-down-tray')
                ->color('gray')
                ->action(fn () => $this->export()),
        ];
    }

    /*
     | T-426 — «يمكن استخراج تسلسل كامل لملف أو عملية دون تغيير السجل».
     |
     | What the screen shows, filtered as it is filtered, in the order it was
     | written. It starts from the resource's own query, so a confidential
     | complaint kept off the screen (T-422) is kept out of the file too.
     |
     | Nothing here writes but one row: the extraction itself, written after
     | the rows were read so it is not inside its own extract. Values are the
     | raw ones the table holds, not their Arabic labels, so the file matches
     | the log exactly.
     */
    private function export(): StreamedResponse
    {
        $rows = $this->getFilteredTableQuery()->reorder()->orderBy('id')->with('actor')->get();

        $fileNumber = trim((string) ($this->tableFilters['file']['file_number'] ?? ''));
        $requestId = trim((string) ($this->tableFilters['request_id']['request_id'] ?? ''));

        AuditTrail::exported(
            ($fileNumber !== '' ? AuditLogResource::fileNumbered($fileNumber) : null) ?? AuditLog::class,
            auth()->user(),
            array_filter([
                'source' => 'audit_log',
                'rows' => $rows->count(),
                'file_number' => $fileNumber,
                'request_id' => $requestId,
            ], fn ($v) => $v !== ''),
        );

        $handle = fopen('php://temp', 'r+');

        // Excel reads a UTF-8 CSV as mojibake without the mark (ReferenceImporter).
        fwrite($handle, "\xEF\xBB\xBF");
        fputcsv($handle, self::COLUMNS, ',', '"', '');

        foreach ($rows as $row) {
            /** @var AuditLog $row */
            fputcsv($handle, [
                $row->id,
                $row->created_at?->format('Y-m-d H:i:s'),
                $row->actor_id,
                $row->actor?->name,
                $row->actor_role,
                $row->action,
                $row->entity_type,
                $row->entity_id,
                $row->result,
                $row->reason_ar,
                $row->risk,
                $row->ip,
                $row->user_agent,
                $row->request_id,
                $row->before_json === null ? null : json_encode($row->before_json, JSON_UNESCAPED_UNICODE),
                $row->after_json === null ? null : json_encode($row->after_json, JSON_UNESCAPED_UNICODE),
            ], ',', '"', '');
        }

        rewind($handle);
        $csv = stream_get_contents($handle);
        fclose($handle);

        return response()->streamDownload(
            fn () => print ($csv),
            'audit-log-'.now()->format('Ymd-His').'.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }
}
