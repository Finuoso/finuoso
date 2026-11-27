<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->decimal('promo_apr_pct', 5)->nullable()->after('apr_pct');
            $table->date('promo_ends_on')->nullable()->after('promo_apr_pct');
            $table->decimal('balance_target', 12)->nullable()->after('minimum_payment');
            $table->date('pay_by_date')->nullable()->after('balance_target');
        });
    }

    public function down(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->dropColumn(['promo_apr_pct', 'promo_ends_on', 'balance_target', 'pay_by_date']);
        });
    }
};
