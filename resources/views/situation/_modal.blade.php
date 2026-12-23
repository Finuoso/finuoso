{{-- Some of the profile's facts in a modal, posting to the profile's one endpoint
     and coming back to the page it opened on. $id, $title, $facts; and what
     situation/_fields.blade.php takes. $ask marks a tool that stopped to ask. --}}
<div class="modal fade" id="{{ $id }}" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <form class="modal-content" method="post" data-modal-form id="{{ $id }}Form" action="{{ route('situation.update') }}">
            @csrf
            @method('PUT')
            @if ($ask ?? false)
                <input type="hidden" name="ask" value="1">
            @endif
            <div class="modal-header">
                <h5 class="modal-title">{{ $title }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                @include('situation._fields', ['prefix' => $id, 'required' => $ask ?? false])
                <p class="small text-body-secondary mt-3 mb-0">
                    Kept with <a href="{{ route('situation.index') }}">your situation</a>, so no other page asks again.
                </p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
