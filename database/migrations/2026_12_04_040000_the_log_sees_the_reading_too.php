<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-360 — «سجل التدقيق يشمل القراءة».
 |
 | Rule 4 says every write to a family or to money is logged, and that reads
 | are not logged in phase one. The association's scope review asks for the
 | other half: «سجل ... يشمل القراءة، صلاحيات عالية الخطورة، Break Glass،
 | استثناءات مؤقتة، ضوابط تصدير وطباعة وبحث حساس».
 |
 | Three of those exist already — break glass and its temporary exception are
 | T-356, and a restricted governance document has recorded every ask since
 | T-291. What is missing is a read of a family's own file, a search by
 | national number, and a table carried out of the system; and, under all
 | three, the columns that make a record of a read worth keeping.
 |
 | A read logged as «somebody looked» answers nothing. The questions an
 | auditor actually asks are «who, from where, how many in how long, and were
 | they refused» — so the row carries the address it came from, the client
 | that made it, the request it belonged to, and whether the answer was yes.
 |
 | Rule 10 is not relaxed by any of it: a row says that a number was searched
 | for and never which number.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_log', function (Blueprint $table) {
            // Where from and with what. A single read tells you nothing; two
            // hundred from one address in an hour is the whole signal.
            $table->string('ip', 45)->nullable();
            $table->string('user_agent', 255)->nullable();

            // One act can write several rows. This is what joins them.
            $table->string('request_id', 36)->nullable();

            /*
             | Whether it was allowed. T-291 learnt this on the governance
             | documents: «a read by the right person tells you nothing later,
             | and a refused one tells you something».
             */
            $table->string('result')->default('allowed');

            // Why, in the words somebody typed: the reason on a break-glass
            // grant, the reason on a legal hold, the reason a read was refused.
            $table->text('reason_ar')->nullable();

            /*
             | Whether this is one of the lines an auditor is looking for.
             | Not a new taxonomy: it is set by the acts that are already
             | exceptional in this system — break glass, a legal hold, an
             | erasure, a search by national number, a table taken out.
             */
            $table->string('risk')->default('normal');

            // The two questions a report asks of this table.
            $table->index(['action', 'created_at']);
            $table->index(['risk', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('audit_log', function (Blueprint $table) {
            $table->dropIndex(['action', 'created_at']);
            $table->dropIndex(['risk', 'created_at']);
            $table->dropColumn(['ip', 'user_agent', 'request_id', 'result', 'reason_ar', 'risk']);
        });
    }
};
