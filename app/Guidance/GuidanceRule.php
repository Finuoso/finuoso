<?php

namespace App\Guidance;

use App\Models\User;

/**
 * One guidance scenario: a question the app asks about a user's data, and what
 * to say when the answer is yes.
 *
 * Modeled on App\Dashboard\WidgetType, and for the same reason — the whole
 * point of this framework is that adding a scenario costs one class plus one
 * registry line. A rule holds no state: everything it knows it reads back out of
 * the user's data on each evaluation, and the only thing persisted is the user's
 * *answer* (dismissed, snoozed, done) on a user_nudges row.
 *
 * evaluate() returning null means "does not apply right now", which is also how
 * a nudge goes away when the user acts on it: SetUpCategoriesRule stops firing
 * the moment a category exists, so nothing has to notice that it was completed.
 * A rule whose completion cannot be read back out of the data is what the `done`
 * state is for.
 */
abstract class GuidanceRule
{
    abstract public function key(): string;

    /**
     * Human name for this scenario, in the app's voice rather than the rule's.
     *
     * The two nudge surfaces never draw it — they show the Nudge's own title,
     * which speaks about *this* firing ("3 categories are running over budget").
     * The guidance page does, because it lists rules that are not firing and so
     * have no nudge to be named by.
     */
    abstract public function label(): string;

    /**
     * One line on what this rule watches for, shown under the label on the
     * guidance page. Defaults to nothing, so a rule may decline to explain
     * itself and the page simply renders its name.
     *
     * Present tense and about the *condition*, not the advice — the page uses it
     * to say what the app is keeping an eye on even when the answer is "nothing
     * to report", which is most of the time.
     */
    public function description(): string
    {
        return '';
    }

    abstract public function evaluate(User $user): ?Nudge;

    /**
     * Why this rule cannot speak yet, or null when it is free to be evaluated.
     *
     * This is the difference between "you have handled this" and "we have not
     * asked yet", which evaluate() alone cannot express: both were a null, and
     * both drew as *All clear*. A rule with an unmet prerequisite returns the
     * reason here instead, and the evaluator places it in RuleState::Waiting
     * without running evaluate() at all.
     *
     * Being a *pre*-gate is the other half of its job. It runs before the rule's
     * real work, so a projector-backed rule answers "does this user even have
     * debts?" for the price of one exists() rather than a full simulation — the
     * pre-gate the volume rule in docs/guidance-framework.md asks of every
     * projector-backed rule. Put the cheap query here and the expensive one in
     * evaluate(), and gates that mean "not yet" belong here in either case.
     *
     * The string is shown to the user, and the page renders it as "Starts
     * watching …", so write it as a lowercase clause opening with "once":
     * "once you have categories", "once November arrives". Every rule phrasing it
     * the same way is what lets the page render one sentence rather than holding a
     * per-rule template.
     */
    public function dormantReason(User $user): ?string
    {
        return null;
    }

    /**
     * A help topic explaining the feature this rule is about, or null.
     *
     * Additive in the shape of Explainer::related(): one method with a null
     * default, surfaced by the three nudge surfaces and validated by a test, with
     * no migration and nothing in the evaluator to change.
     *
     * It exists because guidance and help answer different questions and a new
     * user needs both. A nudge says *do this*; being told to plan next year's
     * budget is useless advice if you have not worked out what the planner is.
     * The rules most worth giving one to are therefore the onboarding ones,
     * where the reader is least likely to know what is being asked — and null
     * stays a perfectly good answer for a rule about a feature the user is
     * demonstrably already using.
     *
     * The key is a resources/help filename. HelpRegistryTest checks every
     * non-null one resolves, so a renamed topic fails in CI rather than
     * rendering a link that 404s.
     */
    public function helpKey(): ?string
    {
        return null;
    }

    /** Lower speaks first. The banner shows the lowest of all; the widget lists them in this order. */
    public function priority(): int
    {
        return 100;
    }

