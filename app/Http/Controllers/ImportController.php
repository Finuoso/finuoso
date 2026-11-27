<?php

namespace App\Http\Controllers;

use App\Enums\AliasSource;
use App\Enums\MerchantLabel;
use App\Enums\RuleMatchField;
use App\Http\Controllers\Concerns\StagesCsvUploads;
use App\Models\Account;
use App\Models\Category;
use App\Models\CategoryAlias;
use App\Models\CategoryRule;
use App\Models\ImportLayout;
use App\Services\CsvImportService;
use App\Support\CategoryMatcher;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * Three-step CSV import: upload → preview (map columns, pick categories,
 * resolve duplicates) → commit. The uploaded file is parked in
 * storage/app/imports under a UUID token that travels through the preview
 * forms as a hidden field — no session state to expire between steps.
 */
class ImportController extends Controller
{
    use StagesCsvUploads;

    public function __construct(private readonly CsvImportService $csv) {}

    public function create(Account $account): View
    {
        $this->authorizeAccount($account);

        return view('import.create', ['account' => $account]);
    }

    public function preview(Request $request, Account $account): View
    {
        $this->authorizeAccount($account);

        $token = $request->hasFile('file')
            ? $this->stageUpload($request)
            : $this->validatedToken($request);

        $path = $this->pathForToken($token);
        ['headers' => $headers, 'rows' => $rows] = $this->csv->parse($path);

        // Posted mapping → remembered layout → header guess. The remembered
        // tier is consulted only when nothing was posted, which is to say on
        // the first screen: once the user has pressed Apply Mapping the answer
        // on screen is theirs, and re-deciding underneath it is how a form
        // stops agreeing with the rows drawn beneath it. That is also why the
        // banner disappears after a round trip — by then it is reporting a
        // decision the user has already looked at.
        $posted = $this->mappingFrom($request);
        $remembered = $posted === null ? ImportLayout::resolve($account, $headers) : null;
        $mapping = $posted ?? $remembered?->mapping ?? $this->csv->guessMapping($headers);
        $preview = $this->mappingComplete($mapping)
            ? $this->csv->preview($account, $path, $mapping)
            : null;
        $categories = Category::forUser()->ordered()->get();

        // Collapsed once the mapping is no longer an open question: a mapping
        // just applied (posted wins), or an own saved layout being reported
        // rather than a borrowed one being offered for review. Requires a
        // complete preview either way, so an incomplete post or a bare guess
        // never collapses onto nothing to look at.
        $mappingCollapsed = $preview !== null
            && ($posted !== null || ($remembered !== null && ! $remembered->isBorrowed()));

        return view('import.preview', [
            'account' => $account,
            'token' => $token,
            'headers' => $headers,
            'rowCount' => count($rows),
            'mapping' => $mapping,
            'remembered' => $remembered,
            'mappingCollapsed' => $mappingCollapsed,
            'preview' => $preview,
            'categories' => $categories,
            'distinctCategories' => $this->distinctCategories($preview ?? []),
            'unmappedLabels' => $this->unmappedLabels($preview ?? []),
            'groups' => $categories->pluck('group_name')->unique()->sort()->values(),
            // Keyed by id so a row resolved by a rule can prefill its Edit
            // button from the rule itself. The preview row carries only the id
            // (see the tier reporting in CsvImportService::preview()), and a
            // rule's pattern is not derivable from the payee it matched.
            'rules' => CategoryRule::forUser()->get()->keyBy('id'),
        ]);
    }

