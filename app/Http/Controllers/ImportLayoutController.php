<?php

namespace App\Http\Controllers;

use App\Models\ImportLayout;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;

/**
 * Forgetting a remembered import column layout. There is no store and no
 * update: a layout is only ever written as a side effect of committing an
 * import (see ImportLayout::remember()), and it is corrected by re-mapping the
 * columns on the next preview of that file, which overwrites it. Forgetting is
 * the one thing that screen cannot do — the same division CategoryAliasController
 * draws for a learned name.
 *
 * The listing lives on CategoryAliasController::index with the rest of Import
 * Memory; only the destroy is here, which is how the Categorization Rules card
 * is already split.
 */
class ImportLayoutController extends Controller
{
    public function destroy(ImportLayout $layout): RedirectResponse
    {
        // Route-model binding is already user-scoped by BelongsToUser; assert it
        // anyway, the way every other controller here does.
        abort_unless($layout->user_id === CurrentUser::id(), 404);

        $account = $layout->account?->name;
        $layout->delete();

        return redirect()->route('settings.import-mappings')
            ->with('status', $account === null
                ? 'Forgot that import layout.'
                : 'Forgot the import layout for '.$account.'.');
    }
}
