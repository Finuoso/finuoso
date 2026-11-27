<?php

namespace App\Http\Controllers;

use App\Models\Category;
use App\Services\CategorySetInstaller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The "start with a sample set" half of the Set up categories modal, offered
 * from the budget planner's and tracking worksheet's empty states.
 *
 * There is nothing to validate — the set is authored in config, not posted —
 * so the whole endpoint is the refusal plus the write.
 */
class CategorySetupController extends Controller
{
    public function store(Request $request, CategorySetInstaller $installer): RedirectResponse
    {
        // The modal only renders with zero categories, so reaching this with any
        // is a double-click or a stale second tab. Say so and move on; a 409
        // error page would be a hostile answer to a race the user can't see.
        if (Category::forUser()->exists()) {
            return back()->with('status', 'You already have categories — nothing was added.');
        }

        $installer->install($request->user(), config('finuoso.sample_categories'));

        // back() returns to whichever page opened the modal (budget or tracking),
        // which is also where the new categories need to appear.
        return back()->with('status', 'Sample categories created.');
    }
}
