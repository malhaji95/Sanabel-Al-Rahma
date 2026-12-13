<?php

namespace App\Filament\Resources\AuditLogResource\Pages;

use App\Filament\Resources\AuditLogResource;
use App\Models\AuditLog;
use App\Services\AuditTrail;
use Filament\Actions;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Database\Eloquent\Builder;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ListAuditLogs extends ListRecords
{
    protected static string $resource = AuditLogResource::class;

    /** The extract's columns, in the table's own names. */
    private const COLUMNS = [
        'id', 'created_at', 'actor_id', 'actor_name', 'actor_role', 'action', 'entity_type', 'entity_id',
        'result', 'reason_ar', 'risk', 'ip', 'user_agent', 'request_id', 'before_json', 'after_json',
    ];

    /** T-429 — a question about a person brings back no complaint row (AuditLogResource). */
    public function filterTableQuery(Builder $query): Builder
    {
        $query = parent::filterTableQuery($query);

        if (filled($this->tableFilters['actor_id']['value'] ?? null) || filled($this->getTableSearch())) {
            AuditLogResource::withoutComplaintsForPersonQuery($query);
        }

        return $query;
    }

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
     | T-429 — the acceptance names ONE file or ONE operation, so an extract
     | is taken only with the file-number or the request-id filter set; the
     | whole log is not carried out in one click. The rows are streamed by id
     | rather than held in memory, and the one row this writes — the
     | extraction itself — is written after the last row was read, so it is
     | never inside its own extract and is not written for an extract that
     | was refused. Values are the raw ones the table holds, not their Arabic
     | labels, so the file matches the log exactly; a cell a spreadsheet would
     | run as a formula is neutralised.
     */
    private function export(): ?StreamedResponse
    {
        $fileNumber = trim((string) ($this->tableFilters['file']['file_number'] ?? ''));
        $requestId = trim((string) ($this->tableFilters['request_id']['request_id'] ?? ''));

        if ($fileNumber === '' && $requestId === '') {
            Notification::make()->title(__('sanabel.audit.export_needs_filter'))->warning()->send();

            return null;
        }

        $query = $this->getFilteredTableQuery()->reorder()->with('actor');
        $user = auth()->user();
        $headers = array_map(fn (string $column) => __('sanabel.audit.csv_columns.'.$column), self::COLUMNS);

        return response()->streamDownload(
            function () use ($query, $user, $headers, $fileNumber, $requestId) {
                $handle = fopen('php://output', 'w');

                // Excel reads a UTF-8 CSV as mojibake without the mark (ReferenceImporter).
                fwrite($handle, "\xEF\xBB\xBF");
                fputcsv($handle, $headers, ',', '"', '');

                $count = 0;

                foreach ($query->lazyById(500, 'audit_log.id', 'id') as $row) {
                    /** @var AuditLog $row */
                    // T-429 — the screen's masking, in the file too.
                    $before = AuditLogResource::shownPayload($row, $row->before_json);
                    $after = AuditLogResource::shownPayload($row, $row->after_json);
                    // The address and the browser a reporter wrote from name them too.
                    $hidden = AuditLogResource::hidesReporter($row);

                    fputcsv($handle, array_map(self::cell(...), [
                        $row->id,
                        $row->created_at?->format('Y-m-d H:i:s'),
                        $hidden ? null : $row->actor_id,
                        AuditLogResource::shownActor($row),
                        $row->actor_role,
                        $row->action,
                        $row->entity_type,
                        $row->entity_id,
                        $row->result,
                        $row->reason_ar,
                        $row->risk,
                        $hidden ? null : $row->ip,
                        $hidden ? null : $row->user_agent,
                        $row->request_id,
                        $before === null ? null : json_encode($before, JSON_UNESCAPED_UNICODE),
                        $after === null ? null : json_encode($after, JSON_UNESCAPED_UNICODE),
                    ]), ',', '"', '');

                    $count++;
                }

                fclose($handle);

                AuditTrail::exported(
                    ($fileNumber !== '' ? AuditLogResource::fileNumbered($fileNumber) : null) ?? AuditLog::class,
                    $user,
                    array_filter([
                        'source' => 'audit_log',
                        'rows' => $count,
                        'file_number' => $fileNumber,
                        'request_id' => $requestId,
                    ], fn ($v) => $v !== ''),
                );
            },
            'audit-log-'.now()->format('Ymd-His').'.csv',
            ['Content-Type' => 'text/csv; charset=UTF-8'],
        );
    }

    /** A text cell a spreadsheet would run as a formula is kept as text. */
    private static function cell(mixed $value): mixed
    {
        if (is_string($value) && $value !== '' && in_array($value[0], ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$value;
        }

        return $value;
    }
}
