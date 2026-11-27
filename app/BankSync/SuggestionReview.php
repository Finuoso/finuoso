<?php

namespace App\BankSync;

use App\Enums\RuleMatchField;
use App\Enums\TransactionSource;
use App\Import\ImportCategoryResolver;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\DismissedSuggestion;
use App\Models\RemoteTransaction;
use App\Models\Transaction;
use App\Support\CategoryRuleMatcher;
use App\Support\RulePattern;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The categories a sync suggested for one ledger's uncategorized rows, gathered
 * by merchant, and the three answers a group can be given. The ledger's banner
 * and its modal are the page; this is the rule. See the suggestion-review rule
 * in docs/bank-sync-rules.md.
 *
 * A suggestion is still never applied by the server on its own: nothing here
 * writes until the owner posts an answer, and the only thing that categorizes
 * a *future* row unasked is a payee rule they ticked a box to create.
 */
final class SuggestionReview
{
    /** File the group's rows under the suggested category. */
    public const USE = 'use';

    /** Leave it; the group is offered again next time. */
    public const SKIP = 'skip';

    /** Drop the suggestion and do not make it again for this merchant. */
    public const DISMISS = 'dismiss';

    public const ANSWERS = [self::USE, self::SKIP, self::DISMISS];

    /** Below this a pattern claims far too much; RulePattern's own floor. */
    private const MIN_PATTERN = 3;

    /** What the manual run calls a suggestion one of the user's own rules made. */
    public const VIA_RULE = 'rule';

    /** The most rows one manual run classifies, newest first; the rest wait for the next run. */
    private const SCAN_LIMIT = 2000;

    /** A merchant needs this many rows filed under one category before a rule is proposed. */
    private const PROPOSE_MIN_ROWS = 3;

    /** …across this many calendar months, so one busy weekend is not a habit. */
    private const PROPOSE_MIN_MONTHS = 2;

    /** The most rule proposals one review offers. */
    private const PROPOSE_MAX = 25;

    /** How much of the ledger the proposals read, newest first. */
    private const PROPOSE_SCAN_LIMIT = 5000;

    /**
     * Every open suggestion in one ledger, newest merchant first.
     *
     * Read from the whole ledger rather than the page being shown, which is
     * the point of moving this off the rows: the queue is usually spread over
     * several pages and a filter hides most of it.
     *
     * @return Collection<int, SuggestionGroup>
     */
    public function groups(Account $account, bool $scan = false): Collection
    {
        $candidates = $this->stored($account);
        if ($scan) {
            $candidates = [...$candidates, ...$this->scanned($account, array_column($candidates, 'transaction_id'))];
        }

        if ($candidates === []) {
            return collect();
        }
        // Newest merchant first, whichever source a row came from.
        usort($candidates, fn (array $a, array $b) => [$b['date'], $b['transaction_id']] <=> [$a['date'], $a['transaction_id']]);

        $categories = Category::query()
            ->where('user_id', $account->user_id)
            ->whereIn('id', array_unique(array_column($candidates, 'category_id')))
            ->get()->keyBy('id');
        // A dismissal made from another ledger, or since these rows were
        // staged, has to hold here too; the resolver only stops *new* ones.
        $dismissed = DismissedSuggestion::pairsFor((int) $account->user_id);

        $buckets = [];
        foreach ($candidates as $row) {
            $categoryId = $row['category_id'];
            if (! $categories->has($categoryId)) {
                continue;
            }

            $merchantKey = DismissedSuggestion::keyFor($row['payee'], $row['memo']);
            if ($merchantKey !== '' && isset($dismissed[DismissedSuggestion::pair($merchantKey, $categoryId)])) {
                continue;
            }

            // A descriptor the normalizer makes nothing of still groups with
            // its exact repeats; it just cannot be remembered as a merchant.
            $bucket = ($merchantKey !== '' ? $merchantKey : 'raw:'.mb_strtolower(trim($row['payee'])))."\n".$categoryId;
            $buckets[$bucket]['key'] = $merchantKey;
            $buckets[$bucket]['category'] = $categoryId;
            $buckets[$bucket]['rows'][] = $row;
        }

        return collect($buckets)->map(function (array $bucket, string $name) use ($categories) {
            $rows = $bucket['rows'];
            $first = $rows[0];
            // A group one of the user's own rules already answers needs no
            // second rule offered beside it.
            $pattern = $first['via'] === self::VIA_RULE ? null : self::sharedPattern(array_column($rows, 'payee'));

            return new SuggestionGroup(
                token: substr(sha1($name), 0, 16),
                merchantKey: $bucket['key'],
                // The part every row shares names the group better than any one
                // row does: "CORNER GROCER", not whichever store came last.
                payee: $pattern ?? (trim($first['payee']) !== '' ? $first['payee'] : (string) $first['memo']),
                category: $categories[$bucket['category']],
                via: $first['via'],
                count: count($rows),
                total: round(array_sum(array_column($rows, 'amount')), 2),
                latest: $first['date'],
                pattern: $pattern,
                transactionIds: array_column($rows, 'transaction_id'),
                remoteIds: array_values(array_filter(array_column($rows, 'remote_id'))),
            );
        })->values();
    }

