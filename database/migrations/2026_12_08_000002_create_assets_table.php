<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a household owns that is not an account: a home, a vehicle. It counts
 * toward net worth and toward nothing else — see the asset rule in
 * docs/asset-rules.md.
 *
 * Its own table rather than columns on `debt_accounts`, because a debt is
 * closed out the day it is paid off and `open()` then takes it out of every
 * reader. A home's value stored on its mortgage would leave net worth on the
 * day the house became fully yours.
 *
 * So the link runs from the debt to the asset: `debt_accounts.asset_id`,
 * nullable and **not unique** (a mortgage and a home-equity line can share one
 * house), `nullOnDelete` so removing the asset leaves the loan standing.
 * Deleting or closing the debt touches the asset not at all.
 *
 * `valued_on` is when somebody last vouched for `value`, written by the server
 * when the figure moves or is confirmed, never typed. `updated_at` would not
 * do: renaming the car would make a three-year-old value look fresh.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('kind', 16);
            $table->decimal('value', 12, 2);
            $table->date('valued_on');
            $table->timestamps();

            $table->unique(['user_id', 'name']);
        });

        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->foreignId('asset_id')->nullable()->after('account_id')
                ->constrained('assets')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('debt_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('asset_id');
        });

        Schema::dropIfExists('assets');
    }
};
