<?php

namespace App\Http\Requests;

use App\Enums\CashFlow;
use App\Enums\SpendingStyle;
use App\Support\CurrentUser;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;

class StoreCategoryRequest extends FormRequest
{
    public function rules(): array
    {
        return [
            'name' => [
                'required', 'string', 'max:40',
                Rule::unique('categories', 'name')->where('user_id', CurrentUser::id()),
            ],
            'group_name' => ['required', 'string', 'max:40'],
            'cash_flow' => ['required', new Enum(CashFlow::class)],
            'show_as' => ['required', new Enum(SpendingStyle::class)],
        ];
    }

    public function messages(): array
    {
        // Reaches the user on the field itself (see applyFormErrors), so it says
        // what is wrong and stops — the red box is its own instruction.
        return ['name.unique' => 'This name already exists.'];
    }
}
