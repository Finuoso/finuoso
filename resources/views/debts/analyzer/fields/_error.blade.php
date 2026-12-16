{{-- A field's own message, under it. The class is d-block because a money field
     sits in an input-group, and Bootstrap reveals .invalid-feedback only as a
     sibling of .is-invalid (the modal form rule's reason). The same messages
     still head the page through the header's flash errors. --}}
@foreach ((array) $names as $name)
    @error($name)
        <div class="invalid-feedback d-block">{{ $message }}</div>
    @enderror
@endforeach
