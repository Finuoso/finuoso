<?php

namespace App\Http\Resources;

use App\Models\Category;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Str;

/**
 * One category, for the phone's picker. `section` is the cash-flow heading in
 * the user's own wording (the cash-flow wording rule), so the app groups the
 * list exactly as the web app's pickers do without knowing the vocabulary.
 *
 * @mixin Category
 */
class CategoryResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'group' => $this->group_name,
            'cash_flow' => Str::snake($this->cash_flow->name),
            'section' => $this->cash_flow->sectionHeading(),
        ];
    }
}
