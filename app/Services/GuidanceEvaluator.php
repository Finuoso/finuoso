<?php

namespace App\Services;

use App\Guidance\Cadence;
use App\Guidance\Channel;
use App\Guidance\GuidanceRegistry;
use App\Guidance\GuidanceRule;
use App\Guidance\GuidanceSnapshot;
use App\Guidance\Nudge;
use App\Guidance\RuleOutcome;
use App\Guidance\RuleState;
use App\Models\User;
use App\Models\UserNudge;
use App\Support\UserClock;
use App\Support\ViewPreference;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

/**
 * Which guidance a user should see right now.
 *
 * One query loads every answer the user has on file; the rules are then run in
 * priority order and each reads whatever data it needs for itself. The result is
 * a GuidanceSnapshot — not a list of nudges — because the guidance page has to
 * answer what was held back and why, which a list of what survived cannot.
 *
 * # Three layers of not doing the work twice
 *
 * 1. The banner's view composer never asks at all except on the landing route.
 * 2. Within a request the answer is memoized per user. Both surfaces render on
 *    one dashboard load, so the service is bound as a singleton in
 *    AppServiceProvider for the memo to actually be shared.
 * 3. Across requests the snapshot is cached for config('finuoso.guidance.cache_ttl').
 *
 * The third is the one that matters as the registry grows: a rule backed by a
 * projector costs the same whether it is the first or the fortieth, and without
 * this every landing-page load pays for all of them while the user waits.
 *
 * # Why there is no write-side invalidation
 *
 * Because the cheap-looking version of it is a trap. Concerns\BelongsToUser is
 * on every domain model and already hooks creating(), so bumping a counter there
 * would give exact freshness — at the price of a write on every domain write,
 * and the autosaving money grids fire one request per debounced cell. Paying an
 * UPDATE on the app's hottest write path to save reads on two pages is the wrong
 * trade, and it would invalidate on edits no rule reads. The TTL is short enough
 * that the worst case is a few minutes stale, /guidance has a Refresh button,
 * and the writes that certainly change the answer clear it directly through
 * forget(): the user answering a nudge, saving a debt, a goal or a retirement
 * account (which is what the adoption rules and the ledger link ask for), and the tracking worksheet's writes
 * (a cell, a cleared month, a month filled from the budget, a CSV import, a
 * backfill). Those last are the one exception to the cost argument above,
 * taken on purpose: track-last-month is
 * the rule a reader is actively working off when they fill a month in, and it
 * went on saying "Nothing is recorded for November" for five minutes after
 * November was done. It is one keyed cache delete per cell save, on that path
 * only — not a hook on every domain model.
 *
 * # The one behavior this cost
 *
 * recordShown() now runs on a cold compute rather than on every page load, so
 * user_nudges.shown_count and last_shown_at count evaluation windows rather than
 * views. Nothing reads either. The cadence rollover inside it is unaffected: it
 * happens on the first compute after a period turns, and the TTL is far shorter
 * than the shortest cadence.
 */
