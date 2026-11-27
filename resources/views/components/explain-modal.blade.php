{{-- The one "show my math" dialog, rendered once per page rather than once per
     figure. Its body is filled by resources/js/explain.js when a link is
     pressed; see the explain-modal rule in docs/frontend-rules.md.

     Global and self-contained, so it sits beside x-feedback-modal in the layout
     for the same reason. Deliberately **not** data-modal-form: that attribute is
     for a POST whose redirect comes back as JSON so the dialog survives a
     rejection, and nothing here posts at all.

     The arithmetic is **always shown**, and the switch that used to gate it is
     gone — see the disclosure note in docs/explain-rules.md. An explainer only
     carries a formula when the formula says something the rows do not, so
     hiding it by default was withholding the one part of the dialog that
     answers the question the reader pressed the link to ask. --}}
<div class="modal fade" id="explainModal" tabindex="-1" aria-labelledby="explainModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="explainModalTitle">How this is worked out</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            {{-- aria-live so the swap between two related explanations is
                 announced; the dialog itself never closes between them. --}}
            <div class="modal-body explain-body" id="explainModalBody" aria-live="polite" aria-busy="false"></div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
