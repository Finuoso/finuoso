{{--
    How much of the plan one line takes: the way it is set, and the figure when
    that way needs one. $rest adds the main line's default, whatever the others
    leave. giving.js shows the unit that fits and hides the figure otherwise.
--}}
<div class="d-flex flex-wrap align-items-center gap-2" data-giving-line-share>
    <select class="form-select giving-line-source" name="{{ $sourceName }}" aria-label="{{ $label }}: how it is set" data-giving-line-source>
        @if ($rest)<option value="" @selected($source === '')>The rest of the plan</option>@endif
        @foreach (\App\Enums\GivingLineSource::cases() as $case)
            <option value="{{ $case->value }}" @selected($source === $case->value)>{{ $case->label() }}</option>
        @endforeach
    </select>
    <div class="input-group giving-line-value" data-giving-line-figure>
        <span class="input-group-text" data-giving-unit="fixed">$</span>
        <input type="text" inputmode="decimal" class="form-control text-end" name="{{ $valueName }}" value="{{ $value }}"
               aria-label="{{ $label }}: amount or percentage" data-giving-line-value>
        <span class="input-group-text" data-giving-unit="percent">%</span>
    </div>
</div>