class GuidanceEvaluator
{
    /**
     * Bump when GuidanceSnapshot's stored shape changes.
     *
     * The cache store is the database in every environment, so a warm entry
     * outlives the release that wrote it and the next image would read a payload
     * it no longer understands. GuidanceSnapshot::fromArray() is defensive about
     * exactly that, but this is the deliberate half — deploy.sh flushes nothing.
     *
     * v2 added RuleOutcome::$reason and re-pointed the 'waiting' state string at
     * a new meaning (see RuleState), so a v1 payload must never be read back.
     *
     * v3 added thirteen retirement rules. New keys alone would be survivable —
     * fromArray() drops what it does not recognize — but a v2 payload lists
     * every rule as evaluated, so a warm entry would report the whole
     * retirement half as *All clear* rather than as unevaluated, which is the
     * one wrong answer this framework exists to avoid.
     *
     * v6 changed what retirement-contribution-headroom means by a figure rather
     * than by a key: PaymentCapacityService::forContributions() stopped folding
     * the current contribution into the funded ceiling, so a warm v5 entry
     * quotes a nudge body built on the old arithmetic — a dollar figure the
     * page beside it no longer agrees with.
     *
     * v7 added enactment-stale. A new key alone is survivable for the reason v3
     * gives, but the same reasoning applies in reverse: a warm v6 entry has no
     * row for it, so somebody carrying a week-old unmade phone call would be
     * shown a snapshot that says nothing about it until the cache expired.
     *
     * v8 added retirement-return-optimistic, and moved a figure as well as
     * adding a key. Retirement accounts state a stocks/bonds/cash mix now and
     * the return follows from it, so retirement-return-unset's own reading of
     * the column changed underneath a warm entry — a v7 payload can report an
     * account as growing at nothing when the mix it has since stated says
     * otherwise. Both halves of the v3 and v6 reasoning apply at once.
     *
     * v9 added goal-target-drifted, for the reason v7 gives.
     *
     * v10 added the three insurance rules, and is the v3 case rather than the
     * v7 one: a warm v9 entry lists every rule as evaluated, so a user whose
     * cover runs out in three years would be shown a snapshot saying the whole
     * insurance half is *All clear* until the entry expired.
     *
     * v11 added goal-reached and debt-paid-off with the close-out, the v3 case
     * again: a warm v10 entry would report a finished goal and a cleared card
     * as *All clear* rather than offering the close-out built to end them.
     *
     * v12 added debt-balances-stale, and is the v7 case — a new key means a
     * warm entry says nothing at all about it, so a reader whose balances have
     * not moved since the spring would go on being told the debt half is fine
     * until the entry expired.
     *
     * v13 added goal-balance-stale, the same case again.
     *
     * v14 added ledger-review-overdue, the same case again.
     *
     * v15 made the insurance rules answer to their module (docs/module-rules.md).
     * No key moved, but a warm entry predates the filter, and a toggle drops
     * only the toggling user's entry.
     *
     * v16 added the emergency-fund ladder: emergency-cushion and
     * debt-goal-deadline are new keys (the v7 case), and high-apr-vs-savings
     * changed what it counts as spare (the v6 case), so a warm v15 entry quotes
     * a figure the savings page beside it no longer agrees with.
     *
     * v17 added goal-behind, the v7 case (v16 on the 0.3.x line, whose
     * numbering diverged from master's at v15).
     *
     * v18 split over-budget's spending from income and transfers coming in
     * short, the v6 case: no key moved, but a warm v17 entry goes on counting a
     * short paycheck as a category "running over budget" and sending the
     * reader to a Where to Focus that says nothing is.
     *
     * v19 added a nudge's action, and the widget suggestions (the v7 case): a warm
     * v18 entry would draw the charge rules without their button.
     *
     * v20 added retirement-ledger-unlinked, the v7 case.
     */
    private const CACHE_VERSION = 'v20';

    /** @var array<int, GuidanceSnapshot> */
    private array $memo = [];

    public function __construct(private GuidanceRegistry $registry) {}

    /**
     * Every in-app nudge that applies to this user, lowest priority number first.
     *
     * @return Collection<int, Nudge>
     */
    public function for(User $user): Collection
    {
        return $this->snapshot($user)->showing();
    }

    /**
     * One rule's nudge, for a page that carries it beside the figures it is
     * about — the third nudge surface, after the banner and the Next Steps
     * widget. `<x-guidance-nudge>` draws it.
     *
     * The banner only ever renders on the landing page, so a reader who goes
     * straight to the page a nudge talks about would otherwise never meet it.
     * Carrying it there is what this is for, and two conditions keep it honest:
     *
     * - **Only while the rule is Showing.** The off switch, a dismissal and a
     *   snooze all silence it here too, and answering it here answers it
     *   everywhere — the snapshot is the one source of truth.
     * - **Not when the banner is already drawing it.** If this page is the
     *   reader's landing page and this nudge is the one the banner chose, the
     *   page would say the same sentence twice.
     */
    public function carried(User $user, string $key): ?Nudge
    {
        $outcome = $this->snapshot($user)->outcome($key);
        $nudge = $outcome?->is(RuleState::Showing) ? $outcome->nudge : null;

        if ($nudge !== null
            && request()->routeIs($user->settings->landingRoute())
            && $this->for($user)->first()?->key === $key) {
            return null;
        }

        return $nudge;
    }

