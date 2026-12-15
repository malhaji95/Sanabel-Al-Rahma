<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 | T-470 — «ونحتاج معرفة مدة بقاء الملفات في كل حالة وإظهار الملفات
 | المتأخرة», 15 December.
 |
 | When a file entered the status it is in. The model writes it on every
 | change from now on (Beneficiary::setStatusAttribute); this fills it once
 | for the files that already exist.
 |
 | The audit log holds every status change the application made (rule 4): an
 | «updated» row carries `status` only when it changed, and a «created» row
 | carries the status the file was opened in. So the latest such row of a file
 | is the moment it entered its status — provided it names the status the file
 | is in now. A file with no such row, or whose latest logged status is not its
 | present one, is dated from its opening.
 |
 | Plain queries and a JSON path the query builder writes for each database:
 | no raw SQL, so it runs alike on PostgreSQL and MariaDB.
 */
return new class extends Migration
{
    private const ENTITY = 'App\\Models\\Beneficiary';

    public function up(): void
    {
        if (! Schema::hasColumn('beneficiaries', 'status_changed_at')) {
            Schema::table('beneficiaries', function (Blueprint $table) {
                $table->timestamp('status_changed_at')->nullable();
            });
        }

        $latest = DB::table('audit_log')
            ->where('entity_type', self::ENTITY)
            ->whereIn('action', ['created', 'updated'])
            ->whereNotNull('after_json->status')
            ->groupBy('entity_id')
            ->select('entity_id', DB::raw('MAX(id) AS id'));

        DB::table('audit_log')
            ->joinSub($latest, 'latest', 'latest.id', '=', 'audit_log.id')
            ->join('beneficiaries', 'beneficiaries.id', '=', 'audit_log.entity_id')
            ->whereNull('beneficiaries.status_changed_at')
            ->select('audit_log.id', 'audit_log.entity_id', 'audit_log.created_at', 'audit_log.after_json', 'beneficiaries.status')
            // By key, not by page: a row written here leaves the whereNull
            // above, and an offset would step over the rows behind it.
            ->chunkById(500, function ($rows) {
                foreach ($rows as $row) {
                    $after = json_decode((string) $row->after_json, true);

                    if (($after['status'] ?? null) !== $row->status) {
                        continue;
                    }

                    DB::table('beneficiaries')
                        ->where('id', $row->entity_id)
                        ->update(['status_changed_at' => $row->created_at]);
                }
            }, 'audit_log.id', 'id');

        DB::table('beneficiaries')
            ->whereNull('status_changed_at')
            ->update(['status_changed_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        Schema::table('beneficiaries', function (Blueprint $table) {
            $table->dropColumn('status_changed_at');
        });
    }
};
