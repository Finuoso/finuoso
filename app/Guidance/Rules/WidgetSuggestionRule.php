<?php

namespace App\Guidance\Rules;

use App\Dashboard\WidgetRegistry;
use App\Dashboard\WidgetType;
use App\Guidance\Cadence;
use App\Guidance\GuidanceRegistry;
use App\Guidance\GuidanceRule;
use App\Guidance\Nudge;
use App\Guidance\NudgeAction;
use App\Models\DashboardWidget;
use App\Models\User;
use App\Models\UserNudge;

/**
 * A dashboard widget this reader has the data for and has never had (class E,
 * the widget-suggestion rule in docs/guidance-framework.md).
 *
 * **One rule per widget type**, because `user_nudges` holds one answer per rule:
 * "not now" to Debt Payoff must not silence Net Worth.
 *
 * **Never one the reader removed.** DashboardWidgetController::destroy() records
 * the type on the settings row, and that record is not cleared by Restore
 * defaults or by adding the widget again. The types in WidgetRegistry::DEFAULTS
 * have no rule at all, for the same reason: everybody was given those, so one
 * that is missing was taken off, on any date, including before there was a
 * record to say so.
 *
 * **One at a time.** Each stands aside while a sibling ahead of it in ORDER is
 * still waiting for an answer, so a dashboard is never asked about three widgets
 * at once. A sibling that was answered, snoozed included, gives up its turn.
 *
 * The suggestion is conditional on the data; the layout never is. The dashboard
 * still draws exactly the saved rows.
 */
abstract class WidgetSuggestionRule extends GuidanceRule
{
    /** @var list<class-string<self>> who speaks first */
    public const ORDER = [
        SuggestDebtPayoffWidgetRule::class,
        SuggestNetWorthWidgetRule::class,
        SuggestCashFlowWidgetRule::class,
    ];

    /** The WidgetRegistry key this suggests. */
    abstract protected function widget(): string;

    /** Why the evidence is not there yet, as a dormantReason() clause, or null when it is. */
    abstract protected function missingEvidence(User $user): ?string;

    abstract protected function title(): string;

    abstract protected function body(): string;

    public function key(): string
    {
        return 'widget-'.$this->widget();
    }

    public function label(): string
    {
        return $this->type()->label().' on your dashboard';
    }

    public function description(): string
    {
        return 'Whether you have what the '.$this->type()->label().' widget shows, and not the widget.';
    }

    /** Behind everything that concerns the money itself. */
    public function priority(): int
    {
        return 90;
    }

    /** It is an offer, so one no is the answer. */
    public function cadence(): Cadence
    {
        return Cadence::Once;
    }

    public function requiresAccounts(): bool
    {
        return $this->type()->requiresAccounts();
    }

    public function dormantReason(User $user): ?string
    {
        return $user->settings->dashboard_seeded_at === null
            ? 'once you have opened your dashboard'
            : $this->missingEvidence($user);
    }

    public function evaluate(User $user): ?Nudge
    {
        if (! $this->wanted($user) || $this->siblingWaiting($user)) {
            return null;
        }

        return new Nudge(
            key: $this->key(),
            title: $this->title(),
            body: $this->body(),
            ctaLabel: 'Open your dashboard',
            ctaUrl: route('dashboard'),
            context: ['widget' => $this->widget()],
            action: new NudgeAction(
                token: $this->widget(),
                label: 'Add it',
                replacesCta: true,
            ),
        );
    }

    public function act(User $user, Nudge $nudge): string
    {
        DashboardWidget::place($this->widget());

        return $this->type()->label().' is on your dashboard, after your other widgets.';
    }

    /** Neither on the dashboard nor taken off it. */
    private function wanted(User $user): bool
    {
        return ! $user->settings->hasRemovedWidget($this->widget())
            && DashboardWidget::forUser()->where('type', $this->widget())->doesntExist();
    }

    private function siblingWaiting(User $user): bool
    {
        $available = app(GuidanceRegistry::class)->available();

        foreach (self::ORDER as $class) {
            if ($class === static::class) {
                return false;
            }

            $sibling = app($class);

            if (isset($available[$sibling->key()])
                && $sibling->dormantReason($user) === null
                && $sibling->wanted($user)
                && ! $this->answered($sibling->key())) {
                return true;
            }
        }

        return false;
    }

    private function answered(string $key): bool
    {
        $row = UserNudge::forUser()->where('key', $key)->first();

        return $row !== null && ($row->isAnswered() || $row->isSnoozed());
    }

    private function type(): WidgetType
    {
        return app(WidgetRegistry::class)->get($this->widget());
    }
}
