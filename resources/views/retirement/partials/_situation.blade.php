{{--
    The retirement half of the reader's situation, on the page that projects from
    it. The facts themselves live on /situation (docs/situation-rules.md) and this
    is a second door onto them, never a second copy: both draw
    situation/_fields.blade.php and post to the one endpoint.

    Before there is a plan the page has nothing to show, so it asks outright, and
    only for what a projection cannot start without: inflation and tax take their
    defaults and wait in the modal. Once there is one, the facts are a line under
    the answer with Edit beside it.
--}}
@use(App\Situation\SituationFact)
@php($situation = \App\Models\Situation::current())
@if (! $plan)
    <div class="card mb-4">
        <div class="card-header">Your situation</div>
        <div class="card-body">
            <form method="post" action="{{ route('situation.update') }}">
                @csrf
                @method('PUT')
                <input type="hidden" name="ask" value="1">
                @include('situation._fields', [
                    'facts' => array_values(array_filter(
                        [SituationFact::BirthDate, SituationFact::RetirementAge, SituationFact::LifeExpectancy],
                        fn (SituationFact $fact) => ! $fact->isAnswered($situation, null),
                    )),
                    'prefix' => 'plan',
                    'required' => true,
                ])
                <button type="submit" class="btn btn-primary mt-3">Start projecting</button>
            </form>
        </div>
    </div>
@else
    @php($percent = fn ($value) => (float) $value.'%')
    <div class="card mb-4">
        <div class="card-header section-head">
            Your situation
            <button type="button" class="btn btn-sm btn-outline-secondary" data-bs-toggle="modal"
                    data-bs-target="#retirementSituationModal">Edit</button>
        </div>
        <div class="card-body">
            <p class="mb-1">
                Born {{ $plan->birth_date->format('M j, Y') }}
                &middot; retiring at {{ $plan->target_retirement_age }}
                &middot; planning until {{ $plan->life_expectancy }}
                &middot; {{ $percent($plan->spend_growth_pct) }} inflation
                &middot; {{ $percent($plan->retirement_tax_rate_pct) }} tax in retirement
                @if ($plan->hasTargetOverride())
                    &middot; aiming for <x-money :amount="$plan->target_amount" :precision="0" />
                @endif
            </p>
            <a class="small" href="{{ route('situation.index') }}">See everything in your situation</a>
        </div>
    </div>
    @include('situation._modal', [
        'id' => 'retirementSituationModal',
        'title' => 'Your situation',
        'facts' => [SituationFact::BirthDate, ...SituationFact::retirement()],
        'recommended' => $projection['required_pot'] ?? null,
    ])
@endif
