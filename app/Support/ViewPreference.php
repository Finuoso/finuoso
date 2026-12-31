<?php

namespace App\Support;

use App\Enums\BudgetAmountDisplay;
use App\Enums\HealthCurveScale;
use App\Enums\ReportCashGaugeView;
use App\Enums\ReportGaugeView;
use App\Enums\RetirementChartSpan;
use App\Enums\SavingsRateBasis;
use App\Models\User;
use App\Models\UserSetting;
use BackedEnum;
use Illuminate\Validation\Rule;
use InvalidArgumentException;

/**
 * Per-view display state, remembered per user.
 *
 * Deliberately the opposite of App\Support\YearParam. The year a page opens on is
 * *shared* across the planner, the worksheet and the report, because those are
 * three views of one year and a user moving between them means the same year. How
 * each page draws itself is the other case: a user may reasonably want groups
 * showing on the planner and hidden on the worksheet, so every key here is scoped
 * to one view and nothing propagates.
 *
 * They still live on the user rather than in localStorage, so they follow between
 * browsers — the color-mode rule. <x-grid-zoom> remains the one exception there,
 * because a zoom level measures the screen in front of you, not a preference.
 *
 * All of it is one JSON column, so adding a toggle is a line in KEYS and nothing
 * else: no migration, no model change, no endpoint, no test of its own plumbing.
 */
final class ViewPreference
{
    /**
     * Every storable key, mapped to its default — which also declares its type.
     *
     * A `bool` is a plain toggle. An enum *case* is a choice, and its class is the
     * whitelist (see rule()). Removing a key is safe: a value left behind in a
     * stored blob is simply never read again.
     *
     * `guidance.enabled` is the one key not scoped to a single view: it
     * silences the guidance framework everywhere at once
     * (App\Services\GuidanceEvaluator asks once, on behalf of both surfaces).
     * The test that lets it in is that it is a plain boolean the user sets and
     * nothing else derives from, so a dedicated column would have bought a
     * migration and a model change for exactly the storage this already gives —
     * and it belongs to the *reader* rather than to a page, which is why
     * scoping it per view would be the wrong answer rather than a stricter one.
     * Its control is in Settings → General rather than on a page, since it
     * governs pages rather than belonging to one.
     *
     * `explain.show_formulas` was the second of that class and **has been
     * removed**, which is worth recording because the reasoning above was
     * sound and still produced a switch worth deleting. It was a legitimate
     * reader-level boolean; it just gated something that should never have been
     * optional. An explainer carries a formula only where the formula says
     * something its rows do not, so defaulting that to off hid the one part of
     * the dialog answering the question the link was pressed to ask — and every
     * *trivial* formula it protected the reader from was a sign the figure
     * needed no explainer, not that it needed a switch. The lesson for the next
     * key: passing this registry's test says a preference *can* live here, never
     * that the choice is worth offering. See docs/explain-rules.md.
     *
     * `budget.amount_display` had its own `user_settings` column for a day before
     * this existed. It is folded in rather than left alone because it is a view
     * preference by every test — display-only (it never touches the stored annual
     * figure), scoped to one page, driven by an in-page control rather than a
     * Settings tab — and because being an enum rather than a bool is what keeps
     * this registry honestly typed.
     */
    public const KEYS = [
        'budget.amount_display' => BudgetAmountDisplay::Annual,
        'budget.show_groups' => true,
        'budget.show_prev_year' => false,
        'budget.show_notes' => true,
        'tracking.show_groups' => true,
        'tracking.month_mode' => false,
        'report.amount_display' => BudgetAmountDisplay::Annual,
        'report.gauge_view' => ReportGaugeView::AnnualTotal,
        'report.cash_gauge_view' => ReportCashGaugeView::YearToDate,
        'report.savings_rate_basis' => SavingsRateBasis::AfterTax,
        // Whether the Overview's payment axis draws each saved plan as its own
        // series. Off by default because it is the one key here that gates
        // *work* rather than styling: each series is a full sweep of
        // whole-portfolio simulations, so its control carries
        // data-view-pref-reload — the value decides what the server computes,
        // which no amount of CSS can express.
        //
        // `retirement.show_band` used to sit here as its deliberate opposite —
        // shading that shipped with the series either way and so needed only a
        // CSS rule. It was removed when the retirement chart's best/worst-case
        // band became a Monte Carlo fan, which is neither: the fan is neither
        // free to compute nor composable in the browser, so it is not a
        // preference at all but a button whose answer clears when an input
        // moves. A third thing a toggle cannot be, and worth remembering before
        // reaching for one. See the Monte Carlo rule in
        // docs/retirement-rules.md.
        'debt.axis_plans' => false,
        // Whether the help pages open with the table of contents beside the
        // article. One key for every help page rather than one per page: the
        // reader is moving between topics, and the panel has to stay open as
        // they do. Pure layout, so CSS expresses it and no reload follows.
        'help.show_contents' => false,
        // How the health Overview's break-even chart lays out its money axis.
        // Log by default: a linear axis running out to every plan's maximum
        // squeezes the first few thousand dollars — where a low-premium plan
        // wins — into a sliver, and the log axis shows both ends at once.
        // The chart is drawn in the browser from points it already holds, so
        // the page's own script redraws and no reload follows. Its *reach* is
        // deliberately not a key: that records where the reader was looking,
        // and its stops are each comparison's own.
        'health.curve_scale' => HealthCurveScale::Log,
        // How much of the retirement Overview's balance axis to draw: the
        // saving years, the whole plan, or Auto, which the browser resolves
        // from the life stage the payload carries. Every figure on the page —
        // the course table, the readout, the "makes it last" ticks — still
        // reads the whole horizon; only the drawing is clipped, so the page's
        // own script redraws and no reload follows. See the stage rule in
        // docs/retirement-rules.md.
        'retirement.chart_span' => RetirementChartSpan::Auto,
        // Whether net worth counts what the reader owns beyond their accounts
        // (a home, a car). On by default: a mortgage counts in full against
        // net worth, and leaving out the house it bought is the more
        // misleading figure. Some readers keep their home out on purpose,
        // since it is not money they can spend, and this is that choice.
        // Like `debt.axis_plans` it decides what the server totals, so its
        // control on the net worth widget carries data-view-pref-reload. Read
        // by the widget's own data(), so /glance and the MCP snapshot answer
        // the same way for the same reader. See docs/asset-rules.md.
        'dashboard.net_worth_assets' => true,
        'guidance.enabled' => true,
    ];

