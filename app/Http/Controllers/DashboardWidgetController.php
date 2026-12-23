<?php

namespace App\Http\Controllers;

use App\Dashboard\WidgetRegistry;
use App\Models\Category;
use App\Models\DashboardWidget;
use App\Services\GuidanceEvaluator;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class DashboardWidgetController extends Controller
{
    public function store(Request $request, WidgetRegistry $registry, GuidanceEvaluator $guidance): JsonResponse
    {
        $validated = $request->validate([
            'type' => ['required', 'string', Rule::in(array_keys($registry->available()))],
        ]);

        $type = $registry->get($validated['type']);
        $settings = $type->isConfigurable()
            ? $request->validate($type->settingsRules())['settings']
            : null;

        $widget = DB::transaction(fn () => DashboardWidget::place($validated['type'], $settings));
        $this->dismissTip($request);
        // Adding one by hand is the answer to a suggestion to add it.
        $guidance->forget($request->user());

        return response()->json([
            'id' => $widget->id,
            'html' => view('dashboard.widgets._frame', [
                'widget' => $widget,
                'type' => $type,
                'data' => $type->data($widget),
                'beforeSetUp' => Category::forUser()->doesntExist(),
            ])->render(),
        ], 201);
    }

    /**
     * Point a spotlight at a different subject, keeping its place on the board.
     * Validated by the same settingsRules() the add route uses, so a closed goal
     * or another user's account is refused here exactly as it is there. A widget
     * whose type is turned off (Accounts) is not on the page and answers 404.
     */
    public function update(Request $request, WidgetRegistry $registry, DashboardWidget $widget): JsonResponse
    {
        abort_unless($widget->user_id === CurrentUser::id(), 404);
        abort_unless(isset($registry->available()[$widget->type]), 404);

        $type = $registry->get($widget->type);

        if (! $type->isConfigurable()) {
            throw ValidationException::withMessages([
                'settings' => 'This widget has nothing to change.',
            ]);
        }

        $widget->settings = $request->validate($type->settingsRules())['settings'];
        $widget->save();
        $this->dismissTip($request);

        return response()->json([
            'id' => $widget->id,
            'html' => view('dashboard.widgets._frame', [
                'widget' => $widget,
                'type' => $type,
                'data' => $type->data($widget),
                'beforeSetUp' => Category::forUser()->doesntExist(),
            ])->render(),
        ]);
    }

    public function order(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer', 'distinct'],
        ]);

        $ids = array_map('intval', $validated['ids']);
        $owned = DashboardWidget::forUser()->pluck('id')->all();

        // The payload must account for every widget exactly once, or the
        // client's view of the dashboard is stale.
        if (count($ids) !== count($owned) || array_diff($ids, $owned) !== []) {
            throw ValidationException::withMessages([
                'ids' => 'The widget list is out of date — reload the dashboard.',
            ]);
        }

        DB::transaction(function () use ($ids) {
            foreach ($ids as $position => $id) {
                DashboardWidget::forUser()->whereKey($id)->update(['sort_order' => $position]);
            }
        });

        $this->dismissTip($request);

        return response()->json(['ids' => $ids]);
    }

    /**
     * Replace the layout with WidgetRegistry::DEFAULTS, from a clean slate: every
     * widget goes, including one hidden while Accounts is off, which the confirm
     * says ("every widget you have now").
     */
    public function restore(Request $request): RedirectResponse
    {
        DB::transaction(function () {
            DashboardWidget::forUser()->delete();
            DashboardWidget::seedDefaults();
        });
        $this->dismissTip($request);

        return redirect()->route('dashboard');
    }

    public function destroy(Request $request, DashboardWidget $widget): JsonResponse
    {
        abort_unless($widget->user_id === CurrentUser::id(), 404);

        $widget->delete();
        // Remembered by type, so guidance never suggests it back. Restore defaults
        // does not come here: asking for the standard layout refuses no widget.
        $request->user()->settings->recordRemovedWidget($widget->type);
        $this->dismissTip($request);

        return response()->json(['deleted' => true]);
    }

    /** The tip tile's own close button. */
    public function dismissHint(Request $request): JsonResponse
    {
        $this->dismissTip($request);

        return response()->json(['dismissed' => true]);
    }

    /**
     * The "choose Edit to change this dashboard" tile retires the first time the
     * user changes the dashboard themselves, by any route. A flag rather than a
     * look at the layout, so rebuilding the default layout by hand does not
     * bring the tip back.
     */
    private function dismissTip(Request $request): void
    {
        $settings = $request->user()->settings;

        if ($settings->dashboard_hint_dismissed_at === null) {
            $settings->dashboard_hint_dismissed_at = now();
            $settings->save();
        }
    }
}
