{{--
    What an income figure is: the money that reaches the reader's account, which
    is also what bank sync and CSV imports record. Expects $period, the unit the
    amounts beside it are typed in ('month' or 'year'); the planner's Amounts
    picker rewrites that word. See the income-wording rule in
    docs/budget-planner-rules.md before changing a word of it.
--}}
Enter your pay as it lands in your bank account, counting every paycheck in the
<span data-income-period>{{ $period }}</span>. If you pay your own income tax (self-employed or a side
business), enter the full amount you receive and record the tax you set aside under Taxes.
