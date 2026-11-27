{{-- Which sign convention this file is in, for each of the two independently
     flippable sections, and the one control that changes each.

     Sits inside the commit form and above everything else, because a flip
     moves every figure in its section and that is not news to put under a
     to-do list. One consequence worth knowing: this makes the first section's
     button the form's implicit submit, so an Enter keypress re-previews with
     the signs toggled instead of committing — which is the safer of the two,
     and better than what it replaced (with no mappings card on screen, Enter
     used to commit outright).

     The per-section markup and its five-branch logic live in
     _sign-flip-section.blade.php, included once per section below — see the
     sign-convention rule in docs/csv-import-rules.md for why the two sections
     carry independent flip decisions rather than one shared toggle. --}}

@php($out = \App\Enums\CashFlow::Expense->sectionHeading())
@php($transfer = \App\Enums\CashFlow::Transfer->sectionHeading())
@php($in = \App\Enums\CashFlow::Income->sectionHeading())

@include('tracking.import._sign-flip-section', [
    'label' => $out.' and '.$transfer,
    'fieldName' => 'set_flip',
    'flip' => $flipSigns,
    'autoFlipped' => $autoFlipped,
    'signed' => $census->outflowSigned,
    'negative' => $census->outflowNegative,
    'readsAsInverted' => $census->readsAsMoneyOutNegative(),
    'readsAsWorksheetSigned' => $census->readsAsWorksheetSigned(),
    'normalNoun' => 'spending',
    'creditNoun' => 'refunds',
])

@include('tracking.import._sign-flip-section', [
    'label' => $in,
    'fieldName' => 'set_flip_income',
    'flip' => $flipIncome,
    'autoFlipped' => $autoFlippedIncome,
    'signed' => $census->incomeSigned,
    'negative' => $census->incomeNegative,
    'readsAsInverted' => $census->readsAsIncomeNegative(),
    'readsAsWorksheetSigned' => $census->readsAsIncomeWorksheetSigned(),
    'normalNoun' => 'income',
    'creditNoun' => 'clawbacks',
])
