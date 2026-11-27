@extends('layouts.app')

@section('title', 'Finuoso: Settings — Appearance')

@section('content')
    <x-settings-layout title="Appearance">
        <div id="appearanceForm">
            <div class="card mb-4">
                <div class="card-header">Color mode</div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        Saved to your account, so it follows you to every browser you sign in from.
                        The moon/sun button in the top bar flips between light and dark and saves
                        the change here too.
                    </p>

                    @foreach ($colorModes as $mode)
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="theme"
                                   value="{{ $mode->value }}" id="theme_{{ $mode->value }}"
                                   @checked($settings->theme === $mode)>
                            <label class="form-check-label" for="theme_{{ $mode->value }}">
                                {{ $mode->label() }}
                                <span class="d-block small text-body-secondary">{{ $mode->description() }}</span>
                            </label>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">Density</div>
                <div class="card-body">
                    @foreach ($densities as $density)
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="density"
                                   value="{{ $density->value }}" id="density_{{ $density->value }}"
                                   @checked($settings->density === $density)>
                            <label class="form-check-label" for="density_{{ $density->value }}">
                                {{ $density->label() }}
                                <span class="d-block small text-body-secondary">{{ $density->description() }}</span>
                            </label>
                        </div>
                    @endforeach
                </div>
            </div>

            <div class="card mb-4">
                <div class="card-header">Category lists</div>
                <div class="card-body">
                    <p class="text-body-secondary">
                        How every category picker orders its choices — the ledger, the import
                        previews and the reports. Typing in a closed picker jumps to the first
                        name starting with those letters, which is easiest to predict alphabetically.
                    </p>

                    @foreach ($categorySorts as $sort)
                        <div class="form-check mb-2">
                            <input class="form-check-input" type="radio" name="category_sort"
                                   value="{{ $sort->value }}" id="category_sort_{{ $sort->value }}"
                                   @checked($settings->category_sort === $sort)>
                            <label class="form-check-label" for="category_sort_{{ $sort->value }}">
                                {{ $sort->label() }}
                                <span class="d-block small text-body-secondary">{{ $sort->description() }}</span>
                            </label>
                        </div>
                    @endforeach
                </div>
            </div>
        </div>
    </x-settings-layout>
@endsection

@push('scripts')
<script type="module" @cspNonce>
    // Preview the choice as it is made — a color setting you cannot see until it
    // saves is a guess — and save it immediately, the same instant-save every other
    // preference control in the app already gets.
    const indicator = window.createAutosaveIndicator();
    const url = '{{ route('settings.appearance.update') }}';

    function currentTheme() {
        return document.querySelector('#appearanceForm input[name="theme"]:checked').value;
    }

    function currentDensity() {
        return document.querySelector('#appearanceForm input[name="density"]:checked').value;
    }

    function currentCategorySort() {
        return document.querySelector('#appearanceForm input[name="category_sort"]:checked').value;
    }

    function save(payload) {
        indicator.begin();
        window.apiFetch(url, { method: 'PUT', body: payload })
            .then(() => indicator.end())
            .catch(() => indicator.end({ failed: true }));
    }

    document.querySelectorAll('#appearanceForm input[name="theme"]').forEach((input) => {
        input.addEventListener('change', () => {
            window.applyThemePreference(input.value);
            save({ theme: input.value, density: currentDensity(), category_sort: currentCategorySort() });
        });
    });

    document.querySelectorAll('#appearanceForm input[name="density"]').forEach((input) => {
        input.addEventListener('change', () => {
            document.body.setAttribute('data-density', input.value);
            save({ theme: currentTheme(), density: input.value, category_sort: currentCategorySort() });
        });
    });

    // Nothing to preview on this page — no picker is drawn here — so the choice
    // just saves, and the next page with a category list renders in it.
    document.querySelectorAll('#appearanceForm input[name="category_sort"]').forEach((input) => {
        input.addEventListener('change', () => {
            save({ theme: currentTheme(), density: currentDensity(), category_sort: input.value });
        });
    });
</script>
@endpush
