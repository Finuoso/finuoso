{{-- The review behind the ledger's suggestion banner: one line per merchant, each
     answered Use / Not now / Never, and nothing written until the form is saved.
     A data-modal-form like every other posting dialog here, so a refusal lands in
     the open dialog and success reloads the ledger where it was.

     Each line's "Change category…" picker is empty here and filled in the browser
     from the transaction modal's own picker by ledger-review.js — a further
     category-options render on this page would be another copy of every grouped
     label, which CategoryOptionsTest counts exactly (the split editor and the bulk
     bar clone for the same reason). It stays disabled, and so unposted, until it
     is opened.

     See the suggestion-review rule in docs/bank-sync-rules.md. --}}
{{-- $reviewRun is the manual run (the header's Review categories link): the lines
     then cover every uncategorized row, not only synced ones, the dialog opens by
     itself, and the form says so with `scan` so its answers are matched against the
     same groups. --}}
<div class="modal fade" id="suggestionsModal" tabindex="-1" aria-labelledby="suggestionsTitle" aria-hidden="true"
     @if ($reviewRun) data-auto-open @endif>
    @php($noCategoryLines = $suggestionGroups->isEmpty() && $autoFiled->isEmpty() && $proposals->isEmpty())
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <form class="modal-content" method="post" data-modal-form id="suggestionsForm"
              action="{{ route('ledger.suggestions', $account) }}">
            @csrf
            @if ($reviewRun)
                <input type="hidden" name="scan" value="1">
            @endif
            <div class="modal-header">
                <h5 class="modal-title" id="suggestionsTitle">{{ $reviewRun ? 'Review categories' : ($noCategoryLines ? 'Card payments' : 'Category suggestions') }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            {{-- When this review was drawn: saving it moves the ledger's review checkpoint
                 here, so a row a sync files while the dialog is open waits for the next. --}}
            <input type="hidden" name="reviewed_through" value="{{ now()->toIso8601String() }}">
            <div class="modal-body">
                {{-- One payment, two rows: the card-payment rule in docs/transfer-rules.md. A line
                     that would clear a category waits for the reader to choose it. --}}
                @if ($payments->isNotEmpty())
                    @unless ($noCategoryLines && ! $reviewRun)
                        <h6 class="mb-2">Card payments</h6>
                    @endunless
                    <p class="text-body-secondary">
                        Each of these looks like one payment recorded in two accounts.
                        <strong>Same payment</strong> links the two as a transfer. Dates and names stay as they are.
                    </p>
                    <ul @class(['list-group list-group-flush suggestion-list', 'mb-4' => ! $noCategoryLines || $reviewRun])>
                        @foreach ($payments as $payment)
                            <li class="list-group-item px-0 suggestion-group" data-payment-group>
                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                    <div class="suggestion-what">
                                        <div class="fw-semibold"><x-money :amount="$payment->in->amount" />
                                            from {{ $payment->out->account->name }} to {{ $payment->in->account->name }}</div>
                                        @foreach ([$payment->out, $payment->in] as $side)
                                            <div class="small text-body-secondary text-break">{{ $side->account->name }}: {{ $side->payee }}, {{ $side->date->format('M j, Y') }}</div>
                                        @endforeach
                                    </div>
                                    <div class="btn-group btn-group-sm flex-shrink-0" role="group"
                                         aria-label="Is {{ $payment->out->payee }} the same payment as {{ $payment->in->payee }}?">
                                        @foreach ([\App\BankSync\SuggestionReview::USE => 'Same payment', \App\BankSync\SuggestionReview::SKIP => 'Not now', \App\BankSync\SuggestionReview::DISMISS => 'Never'] as $value => $label)
                                            <input type="radio" class="btn-check" autocomplete="off"
                                                   name="payments[{{ $payment->token }}][action]" value="{{ $value }}"
                                                   id="payment-{{ $payment->token }}-{{ $value }}"
                                                   @checked($value === ($payment->cleared() ? \App\BankSync\SuggestionReview::SKIP : \App\BankSync\SuggestionReview::USE))>
                                            <label class="btn {{ $loop->first ? 'btn-outline-primary' : 'btn-outline-secondary' }}" for="payment-{{ $payment->token }}-{{ $value }}">{{ $label }}</label>
                                        @endforeach
                                    </div>
                                </div>
                                @if ($payment->clearsBoth())
                                    <div class="small">Linking clears {{ $payment->cleared()->name }} from both, since the two cancel out.</div>
                                @elseif ($payment->cleared())
                                    <div class="small">Linking clears {{ $payment->cleared()->name }} from the {{ $payment->in->account->name }} side{{ $payment->kept() ? ' and keeps '.$payment->kept()->name.' on the other' : '' }}.</div>
                                @endif
                                <div class="small text-body-secondary mt-1 d-none" data-suggestion-never>
                                    Finuoso will not offer these two again. Settings → Import Memory can undo that.
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
                @if ($reviewRun && $noCategoryLines)
                    <p class="mb-0" data-review-empty>
                        Nothing to suggest. Finuoso looked again at the
                        {{ $awaitingCategory }} uncategorized {{ Str::plural('transaction', $awaitingCategory) }}
                        in this ledger and has no category to offer for any of them yet.
                    </p>
                @elseif ($suggestionGroups->isEmpty())
                    @if ($reviewRun)
                        <p class="text-body-secondary" data-review-empty>
                            Nothing to suggest for the {{ $awaitingCategory }} uncategorized
                            {{ Str::plural('transaction', $awaitingCategory) }} in this ledger.
                        </p>
                    @endif
                @else
                    @if ($autoFiled->isNotEmpty() || $payments->isNotEmpty())
                        <h6 class="mb-2">Suggestions</h6>
                    @endif
                    <p class="text-body-secondary">
                        @if ($reviewRun)
                            Finuoso looked again at every uncategorized transaction in this ledger,
                            imported and entered by hand as well as synced.
                        @else
                            These came from your bank with no category.
                        @endif
                        Each line is one payee and the
                        category Finuoso would file it under. Nothing changes until you save, and a
                        line left on <strong>Not now</strong> is asked about again next time. To file
                        a payee somewhere else, choose <strong>Change category</strong> on its line.
                    </p>
                @endif
                <ul class="list-group list-group-flush suggestion-list">
                    @foreach ($suggestionGroups as $group)
                        <li class="list-group-item px-0 suggestion-group" data-suggestion-group>
                            <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                <div class="suggestion-what">
                                    <div>
                                        <span class="fw-semibold text-break">{{ $group->payee }}</span>
                                        <span class="text-body-secondary" aria-hidden="true">&rarr;</span>
                                        <span class="visually-hidden">suggested category</span>
                                        <span class="fw-semibold">{{ $group->category->name }}</span>
                                    </div>
                                    <div class="small text-body-secondary">
                                        {{ $group->count }} {{ Str::plural('transaction', $group->count) }}
                                        &middot; <x-money :amount="$group->total" />
                                        &middot; {{ $group->count === 1 ? 'on' : 'latest' }} {{ $group->latest->format('M j, Y') }}
                                        &middot; {{ $group->reason() }}
                                    </div>
                                </div>
                                <div class="btn-group btn-group-sm flex-shrink-0" role="group"
                                     aria-label="What to do with {{ $group->payee }}">
                                    <input type="radio" class="btn-check" autocomplete="off" checked
                                           name="groups[{{ $group->token }}][action]" value="{{ \App\BankSync\SuggestionReview::USE }}"
                                           id="suggest-{{ $group->token }}-use">
                                    <label class="btn btn-outline-primary" for="suggest-{{ $group->token }}-use">Use</label>
                                    <input type="radio" class="btn-check" autocomplete="off"
                                           name="groups[{{ $group->token }}][action]" value="{{ \App\BankSync\SuggestionReview::SKIP }}"
                                           id="suggest-{{ $group->token }}-skip">
                                    <label class="btn btn-outline-secondary" for="suggest-{{ $group->token }}-skip">Not now</label>
                                    <input type="radio" class="btn-check" autocomplete="off"
                                           name="groups[{{ $group->token }}][action]" value="{{ \App\BankSync\SuggestionReview::DISMISS }}"
                                           id="suggest-{{ $group->token }}-dismiss">
                                    <label class="btn btn-outline-secondary" for="suggest-{{ $group->token }}-dismiss">Never</label>
                                </div>
                            </div>
                            {{-- Offered only where one pattern is in every descriptor of the
                                 group; ticked to begin with only when the reader's own history
                                 made the suggestion. A disabled box is not posted, so the
                                 server reads "always" only beside Use either way. --}}
                            @if ($group->pattern !== null)
                                <div class="form-check small mt-1" data-suggestion-always>
                                    <input type="checkbox" class="form-check-input" value="1"
                                           name="groups[{{ $group->token }}][always]"
                                           id="suggest-{{ $group->token }}-always" @checked($group->alwaysByDefault())>
                                    <label class="form-check-label" for="suggest-{{ $group->token }}-always">
                                        From now on, file any payee containing
                                        <span class="fw-semibold text-break">{{ $group->pattern }}</span>
                                        under <span data-suggestion-always-category>{{ $group->category->name }}</span>
                                        @if ($group->waitingIds !== [])
                                            <span class="d-block text-body-secondary">Also files {{ count($group->waitingIds) }}
                                                other uncategorized {{ Str::plural('transaction', count($group->waitingIds)) }} it matches in this account.</span>
                                        @endif
                                    </label>
                                </div>
                            @endif
                            <div class="small mt-1" data-suggestion-change>
                                <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-suggestion-change-open>
                                    Change category&hellip;
                                </button>
                                <div class="d-none mt-1" data-suggestion-change-field>
                                    <label class="form-label small mb-1" for="suggest-{{ $group->token }}-category">
                                        File {{ $group->count === 1 ? 'it' : 'them' }} under
                                    </label>
                                    <select class="form-select form-select-sm" disabled
                                            id="suggest-{{ $group->token }}-category"
                                            name="groups[{{ $group->token }}][category_id]"
                                            data-suggestion-category data-category-picker data-suggested="{{ $group->category->id }}"></select>
                                </div>
                            </div>
                            <div class="small text-body-secondary mt-1 d-none" data-suggestion-never>
                                {{ $group->merchantKey !== ''
                                    ? 'Finuoso will stop suggesting '.$group->category->name.' for this payee. Settings → Import Memory can undo that.'
                                    : 'This suggestion is dropped; the '.Str::plural('transaction', $group->count).' '.($group->count === 1 ? 'stays' : 'stay').' uncategorized.' }}
                            </div>
                        </li>
                    @endforeach
                </ul>

                {{-- Habits worth a rule: a merchant this ledger has filed under one category,
                     by hand or by a file, three or more times over two or more months, that no
                     rule holds. Only the manual run finds them. Each line starts on Not now —
                     Remember writes a rule, and a rule is only ever written when asked for.
                     Never refuses the rule and not the category: the payee can still be
                     suggested there. See the remember-proposals half of the suggestion-review
                     rule. --}}
                @if ($proposals->isNotEmpty())
                    <h6 @class(['mb-2', 'mt-4' => $suggestionGroups->isNotEmpty() || $reviewRun]) data-remember-heading>
                        Remember these?
                    </h6>
                    <p class="text-body-secondary small">
                        You have filed each of these payees under the same category every time.
                        <strong>Remember</strong> makes a payee rule, so the next one is filed as it
                        arrives, and files any still waiting here.
                    </p>
                    <ul class="list-group list-group-flush suggestion-list">
                        @foreach ($proposals as $proposal)
                            <li class="list-group-item px-0 suggestion-group" data-remember-group>
                                <div class="d-flex flex-wrap justify-content-between align-items-start gap-2">
                                    <div class="suggestion-what">
                                        <div>
                                            <span class="fw-semibold text-break">{{ $proposal->pattern }}</span>
                                            <span class="text-body-secondary" aria-hidden="true">&rarr;</span>
                                            <span class="visually-hidden">always filed under</span>
                                            <span class="fw-semibold">{{ $proposal->category->name }}</span>
                                        </div>
                                        <div class="small text-body-secondary">
                                            Filed here {{ $proposal->filed }} times over {{ $proposal->months }} months
                                            &middot; latest {{ $proposal->latest->format('M j, Y') }}
                                            @if ($proposal->waiting !== [])
                                                &middot; {{ count($proposal->waiting) }} still waiting
                                            @endif
                                        </div>
                                    </div>
                                    <div class="btn-group btn-group-sm flex-shrink-0" role="group"
                                         aria-label="Remember {{ $proposal->pattern }}?">
                                        <input type="radio" class="btn-check" autocomplete="off"
                                               name="remember[{{ $proposal->token }}][action]" value="{{ \App\BankSync\SuggestionReview::USE }}"
                                               id="remember-{{ $proposal->token }}-use">
                                        <label class="btn btn-outline-primary" for="remember-{{ $proposal->token }}-use">Remember</label>
                                        <input type="radio" class="btn-check" autocomplete="off" checked
                                               name="remember[{{ $proposal->token }}][action]" value="{{ \App\BankSync\SuggestionReview::SKIP }}"
                                               id="remember-{{ $proposal->token }}-skip">
                                        <label class="btn btn-outline-secondary" for="remember-{{ $proposal->token }}-skip">Not now</label>
                                        <input type="radio" class="btn-check" autocomplete="off"
                                               name="remember[{{ $proposal->token }}][action]" value="{{ \App\BankSync\SuggestionReview::DISMISS }}"
                                               id="remember-{{ $proposal->token }}-dismiss">
                                        <label class="btn btn-outline-secondary" for="remember-{{ $proposal->token }}-dismiss">Never</label>
                                    </div>
                                </div>
                                <div class="small text-body-secondary mt-1 d-none" data-suggestion-never>
                                    Finuoso will stop offering this rule. It can still suggest
                                    {{ $proposal->category->name }} for this payee, and Settings → Import Memory can undo it.
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif

                {{-- What a sync filed by itself — the bank's own category name, or one of the
                     reader's rules — since this ledger was last reviewed. Left as it is unless
                     changed; saving the review is what marks them seen. No rule tick here: a
                     rule that filed something wrongly is fixed in Import Memory, not by
                     stacking a second one under it. --}}
                @if ($autoFiled->isNotEmpty())
                    <h6 @class(['mb-2', 'mt-4' => $suggestionGroups->isNotEmpty() || $reviewRun]) data-filed-heading>
                        Filed automatically{{ $account->categories_reviewed_at ? ' since you last looked, '.App\Support\UserClock::local($account->categories_reviewed_at)->format('M j') : '' }}
                    </h6>
                    <p class="text-body-secondary small">
                        Your bank sync filed these by itself. Each stays where it is unless you change
                        it, and saving marks them as seen.
                    </p>
                    <ul class="list-group list-group-flush suggestion-list">
                        @foreach ($autoFiled as $filed)
                            <li class="list-group-item px-0 suggestion-group" data-filed-group>
                                <div>
                                    <span class="fw-semibold text-break">{{ $filed->payee }}</span>
                                    <span class="text-body-secondary" aria-hidden="true">&rarr;</span>
                                    <span class="visually-hidden">filed under</span>
                                    <span class="fw-semibold">{{ $filed->category->name }}</span>
                                </div>
                                <div class="small text-body-secondary">
                                    {{ $filed->count }} {{ Str::plural('transaction', $filed->count) }}
                                    &middot; <x-money :amount="$filed->total" />
                                    &middot; {{ $filed->count === 1 ? 'on' : 'latest' }} {{ $filed->latest->format('M j, Y') }}
                                    &middot; {{ $filed->reason() }}
                                </div>
                                <div class="small mt-1" data-suggestion-change>
                                    <button type="button" class="btn btn-link btn-sm p-0 align-baseline" data-suggestion-change-open>
                                        Change category&hellip;
                                    </button>
                                    <div class="d-none mt-1" data-suggestion-change-field>
                                        <label class="form-label small mb-1" for="filed-{{ $filed->token }}-category">
                                            Move {{ $filed->count === 1 ? 'it' : 'them' }} to
                                        </label>
                                        <select class="form-select form-select-sm" disabled
                                                id="filed-{{ $filed->token }}-category"
                                                name="filed[{{ $filed->token }}][category_id]"
                                                data-suggestion-category data-category-picker data-suggested="{{ $filed->category->id }}"></select>
                                    </div>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </div>
            <div class="modal-footer">
                @if ($noCategoryLines && $payments->isEmpty())
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
                @else
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary">{{ $suggestionGroups->isEmpty() && $proposals->isEmpty() && $payments->isEmpty() ? 'Mark as seen' : 'Save' }}</button>
                @endif
            </div>
        </form>
    </div>
</div>
