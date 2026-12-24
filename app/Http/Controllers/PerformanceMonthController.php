<?php

namespace App\Http\Controllers;

use App\Models\PerformanceAccount;
use App\Models\PerformanceMonth;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use App\Support\YearParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Saves one account's twelve months for a year in one press. A month left
 * entirely blank is removed rather than stored as zeros, because a zero ending
 * balance is a figure (an emptied account) and a blank one is not.
 */
class PerformanceMonthController extends Controller
{
    private const FIELDS = [
        'start' => 'starting_balance',
        'contributions' => 'contributions',
        'fees' => 'fees',
        'withdrawals' => 'withdrawals',
        'end' => 'ending_balance',
    ];

    public function update(Request $request, int $year, PerformanceAccount $account): RedirectResponse
    {
        abort_unless($account->user_id === CurrentUser::id(), 404);
        $year = YearParam::clamp($year);

        $months = (array) $request->input('months', []);
        foreach ($months as $number => $fields) {
            $months[$number] = NumericInput::sanitizeFields((array) $fields, array_keys(self::FIELDS));
        }
        $request->merge(['months' => $months]);

        $money = ['nullable', 'numeric', 'min:0', 'max:100000000000'];
        $request->validate([
            'months' => ['array'],
            'months.*' => ['array'],
            'months.*.start' => $money,
            'months.*.contributions' => $money,
            'months.*.fees' => $money,
            'months.*.withdrawals' => $money,
            'months.*.end' => $money,
        ], [
            'months.*.*.numeric' => 'Each figure must be a number.',
            'months.*.*.min' => 'Figures cannot be negative. Record money taken out as a withdrawal.',
        ]);

        DB::transaction(function () use ($months, $year, $account) {
            foreach (range(1, 12) as $number) {
                $fields = $months[$number] ?? $months[(string) $number] ?? [];
                $values = [];
                foreach (self::FIELDS as $input => $column) {
                    $value = $fields[$input] ?? null;
                    $values[$column] = ($value === null || $value === '') ? null : round((float) $value, 2);
                }

                $existing = PerformanceMonth::forUser()
                    ->where('performance_account_id', $account->id)
                    ->where('year', $year)->where('month', $number)->first();

                if (array_filter($values, fn ($v) => $v !== null) === []) {
                    $existing?->delete();

                    continue;
                }

                $attributes = [
                    'starting_balance' => $values['starting_balance'],
                    'contributions' => $values['contributions'] ?? 0,
                    'fees' => $values['fees'] ?? 0,
                    'withdrawals' => $values['withdrawals'] ?? 0,
                    'ending_balance' => $values['ending_balance'],
                ];

                if ($existing) {
                    $existing->update($attributes);
                } else {
                    PerformanceMonth::query()->create($attributes + [
                        'performance_account_id' => $account->id, 'year' => $year, 'month' => $number,
                    ]);
                }
            }
        });

        return redirect()->route('investment-performance.months', ['year' => $year, 'account' => $account->id])
            ->with('status', "{$account->name}: {$year} saved.");
    }
}