    public function commit(Request $request, Account $account): RedirectResponse
    {
        $this->authorizeAccount($account);

        $token = $this->validatedToken($request);
        $mapping = $this->mappingFrom($request);
        abort_unless($mapping !== null && $this->mappingComplete($mapping), 422);

        $validated = $request->validate([
            'rows' => ['array'],
            'rows.*.import' => ['nullable', 'boolean'],
            'rows.*.category_id' => [
                'nullable',
                Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
            ],
            'once' => ['array'],
            'labels' => ['array'],
            'labels.*' => [
                'nullable',
                Rule::exists('categories', 'id')->where('user_id', CurrentUser::id()),
            ],
            'remember_layout' => ['nullable', 'boolean'],
        ], [
            // Reachable when a category is deleted between preview and commit.
            'rows.*.category_id.exists' => 'A category used by this import no longer exists — re-upload and map it again.',
        ]);

        $imported = $this->csv->commit(
            $account,
            $this->pathForToken($token),
            $mapping,
            $validated['rows'] ?? [],
            $validated['once'] ?? [],
        );

        // The merchant labels the user pointed somewhere on this preview. Unlike
        // a row's own category, this *is* remembered on commit — see
        // unmappedLabels(): they were shown the label, so there is something
        // here they agreed to. A blank is skipped rather than clearing, because
        // this card only ever renders labels that map to nothing already.
        $this->rememberLabels($validated['labels'] ?? []);

        // Remembered here rather than on the preview for the reason an alias
        // is: a preview the user walked away from settled nothing. The header
        // row is re-read from the staged file, which is still on disk until the
        // discard below, so the signature written is the one the rows were
        // actually mapped through.
        if (! empty($validated['remember_layout'])) {
            ImportLayout::remember($account, $this->csv->headersOf($this->pathForToken($token)), $mapping);
        }

        $this->discardUpload($token);

        return redirect()->route('ledger.index', $account)
            ->with('status', 'Imported '.$imported.' '.Str::plural('transaction', $imported).'.');
    }

    /**
     * Writes a categorization rule from a row of the preview — a new one, or
     * an edit to the one already deciding that row — and answers with every
     * row whose resolution the write changed.
     *
     * It lives here rather than on CategoryRuleController because the useful
     * half of the answer is the fan-out, and that needs the staged file and
     * its column mapping — this controller's own state. The fan-out is
     * computed by re-running preview() rather than by matching in the browser,
     * so tier precedence stays in one engine: a row an *earlier* rule already
     * claimed keeps that rule, and a row whose category column resolved is not
     * a rule's to take.
     *
     * **Editing is why the answer is a diff rather than a list of claims.** A
     * new rule is appended last and can only ever *gain* rows nothing had, so
     * "which rows does it claim" was a complete answer. An edit can also lose
     * them — narrow the pattern and a row falls out — and a row it lets go does
     * not necessarily fall to nothing: a lower-priority rule that this one had
     * been shadowing may pick it up in the same breath. Nothing short of
     * comparing the whole preview either side of the write finds that, which is
     * what the two runs below are for.
     */
    public function saveRule(Request $request, Account $account, ?CategoryRule $rule = null): JsonResponse
    {
        $this->authorizeAccount($account);
        abort_unless($rule === null || $rule->user_id === CurrentUser::id(), 404);

        // Every reason to refuse is settled before anything is written.
        // pathForToken() is the one that 404s on a staged file that has expired
        // or was never this user's, and it used to run after the create — which
        // left a rule behind on a request the user was told had failed.
        $path = $this->pathForToken($this->validatedToken($request));
        $mapping = $this->mappingFrom($request);
        abort_unless($mapping !== null && $this->mappingComplete($mapping), 422);

        $validated = $request->validate(CategoryRule::validationRules());
        $validated['match_field'] = RuleMatchField::from($validated['match_field']);

        $before = $this->resolutions($account, $path, $mapping);

        if ($rule === null) {
            $rule = CategoryRule::createAppended($validated);
        } else {
            $rule->update($validated);
        }

        $after = $this->resolutions($account, $path, $mapping);

        // A row this write let go may be picked up by a *different* rule that
        // the edited one had been shadowing, so a changed row carries whichever
        // rule now holds it rather than the one that was just written — that is
        // what its Edit button has to open.
        $rules = CategoryRule::forUser()->get()->keyBy('id');

        $changed = [];
        foreach ($after as $index => $row) {
            if (($before[$index] ?? null) === $row) {
                continue;
            }

            $holder = $row['rule_id'] === null ? null : $rules->get($row['rule_id']);

            $changed[] = $row + [
                'row' => $index,
                'rule' => $holder === null ? null : [
                    'id' => $holder->id,
                    'pattern' => $holder->pattern,
                    'match_field' => $holder->match_field->value,
                    'category_id' => $holder->category_id,
                ],
            ];
        }

        return response()->json([
            'rule' => [
                'id' => $rule->id,
                'pattern' => $rule->pattern,
                'match_field' => $rule->match_field->value,
                'category_id' => $rule->category_id,
            ],
            'rows' => $changed,
            // What the reader is told. `using` counts every row the rule holds
            // now, not only the ones that just moved — after an edit that
            // narrowed a pattern, "3 rows use it" is the fact being checked,
            // and it is not the size of the diff.
            'using' => collect($after)->where('rule_id', $rule->id)->count(),
            'released' => collect($before)->where('rule_id', $rule->id)->count()
                - collect($after)->where('rule_id', $rule->id)->count(),
        ]);
    }

