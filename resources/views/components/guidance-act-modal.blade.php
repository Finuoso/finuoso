{{--
    What an act-in-place button will do, said before it does it. One per page, in
    the layout beside the dismiss chooser and for the same reason; guidance.js
    fills it from the button that opened it (x-guidance-cta) and sends that
    button's token when it is confirmed.
--}}
<div class="modal fade" id="guidanceActModal" tabindex="-1" aria-labelledby="guidanceActTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="guidanceActTitle"></h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="mb-0" data-guidance-act-text></p>
                <div class="alert alert-danger d-none mt-3 mb-0" role="alert" data-guidance-act-error></div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary me-auto" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" data-guidance-act-confirm></button>
            </div>
        </div>
    </div>
</div>