    /** The whole picture, including what is being withheld — the guidance page reads this. */
    public function snapshot(User $user): GuidanceSnapshot
    {
        // The off switch, honoured once here rather than at each surface: turning
        // guidance off has to silence every channel, present and future, and a
        // surface that forgot to ask would be the whole bug. Read through
        // ViewPreference, which resolves the *authenticated* user — this is an
        // authenticated-request service, and a console command reaching it would
        // call Auth::setUser() first, the idiom console commands already follow.
        //
        // Ahead of the cache on purpose: a user with guidance off never writes an
        // entry, so flipping the preference back needs no invalidation.
        if (! $this->isEnabled()) {
            return new GuidanceSnapshot(now()->toImmutable(), []);
        }

        return $this->memo[$user->id] ??= $this->cached($user);
    }

    /** Drop everything held for this user and evaluate again — the Refresh button. */
    public function refresh(User $user): GuidanceSnapshot
    {
        $this->forget($user);

        return $this->snapshot($user);
    }

    /**
     * Drops the memo and the cached snapshot so a later call re-reads the
     * database — for tests, and for a save that changes the answer.
     *
     * The no-argument form can only reach cache entries this instance has
     * already touched; it exists for tests, where that is every one of them.
     */
    public function forget(?User $user = null): void
    {
        if ($user === null) {
            foreach (array_keys($this->memo) as $id) {
                Cache::forget($this->cacheKey($id));
            }

            $this->memo = [];

            return;
        }

        $this->forgetById($user->id);
    }

    /**
     * Same, by id — for a writer that holds the row but not the User, which is
     * how UserSetting drops the snapshot when Accounts is switched off.
     */
    public function forgetById(int $userId): void
    {
        unset($this->memo[$userId]);
        Cache::forget($this->cacheKey($userId));
    }

    /**
     * Read-through, hand-rolled rather than Cache::remember, because both ends
     * are translated: arrays go in (see GuidanceSnapshot) and a payload that
     * cannot be trusted has to fall through to a recompute rather than throw.
     */
    private function cached(User $user): GuidanceSnapshot
    {
        $stored = Cache::get($this->cacheKey($user->id));

        if (is_array($stored) && ($snapshot = GuidanceSnapshot::fromArray($stored, $this->registry->keys()))) {
            return $snapshot;
        }

        $snapshot = $this->compute($user);

        Cache::put(
            $this->cacheKey($user->id),
            $snapshot->toArray(),
            (int) config('finuoso.guidance.cache_ttl'),
        );

        return $snapshot;
    }

    private function cacheKey(int $userId): string
    {
        return 'guidance:'.self::CACHE_VERSION.':'.$userId;
    }

    private function compute(User $user): GuidanceSnapshot
    {
        $now = now();
        $rows = UserNudge::forUser()->get()->keyBy('key');
        $available = $this->registry->available();

        $outcomes = collect($this->registry->all())
            ->filter(fn (GuidanceRule $rule) => in_array(Channel::InApp, $rule->channels(), true))
            // Sorted before evaluating rather than after: the order is the same,
            // a rule that turns out not to apply then costs nothing to place, and
            // sortBy keeps the keys, so the snapshot is both a map and a list.
            ->sortBy(fn (GuidanceRule $rule) => $rule->priority())
            // The cadence asks when *the reader's* month turned over, so it gets
            // their clock; every column written below keeps the app's.
            ->map(fn (GuidanceRule $rule) => array_key_exists($rule->key(), $available)
                ? $this->outcomeFor($rule, $user, $rows->get($rule->key()), UserClock::local($now, $user))
                : new RuleOutcome($rule->key(), RuleState::Unavailable))
            ->all();

        $snapshot = new GuidanceSnapshot($now->toImmutable(), $outcomes);

        $this->recordShown($user, $snapshot->showing(), $rows, $now);

        return $snapshot;
    }

