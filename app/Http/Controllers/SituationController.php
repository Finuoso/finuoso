<?php

namespace App\Http\Controllers;

use App\Enums\Employment;
use App\Enums\FilingStatus;
use App\Enums\IncomePattern;
use App\Http\Controllers\Concerns\ValidatesAllocations;
use App\Models\RetirementAccount;
use App\Models\RetirementMilestone;
use App\Models\RetirementPlan;
use App\Models\Situation;
use App\Services\GuidanceEvaluator;
use App\Services\RetirementProjector;
use App\Situation\SituationFact;
use App\Situation\SituationSection;
use App\Support\NumericInput;
use App\Support\UserClock;
use Illuminate\Contracts\Validation\Validator as ValidatorContract;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * "Your situation": the page holding every fact about the person, and the one
 * endpoint that writes them.
 *
 * A save names the facts it carries (`facts[]`) and touches nothing else, which
 * is what lets a card on this page, the retirement planner's modal and a
 * question asked in passing on some other page all post here. See
 * docs/situation-rules.md.
 */
class SituationController extends Controller
{
    use ValidatesAllocations;

    public function index(RetirementProjector $projector): View
    {
        $plan = RetirementPlan::forUser()->first();

        return view('situation.index', [
            'situation' => Situation::current(),
            'plan' => $plan,
            'sections' => SituationSection::cases(),
            // The same reading the planner's Outlook takes, so the figure offered
            // beside the target field here is the one shown there.
            'recommended' => $plan === null ? null : $projector->project(
                $plan,
                RetirementAccount::forUser()->orderBy('name')->get(),
                null,
                RetirementMilestone::forUser()->whereNull('strategy_id')->orderBy('sort_order')->orderBy('id')->get(),
            )['required_pot'] ?? null,
        ]);
    }

    public function update(Request $request, GuidanceEvaluator $evaluator): RedirectResponse
    {
        $facts = $this->facts($request);
        $situation = Situation::current();
        $plan = RetirementPlan::forUser()->first();
        $data = $this->validated($request, $facts, $situation, $plan);

        DB::transaction(function () use ($facts, $situation, $plan, $data) {
            $this->write($facts, $situation, $plan, $data);
        });

        // Several rules read these facts, and saving one is how a reader answers
        // them: the guidance cache rule's test.
        $evaluator->forget($request->user());

        return redirect()->back(fallback: route('situation.index'))->with('status', 'Your situation is saved.');
    }

    /** "Don't ask me this": the question stops, wherever it was being asked. */
    public function decline(Request $request): RedirectResponse
    {
        $situation = Situation::current();
        $situation->declined = array_values(array_unique([
            ...($situation->declined ?? []),
            ...array_map(fn (SituationFact $fact) => $fact->value, $this->facts($request)),
        ]));
        $situation->save();

        return redirect()->back(fallback: route('situation.index'))
            ->with('status', 'We won’t ask again. You can fill it in any time under Your situation.');
    }

    /** @return list<SituationFact> */
    private function facts(Request $request): array
    {
        $names = $request->validate([
            'facts' => ['required', 'array'],
            'facts.*' => ['required', Rule::enum(SituationFact::class)],
        ])['facts'];

        return array_values(array_map(SituationFact::from(...), array_unique($names)));
    }

