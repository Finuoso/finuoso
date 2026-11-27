{{-- Export format picker, shared by every budget report. Expects $year,
     $exportTitle, $exportUrl (the CSV download) and $pdfBlurb / $csvBlurb.

     Deliberately NOT a data-modal-form, and it must not join ModalFormTest's
     roster. That contract posts the form with Accept: application/json and
     expects a redirect, which RedirectAsJson rewrites to {redirect: url}; a
     file download is neither a redirect nor JSON, and the PDF branch is not a
     request at all — it is window.print() over the page already on screen.
     See the report export rule in docs/budget-planner-rules.md.

     Two formats because a report is two different things. Charts only exist in
     the browser (report-charts.js draws them), so PDF has to be the browser's
     own print pipeline to contain them; the CSV carries the figures underneath. --}}
<div class="modal fade" id="exportReportModal" tabindex="-1" aria-labelledby="exportReportModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="exportReportModalLabel">{{ $exportTitle }}</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="form-check mb-3">
                    <input class="form-check-input" type="radio" name="exportFormat" id="exportFormatPdf" value="pdf" checked>
                    <label class="form-check-label" for="exportFormatPdf">
                        <strong>PDF</strong>
                        <div class="text-muted small">
                            {{ $pdfBlurb }} Opens your browser's print
                            dialog &mdash; choose <em>Save as PDF</em> as the destination.
                        </div>
                    </label>
                </div>
                <div class="form-check mb-3">
                    <input class="form-check-input" type="radio" name="exportFormat" id="exportFormatCsv" value="csv">
                    <label class="form-check-label" for="exportFormatCsv">
                        <strong>CSV</strong>
                        <div class="text-muted small">{{ $csvBlurb }}</div>
                    </label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="button" class="btn btn-primary" id="exportReportBtn">Export</button>
            </div>
        </div>
    </div>
</div>

@push('scripts')
<script type="module" @cspNonce>
// The Export modal's two branches. Both have to close the modal first: the PDF
// one because an open backdrop prints as a gray wash over the page, the CSV one
// because the download leaves the page in place and would otherwise leave the
// dialog sitting open over it. Closing means releasing the scroll lock either
// way — see the modal-scroll-lock rule.
const exportModal = document.getElementById('exportReportModal');
document.getElementById('exportReportBtn').addEventListener('click', () => {
    const format = document.querySelector('input[name="exportFormat"]:checked')?.value;

    if (format === 'csv') {
        exportModal.addEventListener('hidden.bs.modal', () => {
            window.releaseModalScrollLock?.();
            window.location.href = @js($exportUrl);
        }, { once: true });
        window.bootstrap.Modal.getInstance(exportModal)?.hide();
        return;
    }

    window.printFromModal(exportModal);
});
</script>
@endpush
