<?php

namespace App\Http\Controllers;

use App\Enums\InsuranceLineItemKind;
use App\Enums\InsuranceLineItemLink;
use App\Insurance\NeedsWizard;
use App\Models\Account;
use App\Models\DebtAccount;
use App\Models\InsuranceScenario;
use App\Services\InsuranceNeedsStarter;
use App\Support\CurrentUser;
use App\Support\InsuranceLineItemInput;
use App\Support\NumericInput;
use App\Wizards\WizardStep;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * The guided setup for a needs analysis.
 *
 * A blank forty-column grid with an "Add Line Item" button is a bad way to be
 * asked what your family would need, because the hard part is not entering rows
 * — it is knowing which rows belong. So this walks the five kinds one at a time,
 * teaches each one in the enum's own words, and opens each step with rows built
 * from what Finuoso already knows: the debts, the accounts, the budget, the
 * retirement savings.
 *
 * Three things about its shape.
 *
 * **It is outside the tab strip**, the Manage Scenarios arrangement rather than
 * a fourth tab. The insurance tabs rule makes those three one surface with one
 * width, and a flow you run once does not belong beside three live analysis
 * screens forever.
 *
 * **State lives in posted hidden fields**, the BackfillController estimate →
 * review arrangement. There is no session key and no draft table, which is what
 * makes Back cost nothing to implement and makes an abandoned wizard leave
 * nothing behind to clean up. Going back re-renders the earlier step with the
 * posted values winning over the seeds, so a reader never loses what they typed.
 *
 * **Nothing is written until the review's Finish.** Every step is a form post
 * that renders the next step; only save() touches the database.
 */
class InsuranceNeedsWizardController extends Controller
{
    public function __construct(private readonly InsuranceNeedsStarter $starter) {}

    /** The front door: the intro, with nothing yet entered. */
    public function start(InsuranceScenario $scenario): View
    {
        return $this->render($this->owned($scenario), NeedsWizard::sequence()->first(), []);
    }

    /**
     * Render one step, carrying everything entered so far.
     *
     * One action for Next and Back alike — the posted `step` is where to go, not
     * where you were, so the two buttons differ only in the number they submit
     * and neither direction needs a branch here.
     */
    public function step(Request $request, InsuranceScenario $scenario): View
    {
        $scenario = $this->owned($scenario);

        return $this->render(
            $scenario,
            NeedsWizard::sequence()->fromRequest($request),
            $this->rows($request),
        );
    }

    /**
     * Write the ticked rows, in one transaction.
     *
     * Every row goes through the same normalization the modal's own writes do
     * (App\Support\InsuranceLineItemInput), so the wizard cannot store a
     * combination the modal would have cleaned up — a growth rate on a liability,
     * a year window on a link that owns its timing.
     */
    public function save(Request $request, InsuranceScenario $scenario): RedirectResponse
    {
        $scenario = $this->owned($scenario);
        $rows = array_values(array_filter($this->rows($request), $this->isWritable(...)));

        if ($rows === []) {
            // Nothing ticked, or everything ticked was left blank. A redirect
            // back to the grid saying so beats an empty success message, and
            // beats refusing to leave a flow the reader has finished with.
            return redirect()
                ->to(route('life-insurance.needs', $scenario->id))
                ->with('status', 'Nothing was added — no rows were filled in.');
        }

        DB::transaction(function () use ($scenario, $rows) {
            // sort_order is the position within the kind, which the grid already
            // groups by; counting per kind keeps the order the wizard showed, and
            // starting after the rows already there appends rather than interleaves.
            $positions = [];

            foreach ($rows as $row) {
                $kind = $row['kind'];
                $link = $row['link'];
                $position = $positions[$kind->value] = isset($positions[$kind->value])
                    ? $positions[$kind->value] + 1
                    : $scenario->nextLineItemPosition($kind);

                $scenario->lineItems()->create(InsuranceLineItemInput::normalize([
                    'name' => $row['name'],
                    'kind' => $kind,
                    'base_amount' => $row['amount'],
                    'growth_pct' => $row['growth_pct'],
                    'apr_pct' => $row['apr_pct'],
                    'monthly_payment' => $row['monthly_payment'],
                    'linked_type' => $link,
                    'linked_id' => $row['link_id'],
                    'sort_order' => $position,
                ], $kind, $link));
            }
        });

        // No fragment, per the scroll-restoration rule — modal-form.js is not
        // involved here, but the grid is long and landing where you were beats
        // landing on an anchor.
        return redirect()
            ->to(route('life-insurance.needs', $scenario->id))
            ->with('status', count($rows).' line '.(count($rows) === 1 ? 'item' : 'items').' added.');
    }

