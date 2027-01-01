{{--
    Where money past the required payments goes: the one choice the course and a
    plan both make. Drawn from App\Enums\RolloverScope so the two forms cannot
    word it differently.

    @param $idPrefix  keeps the two forms' ids apart
    @param $chosen    App\Enums\RolloverScope
    @param $rate      the reader's high-interest rate
--}}
<fieldset class="mt-3" data-rollover-choice>
    <legend class="form-label fw-bold fs-6 mb-1">Roll finished payments into</legend>
    @foreach (App\Enums\RolloverScope::cases() as $scope)
        <div class="form-check">
            <input class="form-check-input" type="radio" name="rollover_to" value="{{ $scope->value }}"
                   id="{{ $idPrefix }}Rollover-{{ $scope->value }}" autocomplete="off" @checked($scope === $chosen)>
            <label class="form-check-label" for="{{ $idPrefix }}Rollover-{{ $scope->value }}">
                {{ $scope->label() }}
                <span class="d-block small text-muted">{{ $scope->description($rate) }}</span>
            </label>
        </div>
    @endforeach
</fieldset>
