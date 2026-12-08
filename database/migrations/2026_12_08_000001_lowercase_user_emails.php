<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Lowercase every stored account address, so the rows already written agree
 * with User's email mutator.
 *
 * /setup used to store the administrator's address as typed. Fortify
 * lowercases what is typed at /login and on Forgot password, and SQLite
 * compares case-sensitively, so an owner who typed Me@Example.com could
 * neither sign in with a password nor be sent a reset link. Invitations
 * always lowercased, so /setup's row is the one this is likely to find.
 *
 * Compared in PHP rather than with SQL's `!=`: MySQL's collation is
 * case-insensitive, so there the comparison would find nothing to change.
 * A row whose lowercase form another row already holds is left as it is and
 * logged by id. Only SQLite could hold such a pair, and choosing which of two
 * people keeps an address is not a migration's call.
 *
 * Reset links under an old spelling are deleted: the link carries that
 * spelling, and the broker would no longer find a row for it.
 *
 * Irreversible, and harmless to the code before it: every reader already
 * lowercased its input or compared case-insensitively.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (DB::table('users')->select(['id', 'email'])->lazyById() as $row) {
            $lower = Str::lower(trim($row->email));

            if ($lower === $row->email) {
                continue;
            }

            $other = DB::table('users')
                ->where('id', '!=', $row->id)
                ->where('email', $lower)
                ->value('id');

            if ($other !== null) {
                Log::warning('Account address left as typed: another account holds it in lowercase', [
                    'user_id' => $row->id,
                    'other_user_id' => $other,
                ]);

                continue;
            }

            DB::table('users')->where('id', $row->id)->update(['email' => $lower]);
            DB::table('password_reset_tokens')->where('email', $row->email)->delete();
        }
    }

    public function down(): void
    {
        // The address as typed is not kept anywhere, and nothing needs it back.
    }
};
