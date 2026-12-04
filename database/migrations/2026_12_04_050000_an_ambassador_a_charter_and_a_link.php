<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-363 — سفير سنابل الوفاء: الحساب, والميثاق, والرابط.
 |
 | Our technical reading of the association's V4.1 document, sent on 28
 | November, proposed two stages and said of the first: «ولا تنتظر شيئا». The
 | association approved it. This is that first stage's own table.
 |
 | What is here is the ambassador as a relationship, not as a score. The
 | points, the sunbula and the levels are the second stage and wait on two
 | things the association still owes — the agreed values, and the answer to
 | the one worked example of eight that did not reconcile («متبرع جديد بالف
 | في شهرين»). None of that is needed to know who somebody is, that they
 | signed the charter, and which link is theirs.
 |
 | Three columns carry the whole of the first stage's rules:
 |
 |   · `code` is permanent. «الرابط الشخصي الثابت» — a link printed on a card
 |     and sent to fifty people does not get to change, so the column is
 |     written once and guarded afterwards.
 |   · `charter_accepted_at` and `privacy_accepted_at` are what an account
 |     cannot be active without. An ambassador speaks for the association to
 |     people who have never met it, and a charter nobody accepted is a
 |     charter nobody is held to.
 |   · `status` is a string, not a state machine package (CLAUDE.md §3).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ambassadors', function (Blueprint $table) {
            $table->id();

            /*
             | An account, not a donor row: an ambassador brings donors and
             | need never have given anything themselves. One ambassadorship
             | to an account, said by the database.
             */
            $table->foreignId('user_id')->unique()->constrained()->cascadeOnDelete();

            // pending — asked, not yet active
            // active  — may be given to through their own link
            // suspended — stopped, with a reason, and reversible
            // closed  — ended. The link answers, and says so.
            $table->string('status')->default('pending');

            /*
             | The link. Unique at the database, because two ambassadors
             | sharing a code is two people being credited for one donation —
             | and the whole point of the tag is that exactly one is.
             */
            $table->string('code', 16)->unique();

            // What they accepted and which text they accepted: a charter that
            // is rewritten later must not read as though they signed this one.
            $table->string('charter_version')->nullable();
            $table->timestamp('charter_accepted_at')->nullable();
            $table->timestamp('privacy_accepted_at')->nullable();

            $table->timestamp('activated_at')->nullable();
            $table->foreignId('activated_by')->nullable()->constrained('users');

            $table->timestamp('suspended_at')->nullable();
            $table->foreignId('suspended_by')->nullable()->constrained('users');
            $table->text('suspend_reason_ar')->nullable();

            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users');

            // Who registered them. The trait every other register uses.
            $table->foreignId('created_by')->nullable()->constrained('users');

            $table->timestamps();
            $table->softDeletes();

            // The question a public link asks on every visit.
            $table->index(['status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ambassadors');
    }
};
