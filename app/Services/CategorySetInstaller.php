<?php

namespace App\Services;

use App\Enums\CashFlow;
use App\Enums\SpendingStyle;
use App\Models\Category;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Creates a whole category set from a config list (config/finuoso.php →
 * 'sample_categories'), on request from the "Set up categories" modal. Nothing
 * calls this at sign-up: a new account starts with no categories on purpose.
 *
 * The list is curated — "Rent/Mortgage" belongs above "Utilities" — so this
 * numbers sort_order per (cash flow, group) as it walks, which is what makes
 * the authored order survive. Without it every row falls back to the column
 * default of 0 and Category::scopeOrdered sorts the group alphabetically.
 *
 * The caller decides whether installing is allowed at all; this just writes,
 * in one transaction so a duplicate name can't leave half a set behind.
 */
class CategorySetInstaller
{
    /**
     * @param  array<int, array{name: string, group_name: string, cash_flow: CashFlow, show_as: SpendingStyle}>  $categories
     */
    public function install(User $user, array $categories): void
    {
        DB::transaction(function () use ($user, $categories) {
            $nextSortOrder = [];

            foreach ($categories as $category) {
                $group = $category['cash_flow']->value.'|'.$category['group_name'];
                $sortOrder = $nextSortOrder[$group] ?? 0;
                $nextSortOrder[$group] = $sortOrder + 1;

                // forceFill for the owner: `user_id` is out of every $fillable
                // (see BelongsToUser), and this runs at invite acceptance, where
                // the user being set up is not necessarily the one signed in —
                // so the trait's CurrentUser default is not the right answer.
                $model = new Category(['sort_order' => $sortOrder] + $category);
                $model->forceFill(['user_id' => $user->id])->save();
            }
        });
    }
}