    /**
     * Synced rows a confident tier filed by itself since this ledger was last
     * reviewed (accounts.categories_reviewed_at; never reviewed means every
     * row on record), gathered by merchant and category like the suggestions.
     * A query and nothing else, so it is cheap enough for every page load and
     * the banner can count it. A row filed since by hand to something else
     * shows under what it holds now — the line says where the row *is*.
     *
     * @return Collection<int, AutoFiledGroup>
     */
    public function autoFiled(Account $account): Collection
    {
        if (! config('finuoso.bank_sync.enabled')) {
            return collect();
        }

        $rows = Transaction::query()
            ->join('remote_transactions', 'remote_transactions.transaction_id', '=', 'transactions.id')
            ->where('transactions.account_id', $account->id)
            ->where('transactions.source', TransactionSource::Sync)
            ->whereNotNull('transactions.category_id')
            ->whereNull('transactions.transfer_id')
            ->whereDoesntHave('splits')
            ->whereNotNull('remote_transactions.resolved_via')
            ->when($account->categories_reviewed_at, fn ($q, $at) => $q->where('transactions.created_at', '>', $at))
            ->orderByDesc('transactions.date')->orderByDesc('transactions.id')
            ->limit(self::SCAN_LIMIT)
            ->get(['transactions.id', 'transactions.date', 'transactions.payee', 'transactions.memo',
                'transactions.amount', 'transactions.category_id', 'remote_transactions.resolved_via']);

        if ($rows->isEmpty()) {
            return collect();
        }

        $categories = Category::query()
            ->where('user_id', $account->user_id)
            ->whereIn('id', $rows->pluck('category_id')->unique())
            ->get()->keyBy('id');

        $buckets = [];
        foreach ($rows as $row) {
            $merchantKey = DismissedSuggestion::keyFor((string) $row->payee, $row->memo);
            $bucket = 'filed:'.($merchantKey !== '' ? $merchantKey : 'raw:'.mb_strtolower(trim((string) $row->payee)))."\n".$row->category_id;
            $buckets[$bucket][] = $row;
        }

        return collect($buckets)
            ->filter(fn (array $rows) => $categories->has($rows[0]->category_id))
            ->map(function (array $rows, string $name) use ($categories) {
                $first = $rows[0];
                $payees = array_map(fn (Transaction $r) => (string) $r->payee, $rows);
                $pattern = self::sharedPattern($payees);

                return new AutoFiledGroup(
                    token: substr(sha1($name), 0, 16),
                    payee: $pattern ?? (trim((string) $first->payee) !== '' ? (string) $first->payee : (string) $first->memo),
                    category: $categories[$first->category_id],
                    via: (string) $first->resolved_via,
                    count: count($rows),
                    total: round(array_sum(array_map(fn (Transaction $r) => (float) $r->amount, $rows)), 2),
                    latest: $first->date,
                    transactionIds: array_map(fn (Transaction $r) => (int) $r->id, $rows),
                );
            })->values();
    }

