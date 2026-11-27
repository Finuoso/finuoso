{{--
    "What to go do now" — the open follow-ups this page's own applies left behind.

    Deliberately a *summary* rather than a second copy of the follow-ups page:
    it lists the titles and links onward, with no tick controls. Ticking lives in
    one place, so there is one thing to keep in step and no chance of two
    surfaces disagreeing about what is done. The card exists because the moment
    after applying is when this is most relevant, and both applies redirect here.

    Renders nothing at all when there is nothing open, which is the ordinary
    state — a card saying "no follow-ups" would be noise on every visit.

    @param $items  Collection<App\Models\EnactmentItem>
--}}
@if ($items->isNotEmpty())
    <div class="card border-warning mb-4">
        <div class="card-header">What to go do now</div>
        <div class="card-body">
            <p class="text-body-secondary small">
                Finuoso has already changed your records. These are the parts only you can do &mdash;
                until they are done, the figures on this page are running ahead of reality.
            </p>

            <ul class="list-unstyled mb-3">
                @foreach ($items as $item)
                    <li class="mb-1">
                        <strong>{{ $item->title }}</strong>
                        <span class="text-body-secondary small">&mdash; {{ $item->whoWith() }}</span>
                    </li>
                @endforeach
            </ul>

            <a class="btn btn-sm btn-outline-secondary" href="{{ route('enactment.index') }}">
                Tick these off
            </a>
        </div>
    </div>
@endif
