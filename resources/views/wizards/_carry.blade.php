{{-- A flow's carried state as hidden fields (App\Wizards\Carry::fields()).

     The whole of a wizard's state: there is no session key and no draft table.
     Whatever the step on screen renders as real inputs must be left out of
     $fields by the caller, so a field is never posted twice — the second copy
     would win and would be the stale one. --}}
@foreach ($fields as $field => $value)
    <input type="hidden" name="{{ $field }}" value="{{ $value }}">
@endforeach
