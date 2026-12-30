<?php

namespace App\Http\Controllers;

use App\Models\UserSetting;
use App\Modules\Module;
use App\Modules\ModuleRegistry;
use App\Services\GuidanceEvaluator;
use App\Support\PlanningMenu;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * Settings → Tools: the optional planning tools this instance offers, and the
 * switch for each. docs/module-rules.md.
 *
 * Turning one off is visibility only — the row in `user_modules` goes, and
 * nothing the tool owns is touched. The one exception is a core record that reads
 * *from* the tool (Module::linkedRecords()): turning off is refused while one
 * exists, unless the confirm modal posts `release_links`, the accounts-off
 * arrangement in SettingsController::updateGeneral().
 */
class ModuleController extends Controller
{
    public function __construct(private ModuleRegistry $modules) {}

    public function index(Request $request, PlanningMenu $menu): View
    {
        $user = $request->user();
        $enabled = $this->modules->enabledFor($user);

        return view('settings.tools', [
            'modules' => $this->modules->offered(),
            'menu' => $menu->for($user),
            'enabled' => $enabled,
            // Rendered up front for the confirm modal, so turning a tool off costs
            // no round trip — only asked of the tools that are on.
            'linked' => array_map(fn (Module $module) => $module->linkedRecords($user), $enabled),
        ]);
    }

    /**
     * The Financial Planning menu's order, from the page's Menu order list. The
     * ids are entry keys rather than rows, and have to be exactly the entries this
     * user's menu holds, as every dragged list has to match (SavesListOrder).
     */
    public function order(Request $request, PlanningMenu $menu): JsonResponse
    {
        $ids = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['string', 'distinct'],
        ])['ids'];

        $user = $request->user();
        $listed = array_keys($menu->for($user));

        if (count($ids) !== count($listed) || array_diff($ids, $listed) !== []) {
            throw ValidationException::withMessages(['ids' => 'The menu is out of date — reload the page.']);
        }

        $settings = UserSetting::query()->firstOrNew(['user_id' => $user->id]);
        $settings->tool_order = array_values($ids);
        $settings->save();
        // The relation already resolved is a different instance (the settings rule).
        $user->setRelation('settings', $settings);

        return response()->json(['ids' => $settings->tool_order]);
    }

    public function update(Request $request, GuidanceEvaluator $guidance, string $module): RedirectResponse
    {
        abort_unless($this->modules->isOffered($module), 404);

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
            'release_links' => ['sometimes', 'boolean'],
        ]);

        $user = $request->user();
        $tool = $this->modules->get($module);

        if ($validated['enabled']) {
            $user->modules()->firstOrCreate(['module' => $module], ['enabled_at' => now()]);
            $status = "{$tool->label()} is on.";
        } else {
            if ($tool->linkedRecords($user) !== [] && empty($validated['release_links'])) {
                throw ValidationException::withMessages([
                    'enabled' => "Something else still reads from {$tool->label()}. Release it first.",
                ]);
            }

            DB::transaction(function () use ($user, $tool, $module) {
                $tool->releaseLinks($user);
                $user->modules()->where('module', $module)->delete();
            });

            $status = "{$tool->label()} is off. Everything in it is kept for when you turn it back on.";
        }

        // The relation is memoized for the request, and the guidance snapshot was
        // computed against the old set of rules — both are stale now.
        $user->unsetRelation('modules');
        $guidance->forget($user);

        return redirect()->route('settings.tools')->with('status', $status);
    }
}
