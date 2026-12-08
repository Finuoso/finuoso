<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Support\CurrentUser;
use App\Support\NumericInput;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * What a household owns beyond its accounts. The page an asset with no loan
 * lives on — a car owned outright, a home paid off — and where any asset is
 * renamed, revalued or removed. The debt modal can create one too; see the
 * asset rule in docs/asset-rules.md.
 */
class AssetController extends Controller
{
    public function index(): View
    {
        $assets = Asset::forUser()
            ->with(['debts' => fn ($query) => $query->orderBy('name')])
            ->orderByDesc('value')->orderBy('name')
            ->get();

        return view('assets.index', ['assets' => $assets]);
    }

    public function store(Request $request): RedirectResponse
    {
        Asset::query()->create($this->validated($request));

        return redirect()->route('assets.index')->with('status', 'Asset added.');
    }

    public function update(Request $request, Asset $asset): RedirectResponse
    {
        $this->owns($asset);
        $asset->update($this->validated($request, $asset));

        return redirect()->route('assets.index')->with('status', 'Asset updated.');
    }

    /**
     * Any loan naming it keeps standing — `asset_id` is `nullOnDelete` — and
     * simply stops saying what it paid for.
     */
    public function destroy(Asset $asset): RedirectResponse
    {
        $this->owns($asset);
        $asset->delete();

        return redirect()->route('assets.index')->with('status', 'Asset removed.');
    }

    private function validated(Request $request, ?Asset $asset = null): array
    {
        $request->merge(NumericInput::sanitizeFields($request->all(), ['value']));

        return $request->validate(Asset::rules($asset));
    }

    private function owns(Asset $asset): void
    {
        abort_unless($asset->user_id === CurrentUser::id(), 404);
    }
}
