{{-- The red alert at the top of a page after a failed action, with an X at the right.
     Dismissal is Bootstrap's own (data-bs-dismiss) and carries no server state: a
     reload brings it back while its cause stands. Only the flash of a refused post
     is this component's business — a modal's validation summary, a verdict, a nudge
     and an operator warning are not, and each keeps its own markup. `all` lists
     every error instead of the first, for the one page whose form has many fields. --}}
@props(['all' => false])
@if ($errors->any())
    <div class="alert alert-danger alert-dismissible fade show" role="alert">
        @if ($all)
            <ul class="mb-0">
                @foreach ($errors->all() as $error)
                    <li>{{ $error }}</li>
                @endforeach
            </ul>
        @else
            {{ $errors->first() }}
        @endif
        <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Dismiss"></button>
    </div>
@endif
