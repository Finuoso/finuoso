<?php

namespace App\Http\Requests;

use App\Enums\PayrollPart;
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
            // Paid a few times a year: the year-end projection runs no pace on
            // it. `sometimes`, since only the planner's edit modal sends it.
            'irregular' => ['sometimes', 'boolean'],
            // Taken out of a paycheck, and as what. Limited to what the line's
            // section can be: pay is neither, and a transfer is never tax. in()
            // and not enum()->only(), which reads an empty list as no limit and
            // so let an income line be marked.
            'payroll_part' => [
                'sometimes', 'nullable',
                Rule::in(array_column(PayrollPart::for($this->route('category')->cash_flow), 'value')),
            ],
        ];
    }

    public function messages(): array
    {
        return ['name.unique' => 'This name already exists.'];
    }
}