    /**
     * "Remember these?": merchants this ledger has filed under one category
     * often enough to be a habit, offered as a payee rule. The ledger's own
     * picker writes nothing but the row, and the history tier learns from it
     * only as a *suggestion* for the next sync — so a merchant filed by hand
     * every month is asked about every month. This is the step from habit to
     * rule, and like the suggestion tick it is only ever taken when asked.
     *
     * A merchant qualifies when, in this ledger:
     *  - at least PROPOSE_MIN_ROWS rows carry a category and **every** one
     *    carries the same one (a tie or a split habit is no rule);
     *  - those rows fall in at least PROPOSE_MIN_MONTHS calendar months, so a
     *    single shopping spree is not mistaken for a recurring charge;
     *  - none of its rows is already matched by one of the user's rules;
     *  - one pattern is in every descriptor, rows still waiting included,
     *    since Remember files those too (the sharedPattern guarantee);
     *  - the pair was not refused as a rule before (kind `rule`), and it is
     *    not already a suggestion line, whose own tick says the same thing.
     *
     * Read only when the review is run by hand: it walks the ledger's history
     * through the merchant normalizer, which is no page-load cost.
     *
     * @param  Collection<int, SuggestionGroup>  $suggestions  the lines already offered beside it
     * @return Collection<int, RememberProposal>
     */
    public function proposals(Account $account, Collection $suggestions): Collection
    {
        $userId = (int) $account->user_id;
        $rules = new CategoryRuleMatcher(CategoryRule::query()->where('user_id', $userId)->orderBy('sort_order')->get());
        $refused = DismissedSuggestion::pairsFor($userId, DismissedSuggestion::KIND_RULE);
        $offered = $suggestions->mapWithKeys(fn (SuggestionGroup $g) => [DismissedSuggestion::pair($g->merchantKey, $g->category->id) => true])->all();

        $merchants = [];
        $account->transactions()
            ->whereNull('transfer_id')
            ->whereDoesntHave('splits')
            ->orderByDesc('date')->orderByDesc('id')
            ->limit(self::PROPOSE_SCAN_LIMIT)
            ->get(['id', 'date', 'payee', 'memo', 'category_id'])
            ->each(function (Transaction $row) use (&$merchants) {
                $key = DismissedSuggestion::keyFor((string) $row->payee, $row->memo);
                if ($key === '') {
                    return;
                }
                $merchants[$key]['rows'][] = $row;
            });

        $found = [];
        foreach ($merchants as $key => $merchant) {
            $filed = array_values(array_filter($merchant['rows'], fn (Transaction $r) => $r->category_id !== null));
            $categoryIds = array_unique(array_map(fn (Transaction $r) => (int) $r->category_id, $filed));
            if (count($filed) < self::PROPOSE_MIN_ROWS || count($categoryIds) !== 1) {
                continue;
            }
            $categoryId = $categoryIds[0];
            $months = count(array_unique(array_map(fn (Transaction $r) => $r->date->format('Y-m'), $filed)));
            if ($months < self::PROPOSE_MIN_MONTHS
                || isset($refused[DismissedSuggestion::pair($key, $categoryId)])
                || isset($offered[DismissedSuggestion::pair($key, $categoryId)])) {
                continue;
            }
            foreach ($merchant['rows'] as $row) {
                if ($rules->match((string) $row->payee, $row->memo) !== null) {
                    continue 2;
                }
            }
            $pattern = self::sharedPattern(array_map(fn (Transaction $r) => (string) $r->payee, $merchant['rows']));
            if ($pattern === null) {
                continue;
            }
            $found[] = ['key' => $key, 'pattern' => $pattern, 'category' => $categoryId, 'filed' => $filed, 'months' => $months,
                'waiting' => array_values(array_map(fn (Transaction $r) => (int) $r->id,
                    array_filter($merchant['rows'], fn (Transaction $r) => $r->category_id === null)))];
        }

        if ($found === []) {
            return collect();
        }
        $categories = Category::query()->where('user_id', $userId)
            ->whereIn('id', array_column($found, 'category'))->get()->keyBy('id');

        return collect($found)
            ->filter(fn (array $p) => $categories->has($p['category']))
            ->map(fn (array $p) => new RememberProposal(
                token: substr(sha1('remember:'.$p['key']."\n".$p['category']), 0, 16),
                merchantKey: $p['key'],
                pattern: $p['pattern'],
                category: $categories[$p['category']],
                filed: count($p['filed']),
                months: $p['months'],
                latest: $p['filed'][0]->date,
                waiting: $p['waiting'],
            ))
            // The habits with the most behind them first, and only so many.
            ->sortByDesc(fn (RememberProposal $p) => $p->filed)
            ->take(self::PROPOSE_MAX)
            ->values();
    }