    private function owned(InsuranceScenario $scenario): InsuranceScenario
    {
        abort_unless($scenario->user_id === CurrentUser::id(), 404);

        return $scenario;
    }

    /**
     * @param  list<array<string, mixed>>  $entered
     */
    private function render(InsuranceScenario $scenario, WizardStep $step, array $entered): View
    {
        $view = match (true) {
            $step->isIntro() => 'insurance.wizard.intro',
            $step->isReview() => 'insurance.wizard.review',
            default => 'insurance.wizard.kind',
        };

        return view($view, [
            'scenario' => $scenario,
            'step' => $step,
            'entered' => $entered,
            // Every step's rows travel on every step, as hidden fields, so the
            // review has the lot and Back has whatever the reader typed.
            'rows' => $step->isIntro() ? $this->seedAll() : $this->merge($entered),
            'kind' => $step->payload(),
        ]);
    }

    /**
     * The seeds for every kind, as the intro's first pass.
     *
     * @return list<array<string, mixed>>
     */
    private function seedAll(): array
    {
        $rows = [];

        foreach (NeedsWizard::kinds() as $kind) {
            foreach ($this->starter->forKind($kind) as $starter) {
                $rows[] = [
                    'name' => $starter->name,
                    'kind' => $starter->kind,
                    'amount' => $starter->amount,
                    'growth_pct' => $starter->growthPct,
                    'apr_pct' => null,
                    'monthly_payment' => null,
                    'link' => $starter->link,
                    'link_id' => $starter->linkId,
                    'source' => $starter->source,
                    'prompt' => $starter->prompt,
                    'checked' => $starter->checked,
                ];
            }
        }

        return $rows;
    }

