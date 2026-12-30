<?php

namespace App\Http\Controllers;

use App\BankSync\SuggestionReview;
use App\Models\Account;
use App\Models\DismissedSuggestion;
use App\Models\RefusedTransferPair;
use App\Services\CardPaymentPairing;
use App\Support\CurrentUser;
use Carbon\CarbonImmutable;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * The answers to a ledger's category suggestions and card-payment pairs, posted
 * by its review modal, and the Settings half that forgets a refusal. No page of its own: the
 * ledger draws the banner and the modal, Import Memory draws the list. See the
 * suggestion-review rule in docs/bank-sync-rules.md.
 */
class LedgerSuggestionController extends Controller
{
    public function store(Request $request, Account $account, SuggestionReview $review, CardPaymentPairing $pairing): RedirectResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
        // The manual run and the card payments read the ledger, not a feed, so
        // they need no bank sync; only the stored half is a bank-sync feature.
        $scan = $request->boolean('scan');
        $categories = $scan || config('finuoso.bank_sync.enabled');
        abort_unless($categories || $request->has('payments'), 404);

        $ownCategory = Rule::exists('categories', 'id')->where('user_id', CurrentUser::id());
        $validated = $request->validate([
            // A review holding only "Filed automatically" lines posts no
            // groups; saving it still records that it was looked at.
            'groups' => ['required_without_all:reviewed_through,payments', 'array', 'max:1000'],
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
            'payments' => ['sometimes', 'array', 'max:2000'],
            'payments.*.action' => ['required', Rule::in(SuggestionReview::ANSWERS)],
        ]);

        // First, so a row that turns out to be half of a payment is a transfer
        // by the time the category answers look for uncategorized ones.
        $paired = $pairing->apply($account, $validated['payments'] ?? []);

        $done = $paired + (! $categories ? self::NOTHING_FILED : $review->apply(
            $account,
            $validated['groups'] ?? [],
            $scan,
            $validated['filed'] ?? [],
            isset($validated['reviewed_through']) ? CarbonImmutable::parse($validated['reviewed_through']) : null,
            $scan ? ($validated['remember'] ?? []) : [],
        ));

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

    private const NOTHING_FILED = ['categorized' => 0, 'rules' => 0, 'dismissed' => 0, 'recategorized' => 0, 'reviewed' => false];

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

    public function destroyPair(RefusedTransferPair $pair): RedirectResponse
    {
        abort_unless($pair->user_id === CurrentUser::id(), 404);

        $pair->delete();

        return redirect()->route('settings.import-mappings')
            ->with('status', 'Forgotten. Those two can be offered as one payment again.');
    }

    /**
     * @param  array{linked: int, refused: int, categorized: int, rules: int, dismissed: int, recategorized: int, reviewed: bool}  $done
     */
    private static function message(array $done): string
    {
        $parts = array_filter([
            $done['linked'] > 0 ? 'linked '.$done['linked'].' card '.Str::plural('payment', $done['linked']) : null,
            $done['refused'] > 0 ? 'kept '.$done['refused'].' '.Str::plural('pair', $done['refused']).' separate' : null,
            $done['categorized'] > 0 ? 'categorized '.$done['categorized'].' '.Str::plural('transaction', $done['categorized']) : null,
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