    /**
     * What a sync stored for this ledger's uncategorized synced rows. Free to
     * read on every page load: it is a query, not a classification.
     *
     * @return list<array{transaction_id: int, remote_id: ?int, payee: string, memo: ?string, amount: float, date: CarbonInterface, category_id: int, via: ?string}>
     */
    private function stored(Account $account): array
    {
        if (! config('finuoso.bank_sync.enabled')) {
            return [];
        }

        return RemoteTransaction::query()
            ->whereIn('transaction_id', $account->transactions()->needsCategory()->select('transactions.id'))
            ->whereNotNull('suggested_category_id')
            ->get()
            ->map(fn (RemoteTransaction $row) => [
                'transaction_id' => (int) $row->transaction_id,
                'remote_id' => (int) $row->id,
                'payee' => (string) $row->payee,
                'memo' => $row->memo,
                'amount' => (float) $row->amount,
                'date' => $row->posted_on,
                'category_id' => (int) $row->suggested_category_id,
                'via' => $row->suggested_via,
            ])->all();
    }

    /**
     * The manual run: every other row in this ledger still awaiting a
     * category — imported and hand-entered too, not only synced — classified
     * now by the same tiers an import uses. Asked only when the owner asks
     * (the ledger's Review categories link), because building the classifier
     * reads the user's whole categorized history; that cost is what kept
     * ROADMAP's "re-categorize rows already imported" off the page load. Its
     * answers are not stored, so a second run sees whatever has changed.
     *
     * A row one of the user's rules now matches (written after the row came
     * in) is offered too, as `rule` — it is a decision they already made, but
     * applying it to rows already in the ledger is still theirs to confirm.
     *
     * @param  list<int>  $exclude  rows the stored half already speaks for
     * @return list<array{transaction_id: int, remote_id: null, payee: string, memo: ?string, amount: float, date: CarbonInterface, category_id: int, via: ?string}>
     */
    private function scanned(Account $account, array $exclude): array
    {
        $rows = $account->transactions()->awaitingCategory()
            ->when($exclude !== [], fn ($q) => $q->whereNotIn('id', $exclude))
            ->orderByDesc('date')->orderByDesc('id')
            ->limit(self::SCAN_LIMIT)
            ->get(['id', 'date', 'payee', 'memo', 'amount']);

        if ($rows->isEmpty()) {
            return [];
        }

        $resolver = ImportCategoryResolver::forUser((int) $account->user_id, hasCategoryNames: false);
        $found = [];
        foreach ($rows as $row) {
            $answer = $resolver->resolve((string) $row->payee, $row->memo, '', (float) $row->amount);
            $categoryId = $answer['category_id'] ?? $answer['suggested_id'];
            if ($categoryId === null) {
                continue;
            }
            $found[] = [
                'transaction_id' => (int) $row->id,
                'remote_id' => null,
                'payee' => (string) $row->payee,
                'memo' => $row->memo,
                'amount' => (float) $row->amount,
                'date' => $row->date,
                'category_id' => (int) $categoryId,
                'via' => $answer['category_id'] !== null ? self::VIA_RULE : $answer['suggested_via'],
            ];
        }

        return $found;
    }

