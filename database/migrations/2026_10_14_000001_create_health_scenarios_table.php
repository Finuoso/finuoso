<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What-if events on a health comparison: "a broken arm", "having a baby" —
 * care that may or may not happen, built by the user out of services, counts
 * and billed prices. The items are JSON rather than a child table because they
 * point at no ids (the benefits precedent); the person is a column because the
 * copy and the export must remap it. See the what-if rule in
 * docs/health-insurance-rules.md.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('health_scenarios', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('comparison_id')->constrained('health_comparisons')->cascadeOnDelete();
            $table->foreignId('member_id')->constrained('health_members')->cascadeOnDelete();
            $table->string('name', 60);
            $table->json('items');
            $table->decimal('chance_pct', 5, 2)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->text('note')->nullable();
            $table->timestamps();

            $table->unique(['comparison_id', 'name']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('health_scenarios');
    }
};
