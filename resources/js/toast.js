// Shared toast notifications rendered into the fixed #toastContainer (see
// layouts/app.blade.php), so status messages never shift surrounding layout the
// way an inline alert or header text does.

function container() {
    return document.getElementById('toastContainer');
}

function buildToast(variant, { dismissible = false } = {}) {
    const el = document.createElement('div');
    el.className = `toast align-items-center border-0 text-bg-${variant}`;
    el.setAttribute('role', 'status');
    el.setAttribute('aria-live', 'polite');
    el.setAttribute('aria-atomic', 'true');
    el.innerHTML = '<div class="d-flex"><div class="toast-body"></div></div>';
    if (dismissible) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'btn-close btn-close-white me-2 m-auto';
        btn.setAttribute('data-bs-dismiss', 'toast');
        btn.setAttribute('aria-label', 'Close');
        el.firstElementChild.appendChild(btn);
    }
    return el;
}

// One-off notification (e.g. "Transaction added") — created fresh each call and
// removed from the DOM once it finishes hiding.
export function showToast(message, { variant = 'success', delay = 4000 } = {}) {
    const root = container();
    if (!root) return;
    const el = buildToast(variant, { dismissible: true });
    el.querySelector('.toast-body').textContent = message;
    root.appendChild(el);
    const toast = new window.bootstrap.Toast(el, { delay });
    el.addEventListener('hidden.bs.toast', () => el.remove());
    toast.show();
}

// A single reusable toast for "Saving…" / "All changes saved" indicators, so a
// burst of autosaves (e.g. worksheet cell edits) updates one element in place
// instead of stacking a new toast per keystroke. autohide is managed here (not
// via the Toast's own autohide option) so a save that starts mid-hide can cancel
// the pending hide and keep the toast visible.
export function createAutosaveIndicator() {
    let el = null;
    let toast = null;
    let pending = 0;
    let failures = 0;
    let hideTimer = null;

    function ensure() {
        if (toast) return true;
        const root = container();
        if (!root) return false;
        el = buildToast('secondary');
        root.appendChild(el);
        toast = new window.bootstrap.Toast(el, { autohide: false });
        return true;
    }

    return {
        begin() {
            pending++;
            if (!ensure()) return;
            clearTimeout(hideTimer);
            // A failure leaves the element red; a new save starts neutral.
            el.classList.add('text-bg-secondary');
            el.classList.remove('text-bg-danger');
            el.querySelector('.toast-body').textContent = 'Saving…';
            toast.show();
        },
        // A burst reports failure if any save in it failed — claiming "All
        // changes saved" after a rejected request is worse than saying nothing.
        end({ failed = false } = {}) {
            pending = Math.max(0, pending - 1);
            if (failed) failures++;
            if (pending > 0 || !toast) return;
            const ok = failures === 0;
            failures = 0;
            el.classList.toggle('text-bg-secondary', ok);
            el.classList.toggle('text-bg-danger', !ok);
            el.querySelector('.toast-body').textContent = ok
                ? 'All changes saved'
                : 'Could not save — your last change was not applied.';
            clearTimeout(hideTimer);
            hideTimer = setTimeout(() => toast.hide(), ok ? 1500 : 6000);
        },
    };
}
