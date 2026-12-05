<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-373 — «المكتبة الاعلامية»: the shelf an ambassador shares from.
 |
 | The last item of the ambassador's first stage, the one our reading marked
 | «ولا تنتظر شيئا». The other seven are built: the account and its states,
 | the charter and the privacy acceptance, the permanent link and its square,
 | the opportunity's status and its closing, the attribution tag on a
 | donation, the isolation and the audit, and a register that counts rather
 | than scores.
 |
 | What it is, plainly: the association writes the post once — a picture, a
 | sentence to copy, and where it points — and every ambassador shares the
 | same words. Without it each of them writes their own, and the association
 | finds out what was said about a family after it was said.
 |
 | Nothing here is a household's. These are the association's own published
 | words and artwork, which is why the picture sits on the public disk beside
 | a campaign's rather than behind a signed URL.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('media_kit_items', function (Blueprint $table) {
            $table->id();

            $table->string('title_ar');

            // The words an ambassador copies. Kept as the association typed
            // them, line breaks and all.
            $table->text('body_ar')->nullable();

            // Public disk, exactly as a campaign's artwork: an ambassador has
            // to be able to save the picture and send it on.
            $table->string('image')->nullable();

            // Where the post points. A campaign, a file, the site, or their
            // own link, which the page tells them to paste.
            $table->string('link')->nullable();

            $table->boolean('is_published')->default(false);

            // The association's own order, because the newest is not always
            // the one they want shared first.
            $table->integer('sort_order')->default(0);

            $table->foreignId('created_by')->nullable()->constrained('users');

            $table->timestamps();
            $table->softDeletes();

            $table->index(['is_published', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('media_kit_items');
    }
};
