@props(['amount', 'precision' => null, 'compact' => false])
{{ $compact ? \App\Support\Money::compact($amount) : \Illuminate\Support\Number::currency((float) $amount, precision: $precision) }}