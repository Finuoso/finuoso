{{-- The password rule, stated before the first attempt on every form that sets
     a new password. Pass the input's id; the input names this hint in its
     aria-describedby. The length is PasswordPolicy's, the constant the
     validator reads. The breach check is named unconditionally: it is off only
     under the test runner. --}}
<div class="form-text" id="{{ $id }}-rule">At least {{ \App\Support\PasswordPolicy::MIN_LENGTH }} characters. Passwords found in known data breaches are refused.</div>