    /**
     * The preview reduced to what a row *shows*: the value its picker carries
     * and which rule, if any, is behind it. Comparing two of these is how a
     * rule write reports itself, so it holds exactly the fields the page draws
     * — a row whose amount or payee differs has not changed as far as this is
     * concerned, and nothing else in a preview can move between two runs.
     *
     * @return array<int, array{value: ?int, rule_id: ?int, via: ?string}>
     */
    private function resolutions(Account $account, string $path, array $mapping): array
    {
        $resolutions = [];

        foreach ($this->csv->preview($account, $path, $mapping) as $row) {
            $resolutions[$row['row']] = [
                'value' => $row['category_id'] ?? $row['suggested_id'],
                'rule_id' => $row['resolved_rule_id'],
                'via' => $row['resolved_via'],
            ];
        }

        return $resolutions;
    }

    protected function csvUploadDir(): string
    {
        return 'imports/'.CurrentUser::id();
    }

    /**
     * Distinct category names found in the file (case-insensitively deduped,
     * first-seen casing kept for display), each with its auto-resolved id, any
     * close-but-unconfirmed suggestion, the key the "just this once" checkbox
     * posts under, and which rows carry that name — so the card can say what
     * "N rows" actually means before a picker touches them.
     *
     * The dedupe key stays plain lowercase — it is what the row selects carry as
     * data-cat-key — while once_key is the matcher's normalized form, since that
     * is what an alias is stored and looked up by.
     *
     * @param  list<array{category_name: ?string, category_id: ?int, suggested_id: ?int, payee: string}>  $preview
     * @return array<string, array{name: string, category_id: ?int, suggested_id: ?int, once_key: string, count: int, payees: list<string>}>
     */
    private function distinctCategories(array $preview): array
    {
        $groups = [];
        foreach ($preview as $row) {
            if ($row['category_name'] !== null) {
                $groups[mb_strtolower($row['category_name'])][] = $row;
            }
        }
        ksort($groups);

        $distinct = [];
        foreach ($groups as $key => $rows) {
            $first = $rows[0];
            $distinct[$key] = [
                'name' => $first['category_name'],
                'category_id' => $first['category_id'],
                'suggested_id' => $first['suggested_id'],
                'once_key' => CategoryMatcher::normalize($first['category_name']),
                'count' => count($rows),
                'payees' => $this->affectedPayees($rows),
            ];
        }

        return $distinct;
    }

    /**
     * The payees a card's "N rows" is talking about — deduped (a repeat
     * merchant is most of why a count runs high) and capped generously, since
     * the popover that renders this scrolls rather than needing a "+N more"
     * tail for anything short of a pathological file.
     *
     * @param  list<array{payee: string}>  $rows
     * @return list<string>
     */
    private function affectedPayees(array $rows, int $cap = 30): array
    {
        $payees = [];
        foreach ($rows as $row) {
            $payees[$row['payee']] = true;
        }

        return array_slice(array_keys($payees), 0, $cap);
    }

