{{--
    The guided estimate: today's spending, group by group, and what to plan for
    it in retirement — in today's dollars, since inflation is not a per-row
    decision. One rate, entered once at the top, grows every row to the
    retirement year; it is App\Models\RetirementPlan's own spend_growth_pct,
    pre-filled here and written back on save, not a second field.

    The body is empty in markup and filled from GET /retirement/spend/estimate
    when the modal opens. That is deliberate: the worksheet is a dozen rows of
    arithmetic most visits never open, and it reads tracked spend that nothing
    else on this page needs.

    **This form posts nothing.** It used to be an ordinary modal-form POST that
    saved and redirected, and the redirect reset the contribution slider — so a
    reader who had dragged that handle and then opened this lost it without
    being told. retirement-spend.js takes the submit instead: it pushes the
    figure onto the spend slider and stages these rows on the model form, and
    Save these settings is what writes them. Hence no action, no method spoof
    and no csrf directive, and hence its absence from ModalFormTest's roster.

    It stays a real form all the same, because the browser's own constraint
    validation runs before a submit event fires — the modal-form rule's reason
    for reimplementing no rule in JS, which holds just as well for a submit
    nothing sends.

    Rows are named rows[i][…], so FormData serializes them and the model
    endpoint's rows.*.planned rules validate them with no bespoke parsing at
    either end.
--}}
<div class="modal fade" id="spendModal" tabindex="-1" aria-hidden="true" data-bs-backdrop="static">
    <div class="modal-dialog modal-dialog-centered modal-lg modal-dialog-scrollable">
        <form class="modal-content" id="spendForm">
            <input type="hidden" name="source" id="spendSource" value="manual">
            <input type="hidden" name="source_year" id="spendSourceYear" value="">

            <div class="modal-header">
                <h5 class="modal-title">What will retirement cost?</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>

            <div class="modal-body">
                <p id="spendModalLead" class="text-body-secondary">Loading your spending…</p>

                <div class="row g-2 align-items-end mb-3">
                    <div class="col-auto">
                        <label class="form-label fw-bold mb-1" for="spendGrowthPct">Inflation</label>
                        <div class="input-group input-group-sm" style="width: 8rem;">
                            <input type="number" class="form-control" id="spendGrowthPct"
                                   name="spend_growth_pct" min="0" max="20" step="0.1">
                            <span class="input-group-text">%</span>
                        </div>
                    </div>
                    <div class="col">
                        <p class="form-text mb-0">
                            Will replace the rate in the "Your situation" card. To add a planned
                            future change in spending behavior, add a milestone on the overview page.
                        </p>
                    </div>
                </div>

                <div class="table-responsive">
                    <table class="table table-sm align-middle mb-0">
                        <thead>
                            <tr>
                                <th style="width: 42%">Spending</th>
                                <th class="text-end" style="width: 14%">Today</th>
                                <th style="width: 16%">Planned expense</th>
                                <th class="text-center text-body-secondary" style="width: 6%" aria-hidden="true">&rarr;</th>
                                <th class="text-end" style="width: 22%">Then</th>
                            </tr>
                        </thead>
                        <tbody id="spendRows"></tbody>
                        <tfoot>
                            {{-- The middle cell is the figure that actually
                                 lands on the slider — the planned column's own
                                 sum, in today's dollars. It sat empty while
                                 this form saved and reloaded, so the number
                                 being stored was on screen nowhere; pushing a
                                 figure the reader cannot see is the one thing
                                 this modal must not do now that pushing is all
                                 it does. Neither neighbor is that figure:
                                 Today is what the groups cost now, Then is the
                                 plan grown to the retirement year. --}}
                            <tr class="fw-bold">
                                <td>Total</td>
                                <td class="text-end" id="spendTodayTotal">&mdash;</td>
                                <td class="text-end" id="spendPlannedTotal">&mdash;</td>
                                <td class="text-center text-body-secondary" aria-hidden="true">&rarr;</td>
                                <td class="text-end" id="spendFutureTotal">&mdash;</td>
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </div>

            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Cancel</button>
                <button type="submit" class="btn btn-primary" id="spendSubmit" disabled>Use this figure</button>
            </div>
        </form>
    </div>
</div>
