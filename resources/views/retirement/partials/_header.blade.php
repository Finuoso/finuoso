{{--
    The title and tab strip every retirement page opens with — the counterpart
    of insurance/partials/_scenario-header.blade.php, minus a switcher, because
    the retirement planner is deliberately one level deep. There is one
    situation per user and the strategies are proposals against it, so there is
    nothing to switch between. See the strategies rule in docs/retirement-rules.md.

    The lead follows the life stage. It is the one place on the surface where
    the stage changes wording rather than emphasis, and it earns that because a
    page that opens "project your accounts forward" reads as an insult to
    someone who retired last year.
--}}
@php($lead = match ($stage?->value) {
    'retired' => 'See how long what you have built will last, and what changing your spending does to that',
    'approaching' => 'You are close! See where the balance lands, and what it has to cover afterwards',
    default => 'Project your accounts forward, then see what they have to pay for once you stop',
})

<x-page-header title="Retirement Planner" :lead="$lead" />

@include('retirement.partials._tabs')

<x-flash-errors />

{{--
    The one place a click on this app's own links (the tab strip above, the
    navbar, anything else) can be told what it is about to discard, rather
    than falling through to the browser's own generic beforeunload prompt —
    see the leave-guard comment in retirement-model.js.
--}}
<div class="modal fade" id="leaveRetirementModal" tabindex="-1" aria-hidden="true">
    <div class="modal-dialog">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title">Leave this page?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="mb-0" data-leave-message></p>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Stay on this page</button>
                <button type="button" class="btn btn-danger" data-leave-confirm>Leave without saving</button>
            </div>
        </div>
    </div>
</div>
