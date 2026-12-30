import * as bootstrap from 'bootstrap';
import Alpine from '@alpinejs/csp';
import Sortable from 'sortablejs';
import { initTheme, applyThemePreference } from './theme';
import { initNav } from './nav';
import { initGridZoom } from './grid-zoom';
import { initStickyHead } from './sticky-head';
import { renderInsuranceChart } from './insurance-chart';
import { initBudgetReport, initCategoryReport } from './budget-report';
import { printFromModal } from './report-print';
import { initPaymentCurve } from './payment-curve';
import { initRetirementChart } from './retirement-chart';
import { initRetirementSpend } from './retirement-spend';
import { initRetirementModel } from './retirement-model';
import { initRetirementSimulation } from './retirement-simulation';
import { initMoneyInputs, cleanMoneyValue, formatMoney } from './money-input';
import { createMoneyCells } from './money-cell';
import { recomputeTrackingTotals } from './tracking-totals';
import { wireEnactmentList, copyEnactmentList } from './enactment';
import { initConfirmSubmit } from './confirm-submit';
import { initSubmitOnce } from './submit-once';
import { initSortableTables } from './sortable-table';
import { initReorderLists } from './reorder-list';
import { initModalForms, applyFormErrors, clearFormErrors } from './modal-form';
import { initModalScrollLock, releaseModalScrollLock } from './modal-scroll-lock';
import { initNotePopovers } from './note-popover';
import { initLedgerCellPopovers } from './ledger-cell-popover';
import { initCategorySearch } from './category-search';
import { initAccountNumberHints } from './account-number-hint';
import { initViewPrefs } from './view-prefs';
import { initGuidance } from './guidance';
import { initGuidanceArrival } from './guidance-arrival';
import { initPrompts } from './prompts';
import { initMessageLayout } from './message-layout';
import { initBudgetPlan } from './budget-plan';
import { initExplain } from './explain';
import { initHelp } from './help';
import { initHelpPopout } from './help-popout';
import { initHelpContents } from './help-contents';
import { initSessionExpiry } from './session-expiry';
import { initIdleSession } from './idle-session';
import { initTimezone } from './timezone';
import { initDebtAdvisor } from './debt-advisor';
import { initHealthCare } from './health-care';
import { initHealthOptionModal, initHealthPlanModal } from './health-plans';
import { initHealthScenarioModal } from './health-scenarios';
import { initHealthCharts } from './health-charts';
import { initHealthCompare } from './health-compare';
import { initGiving } from './giving';
import { initBills } from './bills';
import { initCloseout } from './closeout';
import { initBankLink } from './bank-link';
import { initBankBalance } from './bank-balance';
import { initBankConnect } from './bank-connect';
import { initBankWidget } from './bank-widget';
import { initBankToken } from './bank-token';
import { initBalanceReview } from './balances';
import { initLedgerExport } from './ledger-export';
import { initLedgerBulk, flushBulkMessage } from './ledger-bulk';
import { initLedgerSplits } from './ledger-splits';
import { initLedgerTransfers } from './ledger-transfers';
import { initTransactionRule } from './ledger-rules';
import { initLedgerReview } from './ledger-review';
import { initTrackingMonths } from './tracking-months';
import { initNeedsWizard } from './needs-wizard';
import { initMilestoneModal } from './retirement-milestones';
import { initReturnCheck } from './return-check';
import { initRetirementLedgerLink } from './retirement-ledger-link';
import { initBackfillEstimate } from './backfill-estimate';
import { apiFetch, isDemo } from './api';
import { initDemoGuard, initDemoLock, demoSortable } from './demo';
import { passkeysSupported, registerPasskey, loginWithPasskey } from './passkeys';
import { showToast, createAutosaveIndicator } from './toast';
import './import-preview';
import './two-factor-challenge';

window.bootstrap = bootstrap;

// Demo mode only, and a no-op everywhere else (resources/js/demo.js): every
// control that would write is locked before it can be touched, and the guard —
// first of the delegated listeners, on the capture phase — is the backstop that
// stops a write the lock did not foresee.
initDemoGuard();
initDemoLock();