    /**
     * What comes back from the page, already shaped like a seed row.
     *
     * Deliberately tolerant rather than validating: this is an intermediate
     * screen, nothing is being written, and rejecting a half-typed amount three
     * steps before the reader has finished would be the worst moment to do it.
     * The real gate is isWritable() at save time, plus the model's own columns.
     *
     * @return list<array<string, mixed>>
     */
    private function rows(Request $request): array
    {
        $posted = $request->input('rows', []);

        if (! is_array($posted)) {
            return [];
        }

        $rows = [];
        $owned = [];

        foreach ($posted as $row) {
            if (! is_array($row)) {
                continue;
            }

            $kind = InsuranceLineItemKind::tryFrom((string) ($row['kind'] ?? ''));

            if ($kind === null) {
                continue;
            }

            // A row added with "Add a row" and never filled in is nobody's answer,
            // so it goes rather than being listed as unnamed on the review.
            $answers = array_filter([$row['name'] ?? null, $row['amount'] ?? null, $row['prompt'] ?? null, $row['link'] ?? null]);
            if ($answers === []) {
                continue;
            }

            $link = InsuranceLineItemLink::tryFrom((string) ($row['link'] ?? ''));

            // A link the kind cannot serve is dropped rather than carried: the
            // matrix is declared once on the enum, and a hand-posted pairing
            // outside it would otherwise reach the writer and be stored as a
            // broken link. The row survives as a plain typed one.
            if ($link !== null && ! $link->servesKind($kind)) {
                $link = null;
            }

            if ($link === InsuranceLineItemLink::Account && ! CurrentUser::accountsEnabled()) {
                $link = null;
            }

            // The id is the signed-in user's own debt or account, as the
            // modal's exists rule holds it. Unchecked, a hand-posted id stored
            // a link to another user's row: the projector reads it within the
            // owner's scope and finds nothing, but the link itself was a
            // foreign key into someone else's data. An id that is not theirs
            // drops the link, and the row survives as a plain typed one.
            $linkId = $link?->requiresId() ? (int) ($row['link_id'] ?? 0) : null;
            if ($linkId !== null && ! in_array($linkId, $owned[$link->value] ??= $this->ownedIds($link), true)) {
                $link = null;
                $linkId = null;
            }

            $rows[] = [
                'name' => mb_substr(trim((string) ($row['name'] ?? '')), 0, 60),
                'kind' => $kind,
                'amount' => $this->number($row['amount'] ?? null),
                // A liability's growth is zeroed by InsuranceLineItemInput on
                // save, the same rule the modal's writes go through.
                'growth_pct' => $this->number($row['growth_pct'] ?? null) ?? 0.0,
                // A liability's own terms, held to the modal's bounds. One
                // outside them is dropped, so the row is carried flat instead.
                'apr_pct' => $this->number($row['apr_pct'] ?? null, 100),
                'monthly_payment' => $this->number($row['monthly_payment'] ?? null, 999999999),
                'link' => $link,
                'link_id' => $linkId,
                'source' => is_string($row['source'] ?? null) ? $row['source'] : null,
                'prompt' => is_string($row['prompt'] ?? null) ? $row['prompt'] : null,
                'checked' => (bool) ($row['checked'] ?? false),
            ];
        }

        return $rows;
    }

    /** @return list<int> the signed-in user's own ids a link of this type may name */
    private function ownedIds(InsuranceLineItemLink $link): array
    {
        $query = $link === InsuranceLineItemLink::DebtAccount ? DebtAccount::forUser() : Account::forUser();

        return $query->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /**
     * Posted rows, with anything missing topped up from the seeds.
     *
     * The wizard only ever posts what it has rendered, so a reader who reaches
     * step 3 has posted steps 1 and 2 and nothing else. Merging keeps the later
     * steps' seeds alive so they are still there when the reader arrives.
     *
     * @param  list<array<string, mixed>>  $entered
     * @return list<array<string, mixed>>
     */
    private function merge(array $entered): array
    {
        $seen = [];

        foreach ($entered as $row) {
            $seen[$row['kind']->value] = true;
        }

        $merged = $entered;

        foreach ($this->seedAll() as $seed) {
            if (! isset($seen[$seed['kind']->value])) {
                $merged[] = $seed;
            }
        }

        return $merged;
    }

    /**
     * A row is written when it is ticked, named, and carries a figure.
     *
     * The amount test is what makes an unanswered prompt free: `base_amount` is
     * required on the model, so a blank row cannot be stored — and a row the app
     * had no figure for is exactly the row it deliberately refused to invent one
     * for. A linked row still needs its figure, since that is the fallback the
     * projector uses when the link cannot resolve.
     *
     * @param  array<string, mixed>  $row
     */
    private function isWritable(array $row): bool
    {
        return $row['checked']
            && $row['name'] !== ''
            && $row['amount'] !== null
            && $row['amount'] >= 0;
    }

    /** A typed figure, or null for a blank, a non-number or one outside 0 to $max where that is given. */
    private function number(mixed $value, ?float $max = null): ?float
    {
        $value = NumericInput::sanitize(is_scalar($value) ? (string) $value : '');

        if ($value === '' || ! is_numeric($value)) {
            return null;
        }

        $number = (float) $value;

        return $max !== null && ($number < 0 || $number > $max) ? null : $number;
    }
}