    /** @return list<string> */
    public static function keys(): array
    {
        return array_keys(self::KEYS);
    }

    public static function has(string $key): bool
    {
        return array_key_exists($key, self::KEYS);
    }

    public static function default(string $key): bool|BackedEnum
    {
        return self::KEYS[$key] ?? throw new InvalidArgumentException("Unknown view preference [{$key}].");
    }

    /** The stored value for one key, or its default when nothing is stored. */
    public static function get(string $key): bool|BackedEnum
    {
        $default = self::default($key);
        $stored = self::stored()[$key] ?? null;

        if ($stored === null) {
            return $default;
        }

        // An unrecognized stored value reads as the default rather than throwing:
        // a key whose enum later loses a case must not 500 every page reading it.
        return $default instanceof BackedEnum
            ? ($default::tryFrom($stored) ?? $default)
            : (bool) $stored;
    }

    /**
     * Every key resolved, for handing to a view in one go.
     *
     * @return array<string, bool|BackedEnum>
     */
    public static function all(): array
    {
        return array_combine(self::keys(), array_map(self::get(...), self::keys()));
    }

    /**
     * How a posted value for one key is validated.
     *
     * @return list<mixed>
     */
    public static function rule(string $key): array
    {
        $default = self::default($key);

        // `required` passes a boolean false — it rejects null/''/[] only — so a
        // toggle being switched off is not mistaken for a missing field.
        return $default instanceof BackedEnum
            ? ['required', Rule::enum($default::class)]
            : ['required', 'boolean'];
    }

    /**
     * Store one key for a user from the server side, typed by the registry: an
     * enum key takes a case of its own enum and a toggle a bool, so a write can
     * no more store a stray value than PUT /settings/view-preference can. The
     * first-run setup is the one caller, saving the Amounts unit its reader
     * typed every figure in.
     */
    public static function put(User $user, string $key, bool|BackedEnum $value): void
    {
        $default = self::default($key);
        if ($default instanceof BackedEnum ? ! $value instanceof $default : ! is_bool($value)) {
            throw new InvalidArgumentException("Wrong type for view preference [{$key}].");
        }

        $settings = UserSetting::query()->firstOrNew(['user_id' => $user->id]);
        $settings->view_preferences = [
            ...$settings->view_preferences ?? [],
            $key => $value instanceof BackedEnum ? $value->value : $value,
        ];
        $settings->save();
        // The relation already resolved is a different instance (the settings rule).
        $user->setRelation('settings', $settings);
    }

    /** What goes into the JSON column: always a scalar, never an enum instance. */
    public static function normalize(string $key, mixed $value): bool|string
    {
        return self::default($key) instanceof BackedEnum ? (string) $value : (bool) $value;
    }

    /** @return array<string, mixed> */
    private static function stored(): array
    {
        // Tolerates having no user, the same latitude CurrentUser::cashFlowTerms()
        // takes: console commands and guest error pages render views that read
        // these, and every one of them wants the default rather than an exception.
        return auth()->user()?->settings->view_preferences ?? [];
    }
}