    /**
     * Apply the owner's answers. A token naming no current group is ignored
     * rather than refused — the group was answered in another tab, or its rows
     * were categorized by hand — so a double post is inert.
     *
     * `category_id` beside Use files the group somewhere other than where it
     * was suggested. The caller has already checked it is one of the owner's
     * categories; this only decides what to do with it.
     *
     * $scan is whether the review being answered was the manual run, so the
     * groups are worked out again the way it drew them; the tokens are hashes
     * of merchant and category, so the same rows give the same tokens.
     *
     * $filed answers the "Filed automatically" lines: a `category_id` other
     * than the line's moves its rows there, anything else leaves them — the
     * line's default is *looks right*. $through is when the review was drawn;
     * given, the checkpoint moves to it (never past now, never backwards), so
     * a row a sync files while the dialog is open waits for the next review.
     *
     * @param  array<string, array{action?: string, always?: mixed, category_id?: mixed}>  $answers  keyed by SuggestionGroup::$token
     *                                                                                               $remember answers the "Remember these?" lines with the same three
     *                                                                                               answers: Use writes the rule and files the merchant's waiting rows,
     *                                                                                               Dismiss refuses the rule (kind `rule`, never the suggestion), and
     *                                                                                               anything else writes nothing. They are worked out from the groups as
     *                                                                                               drawn, before any answer here has filed a row.
     * @param  array<string, array{category_id?: mixed}>  $filed  keyed by AutoFiledGroup::$token
     * @param  array<string, array{action?: string}>  $remember  keyed by RememberProposal::$token
     * @return array{categorized: int, rules: int, dismissed: int, recategorized: int, reviewed: bool}
     */
    public function apply(Account $account, array $answers, bool $scan = false, array $filed = [], ?CarbonInterface $through = null, array $remember = []): array
    {
        $drawn = $this->groups($account, $scan);
        $groups = $drawn->keyBy(fn (SuggestionGroup $group) => $group->token);
        $filedGroups = $filed === [] ? collect() : $this->autoFiled($account)->keyBy(fn (AutoFiledGroup $group) => $group->token);
        $proposals = $remember === [] ? collect() : $this->proposals($account, $drawn)->keyBy(fn (RememberProposal $p) => $p->token);
        $done = ['categorized' => 0, 'rules' => 0, 'dismissed' => 0, 'recategorized' => 0, 'reviewed' => false];

        DB::transaction(function () use ($account, $answers, $groups, $filed, $filedGroups, $through, $remember, $proposals, &$done) {
            foreach ($remember as $token => $answer) {
                $proposal = $proposals->get((string) $token);
                if ($proposal === null) {
                    continue;
                }
                match ($answer['action'] ?? self::SKIP) {
                    self::USE => $this->remember($account, $proposal, $done),
                    self::DISMISS => $this->refuseRule($proposal, $done),
                    default => null,
                };
            }

            foreach ($filed as $token => $answer) {
                $group = $filedGroups->get((string) $token);
                $categoryId = isset($answer['category_id']) && $answer['category_id'] !== '' ? (int) $answer['category_id'] : null;
                if ($group === null || $categoryId === null || $categoryId === $group->category->id) {
                    continue;
                }
                // Only rows still where the line said they were: one moved by
                // hand since the dialog was drawn keeps where it was moved.
                $done['recategorized'] += Transaction::query()
                    ->where('account_id', $account->id)
                    ->whereIn('id', $group->transactionIds)
                    ->where('category_id', $group->category->id)
                    ->whereDoesntHave('splits')
                    ->update(['category_id' => $categoryId]);
            }

            if ($through !== null) {
                $at = $through->greaterThan(now()) ? now() : $through;
                if ($account->categories_reviewed_at === null || $at->greaterThan($account->categories_reviewed_at)) {
                    $account->forceFill(['categories_reviewed_at' => $at])->save();
                    $done['reviewed'] = true;
                }
            }

            foreach ($answers as $token => $answer) {
                $group = $groups->get((string) $token);
                if ($group === null) {
                    continue;
                }

                match ($answer['action'] ?? self::SKIP) {
                    self::USE => $this->accept(
                        $account,
                        $group,
                        filter_var($answer['always'] ?? false, FILTER_VALIDATE_BOOL),
                        isset($answer['category_id']) && $answer['category_id'] !== '' ? (int) $answer['category_id'] : null,
                        $done,
                    ),
                    self::DISMISS => $this->dismiss($group, $done),
                    default => null,
                };
            }
        });

        return $done;
    }

    /**
     * @param  array{categorized: int, rules: int, dismissed: int}  $done
     */
    private function accept(Account $account, SuggestionGroup $group, bool $always, ?int $override, array &$done): void
    {
        // Filed somewhere else than suggested ("Change…"). No dismissal is
        // recorded for the guess it replaced: once these rows sit under the
        // chosen category, the history tier proposes that one next time and
        // the old guess loses on its own.
        $categoryId = $override ?? $group->category->id;

        // One UPDATE, the bulk-edit rule's reasoning: category_id is not a
        // fingerprint input, so there is no saving() hook with work to do.
        // awaitingCategory() again, so a row filed by hand since the page was
        // drawn keeps the category it was given. Not needsCategory(): the
        // manual run offers imported and hand-entered rows too.
        Transaction::query()
            ->where('account_id', $account->id)
            ->whereIn('id', $group->transactionIds)
            ->awaitingCategory()
            ->update(['category_id' => $categoryId]);
        $done['categorized'] += $group->count;

        if (! $always || $group->pattern === null) {
            return;
        }

        // Asked for, never inferred: a rule out of an accepted suggestion is
        // only ever written behind its own tick. A rule already saying the
        // same thing is left as it is.
        if ($this->writeRule($group->pattern, $categoryId)) {
            $done['rules']++;
        }
    }

