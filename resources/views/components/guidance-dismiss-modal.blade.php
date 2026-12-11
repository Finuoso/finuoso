{{--
    The chooser every guidance Dismiss button opens: one per page, in the layout,
    like the explain and help modals, because a page can carry a banner, a Next
    Steps widget and a dozen rows on /guidance, and their copy differs only in
    dates. guidance.js fills the subject and both rows from the button that
    opened it (x-guidance-dismiss), and a row's click sends that answer.

    Drawn as the action chooser's big list-group rows, so the two choices read as
    the decision they are rather than two grey words. Rendered empty here: a
    chooser opened by nothing has nothing to say.
--}}
<div class="modal fade" id="guidanceDismissModal" tabindex="-1" aria-labelledby="guidanceDismissTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="guidanceDismissTitle">Hide this suggestion</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="small text-muted" data-guidance-dismiss-subject></p>
                <div class="list-group">
                    <button type="button" class="list-group-item list-group-item-action p-3 text-start"
                            data-guidance-choice="snooze">
                        <span class="d-block fw-bold" data-choice-title></span>
                        <span class="d-block small text-muted" data-choice-text></span>
                    </button>
                    <button type="button" class="list-group-item list-group-item-action p-3 text-start"
                            data-guidance-choice="dismiss">
                        <span class="d-block fw-bold" data-choice-title></span>
                        <span class="d-block small text-muted" data-choice-text></span>
                    </button>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Keep showing it</button>
            </div>
        </div>
    </div>
</div>
