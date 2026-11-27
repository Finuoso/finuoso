<?php

namespace App\Http\Controllers;

use App\BankSync\SuggestionReview;
use App\Models\Account;
use App\Models\DismissedSuggestion;
use App\Support\CurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The answers to a ledger's category suggestions, posted by its review modal,
 * and the Settings half that forgets a dismissal. No page of its own: the
 * ledger draws the banner and the modal, Import Memory draws the list. See the
 * suggestion-review rule in docs/bank-sync-rules.md.
 */
class LedgerSuggestionController extends Controller
{
    public function store(Request $request, Account $account, SuggestionReview $review): RedirectResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
        // The manual run reads the ledger, not a feed, so it needs no bank
        // sync; only the stored half is a bank-sync feature.
        $scan = $request->boolean('scan');
        abort_unless($scan || config('finuoso.bank_sync.enabled'), 404);

        $ownCategory = Rule::exists('categories', 'id')->where('user_id', CurrentUser::id());
        $validated = $request->validate([
            // A review holding only "Filed automatically" lines posts no
            // groups; saving it still records that it was looked at.
            'groups' => ['required_without:reviewed_through', 'array', 'max:1000'],
            'groups.*.action' => ['required', Rule::in(SuggestionReview::ANSWERS)],
            'groups.*.always' => ['sometimes', 'boolean'],
            // "Change…": file the group under one of the owner's own categories
            // instead. Another user's id is refused, not ignored.
            'groups.*.category_id' => ['sometimes', 'nullable', 'integer', $ownCategory],
            'filed' => ['sometimes', 'array', 'max:1000'],
            'filed.*.category_id' => ['sometimes', 'nullable', 'integer', $ownCategory],
            // When the review was drawn, which is where the checkpoint moves to.
            'reviewed_through' => ['sometimes', 'date'],
            // "Remember these?": only drawn by the manual run, so only read with it.
            'remember' => ['sometimes', 'array', 'max:100'],
            'remember.*.action' => ['required', Rule::in(SuggestionReview::ANSWERS)],
        ]);

        $done = $review->apply(
            $account,
            $validated['groups'] ?? [],
            $scan,
            $validated['filed'] ?? [],
            isset($validated['reviewed_through']) ? CarbonImmutable::parse($validated['reviewed_through']) : null,
            $scan ? ($validated['remember'] ?? []) : [],
        );

        // Back, not the bare ledger route: the review is opened from a
        // filtered or paged ledger and should land where it was opened — less
        // the ?categorize that opened it, or the landing would run it again.
        return redirect()->to(self::withoutRun(url()->previous(), route('ledger.index', $account)))
            ->with('status', self::message($done));
    }

    /** The ledger address the review was opened from, minus its run flag. */
    private static function withoutRun(string $previous, string $fallback): string
    {
        $parts = parse_url($previous);
        if ($parts === false || ! isset($parts['path'])) {
            return $fallback;
        }
        parse_str($parts['query'] ?? '', $query);
        unset($query[self::RUN]);
        $base = strtok($previous, '?');

        return $query === [] ? $base : $base.'?'.http_build_query($query);
    }

    /** The ledger query flag that runs the review and opens it. */
    public const RUN = 'categorize';

    public function destroy(DismissedSuggestion $dismissal): RedirectResponse
    {
        abort_unless($dismissal->user_id === CurrentUser::id(), 404);

        $dismissal->delete();

        return redirect()->route('settings.import-mappings')
            ->with('status', $dismissal->kind === DismissedSuggestion::KIND_RULE
                ? 'Forgotten. "'.$dismissal->payee.'" can be offered as a rule again.'
                : 'Forgotten. "'.$dismissal->payee.'" can be suggested that category again.');
    }

    /**
     * @param  array{categorized: int, rules: int, dismissed: int, recategorized: int, reviewed: bool}  $done
     */
    private static function message(array $done): string
    {
        $parts = array_filter([
            $done['categorized'] > 0 ? 'Categorized '.$done['categorized'].' '.Str::plural('transaction', $done['categorized']) : null,
            $done['recategorized'] > 0 ? 'moved '.$done['recategorized'].' '.Str::plural('transaction', $done['recategorized']) : null,
            $done['rules'] > 0 ? 'added '.$done['rules'].' '.Str::plural('rule', $done['rules']) : null,
            $done['dismissed'] > 0 ? 'dismissed '.$done['dismissed'].' '.Str::plural('suggestion', $done['dismissed']) : null,
        ]);

        if ($parts === []) {
            return $done['reviewed'] ? 'Marked as reviewed.' : 'Nothing changed.';
        }

        return Str::ucfirst(implode(' · ', $parts)).'.';
    }
}
