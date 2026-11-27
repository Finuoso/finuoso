<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Two additions to a needs line item.
     *
     * withdrawal_pct backs the retirement_income link — the share of the
     * projected retirement balance drawn each year once the user retires.
     * decimal(7,4) is the app-wide rate precision set by the widening
     * migration; nullable so a blank box means "the 4% default" rather than a
     * stored zero, which would silently model no income at all.
     *
     * start_year/end_year confine a row to a range of years, which is what lets
     * a cost that begins or ends partway through the horizon be modeled at
     * all — tuition for four years, childcare until a child turns 18, a
     * survivor benefit that starts at 67. Both nullable: no window is the
     * common case and means "every year".
     */
    public function up(): void
    {
        Schema::table('insurance_line_items', function (Blueprint $table) {
            $table->decimal('withdrawal_pct', 7, 4)->nullable()->after('monthly_payment');
            $table->unsignedSmallInteger('start_year')->nullable()->after('withdrawal_pct');
            $table->unsignedSmallInteger('end_year')->nullable()->after('start_year');
        });
    }

    public function down(): void
    {
        Schema::table('insurance_line_items', function (Blueprint $table) {
            $table->dropColumn(['withdrawal_pct', 'start_year', 'end_year']);
        });
    }
};
