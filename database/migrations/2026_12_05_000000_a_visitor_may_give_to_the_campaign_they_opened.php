<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-367 — «تم تسديد دعم للفزعة وتم تأكيدها بس العداد ما تحرك», 5 December.
 |
 | It had not moved because the money never reached the campaign. A signed-in
 | donor pledges through the basket and their money is allocated on
 | verification — sixteen tests hold that path and all of them pass. A visitor
 | who is not signed in was shown a different button: «تبرع الآن», pointing at
 | the general donation page. There the money arrives as general money, tied
 | to nothing, and a campaign totals what was allocated to it. So the
 | association received the transfer, confirmed it, and the bar stayed at
 | zero — correctly, and uselessly.
 |
 | The money was never lost: it is in the general fund, where the association
 | can place it on the campaign by hand. What was lost is the promise the
 | button made.
 |
 | One nullable column. A donation may say which campaign it was given to,
 | and `allocate()` reads it on verification exactly as it already reads a
 | gift's campaign — the same machinery, not a second one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->foreignId('campaign_id')->nullable()->constrained();
        });
    }

    public function down(): void
    {
        Schema::table('donations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('campaign_id');
        });
    }
};
