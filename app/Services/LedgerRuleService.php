<?php

namespace App\Services;

use App\Enums\RuleMatchField;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryRule;
use App\Models\Transaction;
use App\Support\CategoryRuleMatcher;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * A payee rule authored from the ledger: from one row in the edit dialog, or
 * from a selection in the bulk Categorize dialog (the ledger-rule rule in
 * docs/csv-import-rules.md).
 *
 * The ledger has what the import preview lacks, the account's whole history,
 * so reach() reads it to say what a pattern would claim before it is saved.
 * That is where an over-broad pattern shows itself ("2 under Pharmacy, e.g.
 * WALGREENS #1234"), the job the import preview's before-and-after diff does
 * for one file.
 *
 * A rule files rows as they arrive and **never re-files a row already filed**
 * (the suggestion-review rule's "a rule now matching an old row is offered,
 * not applied"). So the one write beyond the rule itself is filing rows still
 * *waiting* for a category, and only when asked, as Remember does.
 */
final class LedgerRuleService
{
    /** How many other categories the reach names before it stops counting them out. */
    private const ELSEWHERE_SHOWN = 3;

    /**
     * What the candidate rule would claim in this ledger, placed where it would
     * sit: last for a new rule (createAppended()), its own place for an edit,
     * since an edit never reorders. A row an earlier rule matches is that
     * rule's, which is the precedence the import preview's diff also honours.
     *
     * Transfer legs and split rows are left out: a rule never files either.
     *
     * @param  list<int>  $exclude  rows being filed into the category by the same act (the edited
     *                              row, a selection): counted as filed, never as waiting
     * @return array{matches: int, decides: int, filed: int, waiting: list<int>, elsewhere: list<array{category: string, count: int, example: string}>, elsewhere_total: int, outranked: int, outranked_by: ?array{pattern: string, category: ?string}, released: int, matches_row: ?bool, duplicate: ?array{pattern: string, category: ?string}}
     */
    public function reach(Account $account, CategoryRule $candidate, array $exclude = [], ?int $row = null): array
    {
        $rules = $this->rules($account);
        $previous = $candidate->exists ? $rules->firstWhere('id', $candidate->id) : null;

        $placed = $candidate->exists
            ? $rules->map(fn (CategoryRule $rule) => $rule->id === $candidate->id ? $candidate : $rule)
            : $rules->concat([$candidate]);
        $after = new CategoryRuleMatcher($placed->values());
        $before = new CategoryRuleMatcher($rules);
        $alone = new CategoryRuleMatcher(collect([$candidate]));

        $excluded = array_flip($exclude);
        $out = [
            'matches' => 0, 'decides' => 0, 'filed' => 0, 'waiting' => [],
            'outranked' => 0, 'released' => 0, 'matches_row' => null,
        ];
        $elsewhere = [];
        $outrankedBy = [];

        foreach ($this->rows($account) as $txn) {
            $payee = (string) $txn->payee;
            $memo = $txn->memo;
            $matched = $alone->match($payee, $memo) !== null;

            if ($row !== null && (int) $txn->id === $row) {
                $out['matches_row'] = $matched;
            }
            if ($previous !== null && ! $matched && $before->match($payee, $memo)?->id === $previous->id) {
                $out['released']++;
            }
            if (! $matched) {
                continue;
            }

            $out['matches']++;
            $holder = $after->match($payee, $memo);
            if ($holder !== $candidate) {
                $out['outranked']++;
                $outrankedBy[$holder->id] = ($outrankedBy[$holder->id] ?? 0) + 1;

                continue;
            }

            $out['decides']++;
            $category = $txn->category_id === null ? null : (int) $txn->category_id;
            // A row the same act is filing (the edited row, the selection) is
            // counted where it is about to be, so the breakdown adds up to the
            // total the reader is shown.
            if ($category === (int) $candidate->category_id || isset($excluded[(int) $txn->id])) {
                $out['filed']++;
            } elseif ($category === null) {
                $out['waiting'][] = (int) $txn->id;
            } else {
                $elsewhere[$category]['count'] = ($elsewhere[$category]['count'] ?? 0) + 1;
                $elsewhere[$category]['example'] ??= $payee;
            }
        }

        arsort($outrankedBy);
        $firstOutranker = array_key_first($outrankedBy);
        $out['outranked_by'] = $firstOutranker === null ? null : $this->describe($rules->firstWhere('id', $firstOutranker));

        uasort($elsewhere, fn (array $a, array $b) => $b['count'] <=> $a['count']);
        $names = Category::forUser()->whereIn('id', array_keys($elsewhere))->pluck('name', 'id');
        $out['elsewhere_total'] = array_sum(array_column($elsewhere, 'count'));
        $out['elsewhere'] = collect($elsewhere)
            ->take(self::ELSEWHERE_SHOWN)
            ->map(fn (array $e, int $id) => ['category' => (string) ($names[$id] ?? ''), 'count' => $e['count'], 'example' => $e['example']])
            ->values()->all();

        $duplicate = $this->duplicateOf($rules, $candidate);
        $out['duplicate'] = $duplicate === null ? null : $this->describe($duplicate);

        return $out;
    }

    /**
     * Write the rule, and file the rows still waiting that it now decides when
     * asked to. A new rule goes last (createAppended()); an edit keeps its
     * place, so narrowing a pattern never promotes it past a rule that was
     * beating it (the import preview's "an edit never reorders").
     *
     * A second rule saying the same pattern on the same field is refused rather
     * than appended, since it could never decide a row: the first one always
     * wins.
     *
     * @param  array{pattern: string, match_field: RuleMatchField, category_id: int}  $attributes
     * @param  list<int>  $exclude
     * @return array{rule: CategoryRule, created: bool, filed: int}
     */
    public function save(Account $account, array $attributes, ?CategoryRule $rule, bool $fileWaiting, array $exclude = [], string $errorKey = 'rule.pattern'): array
    {
        $candidate = $rule === null ? new CategoryRule : (clone $rule);
        $candidate->fill($attributes);

        $duplicate = $this->duplicateOf($this->rules($account), $candidate);
        if ($duplicate !== null) {
            throw ValidationException::withMessages([
                $errorKey => 'You already have a rule for “'.$duplicate->pattern.'”. Edit that one instead.',
            ]);
        }

        $created = $rule === null;
        if ($created) {
            $rule = CategoryRule::createAppended($attributes);
        } else {
            $rule->update($attributes);
        }

        $filed = 0;
        if ($fileWaiting) {
            $waiting = $this->reach($account, $rule, $exclude)['waiting'];
            if ($waiting !== []) {
                // One UPDATE, the bulk-edit rule's reasoning: category_id is not
                // a fingerprint input. awaitingCategory() again, so a row filed by
                // hand in another tab since the reach was read keeps its category.
                $filed = Transaction::query()
                    ->where('account_id', $account->id)
                    ->whereIn('id', $waiting)
                    ->awaitingCategory()
                    ->update(['category_id' => $rule->category_id]);
            }
        }

        return ['rule' => $rule, 'created' => $created, 'filed' => $filed];
    }

    /**
     * What a save says back, as a clause the caller appends to its own
     * sentence: "rule “SHELL OIL” added · filed 3 more transactions".
     *
     * @param  array{rule: CategoryRule, created: bool, filed: int}  $saved
     */
    public static function sentence(array $saved): string
    {
        $clause = 'rule “'.$saved['rule']->pattern.'” '.($saved['created'] ? 'added' : 'updated');

        if ($saved['filed'] > 0) {
            $clause .= ' · filed '.$saved['filed'].' more '.Str::plural('transaction', $saved['filed']);
        }

        return $clause;
    }

    /** @return Collection<int, CategoryRule> */
    private function rules(Account $account): Collection
    {
        return CategoryRule::query()->where('user_id', $account->user_id)
            ->with('category')->orderBy('sort_order')->orderBy('id')->get();
    }

    /** The rows a rule could ever file: no transfer leg, no split. */
    private function rows(Account $account): iterable
    {
        return $account->transactions()
            ->whereNull('transfer_id')
            ->whereDoesntHave('splits')
            ->toBase()
            ->select(['id', 'payee', 'memo', 'category_id'])
            ->orderBy('id')
            ->cursor();
    }

    /** @param  Collection<int, CategoryRule>  $rules */
    private function duplicateOf(Collection $rules, CategoryRule $candidate): ?CategoryRule
    {
        $pattern = mb_strtolower(trim((string) $candidate->pattern));

        return $rules->first(fn (CategoryRule $rule) => $rule->id !== $candidate->id
            && $rule->match_field === $candidate->match_field
            && mb_strtolower($rule->pattern) === $pattern);
    }

    /** @return array{pattern: string, category: ?string} */
    private function describe(CategoryRule $rule): array
    {
        return ['pattern' => $rule->pattern, 'category' => $rule->category?->name];
    }
}