    /**
     * @param  array{categorized: int, rules: int, dismissed: int}  $done
     */
    private function dismiss(SuggestionGroup $group, array &$done): void
    {
        // The rows stay in the ledger and stay uncategorized; only the offer goes.
        RemoteTransaction::query()->whereIn('id', $group->remoteIds)
            ->update(['suggested_category_id' => null, 'suggested_via' => null]);

        if ($group->merchantKey !== '') {
            DismissedSuggestion::forUser()->firstOrCreate(
                ['merchant_key' => $group->merchantKey, 'category_id' => $group->category->id, 'kind' => DismissedSuggestion::KIND_SUGGESTION],
                ['payee' => mb_substr($group->payee, 0, 255)],
            );
        }
        $done['dismissed']++;
    }

    /**
     * @param  array{categorized: int, rules: int, dismissed: int, recategorized: int, reviewed: bool}  $done
     */
    private function remember(Account $account, RememberProposal $proposal, array &$done): void
    {
        if ($this->writeRule($proposal->pattern, $proposal->category->id)) {
            $done['rules']++;
        }

        if ($proposal->waiting !== []) {
            $done['categorized'] += Transaction::query()
                ->where('account_id', $account->id)
                ->whereIn('id', $proposal->waiting)
                ->awaitingCategory()
                ->update(['category_id' => $proposal->category->id]);
        }
    }

    /**
     * @param  array{categorized: int, rules: int, dismissed: int, recategorized: int, reviewed: bool}  $done
     */
    private function refuseRule(RememberProposal $proposal, array &$done): void
    {
        DismissedSuggestion::forUser()->firstOrCreate(
            ['merchant_key' => $proposal->merchantKey, 'category_id' => $proposal->category->id, 'kind' => DismissedSuggestion::KIND_RULE],
            ['payee' => mb_substr($proposal->pattern, 0, 255)],
        );
        $done['dismissed']++;
    }

    /**
     * Append a payee rule unless one already says the same pattern. True when
     * it wrote one. The only two writers are behind something the reader
     * ticked or chose: an "always" beside Use, and Remember.
     */
    private function writeRule(string $pattern, int $categoryId): bool
    {
        $exists = CategoryRule::forUser()->get()
            ->contains(fn (CategoryRule $rule) => mb_strtolower($rule->pattern) === mb_strtolower($pattern));
        if ($exists) {
            return false;
        }

        CategoryRule::createAppended([
            'pattern' => $pattern,
            'match_field' => RuleMatchField::Payee,
            'category_id' => $categoryId,
        ]);

        return true;
    }

    /**
     * One rule pattern that every descriptor in the group contains, or null.
     *
     * RulePattern proposes patterns per descriptor and guarantees each matches
     * the row it came from; a group needs the same guarantee for *every* row,
     * so every proposal from every descriptor is checked against all of them
     * and the longest that survives wins — `SHELL OIL` for `SHELL OIL 5721`
     * and `SHELL OIL 1180`, `TRADER JOE'S` for `TRADER JOE'S #552` and
     * `Trader Joe's #101`. Every proposal is pooled, not just each
     * descriptor's best, because the best is its most specific form and two
     * descriptors of one merchant can spell that form differently. Null rather
     * than a guess when none survives, and then no rule is offered.
     *
     * @param  list<string>  $payees
     */
    private static function sharedPattern(array $payees): ?string
    {
        $payees = array_values(array_unique(array_map('trim', $payees)));
        if ($payees === [] || in_array('', $payees, true)) {
            return null;
        }

        $proposals = [];
        foreach ($payees as $payee) {
            foreach ([...RulePattern::candidates($payee), RulePattern::forPayee($payee)] as $proposal) {
                $proposals[mb_strtolower($proposal)] ??= $proposal;
            }
        }
        $proposals = array_values($proposals);
        usort($proposals, fn (string $a, string $b) => mb_strlen($b) <=> mb_strlen($a));

        foreach ($proposals as $pattern) {
            if (mb_strlen($pattern) < self::MIN_PATTERN) {
                continue;
            }
            foreach ($payees as $payee) {
                if (mb_stripos($payee, $pattern) === false) {
                    continue 2;
                }
            }

            return $pattern;
        }

        return null;
    }
}
