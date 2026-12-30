{{-- What the edit dialog opens with, shared by the button in either list. Read
     by resources/js/bills.js. --}}
data-bs-toggle="modal" data-bs-target="#billModal" data-mode="edit"
data-id="{{ $bill->id }}"
data-name="{{ $bill->name }}"
data-amount="{{ \App\Support\Money::plain((float) $bill->amount) }}"
data-varies="{{ $bill->amount_varies ? '1' : '' }}"
data-frequency="{{ $bill->frequency->value }}"
data-next-due="{{ $bill->nextDueOn($today)->toDateString() }}"
data-ends="{{ $bill->ends_on?->toDateString() }}"
data-category="{{ $bill->category_id }}"
data-account="{{ $bill->account_id }}"
data-note="{{ $bill->note }}"
