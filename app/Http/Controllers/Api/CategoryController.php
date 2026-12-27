<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\CategoryResource;
use App\Import\ImportCategoryResolver;
use App\Models\Category;
use App\Support\CurrentUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Validation\Rule;

/** The user's categories in the planner's own order, for the phone's picker, and a guess at one. */
class CategoryController extends Controller
{
    public function index(): AnonymousResourceCollection
    {
        return CategoryResource::collection(Category::forUser()->ordered()->get());
    }

    /**
     * The category a payee would most likely be filed under, for a transaction
     * being typed in: the user's own payee rules, then how they have filed that
     * payee before, then the bundled merchant table. The importer's resolver
     * answers, so the phone, a CSV and bank sync all say the same thing.
     *
     * Only ever offered. Nothing is written here, and the capture that follows
     * carries whatever the person left in the picker. It is a POST all the same,
     * so the payee and memo travel in the body: the suggestion rule in
     * docs/api-rules.md.
     */
    public function suggestion(Request $request): JsonResponse
    {
        // The body alone: validate() would take them from the query string as well.
        $input = validator($request->post(), [
            'payee' => ['required', 'string', 'max:120'],
            'memo' => ['nullable', 'string', 'max:255'],
            'direction' => ['required', Rule::in(['inflow', 'outflow'])],
        ])->validate();

        // Only the sign of the amount is ever read, and no category name is given.
        $found = ImportCategoryResolver::forUser(CurrentUser::id(), hasCategoryNames: false)->resolve(
            $input['payee'], $input['memo'] ?? null, '', $input['direction'] === 'outflow' ? -1.0 : 1.0,
        );

        return response()->json(['data' => ['category_id' => $found['category_id'] ?? $found['suggested_id']]]);
    }
}
