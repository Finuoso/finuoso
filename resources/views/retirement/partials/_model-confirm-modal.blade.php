{{--
    Confirm step for "Save these settings" — both halves of the modeling chart
    in one dialog, because both are about to be written in one request.

    Fetched fresh on every open (GET /retirement/model/preview) since the two
    slider positions it describes can move between opens with no page reload,
    unlike the Strategies tab's applyModal, whose preview is a fixed target and
    can be rendered once with the page. The contribution rows are the ones
    RetirementStrategyApplier::spreadContribution() would actually write.

    **An unchanged half is shown, not hidden.** The reader is confirming a pair,
    and "your retirement spending is not changing" is the reassurance that makes
    a single button safe to press; a half that silently vanished would leave
    them wondering which one they had just committed.

    The real write still happens through #modelForm — this modal's Confirm
    button submits that form by id rather than posting itself, so there is
    exactly one writer for the pair regardless of which button reaches it.
--}}
<div class="modal fade" id="modelConfirmModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Confirm these settings</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body" id="modelConfirmBody">
                <p class="text-body-secondary mb-0" data-model-loading>Loading…</p>

                <div data-model-sections hidden>
                    <h6 class="mb-1">Monthly contribution</h6>
                    <p class="mb-2" data-model-contribution-summary></p>
                    <ul class="list-unstyled mb-3" data-model-contribution-rows></ul>

                    <h6 class="mb-1">Retirement spending</h6>
                    <p class="mb-0" data-model-spend-summary></p>
                    <p class="form-text mt-1 mb-0" data-model-spend-note hidden></p>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" form="modelForm" class="btn btn-primary" data-model-confirm disabled>Save</button>
            </div>
        </div>
    </div>
</div>