// Before initModalForms, and the order is load-bearing: a cancelled confirm
// calls stopImmediatePropagation, which is what stops a form that is both a
// data-confirm form and a data-modal-form from reaching the fetch anyway.
// Delegated from document, so no DOM-ready wait.
initConfirmSubmit();
initSubmitOnce();
// Delegated from document: click-to-sort headings on short list tables.
initSortableTables();
// Both listeners are delegated from document, so this needs no DOM-ready wait
// and covers every modal form on every page — see the modal form rule.
initModalForms();
// Delegated from document too, and for the same reason.
initModalScrollLock();
// Delegated from document as well, but on the *capture* phase rather than the
// bubble one — see the note popover rule for why it is the exception.
initNotePopovers();
// The tracking grid's ledger buttons; bubble phase, delegated from document.
initLedgerCellPopovers();
// Every category <select> marked data-category-picker; capture phase, delegated
// from document, so a picker added later needs no wiring. It stands down by
// itself — see the category search rule.
initCategorySearch();
// Delegated from document too. Note this one covers every text field in the app
// by *default* — fields opt out rather than in, so a free-text field added later
// inherits the guard instead of quietly missing it.
initAccountNumberHints();
// Delegated from document for the same reason, and the value it acts on is
// already server-rendered — see resources/js/view-prefs.js.
initViewPrefs();
initRetirementSpend();
initRetirementModel();
// Self-guards on its own three elements, and is handed its fetcher rather than
// importing apiFetch — see the module for why that boundary is worth having.
initRetirementSimulation((params) => apiFetch(
    `/retirement/simulation?${new URLSearchParams(params)}`,
));
// Delegated from document for the same reason again — the banner is in the
// layout and the Next Steps widget can arrive over fetch.
initGuidance();
initPrompts();
initMessageLayout();
initBudgetPlan();
// Guarded on the layout's own dialog, and handed its fetcher for the reason
// initRetirementSimulation is: the module is then drivable from a test without
// stubbing fetch itself.
initExplain((key, params) => apiFetch(
    `/explain/${encodeURIComponent(key)}?${new URLSearchParams(params)}`,
));
// Its sibling: what a thing is, rather than how a figure was reached. Same
// guard-on-the-dialog and same injected fetcher; no params, because a topic has
// none — see the module.
initHelp((key) => apiFetch(`/help/${encodeURIComponent(key)}`));
// Guarded on the warning element, which only the sign-in page renders — see the
// page-module rule for why the guard rather than a page check. It also disarms
// itself in a secure context, where the CSRF token is never the thing that fails.
initSessionExpiry();
// A different clock entirely — the session actually expiring, not a stale
// token — so it arms on every authenticated page (guarded on its own config
// element, absent from the guest layout) and does not consult isSecureContext.
initIdleSession();
initTimezone();

window.apiFetch = apiFetch;
// For the AJAX modals that predate modal-form.js: their success paths patch the
// DOM rather than navigate, so they are not candidates for the module itself,
// but a rejection belongs on their fields exactly the same way. The page scripts
// are inline <script type="module"> blocks Vite never sees, so they cannot
// import it — hence the global.
window.applyFormErrors = applyFormErrors;
// Its partner: modal-form.js clears marks on show.bs.modal only for the forms it
// owns, so a form opting into applyFormErrors alone must clear its own.
window.clearFormErrors = clearFormErrors;
// Same reason again: an inline page script that reloads from inside an open
// modal has to let the page scroll before it does, or the reload lands at the
// top — see modal-scroll-lock.js.
window.releaseModalScrollLock = releaseModalScrollLock;
window.debounce = debounce;
window.showToast = showToast;
window.createAutosaveIndicator = createAutosaveIndicator;
window.renderInsuranceChart = renderInsuranceChart;
// The budget report's inline module block calls this with its @js payload —
// the same cannot-import reason as the globals above.
window.initBudgetReport = initBudgetReport;
window.initCategoryReport = initCategoryReport;
// The report's Export modal, same inline-block reason. Importing the module also
// binds its beforeprint/afterprint pair, which is what makes Ctrl-P print light
// too rather than only the modal's PDF button.
window.printFromModal = printFromModal;
// The offer analyzer's inline module block calls this with its @js curve, for
// the same cannot-import reason.
window.initPaymentCurve = initPaymentCurve;
// And the retirement Overview's, for the same reason.
window.initRetirementChart = initRetirementChart;
// On a demo page every list but the dashboard grid is created disabled — see demoSortable().
window.Sortable = isDemo() ? demoSortable(Sortable) : Sortable;
// The lists that need nothing of their own from a drag: the page only marks them up.
const startReorderLists = () => initReorderLists({
    Sortable: window.Sortable,
    save: (url, ids) => apiFetch(url, { method: 'PUT', body: { ids } }),
    locked: isDemo(),
});
window.cleanMoneyValue = cleanMoneyValue;
// Same "inline module blocks Vite never sees" reason as the three above: the
// budget planner, the insurance needs grid and the tracking worksheet all
// repaint rendered figures in place and had each grown their own formatter.
window.formatMoney = formatMoney;
window.createMoneyCells = createMoneyCells;
// The tracking worksheet's aggregate rows, recomputed after each autosave. No
// init call — the module registers no listeners and holds no state; the page
// calls it from the one repaint hook it already has.
window.recomputeTrackingTotals = recomputeTrackingTotals;
// The follow-ups page's inline module block, same cannot-import reason. It
// takes a root rather than wiring on import so a test can hand it a fragment.
window.wireEnactmentList = wireEnactmentList;
window.copyEnactmentList = copyEnactmentList;
window.applyThemePreference = applyThemePreference;
window.passkeys = { supported: passkeysSupported, register: registerPasskey, login: loginWithPasskey };