    /**
     * @param  list<SituationFact>  $facts
     * @return array<string, mixed>
     */
    private function validated(Request $request, array $facts, Situation $situation, ?RetirementPlan $plan): array
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), ['target_amount', 'federal_rate_pct', 'state_rate_pct']));

        $carries = fn (SituationFact $fact) => in_array($fact, $facts, true);
        $makesPlan = array_filter($facts, fn (SituationFact $fact) => $fact->onPlan()) !== [];
        // On its own page a blank is a fine answer. Where a tool stopped to ask,
        // it is not an answer at all.
        $presence = $request->boolean('ask') ? 'required' : 'nullable';

        $rules = [];

        foreach ($facts as $fact) {
            $rules += match ($fact) {
                SituationFact::BirthDate => ['birth_date' => [
                    $plan !== null || $makesPlan ? 'required' : $presence,
                    'date', 'after:1900-01-01', 'before:'.UserClock::today()->toDateString(),
                ]],
                SituationFact::Partner => ['has_partner' => [$presence, 'boolean']],
                SituationFact::Children => [
                    'has_children' => [$presence, 'boolean'],
                    'child_birth_years' => ['nullable', 'required_if_accepted:has_children', 'string', 'max:200'],
                ],
                SituationFact::Employment => ['employment' => [$presence, Rule::enum(Employment::class)]],
                SituationFact::IncomePattern => ['income_pattern' => [$presence, Rule::enum(IncomePattern::class)]],
                SituationFact::FilingStatus => ['filing_status' => [$presence, Rule::enum(FilingStatus::class)]],
                SituationFact::FederalRate => ['federal_rate_pct' => [$presence, 'numeric', 'min:0', 'max:50']],
                SituationFact::StateRate => ['state_rate_pct' => [$presence, 'numeric', 'min:0', 'max:20']],
                SituationFact::RetirementAge => ['target_retirement_age' => ['required', 'integer', 'min:30', 'max:100']],
                SituationFact::LifeExpectancy => ['life_expectancy' => ['required', 'integer', 'min:40', 'max:120']],
                // Blank is the ordinary answer: the target is then worked out from
                // what the user plans to spend. See the derived-target rule.
                SituationFact::TargetAmount => ['target_amount' => ['nullable', 'numeric', 'gt:0', 'max:99999999999']],
                SituationFact::Inflation => ['spend_growth_pct' => ['required', 'numeric', 'min:0', 'max:20']],
                SituationFact::RetirementTax => ['retirement_tax_rate_pct' => ['required', 'numeric', 'min:0', 'max:60']],
                // Blank means "no change at retirement": RetirementPlan::drawdownMix.
                SituationFact::DrawdownMix => $this->allocationRules('post_retirement_allocation'),
            };
        }

        $validator = Validator::make($request->all(), $rules, [
            'birth_date.before' => 'The birth date must be a date before today.',
            'birth_date.required' => 'Retirement is worked out from your birth date, so it is needed here.',
            'child_birth_years.required_if_accepted' => 'Add the year each child was born.',
        ]);

        $validator->after(function (ValidatorContract $validator) use ($request, $carries, $makesPlan, $situation, $plan) {
            if ($makesPlan && ! $carries(SituationFact::BirthDate) && $situation->birthDate($plan) === null) {
                $validator->errors()->add('birth_date', 'Retirement is worked out from your birth date, so it is needed here.');
            }

            // A plan cannot exist without a retirement age, and the form that
            // makes one always carries it.
            if ($makesPlan && $plan === null && ! $carries(SituationFact::RetirementAge)) {
                $validator->errors()->add('target_retirement_age', 'Say when you mean to retire first.');
            }

            // Above the retirement age, or the horizon ends before the money
            // starts coming out and the drawdown half has nothing to draw. Read
            // against the stored half when only one of the two was posted.
            $retires = $carries(SituationFact::RetirementAge) ? $request->input('target_retirement_age') : $plan?->target_retirement_age;
            $lives = $carries(SituationFact::LifeExpectancy) ? $request->input('life_expectancy') : $plan?->life_expectancy;

            if ($makesPlan && is_numeric($retires) && is_numeric($lives) && $lives <= $retires) {
                $validator->errors()->add(
                    $carries(SituationFact::LifeExpectancy) ? 'life_expectancy' : 'target_retirement_age',
                    'Plan for living past the age you retire at.',
                );
            }

            if ($carries(SituationFact::Children) && $request->boolean('has_children')
                && self::birthYears($request->input('child_birth_years')) === null) {
                $validator->errors()->add('child_birth_years', 'Write each year in full, separated by commas, such as 2015, 2018.');
            }

            if ($carries(SituationFact::DrawdownMix)) {
                $this->checkAllocationSum(
                    $validator,
                    $request->input('post_retirement_allocation'),
                    'post_retirement_allocation',
                    'The after-retirement stocks, bonds and cash shares must add up to 100%.',
                );
            }
        });

        $data = $validator->validate();

        // "Use that instead" is a second submit on the same form, so clearing an
        // override cannot be confused with typing a zero, which is refused above.
        if ($carries(SituationFact::TargetAmount) && $request->input('target_source') === 'derived') {
            $data['target_amount'] = null;
        }

        return $carries(SituationFact::DrawdownMix)
            ? $this->normalizedAllocation($data, 'post_retirement_allocation')
            : $data;
    }

    /**
     * @param  list<SituationFact>  $facts
     * @param  array<string, mixed>  $data
     */
    private function write(array $facts, Situation $situation, ?RetirementPlan $plan, array $data): void
    {
        $onPlan = [];

        foreach ($facts as $fact) {
            if ($fact->onPlan()) {
                $onPlan[$fact->value] = $data[$fact->value] ?? null;

                continue;
            }

            if ($fact === SituationFact::Children) {
                $has = $data['has_children'] ?? null;
                $situation->child_birth_years = $has === null
                    ? null
                    : ((bool) $has ? self::birthYears($data['child_birth_years'] ?? null) : []);

                continue;
            }

            $situation->{$fact->value} = $data[$fact->value] ?? null;
        }

        // The birth-date rule: one writer, and it writes both copies.
        $born = in_array(SituationFact::BirthDate, $facts, true) ? $data['birth_date'] ?? null : null;

        if ($onPlan !== []) {
            $plan ??= new RetirementPlan(['birth_date' => $born ?? $situation->birth_date]);
            $plan->fill($onPlan);
        }

        if ($plan !== null) {
            if ($born !== null) {
                $plan->birth_date = $born;
            }

            $situation->birth_date = $plan->birth_date;
            $plan->save();
        }

        // Said now, so no longer declined. A fact saved blank keeps its "don't ask".
        $situation->declined = array_values(array_filter(
            $situation->declined ?? [],
            fn (string $name) => ! SituationFact::tryFrom($name)?->isAnswered($situation, $plan),
        )) ?: null;

        $situation->save();
    }

    /**
     * "2015, 2018" as sorted years, or null when it is not a list of them.
     *
     * @return list<int>|null
     */
    private static function birthYears(mixed $typed): ?array
    {
        $parts = preg_split('/[\s,;]+/', is_string($typed) ? $typed : '', -1, PREG_SPLIT_NO_EMPTY);
        $latest = UserClock::today()->year;

        if ($parts === [] || $parts === false || count($parts) > 20) {
            return null;
        }

        foreach ($parts as $part) {
            if (! preg_match('/^\d{4}$/', $part) || (int) $part < 1900 || (int) $part > $latest) {
                return null;
            }
        }

        $years = array_map('intval', $parts);
        sort($years);

        return $years;
    }
}