    /**
     * Store the label mappings chosen on the preview as taxonomy-sourced
     * aliases, exactly as Settings used to write them.
     *
     * CategoryAlias::remember() refuses a redundant alias on its own — a label
     * the user pointed at a category of the same name needs no row — so there
     * is no guard here for it. A label that is not one of the seventeen is
     * dropped rather than rejected: the array key comes from a form field, and
     * the useful behavior for a stale preview posting a retired label is that
     * the import still succeeds.
     *
     * @param  array<string, mixed>  $labels
     */
    private function rememberLabels(array $labels): void
    {
        $known = array_column(MerchantLabel::cases(), 'value');

        foreach ($labels as $label => $categoryId) {
            if (blank($categoryId) || ! in_array($label, $known, true)) {
                continue;
            }

            CategoryAlias::remember($label, (int) $categoryId, CurrentUser::id(), AliasSource::Merchant);
        }
    }

    /**
     * Merchant labels the classifier recognized on this file but which point at
     * none of the user's categories, how many rows each one claims, and which
     * rows those are.
     *
     * Worth naming separately from "we did not know this merchant", because
     * this one is *fixable* and it is the difference between a file importing
     * half-categorized and importing fully. Since 2026-09 it is fixable *here*
     * rather than only in Settings, which is what let the standing merchant-map
     * card be retired: a label is mapped at the moment it is seen to matter,
     * and commit can then learn the alias honestly — the user has actually been
     * shown the label, which is the precondition an alias resolving silently
     * demands.
     *
     * **Excludes any row the file already gave a category name**, resolved or
     * not — the precedence "Categories Found in File" rule rests on
     * throughout CsvImportService::preview() (the name tier is tried before
     * the classifier ever runs), applied here to the cards themselves rather
     * than only to automatic resolution. Without it a row could be claimed by
     * both cards at once, and whichever picker was touched last would silently
     * overwrite the other for every row they shared. The per-row `data-label`
     * attribute in preview.blade.php's Rows table carries the same condition,
     * so an excluded row's select is never in reach of a label's fan-out
     * either.
     *
     * The count is what makes the card worth reading rather than a list of
     * words: it says which of three unmapped labels is worth a decision now.
     * Sorted so the card reads the same on every preview of the same file.
     *
     * @param  list<array{suggested_label: ?string, suggested_id: ?int, category_name: ?string, payee: string}>  $preview
     * @return array<string, array{count: int, payees: list<string>}>
     */
    private function unmappedLabels(array $preview): array
    {
        $groups = [];
        foreach ($preview as $row) {
            if (($row['suggested_label'] ?? null) !== null
                && $row['suggested_id'] === null
                && $row['category_name'] === null) {
                $groups[$row['suggested_label']][] = $row;
            }
        }
        ksort($groups);

        $labels = [];
        foreach ($groups as $label => $rows) {
            $labels[$label] = [
                'count' => count($rows),
                'payees' => $this->affectedPayees($rows),
            ];
        }

        return $labels;
    }

    /**
     * @return array{date?: int, payee?: int, memo?: int, category?: int, amount?: int, debit?: int, credit?: int, flip?: bool}|null
     */
    private function mappingFrom(Request $request): ?array
    {
        if (! $request->has('mapping')) {
            return null;
        }

        $validated = $request->validate([
            'mapping.date' => ['nullable', 'integer', 'min:0'],
            'mapping.payee' => ['nullable', 'integer', 'min:0'],
            'mapping.memo' => ['nullable', 'integer', 'min:0'],
            'mapping.category' => ['nullable', 'integer', 'min:0'],
            'mapping.amount' => ['nullable', 'integer', 'min:0'],
            'mapping.debit' => ['nullable', 'integer', 'min:0'],
            'mapping.credit' => ['nullable', 'integer', 'min:0'],
            'mapping.flip' => ['nullable', 'boolean'],
        ])['mapping'];

        $mapping = [];
        foreach (['date', 'payee', 'memo', 'category', 'amount', 'debit', 'credit'] as $field) {
            if (($validated[$field] ?? '') !== '' && ($validated[$field] ?? null) !== null) {
                $mapping[$field] = (int) $validated[$field];
            }
        }
        if (! empty($validated['flip'])) {
            $mapping['flip'] = true;
        }

        return $mapping;
    }

    private function mappingComplete(array $mapping): bool
    {
        return isset($mapping['date'], $mapping['payee'])
            && (isset($mapping['amount']) || isset($mapping['debit']) || isset($mapping['credit']));
    }

    private function authorizeAccount(Account $account): void
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
    }
}
