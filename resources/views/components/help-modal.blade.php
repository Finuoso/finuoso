{{-- The one help dialog, rendered once by the layout rather than once per link.
     Its body is filled by resources/js/help.js when a link is pressed.

     Fetched on open for a duller reason than x-explain-modal's: a topic holds no
     live figures, so freshness is not the argument — page weight is. The corpus
     is a few dozen articles and a page carrying three links would otherwise ship
     three articles nobody opened.

     Deliberately not data-modal-form: that attribute is for a POST whose
     redirect comes back as JSON, and nothing here posts at all. --}}
<div class="modal fade" id="helpModal" tabindex="-1" aria-labelledby="helpModalTitle" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-dialog-scrollable modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="helpModalTitle">Help</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            {{-- aria-live so the swap between two related topics is announced;
                 the dialog itself never closes between them. --}}
            <div class="modal-body help-body" id="helpModalBody" aria-live="polite" aria-busy="false"></div>

            <div class="modal-footer justify-content-between">
                {{-- Every topic has a page of its own, and this is the way to it.
                     Href is written by help.js from the payload's own `url`, so
                     the modal never has to construct one. --}}
                <a class="btn btn-link text-decoration-none" id="helpModalPageLink" href="#">Open the full page</a>
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