// The **CSP build** of Alpine, deliberately: its evaluator resolves a property
// or method *name* and nothing else, where the standard build compiles each
// expression with `new Function()` and so needs 'unsafe-eval' in script-src.
// That is the whole reason the component bodies carry getters like
// `ruleModalTitle` instead of the ternaries that used to sit in the templates.
// The cost of the constraint is those getters; what it buys is in
// App\Support\ContentSecurityPolicy.
window.Alpine = Alpine;
Alpine.start();

// Every page-specific initialiser below runs after the globals above are
// published, and the block itself runs synchronously when the module is
// evaluated on an already-parsed document. A throw inside one of them used to
// abandon the rest of the module, so a single page whose markup an initialiser
// did not expect left the app with no window.apiFetch and no window.showToast
// — a failure two features away from its cause. Order is the fix; the throw
// itself is still a bug and still reaches the console.
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => {
        initTheme();
        initNav();
        initHelpPopout();
        initHelpContents();
        initGridZoom();
        initStickyHead();
        initMoneyInputs();
        initDebtAdvisor();
        initCloseout();
        initBankLink();
        initBankBalance(apiFetch);
        initBankConnect();
        initBankWidget();
        initBankToken();
        initBalanceReview();
        initMilestoneModal();
        initNeedsWizard();
        initReturnCheck();
        initRetirementLedgerLink();
        initBackfillEstimate();
        initLedgerExport();
        initLedgerBulk();
        initLedgerSplits();
        initLedgerTransfers();
        initTransactionRule();
        initLedgerReview();
        flushBulkMessage();
        initTrackingMonths();
        initHealthPlanModal();
        initHealthOptionModal();
        initHealthCare();
        initHealthScenarioModal();
        initHealthCharts();
        initHealthCompare();
        initGiving();
        startReorderLists();
        initBills();
        // Last, and a task later: it presses a modal trigger, so every page's
        // own show.bs.modal handler — including inline page scripts listening
        // for DOMContentLoaded themselves — has to be registered first.
        setTimeout(() => initGuidanceArrival());
    });
} else {
    initTheme();
    initNav();
    initHelpPopout();
    initHelpContents();
    initGridZoom();
    initStickyHead();
    initMoneyInputs();
    initDebtAdvisor();
    initCloseout();
    initBankLink();
    initBankBalance(apiFetch);
    initBankConnect();
    initBankWidget();
    initBankToken();
    initBalanceReview();
    initMilestoneModal();
    initNeedsWizard();
    initReturnCheck();
    initRetirementLedgerLink();
    initBackfillEstimate();
    initLedgerExport();
    initLedgerBulk();
    initLedgerSplits();
    initLedgerTransfers();
    initTransactionRule();
    initLedgerReview();
    flushBulkMessage();
    initTrackingMonths();
    initHealthPlanModal();
    initHealthOptionModal();
    initHealthCare();
    initHealthScenarioModal();
    initHealthCharts();
    initHealthCompare();
    initGiving();
    startReorderLists();
    initBills();
    setTimeout(() => initGuidanceArrival());
}

export function debounce(fn, delay) {
    let timeoutId;
    return (...args) => {
        clearTimeout(timeoutId);
        timeoutId = setTimeout(() => fn(...args), delay);
    };
}

