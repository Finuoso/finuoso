<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One remembered "this file's columns mean these fields" decision for the
 * ledger CSV importer, so a bank export imported monthly is mapped once rather
 * than every month. The name→category half of import memory already lives in
 * category_aliases and category_rules; this is the shape half, which nothing
 * remembered before. See the remembered-layout rule in docs/csv-import-rules.md.
 *
 * Keyed on (account_id, signature) rather than on either alone, and both halves
 * earn their place. The **signature** — a hash of the normalized header row —
 * is what makes a bank's added column a *miss* rather than a stale hit: the
 * mapping stores column indices, so a shifted column would otherwise import as
 * a column of nulls with nothing on screen to say so. The **account** is there
 * because "Date,Description,Amount" is a generic header row that two
 * institutions can emit identically with opposite sign conventions, and the
 * account is the only thing that tells those two files apart.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_layouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('account_id')->constrained()->cascadeOnDelete();
            // App\Support\ImportLayoutSignature::of() — sha256 hex.
            $table->char('signature', 64);
            // The raw header cells as read, so the settings page can render
            // "Date ← Posting Date" without re-reading a file that is long gone.
            $table->json('headers');
            // The CsvImportService mapping array: field => column index, plus
            // the flip bool. Stored as indices rather than names because under
            // an exact signature match the two are equivalent, and indices are
            // the shape every reader already takes.
            $table->json('mapping');
            $table->timestamps();

            $table->unique(['account_id', 'signature']);
            // Backs the cross-account lookup: this file's layout as used on
            // another of the user's accounts, offered as a guess.
            $table->index(['user_id', 'signature']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_layouts');
    }
};