    /**
     * Where this rule is allowed to speak. InApp is filtered on by the evaluator;
     * listing Email as well puts the rule in the weekly digest for a reader who
     * has stopped signing in — see App\Guidance\Channel.
     *
     * @return list<Channel>
     */
    public function channels(): array
    {
        return [Channel::InApp];
    }

    public function cadence(): Cadence
    {
        return Cadence::Once;
    }

    /**
     * True for rules that have nothing to say without the account ledger. They
     * are filtered out by GuidanceRegistry::available() for a user who has turned
     * Accounts off — at the consumer, never by removing the key, so a stored
     * user_nudges row of this kind still resolves. See the accounts-off rule in
     * docs/architecture.md; the unguarded-lookup bug it describes is easy to reintroduce.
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

    /**
     * The optional tool this rule would point a reader at, on or off, or null.
     * Unlike module(), it keeps speaking while the tool is off for this reader,
     * since that is when the suggestion matters; it is dropped only where the
     * operator does not offer the tool. See the adoption rule in
     * docs/guidance-framework.md.
     */
    public function suggestsModule(): ?string
    {
        return null;
    }

    /**
     * Whether the user may make this go away without doing anything about it.
     * False is for guidance there is no way around — SetUpCategoriesRule, since
     * an account with no categories cannot budget or track at all. Enforced on
     * the server too (GuidanceController), not only by hiding the button.
     */
    public function dismissible(): bool
    {
        return true;
    }

    /**
     * Whether a standing answer is spent because the situation it answered has
     * moved on — the re-arm rule. `$answered` is the context of the firing the
     * user dismissed or marked done (the row keeps it: only a *shown* nudge's
     * row is rewritten, so a dismissed one still holds what it said); `$nudge`
     * is what the rule would say now.
     *
     * Cadence is a clock and this is an event, and a rule may need both: a
     * suggestion dismissed in February should come back in June if the
     * amount it was about has grown, not wait for January. A snooze is not
     * re-armed — "later" is a date the user picked.
     *
     * Defaults to false. Compare *meaningful* change (a different record, a
     * different stage, a figure that has grown past a floor), never equality,
     * or a dismissal undoes itself every time a balance moves by a dollar. A
     * context written before the rule kept the field being compared must read
     * as "no reason to re-arm".
     *
     * @param  array<string, mixed>  $answered
     */
    public function rearms(Nudge $nudge, array $answered): bool
    {
        return false;
    }

    /**
     * Whether this rule can bring a dismissal back before its cadence does,
     * which the Dismiss chooser says out loud (the dismiss choice rule). Read off
     * whether rearms() is overridden rather than declared beside it, so a rule
     * that starts re-arming cannot leave the chooser promising otherwise.
     */
    final public function rearmsEarly(): bool
    {
        return (new \ReflectionMethod($this, 'rearms'))->getDeclaringClass()->getName() !== self::class;
    }

    /**
     * What brings a dismissal back early, as the Got it row says it: one
     * sentence written from this rule's own rearms(), starting "It comes back
     * sooner". Null keeps the generic sentence, and GuidanceTest refuses that
     * for any rule that re-arms, so the reader is told *what* change counts.
     */
    public function rearmsWhen(): ?string
    {
        return null;
    }

    /**
     * Carry out the action this rule's nudge offered, and say what was done in one
     * sentence for the page that reloads (the act-in-place rule).
     *
     * Called only by GuidanceActionController, inside its transaction, with a nudge
     * evaluated a moment ago whose token matched the button that was pressed. So a
     * rule writes what `$nudge` describes and re-checks nothing. A rule that never
     * attaches a NudgeAction never gets here.
     */
    public function act(User $user, Nudge $nudge): string
    {
        throw new \LogicException(static::class.' offered no action to carry out.');
    }

    /** How long "not now" lasts, in days from today. See Cadence::defaultSnoozeDays(). */
    public function snoozeDays(): int
    {
        return $this->cadence()->defaultSnoozeDays();
    }
}
