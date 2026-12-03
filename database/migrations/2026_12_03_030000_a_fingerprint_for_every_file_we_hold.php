<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-344 — the fingerprint of every file, promised to the association and
 | never built.
 |
 | A file is evidence here: a transfer slip, a delivery proof, a medical
 | report, the document a case was approved on. The row has recorded its name,
 | its type, its size and who uploaded it; it has never recorded what it
 | actually contained. So nothing in the system could answer the one question
 | evidence has to answer — is this the same file the approver looked at.
 |
 | SHA-256 of the bytes, written when the file is stored. It settles two
 | things: a document swapped on the disk no longer matches its row, and the
 | same slip uploaded twice is visible as the same slip rather than as two.
 |
 | Nullable, because the rows already here predate it. `sanabel:hash-media`
 | fills those in; it is a command and not part of this migration on purpose,
 | since reading every file on a live disk is not something a deploy should
 | stop and do.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('media', function (Blueprint $table) {
            // 64 hexadecimal characters, fixed. Not indexed as unique: the
            // same document legitimately belongs to two families — a landlord's
            // identity page, a clinic's price list — and the duplicate is
            // something to notice, never something to refuse.
            $table->string('content_hash', 64)->nullable()->after('size_bytes');
            $table->index('content_hash');
        });
    }

    public function down(): void
    {
        Schema::table('media', function (Blueprint $table) {
            $table->dropIndex(['content_hash']);
            $table->dropColumn('content_hash');
        });
    }
};
