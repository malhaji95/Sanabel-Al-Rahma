<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 | T-345 — a donation says who brought it, and the money is still counted once.
 |
 | Both new paths asked for the same missing thing. The ambassador document's
 | clause 08 wants a donation to carry a mark naming who brought it; the
 | Baraem document's clause 05 wants a donation to carry the child's file. One
 | feature, built once, serving two paths — which is what the association asked
 | for on 3 December: «نؤكد ضرورة بناء المكونات المشتركة مرة واحدة وإعادة
 | استخدامها … مع دعم تعدد أنواع الإسناد دون ازدواج المعالجة المالية».
 |
 | And the rule they fixed the same day: «التبرع ممكن يحمل اكتر من وسم، بس
 | المبلغ بينحسب مرة وحدة بس، وكل وسم باخد اثرو غير المالي لحالو».
 |
 | So this table has no amount column, and that is the whole guarantee. Money
 | cannot be counted twice through a structure that cannot hold a figure. The
 | split of a donation across families already exists and already carries the
 | money: `donation_allocations`. This is a label beside it and nothing more —
 | points for an ambassador, a sunbula for a child, each worked out from the
 | donation's own amount, which is recorded exactly once.
 |
 | `kind` is a string rather than four nullable foreign keys, so a third kind
 | of assignment is a row somebody writes and not a column somebody migrates.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('donation_assignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('donation_id')->constrained()->restrictOnDelete();

            // ambassador | child — and whatever the association names next.
            $table->string('kind', 32);

            /*
             | Who or what the donation is assigned to. Polymorphic because the
             | ambassador is an account that exists today and the child's file
             | is a table that does not yet; a path arriving later needs no
             | change here.
             */
            $table->nullableMorphs('subject');

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            // One subject per kind: a donation has one ambassador and names one
            // child. Two of the same kind would be the first step towards
            // counting the same money twice.
            $table->unique(['donation_id', 'kind']);
            $table->index(['kind', 'subject_type', 'subject_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('donation_assignments');
    }
};
