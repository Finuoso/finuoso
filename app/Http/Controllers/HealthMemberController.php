<?php

namespace App\Http\Controllers;

use App\Enums\HealthMemberRole;
use App\Models\HealthComparison;
use App\Models\HealthMember;
use App\Models\Situation;
use App\Support\CurrentUser;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Who a comparison covers. The count matters beyond the names: two or more
 * people on one plan put it on its family figures, and whether each is an
 * adult or a child decides which premium tier that plan charges. Removing a
 * person removes their care needs with them.
 */
class HealthMemberController extends Controller
{
    public function store(Request $request, HealthComparison $comparison): RedirectResponse
    {
        abort_unless($comparison->user_id === CurrentUser::id(), 404);

        HealthMember::query()->create($this->validated($request, $comparison) + [
            'comparison_id' => $comparison->id,
            'sort_order' => (int) $comparison->members()->max('sort_order') + 1,
        ]);

        return redirect()->back()->with('status', 'Person added.');
    }

    /**
     * Fill an empty comparison with the household the reader's situation names:
     * a start to rename and trim, so it writes only where nobody is listed yet.
     */
    public function household(HealthComparison $comparison): RedirectResponse
    {
        abort_unless($comparison->user_id === CurrentUser::id(), 404);

        if ($comparison->members()->doesntExist()) {
            DB::transaction(function () use ($comparison) {
                foreach (self::householdOf(Situation::current(), $comparison->plan_year) as $i => $person) {
                    HealthMember::query()->create($person + ['comparison_id' => $comparison->id, 'sort_order' => $i + 1]);
                }
            });
        }

        return redirect()->back()->with('status', 'Household added. Rename or remove anyone the plan would not cover.');
    }

    /**
     * Children count until the year they turn 26, when a parent's plan stops
     * having to cover them.
     *
     * @return list<array{name: string, role: HealthMemberRole}>
     */
    public static function householdOf(Situation $situation, int $planYear): array
    {
        $people = [['name' => 'You', 'role' => HealthMemberRole::Adult]];

        if ($situation->hasPartner()) {
            $people[] = ['name' => 'Partner', 'role' => HealthMemberRole::Adult];
        }

        $seen = [];

        foreach ($situation->childrenUnder(27, $planYear) as $born) {
            $seen[$born] = ($seen[$born] ?? 0) + 1;
            $people[] = [
                'name' => 'Child born '.$born.($seen[$born] > 1 ? ' ('.$seen[$born].')' : ''),
                'role' => HealthMemberRole::Child,
            ];
        }

        return $people;
    }

    public function update(Request $request, HealthMember $member): RedirectResponse
    {
        abort_unless($member->user_id === CurrentUser::id(), 404);
        $member->update($this->validated($request, $member->comparison, $member));

        return redirect()->back()->with('status', 'Person updated.');
    }

    public function destroy(HealthMember $member): RedirectResponse
    {
        abort_unless($member->user_id === CurrentUser::id(), 404);
        $member->delete();

        return redirect()->back()->with('status', 'Person removed.');
    }

    private function validated(Request $request, HealthComparison $comparison, ?HealthMember $member = null): array
    {
        return $request->validate([
            'name' => [
                'required', 'string', 'max:60',
                Rule::unique('health_members', 'name')->where('comparison_id', $comparison->id)->ignore($member?->id),
            ],
            'role' => ['sometimes', Rule::enum(HealthMemberRole::class)],
        ], ['name.unique' => 'Someone in this comparison already has that name.']);
    }
}
