<?php

namespace App\Http\Controllers;

use App\Models\PortfolioTarget;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The one stock/bond split aimed for across every account. Blank clears it. */
class PortfolioTargetController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        $request->replace(NumericInput::sanitizeFields($request->all(), ['stocks_pct']));
        $data = $request->validate(['stocks_pct' => ['nullable', 'numeric', 'min:0', 'max:100']]);

        $target = PortfolioTarget::forUser()->first();
        if (($data['stocks_pct'] ?? null) === null) {
            $target?->delete();

            return redirect()->route('portfolio.index')->with('status', 'Target allocation cleared.');
        }

        $target
            ? $target->update(['stocks_pct' => $data['stocks_pct']])
            : PortfolioTarget::query()->create(['stocks_pct' => $data['stocks_pct']]);

        return redirect()->route('portfolio.index')->with('status', 'Target allocation saved.');
    }
}
