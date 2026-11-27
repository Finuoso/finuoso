<?php

namespace App\Http\Requests;

use App\Enums\SpendingStyle;
use App\Support\CurrentUser;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class UpdateCategoryRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => [
                'required', 'string', 'max:40',
                Rule::unique('categories', 'name')
                    ->where('user_id', CurrentUser::id())
                    ->ignore($this->route('category')),
            ],
            'group_name' => ['required', 'string', 'max:40'],
            // cash_flow is intentionally immutable after creation (matches legacy UI):
            // flipping income/expense would silently invert historical totals
            'show_as' => ['required', new Enum(SpendingStyle::class)],
        ];
    }

    public function messages(): array
    {
        return ['name.unique' => 'This name already exists.'];
    }
}
