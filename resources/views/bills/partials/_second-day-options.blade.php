{{-- The other day something comes on, twice a month. 31 is stored for the last
     day (BillFrequency::after()). --}}
<option value="">Choose a day</option>
@foreach (range(1, 30) as $day)
    <option value="{{ $day }}">{{ \Illuminate\Support\Number::ordinal($day) }}</option>
@endforeach
<option value="31">Last day of the month</option>
