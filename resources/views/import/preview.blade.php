@extends('layouts.app')

@section('title', 'Finuoso: Import Preview')

@section('content')
<x-page-header title="Import Preview">
    <p class="lead">{{ $rowCount }} {{ Str::plural('row', $rowCount) }} found for
        <strong>{{ $account->name }}</strong>. Map the columns, review, then import.</p>
</x-page-header>

<x-flash-errors />

@include('import._layout-banner')

{{-- Step 1: column mapping --}}
<div class="card mb-4">
    <div class="card-header d-flex justify-content-between align-items-center">
        <span>Column Mapping
            @if ($remembered !== null && ! $remembered->isBorrowed())
                <span class="fw-normal text-body-secondary">(using the column layout you saved)</span>
            @endif
        </span>
        @if ($mappingCollapsed)
            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="collapse"
                    data-bs-target="#columnMappingBody" aria-expanded="false" aria-controls="columnMappingBody">
                Edit Mapping
            </button>
        @endif
    </div>
    <div class="card-body collapse{{ $mappingCollapsed ? '' : ' show' }}" id="columnMappingBody">
        {{-- The remembered mapping arrives as data attributes rather than as
             arguments to importMapping(), because Alpine's CSP build evaluates a
             component *name* and nothing else — a call with arguments is an
             expression. init() reads them off $el before any child x-model binds,
             which is safe: Alpine defers directive handlers and flushes the root's
             before the children's. --}}
        <form method="post" action="{{ route('import.preview', $account) }}"
              x-data="importMapping"
              data-amount="{{ $mapping['amount'] ?? '' }}"
              data-debit="{{ $mapping['debit'] ?? '' }}"
              data-credit="{{ $mapping['credit'] ?? '' }}">
            @csrf
            <input type="hidden" name="token" value="{{ $token }}">
            <div class="row row-cols-2 row-cols-md-4 g-2 align-items-end">
                @foreach (['date' => 'Date', 'payee' => 'Payee', 'memo' => 'Memo', 'category' => 'Category', 'amount' => 'Amount', 'debit' => 'Debit', 'credit' => 'Credit'] as $field => $label)
                    <div class="col">
                        <label class="form-label fw-bold mb-1" for="map-{{ $field }}">{{ $label }}
                            @if (in_array($field, ['memo', 'category']))
                                <span class="text-muted fw-normal small">(opt.)</span>
                            @endif
                        </label>
                        <select class="form-select form-select-sm" id="map-{{ $field }}" name="mapping[{{ $field }}]"
                                @if ($field === 'amount') x-model="amount" x-bind:disabled="amountDisabled" x-on:change="pickAmount"
                                @elseif (in_array($field, ['debit', 'credit'])) x-model="{{ $field }}" x-bind:disabled="splitDisabled" @endif>
                            <option value="">—</option>
                            @foreach ($headers as $index => $header)
                                <option value="{{ $index }}" @selected(($mapping[$field] ?? null) === $index)>{{ $header }}</option>
                            @endforeach
                        </select>
                    </div>
                @endforeach
            </div>
            <div class="d-flex justify-content-between align-items-center mt-3">
                {{-- Disabled in Debit/Credit mode, where the columns already say which
                     way each amount goes and a flip has nothing left to mean — it was
                     inert there but still tickable, so a user could set it, watch it
                     survive preview and commit, and have it change nothing. A disabled
                     checkbox does not submit, which ImportController reads as false:
                     exactly right, and the box re-renders from the server on the next
                     Apply Mapping, so the state self-corrects in one round trip. Unlike
                     the selects above it needs no blanking first, since "absent" and
                     "unchecked" already mean the same thing. --}}
                <div class="d-flex flex-wrap gap-3">
                    <div class="form-check">
                        <input class="form-check-input" type="checkbox" id="mapFlip" name="mapping[flip]" value="1"
                               x-bind:disabled="amountDisabled"
                               @checked(! empty($mapping['flip']))>
                        <label class="form-check-label" for="mapFlip">
                            Amounts are positive for money out (flip signs)</label>
                    </div>
                    @if ($preview !== null)
                        {{-- form= reaches the commit form below, which this card sits
                             outside of — the once[] opt-outs' own trick. It rides the
                             commit rather than this form because a mapping is only worth
                             remembering once it has actually imported something, the same
                             rule an alias follows. Gated on a preview existing at all,
                             since without one there is no commitForm for it to reach.
                             Re-defaults to checked after an Apply Mapping round trip,
                             which the import checkboxes get away with for the same
                             reason: checked is the answer that costs nothing to repeat. --}}
                        <div class="form-check">
                            <input class="form-check-input" type="checkbox" id="rememberLayout" value="1"
                                   form="commitForm" name="remember_layout" checked>
                            <label class="form-check-label" for="rememberLayout">
                                Remember this layout for {{ $account->name }}</label>
                        </div>
                    @endif
                </div>
                <button type="submit" class="btn btn-outline-primary">Apply Mapping</button>
            </div>
            <div class="form-text mt-2">Every row needs an amount — from either a single signed
                <em>Amount</em> column <strong>or</strong> separate <em>Debit</em> (money out) and
                <em>Credit</em> (money in) columns, not both.</div>
        </form>
    </div>
</div>

@if ($preview === null)
    <div class="alert alert-info text-center">
        Map at least a Date and Payee column plus an Amount (or Debit/Credit) column to preview rows.
    </div>
@else
{{-- One JSON attribute rather than arguments to importCategories(): Alpine's
     CSP build evaluates a component *name*, so a call is not something its
     evaluator can run. Blade escapes the attribute and the browser decodes it,
     which is why @json is right here and Js::from — a *JavaScript* literal — is
     not. --}}
<div x-data="importCategories"
     data-config="{{ json_encode([
        'storeUrl' => route('categories.store'),
        'headings' => collect(App\Enums\CashFlow::cases())->mapWithKeys(fn ($c) => [$c->value => $c->sectionHeading()]),
        'separator' => config('finuoso.category_option_separator'),
        'sort' => App\Support\CurrentUser::categorySort()->value,
        'ruleUrl' => route('import.rule', $account),
        'token' => $token,
        'mapping' => $mapping,
     ]) }}">

    {{-- Recognized the merchant, but the label it answers in points at none of
         this user's categories. Distinct from an unknown merchant, and fixable
         *here* since 2026-09 rather than on a standing card in Settings — which
         is what let that card be retired. Mapping a label at the moment it is
         seen to matter is also what makes commit's alias honest: an alias
         resolves silently ever after, so the user has to have been shown the
         word they are agreeing to.

         Excludes any row the file already gave its own category name, resolved
         or not — see the precedence note in ImportController::unmappedLabels().
         That row belongs to "Categories Found in File" below and only there, so
         the two cards can never fan out to the same row and silently overwrite
         one another.

         Shaped like "Categories Found in File" below deliberately — same job,
         different vocabulary, same New… and row-popover affordances — and it
         sits outside the commit form for the same reason that one does,
         reaching it with form="commitForm". --}}
    @if (count($unmappedLabels))
        <div class="card mb-4">
            <div class="card-header">Recognized, but not mapped to your categories</div>
            <div class="card-body">
                <p class="text-body-secondary">
                    Finuoso knew these merchants but has nothing of yours to file them under.
                    Choose a category and it will be remembered for next time — leave one blank
                    and those rows simply import uncategorized.
                </p>
                <div class="row row-cols-1 row-cols-md-3 g-3">
                    @foreach ($unmappedLabels as $label => $entry)
                        <div class="col">
                            <label class="form-label fw-bold mb-1 d-block text-truncate"
                                   for="label-{{ Str::slug($label) }}">
                                {{ $label }}
                                &middot;
                                @include('import._affected-rows-popover', ['payees' => $entry['payees'], 'count' => $entry['count']])
                            </label>
                            <div class="d-flex gap-2">
                                <select data-category-picker class="form-select form-select-sm" form="commitForm"
                                        id="label-{{ Str::slug($label) }}" name="labels[{{ $label }}]"
                                        data-label="{{ $label }}" x-on:change="fanOutLabel"
                                        aria-label="Category for merchants recognized as {{ $label }}">
                                    <x-category-options :categories="$categories" placeholder="— Uncategorized —" />
                                </select>
                                <button type="button" class="btn btn-sm btn-outline-primary text-nowrap"
                                        data-bs-toggle="modal" data-bs-target="#newCategoryModal"
                                        data-cat-key="{{ $label }}" data-cat-name="{{ $label }}"
                                        data-cat-kind="label">New…</button>
                            </div>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    @endif

    {{-- Step 2: map the category names found in the file --}}
    @if (count($distinctCategories))
        <div class="card mb-4">
            <div class="card-header">Categories Found in File</div>
            <div class="card-body">
                <div class="row row-cols-1 row-cols-md-3 g-3">
                    @foreach ($distinctCategories as $key => $entry)
                        <div class="col">
                            <label class="form-label fw-bold mb-1 d-block text-truncate">
                                {{ $entry['name'] }}
                                @if ($entry['category_id'] === null && $entry['suggested_id'])
                                    <span class="badge text-bg-warning ms-1">Suggested</span>
                                @endif
                                &middot;
                                @include('import._affected-rows-popover', ['payees' => $entry['payees'], 'count' => $entry['count']])
                            </label>
                            <div class="d-flex gap-2">
                                <select data-category-picker class="form-select form-select-sm" data-distinct data-cat-key="{{ $key }}"
                                        x-on:change="fanOut" aria-label="Category for {{ $entry['name'] }}">
                                    <x-category-options :categories="$categories"
                                                       :selected="$entry['category_id'] ?? $entry['suggested_id']"
                                                       placeholder="— Uncategorized —" />
                                </select>
                                @if ($entry['category_id'] === null)
                                    <button type="button" class="btn btn-sm btn-outline-primary text-nowrap"
                                            data-bs-toggle="modal" data-bs-target="#newCategoryModal"
                                            data-cat-key="{{ $key }}" data-cat-name="{{ $entry['name'] }}"
                                            data-cat-kind="category">New…</button>
                                @endif
                            </div>
                            @if ($entry['category_id'] === null)
                                {{-- Only an unresolved name can become an alias, so the opt-out
                                     is only meaningful here. form= reaches the commit form below,
                                     which this card sits outside of. --}}
                                <div class="form-check form-check-inline mt-1">
                                    <input class="form-check-input" type="checkbox" value="1" form="commitForm"
                                           id="once-{{ $entry['once_key'] }}" name="once[{{ $entry['once_key'] }}]">
                                    <label class="form-check-label small text-muted" for="once-{{ $entry['once_key'] }}">
                                        just this once
                                    </label>
                                </div>
                            @endif
                        </div>
                    @endforeach
                </div>
                <div class="form-text mt-2">Choosing a category here updates every row with that name below.</div>
            </div>
        </div>
    @endif

    {{-- What a just-authored rule did. A rule match is deliberately unbadged on
         the rows themselves, so the count is where the fan-out is reported. --}}
    <div class="alert alert-success" x-show="ruleStatus" x-cloak role="status">
        <div class="d-flex justify-content-between align-items-center">
            <span x-text="ruleStatus"></span>
            <button type="button" class="btn-close" aria-label="Dismiss" x-on:click="dismissRuleStatus"></button>
        </div>
    </div>

    {{-- Step 3: row review + commit --}}
    <form method="post" action="{{ route('import.commit', $account) }}" id="commitForm" x-on:change="countOpeningRows">
        @csrf
        <input type="hidden" name="token" value="{{ $token }}">
        @foreach ($mapping as $field => $value)
            <input type="hidden" name="mapping[{{ $field }}]" value="{{ $field === 'flip' ? 1 : $value }}">
        @endforeach

        {{-- The opening-balance rule, said before it is applied. Drawn when any row
             is inside the starting balance; how many of the *checked* ones are, and
             whether to show it at all, follows the ticks (import-preview.js). --}}
        @if (collect($preview)->contains(fn ($row) => $row['error'] === null && App\BankSync\OpeningBalance::covers($account, $row['date'])))
            <div class="alert alert-info" x-show="coversOpeningRows" data-opening-note>
                Rows dated on or before {{ $account->balanceStatedOn()->format('M j, Y') }} are already counted in
                this ledger's starting balance, so importing them leaves today's balance the same.
                <span x-text="openingCoverage"></span>
            </div>
        @endif

        <div class="card mb-4">
            <div class="card-header d-flex justify-content-between align-items-center">
                Rows
                <span class="text-muted small">
                    {{ collect($preview)->where('duplicate', true)->count() }} likely ·
                    {{ collect($preview)->where('possible_duplicate', true)->count() }} possible
                    {{ Str::plural('duplicate', collect($preview)->where('duplicate', true)->count() + collect($preview)->where('possible_duplicate', true)->count()) }} unchecked
                </span>
            </div>
            <div class="card-body p-0">
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0 align-middle import-preview-table">
                        <thead>
                            <tr>
                                <th class="text-center">Import</th>
                                <th>Date</th>
                                <th>Payee</th>
                                <th>Memo</th>
                                <th class="text-end">Amount</th>
                                <th>Category</th>
                                <th>Status</th>
                            </tr>
                        </thead>
                        <tbody>
                            @foreach ($preview as $row)
                                <tr @class(['table-warning' => $row['duplicate'] || $row['possible_duplicate'], 'table-danger' => $row['error'] !== null])>
                                    <td class="text-center">
                                        <input type="checkbox" class="form-check-input"
                                               name="rows[{{ $row['row'] }}][import]" value="1"
                                               @checked($row['error'] === null && ! $row['duplicate'] && ! $row['possible_duplicate'])
                                               @disabled($row['error'] !== null)
                                               @if ($row['error'] === null && App\BankSync\OpeningBalance::covers($account, $row['date'])) data-in-opening @endif
                                               aria-label="Import row {{ $row['row'] + 1 }}">
                                    </td>
                                    <td class="text-nowrap">{{ $row['date'] ?? '—' }}</td>
                                    <td>{{ $row['payee'] !== '' ? $row['payee'] : '—' }}</td>
                                    <td class="text-muted">{{ $row['memo'] }}</td>
                                    <td class="text-end font-monospace {{ ($row['amount'] ?? 0) < 0 ? '' : 'text-success' }}">
                                        {{ $row['amount'] !== null ? number_format($row['amount'], 2) : '—' }}
                                    </td>
                                    <td>
                                        @if ($row['error'] === null)
                                            {{-- Selected the same way the distinct card above is —
                                                 resolved id, else the suggestion. The card's choice only
                                                 fans out on `change`, so a row left at $row['category_id']
                                                 would sit on Uncategorized while the card overhead showed
                                                 a suggestion, and committing would import it uncategorized
                                                 unless the user happened to toggle the card off and back. --}}
                                            <div class="d-flex gap-1 align-items-center import-row-category">
                                                <select data-category-picker class="form-select form-select-sm" name="rows[{{ $row['row'] }}][category_id]"
                                                        data-cat-key="{{ Str::lower($row['category_name'] ?? '') }}"
                                                        {{-- Only when the file gave this row no category name of its
                                                             own — see the precedence note in
                                                             ImportController::unmappedLabels() — so a row already
                                                             claimed by "Categories Found in File" is never also in
                                                             reach of a label's fan-out. --}}
                                                        @if (($row['suggested_label'] ?? null) && $row['category_name'] === null)
                                                            data-label="{{ $row['suggested_label'] }}"
                                                        @endif
                                                        aria-label="Category for row {{ $row['row'] + 1 }}">
                                                    <x-category-options :categories="$categories"
                                                                       :selected="$row['category_id'] ?? $row['suggested_id']"
                                                                       placeholder="— Uncategorized —" />
                                                </select>
                                                {{-- One button, two modes, and the row's own tier picks which.
                                                     Nothing has claimed it → **add** a rule; a rule claimed it →
                                                     **edit** that rule, which is where an over-broad pattern is
                                                     noticed and is the only place the rule that did it is
                                                     identified. A row whose own category column resolved gets
                                                     neither: that tier outranks rules in preview(), so a rule
                                                     written here would sit inert and an edit would be an edit to
                                                     something not in play. A row carrying a suggestion is offered
                                                     Add — a guess turning into a decision is the whole point. --}}
                                                @php($rowRule = $row['resolved_rule_id'] ? ($rules[$row['resolved_rule_id']] ?? null) : null)
                                                <span class="rule-slot">
                                                    @if ($row['payee'] !== '' && ($rowRule !== null || $row['resolved_via'] === null))
                                                        @php($addPattern = App\Support\RulePattern::forPayee($row['payee']))
                                                        {{-- data-add-pattern is the derived one and never changes;
                                                             data-pattern is whatever the modal should open with, so
                                                             a row released by an edit has somewhere to read its Add
                                                             pattern back from. Both glyphs ship and .is-editing
                                                             picks, so re-moding is a class rather than new markup. --}}
                                                        <button type="button" @class(['btn btn-sm rule-btn', 'btn-secondary' => $rowRule === null, 'btn-outline-secondary is-editing' => $rowRule !== null])
                                                                data-bs-toggle="modal" data-bs-target="#importRuleModal"
                                                                data-row="{{ $row['row'] }}"
                                                                data-payee="{{ $row['payee'] }}"
                                                                data-add-pattern="{{ $addPattern }}"
                                                                @if ($rowRule !== null)
                                                                    data-rule-id="{{ $rowRule->id }}"
                                                                    data-pattern="{{ $rowRule->pattern }}"
                                                                    data-match="{{ $rowRule->match_field->value }}"
                                                                    data-category="{{ $rowRule->category_id }}"
                                                                    title="Edit the rule that categorized this"
                                                                    aria-label="Edit the rule matching &quot;{{ $rowRule->pattern }}&quot;"
                                                                @else
                                                                    data-pattern="{{ $addPattern }}"
                                                                    title="Always categorize this"
                                                                    aria-label="Always categorize {{ $row['payee'] }}"
                                                                @endif>
                                                            <span class="rule-icon-add"><x-icon-plus /></span>
                                                            <span class="rule-icon-edit"><x-icon-pencil /></span>
                                                        </button>
                                                    @endif
                                                </span>
                                            </div>
                                        @endif
                                    </td>
                                    <td>
                                        <div class="d-flex gap-1 flex-wrap align-items-center">
                                            @if ($row['error'] !== null)
                                                <span class="badge text-bg-danger">{{ $row['error'] }}</span>
                                            @else
                                                @if ($row['duplicate'])
                                                    <span class="badge text-bg-warning">Likely duplicate</span>
                                                @elseif ($row['possible_duplicate'])
                                                    {{-- The softer dedupe tier: same amount, a nearby
                                                         date, a different payee. Named separately from
                                                         Likely duplicate because it is weaker evidence,
                                                         and it names the row it matched so the reader
                                                         can judge rather than trust. --}}
                                                    <span class="badge text-bg-warning bg-opacity-50"
                                                          title="Same amount as {{ $row['duplicate_of']['payee'] }} on {{ $row['duplicate_of']['date'] }}">Possible duplicate</span>
                                                    <span class="small text-muted">of {{ $row['duplicate_of']['date'] }} · {{ $row['duplicate_of']['payee'] }}</span>
                                                @endif
                                                @if ($row['category_id'] === null && $row['suggested_id'])
                                                    {{-- Which tier answered, in a word. The
                                                         category-resolution rule asks that work done
                                                         on the user's behalf be visible rather than
                                                         look like magic, and these are not equally
                                                         trustworthy: their own past decision is much
                                                         stronger evidence than a merchant we shipped,
                                                         and **Likely match** is weaker still — a
                                                         merchant we recognized pointing at a label
                                                         nothing was mapped to, placed by reading the
                                                         label and one of their category names as
                                                         meaning the same thing. Two inferences stacked.
                                                         It needs its own word or the weakest tier wears
                                                         the strongest badge. Informational rather than
                                                         cautionary — text-bg-info, not the warning color
                                                         the duplicate badges use, since the two are
                                                         unrelated signals that can now sit side by
                                                         side. --}}
                                                    <span class="badge text-bg-info">{{ [
                                                        'history' => 'Seen before',
                                                        'merchant' => 'Merchant',
                                                        'merchant-concept' => 'Likely match',
                                                    ][$row['suggested_via']] ?? 'Suggested' }}</span>
                                                @elseif ($row['category_id'] === null && $row['suggested_via'] === 'peer')
                                                    {{-- A payment to a person, left unguessed on
                                                         purpose (TransactionClassifier::suggest()):
                                                         said in words, so the blank picker does not
                                                         read as a merchant we failed to recognise. The
                                                         row's own rule button already proposes the
                                                         recipient as its pattern. --}}
                                                    <span class="small text-muted">Payment to a person &mdash; a rule can file them</span>
                                                @endif
                                            @endif
                                        </div>
                                    </td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="card-footer d-flex justify-content-between">
                <a class="btn btn-outline-secondary" href="{{ route('import.create', $account) }}">Start Over</a>
                <button type="submit" class="btn btn-primary">Import Checked Rows</button>
            </div>
        </div>
    </form>

    {{-- Outside the commit form — forms can't nest --}}
    <x-new-category-modal :groups="$groups" />

    {{-- Writing a rule from the row in front of you — a new one, or the one
         already deciding that row. Not a `data-modal-form`: its success patches
         the rows on this page rather than navigating, so it takes the AJAX half
         of the modal form rule — apiFetch plus applyFormErrors — exactly as the
         new-category modal beside it does. One dialog serves both modes, since
         the fields are the same three and only the copy differs. --}}
    <div class="modal fade" id="importRuleModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
        <div class="modal-dialog modal-dialog-centered">
            <form class="modal-content" id="importRuleForm" x-on:submit.prevent="saveRule">
                <div class="modal-header">
                    <h5 class="modal-title" x-text="ruleModalTitle"></h5>
                    <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
                </div>
                <div class="modal-body">
                    <p class="text-body-secondary small" x-show="addingRule">
                        Rules run on every import from now on, so a name you see every month only
                        has to be categorized once. Edit them later under
                        Settings → Import Memory.
                    </p>
                    {{-- The one thing an edit has to say that an add does not: this
                         rule is not scoped to the file on screen. Rows here are the
                         visible part of what changes, not the whole of it. --}}
                    <p class="text-body-secondary small" x-show="editingRule" x-cloak>
                        This rule categorized the row you clicked. Changing it re-runs the rules
                        over every row in this file — some may stop matching — and applies to
                        every future import too.
                    </p>
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="importRulePattern">Pattern</label>
                        <input type="text" class="form-control" id="importRulePattern" name="pattern"
                               maxlength="100" required x-model="rulePattern">
                        <div class="form-text">
                            Text to look for, case-insensitive. Trim it to the part that repeats —
                            this row reads
                            <span class="font-monospace" x-text="rulePayee"></span>.
                        </div>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="importRuleMatchField">Matches</label>
                        <select class="form-select" id="importRuleMatchField" name="match_field" required>
                            @foreach (App\Enums\RuleMatchField::cases() as $field)
                                <option value="{{ $field->value }}">{{ $field->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="mb-3">
                        <label class="form-label fw-bold" for="importRuleCategory">Resolves to</label>
                        <select data-category-picker class="form-select" id="importRuleCategory" name="category_id" required>
                            <option value="">Select Category</option>
                            <x-category-options :categories="$categories" />
                        </select>
                    </div>
                </div>
                <div class="modal-footer">
                    <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                    <button type="submit" class="btn btn-primary" x-bind:disabled="savingRule">
                        <span x-text="saveRuleLabel"></span>
                    </button>
                </div>
            </form>
        </div>
    </div>
</div>
@endif
@endsection
