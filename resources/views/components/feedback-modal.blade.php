<div class="modal fade" id="feedbackModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered modal-lg">
        <form class="modal-content" method="post" data-modal-form action="{{ route('feedback.store') }}">
            @csrf
            <div class="modal-header">
                <h5 class="modal-title">Send Feedback</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <div class="mb-3">
                    <label class="form-label" for="feedbackContactMode">Contact</label>
                    <select class="form-select" id="feedbackContactMode" name="contact_mode">
                        <option value="account" selected>Use my account info</option>
                        <option value="alternate">Use an alternate contact</option>
                        <option value="anonymous">Submit anonymously</option>
                    </select>
                </div>
                <div class="row g-3 mb-3">
                    <div class="col-sm-6">
                        <label class="form-label" for="feedbackName">Name</label>
                        <input type="text" class="form-control" id="feedbackName" name="name" maxlength="120" disabled value="{{ auth()->user()->name }}">
                    </div>
                    <div class="col-sm-6">
                        <label class="form-label" for="feedbackEmail">Email</label>
                        <input type="email" class="form-control" id="feedbackEmail" name="email" maxlength="255" disabled value="{{ auth()->user()->email }}">
                    </div>
                </div>
                <div class="alert alert-warning d-none" id="feedbackAnonymousNotice">We will not be able to contact you.</div>
                <div class="mb-1">
                    <label class="form-label" for="feedbackMessage">Feedback</label>
                    <textarea class="form-control" id="feedbackMessage" name="message" rows="10" maxlength="5000" required></textarea>
                    <div class="form-text">Basic Markdown is supported — leave a blank line between paragraphs.</div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary">Send</button>
            </div>
        </form>
    </div>
</div>
<script @cspNonce>
    (() => {
        const mode = document.getElementById('feedbackContactMode');
        const nameInput = document.getElementById('feedbackName');
        const emailInput = document.getElementById('feedbackEmail');
        const notice = document.getElementById('feedbackAnonymousNotice');
        const accountName = nameInput.value;
        const accountEmail = emailInput.value;

        mode.addEventListener('change', () => {
            const isAlternate = mode.value === 'alternate';

            notice.classList.toggle('d-none', mode.value !== 'anonymous');
            nameInput.disabled = !isAlternate;
            emailInput.disabled = !isAlternate;
            emailInput.required = isAlternate;

            if (mode.value === 'account') {
                nameInput.value = accountName;
                emailInput.value = accountEmail;
            } else {
                nameInput.value = '';
                emailInput.value = '';
            }
        });
    })();
</script>
