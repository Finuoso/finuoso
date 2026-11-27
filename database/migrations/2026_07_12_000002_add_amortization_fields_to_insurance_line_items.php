<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('insurance_line_items', function (Blueprint $table) {
            // Standalone "liability" items amortize base_amount (the balance
            // today) with these terms; both stay NULL for every other kind
            // and for linked liabilities, whose schedule comes from the link.
            $table->decimal('apr_pct', 5)->nullable()->after('growth_pct');
            $table->decimal('monthly_payment', 12)->nullable()->after('apr_pct');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_line_items', function (Blueprint $table) {
            $table->dropColumn(['apr_pct', 'monthly_payment']);
        });
    }
};