    /**
     * Run one rule and place its answer.
     *
     * Note that a suppressed rule is still evaluated. That is the deliberate cost
     * of the snapshot: it is what lets the guidance page say a nudge you dismissed
     * in March is *still true*, which is the one thing the two surfaces can never
     * tell you. It is paid once per cache window rather than once per page load.
     *
     * A *dormant* rule is the exception, and is not evaluated at all. Two things
     * follow, both intended. Its expensive body never runs, which is what makes
     * the pre-gate worth having as the registry grows. And dormancy outranks a
     * stored answer: a rule the user dismissed which later loses a prerequisite
     * reports Waiting, while its user_nudges row is left untouched, so the answer
     * still stands when the rule wakes back up.
     */
    private function outcomeFor(GuidanceRule $rule, User $user, ?UserNudge $row, CarbonInterface $now): RuleOutcome
    {
        // Before evaluate(), never after — see GuidanceRule::dormantReason().
        if (($reason = $rule->dormantReason($user)) !== null) {
            return new RuleOutcome($rule->key(), RuleState::Waiting, reason: $reason);
        }

        $nudge = $rule->evaluate($user);

        if ($nudge === null) {
            return new RuleOutcome($rule->key(), RuleState::Quiet);
        }

        if ($this->speaks($rule, $row, $now, $nudge)) {
            return new RuleOutcome($rule->key(), RuleState::Showing, $nudge);
        }

        return new RuleOutcome(
            key: $rule->key(),
            state: RuleState::Dismissed,
            nudge: $nudge,
            until: $this->suppressedUntil($rule, $row, $now),
            answer: $this->answerFor($row),
        );
    }

    /**
     * Which of the three things the user did, for a Dismissed outcome. Snooze
     * first, matching the order speaks() rejects in: a snoozed row is still
     * `open`, so reading `state` alone would call it unanswered and say nothing
     * at all.
     */
    private function answerFor(?UserNudge $row): ?string
    {
        return match (true) {
            $row === null => null,
            $row->isSnoozed() => RuleOutcome::ANSWER_SNOOZED,
            $row->state === UserNudge::STATE_DONE => RuleOutcome::ANSWER_DONE,
            default => RuleOutcome::ANSWER_DISMISSED,
        };
    }

    /** Whether a rule is free to speak, given what the user has already said back to it. */
    private function speaks(GuidanceRule $rule, ?UserNudge $row, CarbonInterface $now, Nudge $nudge): bool
    {
        if ($row === null) {
            return true;
        }

        if ($row->isSnoozed()) {
            return false;
        }

        if (! $row->isAnswered()) {
            return true;
        }

        // Either releases the answer: the clock (cadence) or the event (the
        // re-arm rule, GuidanceRule::rearms()). Showing it again goes through
        // recordShown(), which puts the row back to open with the new context,
        // so the next dismissal is measured from what it says now.
        return $rule->cadence()->allowsAgainSince($row->updated_at, $now)
            || $rule->rearms($nudge, is_array($row->context) ? $row->context : []);
    }

    /**
     * When the thing holding a nudge down lets go. Null means nothing will:
     * a Cadence::Once answer stands until the user takes it back, which is what
     * the restore control on /guidance is for.
     */
    private function suppressedUntil(GuidanceRule $rule, ?UserNudge $row, CarbonInterface $now): ?CarbonInterface
    {
        if ($row === null) {
            return null;
        }

        // Checked in the order speaks() checks them: the two axes are exclusive
        // in practice — GuidanceController clears one whenever it writes the
        // other — but the snooze is the nearer of the two if they ever overlap.
        return $row->isSnoozed()
            ? $row->snoozed_until
            : $rule->cadence()->nextPeriodStart($now);
    }

    /**
     * Stamp the rows for the nudges about to be shown.
     *
     * Writing `open` back is not bookkeeping, it is what keeps the cadence honest:
     * a dismissed row that has outlived its Cadence period is being shown again,
     * so the old answer is spent. Left as `dismissed`, this very write would move
     * its updated_at forward and the rule would re-suppress itself for another
     * whole period — silently, and only ever on the first day of one.
     *
     * @param  Collection<int, Nudge>  $nudges
     * @param  Collection<string, UserNudge>  $rows
     */
    private function recordShown(User $user, Collection $nudges, Collection $rows, CarbonInterface $now): void
    {
        if ($nudges->isEmpty()) {
            return;
        }

        UserNudge::query()->upsert(
            $nudges->map(fn (Nudge $nudge) => [
                'user_id' => $user->id,
                'key' => $nudge->key,
                'state' => UserNudge::STATE_OPEN,
                'snoozed_until' => null,
                'last_shown_at' => $now,
                'shown_count' => ($rows->get($nudge->key)?->shown_count ?? 0) + 1,
                'context' => json_encode($nudge->context),
            ])->all(),
            ['user_id', 'key'],
            ['state', 'snoozed_until', 'last_shown_at', 'shown_count', 'context'],
        );
    }

