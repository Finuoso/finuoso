<?php

namespace App\Http\Controllers;

use App\Dashboard\WidgetRegistry;
use App\Models\Category;
use App\Models\DashboardWidget;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function index(Request $request, WidgetRegistry $registry): View
    {
        // First visit only: lay out the default widgets, once. A user who later
        // removes every widget has said something, so an emptied dashboard stays
        // empty and offers Add widget / Restore defaults instead of refilling
        // itself. A user who already has widgets (laid out before the marker
        // existed) is simply marked — and if that layout is no longer the
        // defaults, they have already shown they can change it, so the tip tile
        // is dismissed for them too. This is the only place the layout is ever
        // compared: after it, the tile answers to the flag alone.
        $settings = $request->user()->settings;

        if ($settings->dashboard_seeded_at === null) {
            DB::transaction(function () use ($settings) {
                $existing = DashboardWidget::forUser()->orderBy('sort_order')->orderBy('id')->pluck('type')->all();

                if ($existing === []) {
                    DashboardWidget::seedDefaults();
                } elseif ($existing !== WidgetRegistry::DEFAULTS) {
                    $settings->dashboard_hint_dismissed_at = now();
                }

                $settings->dashboard_seeded_at = now();
                $settings->save();
            });
        }

        $available = $registry->available();

        $widgets = DashboardWidget::forUser()
            ->orderBy('sort_order')->orderBy('id')
            ->get()
            // A saved widget of a type this user has turned off (Accounts) is
            // skipped, not deleted — it returns when the feature does.
            ->filter(fn (DashboardWidget $widget) => isset($available[$widget->type]))
            ->map(function (DashboardWidget $widget) use ($registry) {
                $type = $registry->get($widget->type);

                return ['widget' => $widget, 'type' => $type, 'data' => $type->data($widget)];
            });

        return view('dashboard.index', [
            'widgets' => $widgets,
            'available' => $available,
            'showHint' => $settings->dashboard_hint_dismissed_at === null,
            // Read once here, not per partial: while there are no categories every
            // widget's empty state drops its button and Next Steps carries the one
            // way in (the quiet-until-set-up rule in docs/frontend-rules.md).
            'beforeSetUp' => Category::forUser()->doesntExist(),
        ]);
    }
}
