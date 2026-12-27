{{--
    "Who is this for?" — the same control in the scenario modal and the policy
    modal, because they have to agree: a scenario counts a policy only when both
    name the same person. A picker rather than free text is the whole point; a
    typo on either side would read as "no coverage" and look identical to
    genuinely having none.

    required so the browser asks before anything is posted: this is the one field
    whose omission used to cost the user a whole modal's worth of typing. The
    placeholder option is value="", and __new is not, so "Someone else…" satisfies
    it — its name box gets its own required in _insured-picker-scripts. The server rule
    in ResolvesInsuredPerson stays the backstop, never the only check.

    The people in the reader's situation are offered too, each as another way into
    the name box: the same "__new" value, with a name to start from. A situation
    holds no names (docs/situation-rules.md), so the box is where a real one goes.

    $id: element id prefix, so both modals can carry one without colliding.
    $label: field label.
    $insuredSuggestions: list of {label, name}, from ResolvesInsuredPerson.
--}}
<div class="mb-3">
    <label class="form-label fw-bold" for="{{ $id }}">{{ $label }}</label>
    <select class="form-select insured-select" id="{{ $id }}" name="insured_id" required>
        <option value="">Select who this is for</option>
        @foreach ($insuredPeople as $person)
            <option value="{{ $person->id }}">{{ $person->name }}</option>
        @endforeach
        @foreach ($insuredSuggestions as $suggestion)
            <option value="__new" data-name="{{ $suggestion['name'] }}">&plus; {{ $suggestion['label'] }}</option>
        @endforeach
        <option value="__new">&plus; Someone else&hellip;</option>
    </select>
    <input type="text" class="form-control mt-2 d-none insured-new-name" name="insured_name"
           maxlength="60" placeholder="Their name" aria-label="{{ $label }} — new person">
</div>