    /**
     * How long "not now" lasts for one key — the controller's half of the snooze,
     * kept here so the rule stays the single definition of its own cadence.
     */
    public function snoozeUntil(string $key): CarbonInterface
    {
        return UserClock::today()->addDays($this->registry->get($key)->snoozeDays());
    }

    /**
     * Preview of when a dismiss given *right now* would lift — the Dismiss
     * button's half of snoozeUntil() above. Null for Cadence::Once, which never
     * expires on its own (only Restore on /guidance brings it back).
     */
    public function dismissUntil(string $key): ?CarbonInterface
    {
        return $this->registry->get($key)->cadence()->nextPeriodStart(UserClock::today());
    }

    /**
     * The two choices behind a nudge's one Dismiss button, as the chooser shows
     * them: a title and a sentence each, computed here so no surface does its own
     * date math (the dismiss choice rule in docs/guidance-framework.md).
     *
     * They are two different answers, and the titles have to say so. "Not now" is
     * a delay the reader picks, so it alone is dated: hidden until that day, back
     * then if it still applies. "Got it" is an answer that stands for the rule's
     * cadence, so it names that cycle and says when the rule is checked fresh.
     * Dating both read as one choice with two dates, and late in a month the
     * dismissal's date fell before the snooze's. "Got it" never says *done*: the
     * guidance rule in docs/enactment-rules.md is why nothing sends that answer.
     * A rule that re-arms says it may come back sooner.
     *
     * @return array{later: array{title: string, text: string}, dismiss: array{title: string, text: string}}
     */
    public function suppressionChoices(string $key): array
    {
        $rule = $this->registry->get($key);
        $dismissUntil = $this->dismissUntil($key);
        $laterUntil = $this->day($this->snoozeUntil($key));

        $handled = "You've handled it, or it doesn't fit your situation.";

        $dismiss = match ($rule->cadence()) {
            Cadence::Once => [
                'title' => "Got it — don't show this again",
                'text' => $handled." It won't come back on its own; Suggestions can bring it back.",
            ],
            Cadence::Monthly, Cadence::Annually => [
                'title' => 'Got it — hide it for this '.($rule->cadence() === Cadence::Monthly ? 'month' : 'year'),
                'text' => $handled." It's checked fresh from ".$this->day($dismissUntil).' and only shows again if it applies then.',
            ],
            Cadence::Always => [
                'title' => 'Got it — hide it for today',
                'text' => $handled." It's checked fresh tomorrow and only shows again if it applies then.",
            ],
        };

        // The re-arm rule: a dismissal can lapse on an event as well as the clock.
        // A snooze never does, so only this row says so.
        if ($rule->rearmsEarly() && $rule->cadence() !== Cadence::Once) {
            $dismiss['text'] .= ' '.($rule->rearmsWhen() ?? 'It comes back sooner if the figures behind it change enough to matter.');
        }

        return [
            'later' => [
                'title' => "Not now — remind me {$laterUntil}",
                'text' => "You still mean to act on it. It's hidden until {$laterUntil}, then comes back if it still applies.",
            ],
            'dismiss' => $dismiss,
        ];
    }

    /** "Sep 29", with the year once it is not this one ("Jan 1, 2027"). */
    private function day(CarbonInterface $date): string
    {
        return $date->isoFormat($date->year === UserClock::today()->year ? 'MMM D' : 'MMM D, YYYY');
    }

    /** Exposed so a surface can explain an empty list rather than just showing one. */
    public function isEnabled(): bool
    {
        return (bool) ViewPreference::get('guidance.enabled');
    }
}
