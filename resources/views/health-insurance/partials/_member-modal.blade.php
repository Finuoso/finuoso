<div class="modal fade" id="healthMemberModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static"
     data-store-url="{{ route('health-insurance.members.store', $comparison) }}">
    <div class="modal-dialog modal-dialog-centered">
        <form class="modal-content" method="post" data-modal-form id="healthMemberForm"
              action="{{ route('health-insurance.members.store', $comparison) }}">
            @csrf
            <input type="hidden" name="_method" id="healthMemberMethod" value="POST">
            <div class="modal-header">
                <h5 class="modal-title" id="healthMemberModalTitle">Add Person</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <label class="form-label fw-bold" for="healthMemberName">Name</label>
                <input type="text" class="form-control" id="healthMemberName" name="name" maxlength="60"
                       placeholder="e.g. Sam" required>
                <div class="form-text">Any name you like; it only labels this person's care.</div>
                <fieldset class="mt-3">
                    <legend class="form-label fw-bold fs-6">Covered as</legend>
                    @foreach (\App\Enums\HealthMemberRole::cases() as $role)
                        <div class="form-check form-check-inline">
                            <input class="form-check-input" type="radio" name="role" id="healthMemberRole{{ ucfirst($role->value) }}"
                                   value="{{ $role->value }}" @checked($loop->first)>
                            <label class="form-check-label" for="healthMemberRole{{ ucfirst($role->value) }}">{{ $role->label() }}</label>
                        </div>
                    @endforeach
                    <div class="form-text">Decides the coverage level a plan charges for &mdash; self + spouse, self + children or family.</div>
                </fieldset>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Save</button>
            </div>
        </form>
    </div>
</div>
