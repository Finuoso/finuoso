<?php

namespace App\Explain;

use Illuminate\Support\Number;

/**
 * One figure the app can show its working for.
 *
 * Modeled on App\Guidance\GuidanceRule, and for the same reason: adding one
 * should cost a class in Explainers/ and a line in ExplainRegistry::TYPES, with
 * no migration, no endpoint and no plumbing of its own.
 *
 * An explainer holds no state. It reads the user's data back through the very
 * same seam the page it explains reads it through — RetirementProjector::outlook(),
 * the insurance projector's per-year array — and then only *formats*. It must
 * never do the arithmetic itself; see the rule in Explanation's docblock for why
 * a re-derived figure is worse than none.
 *
 * explain() returning null means "there is nothing to explain here", which is the
 * ordinary answer for a user who has no retirement plan or no scenario yet. The
 * controller turns that into a 404 rather than an empty dialog, and the link is
 * usually not on the page in that state anyway, since a page with no figure
 * renders no <x-explain-link>.
 */
abstract class Explainer
{
    abstract public function key(): string;

    /**
     * Money, formatted exactly as the page formatted it.
     *
     * Number::currency() rather than a format of this framework's own, because
     * the x-money Blade component is Number::currency() and ExplainInvariantTest
     * compares the two **as strings**. A second formatter here would fail that
     * test over a currency symbol while both numbers were right.
     */
    protected function money(float|int|null $amount, ?int $precision = null): string
    {
        return Number::currency((float) $amount, precision: $precision);
    }

    /** A rate, at the one decimal place the app's assumptions are stated to. */
    protected function percent(float|int|null $rate): string
    {
        return rtrim(rtrim(number_format((float) $rate, 1), '0'), '.').'%';
    }

    /** The dialog's heading. A noun phrase naming the figure, not a question. */
    abstract public function title(): string;

    abstract public function kind(): ExplanationKind;

    abstract public function explain(ExplainContext $context): ?Explanation;

    /**
     * How a posted input for this explainer is validated.
     *
     * Where an explainer reads a live handle position, these must be the **same
     * rules the page's own endpoint uses** for the same field — a modal that
     * accepted a figure the chart would have rejected could explain a course
     * that cannot exist.
     *
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [];
    }

    /**
     * Sibling figures worth offering once this one has been read.
     *
     * This is what lets a card carry **one** link and still reach every
     * explanation on it: the modal renders these as quiet footer links that
     * refetch in place. Keys are resolved through the registry at render time,
     * so an unknown one is dropped rather than drawn as a dead link.
     *
     * @return list<string>
     */
    public function related(): array
    {
        return [];
    }

    /**
     * True for an explainer with nothing to say without the account ledger.
     *
     * Filtered on by ExplainRegistry::available(), never by removing the key —
     * the accounts-off rule in docs/architecture.md, whose unguarded-lookup failure is easy
     * to reintroduce.
     */
    public function requiresAccounts(): bool
    {
        return false;
    }

    /**
     * The optional tool (App\Modules) this belongs to, or null for the core. A
     * module's surfaces are filtered by the registry's available() exactly as
     * requiresAccounts() ones are — never removed from TYPES, so a saved row or a
     * stale link still resolves. See docs/module-rules.md.
     */
    public function module(): ?string
    {
        return null;
    }
}
