<nav class="navbar navbar-expand-md bg-body-tertiary fixed-top" data-bs-theme="dark">
    <div class="container-fluid">
        <a class="navbar-brand" href="{{ route('home') }}">
            <img src="{{ asset('images/finuoso_logo.svg') }}" alt="Finuoso" class="navbar-logo">
        </a>
        {{-- The color-mode toggle rides with the hamburger rather than living inside the
             collapse: on a phone it is a one-tap control that should not cost opening the
             menu first. .navbar-toggler is display:none at >=md on its own, and
             .order-md-last (a min-width rule, so it is inert below md) moves the wrapper
             back past the collapse, which is what keeps the desktop order
             brand -> nav -> user menu -> toggle. Leaving the wrapper at order 0 below md
             is equally deliberate: .navbar-collapse is flex-basis 100%, so anything
             ordered after it lands on a third line of its own. --}}
        <div class="d-flex align-items-center gap-2 order-md-last ms-md-2">
            <button id="theme-toggle" type="button" class="btn btn-outline-light btn-sm"
                    data-save-url="{{ route('settings.appearance.update') }}"
                    aria-label="Switch color mode" title="Switch color mode">
                <svg class="theme-icon-moon" xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                     viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                    <path d="M6 .278a.768.768 0 0 1 .08.858 7.208 7.208 0 0 0-.878 3.46c0 4.021 3.278 7.277 7.318 7.277.527 0 1.04-.055 1.533-.16a.787.787 0 0 1 .81.316.733.733 0 0 1-.031.893A8.349 8.349 0 0 1 8.344 16C3.734 16 0 12.286 0 7.71 0 4.266 2.114 1.312 5.124.06A.752.752 0 0 1 6 .278z"/>
                </svg>
                <svg class="theme-icon-sun d-none" xmlns="http://www.w3.org/2000/svg" width="16" height="16"
                     viewBox="0 0 16 16" fill="currentColor" aria-hidden="true">
                    <path d="M8 11a3 3 0 1 1 0-6 3 3 0 0 1 0 6zm0 1a4 4 0 1 0 0-8 4 4 0 0 0 0 8zM8 0a.5.5 0 0 1 .5.5v2a.5.5 0 0 1-1 0v-2A.5.5 0 0 1 8 0zm0 13a.5.5 0 0 1 .5.5v2a.5.5 0 0 1-1 0v-2A.5.5 0 0 1 8 13zm8-5a.5.5 0 0 1-.5.5h-2a.5.5 0 0 1 0-1h2a.5.5 0 0 1 .5.5zM3 8a.5.5 0 0 1-.5.5h-2a.5.5 0 0 1 0-1h2A.5.5 0 0 1 3 8zm10.657-5.657a.5.5 0 0 1 0 .707l-1.414 1.415a.5.5 0 1 1-.707-.708l1.414-1.414a.5.5 0 0 1 .707 0zm-9.193 9.193a.5.5 0 0 1 0 .707L3.05 13.657a.5.5 0 0 1-.707-.707l1.414-1.414a.5.5 0 0 1 .707 0zm9.193 2.121a.5.5 0 0 1-.707 0l-1.414-1.414a.5.5 0 0 1 .707-.707l1.414 1.414a.5.5 0 0 1 0 .707zM4.464 4.465a.5.5 0 0 1-.707 0L2.343 3.05a.5.5 0 1 1 .707-.707l1.414 1.414a.5.5 0 0 1 0 .708z"/>
                </svg>
            </button>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#mainNav"
                    aria-controls="mainNav" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
        </div>

        <div class="collapse navbar-collapse" id="mainNav">
            <ul class="navbar-nav me-auto">
                <li class="nav-item">
                    <a class="nav-link {{ request()->routeIs('dashboard') ? 'active' : '' }}"
                       href="{{ route('dashboard') }}">Dashboard</a>
                </li>
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle {{ request()->routeIs('budget.*', 'categories.*', 'tracking.*', 'reports.*') ? 'active' : '' }}"
                       href="#" data-bs-toggle="dropdown" aria-expanded="false">Budgeting</a>
                    {{-- Every item carries its own active state, not just the parent: below md
                         the parent is a muted section label (see the flattened-navbar block in
                         app.scss), so without this nothing would mark the current page. --}}
                    <ul class="dropdown-menu">
                        <li><a class="dropdown-item {{ request()->routeIs('budget.*') ? 'active' : '' }}"
                               href="{{ route('budget.index') }}">Budget Planner</a></li>
                        <li><a class="dropdown-item {{ request()->routeIs('tracking.*') ? 'active' : '' }}"
                               href="{{ route('tracking.index') }}">Tracking Worksheet</a></li>
                        <li><a class="dropdown-item {{ request()->routeIs('reports.*') ? 'active' : '' }}"
                               href="{{ route('reports.budget') }}">Budget Report</a></li>
                    </ul>
                </li>
                @if (auth()->user()->settings->accounts_enabled)
                    <li class="nav-item dropdown">
                        <a class="nav-link dropdown-toggle {{ request()->routeIs('accounts.*', 'ledger.*', 'import.*', 'transactions.*') ? 'active' : '' }}"
                           href="#" data-bs-toggle="dropdown" aria-expanded="false">Accounts</a>
                        <ul class="dropdown-menu">
                            {{-- The route's account is only a model once binding has run; on an
                                 error page for somebody else's account it is still the raw id. --}}
                            @php($openAccount = request()->route('account'))
                            @foreach ($menuAccounts as $menuAccount)
                                <li><a class="dropdown-item {{ request()->routeIs('ledger.index') && $openAccount instanceof \App\Models\Account && $openAccount->is($menuAccount) ? 'active' : '' }}"
                                       href="{{ route('ledger.index', $menuAccount) }}">{{ $menuAccount->name }}</a></li>
                            @endforeach
                            @if ($menuAccounts->isNotEmpty())
                                <li><hr class="dropdown-divider"></li>
                            @endif
                            <li><a class="dropdown-item {{ request()->routeIs('accounts.*') ? 'active' : '' }}"
                                   href="{{ route('accounts.index') }}">Manage Accounts</a></li>
                        </ul>
                    </li>
                @endif
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle {{ request()->routeIs('retirement.*', 'savings-goals.*', 'debts.*', 'debt-advisor', 'life-insurance.*', 'insurance.*', 'health-insurance.*') ? 'active' : '' }}"
                       href="#" data-bs-toggle="dropdown" aria-expanded="false">Financial Planning</a>
                    <ul class="dropdown-menu">
                        <li><a class="dropdown-item {{ request()->routeIs('savings-goals.*') ? 'active' : '' }}"
                               href="{{ route('savings-goals.index') }}">Savings Goals</a></li>
                        <li><a class="dropdown-item {{ request()->routeIs('debt-advisor', 'debts.*') ? 'active' : '' }}"
                               href="{{ route('debt-advisor') }}">Debt Advisor</a></li>
                        {{-- Optional tools: an entry per module this user has turned on
                             (docs/module-rules.md), in the registry's order. --}}
                        @foreach ($enabledModules as $module)
                            <li><a class="dropdown-item {{ request()->routeIs(...$module->routePatterns()) ? 'active' : '' }}"
                                   href="{{ route($module->homeRoute()) }}">{{ $module->label() }}</a></li>
                        @endforeach
                        <li><a class="dropdown-item {{ request()->routeIs('retirement.*') ? 'active' : '' }}"
                               href="{{ route('retirement.index') }}">Retirement</a></li>
                        {{-- The Manage Accounts shape: a divider, then the page that decides
                             what the menu above it holds. Absent when the instance offers no
                             tools, since the page would have nothing to manage. --}}
                        @if ($offersModules)
                            <li><hr class="dropdown-divider"></li>
                            <li><a class="dropdown-item {{ request()->routeIs('settings.tools') ? 'active' : '' }}"
                                   href="{{ route('settings.tools') }}">Manage Tools</a></li>
                        @endif
                    </ul>
                </li>
            </ul>

            <ul class="navbar-nav">
                {{-- Not in the user dropdown any more: these are meant to be
                     short-lived (see EnactmentStaleRule), so the link only
                     exists at all while there is something open, and sits
                     right beside the user menu — the last thing seen before
                     it — rather than one level down inside it. --}}
                @if ($openFollowUpsCount > 0)
                    <li class="nav-item">
                        <a class="nav-link fw-semibold text-warning-emphasis {{ request()->routeIs('enactment.*') ? 'active' : '' }}"
                           href="{{ route('enactment.index') }}">
                            To-do
                            <span class="badge text-bg-warning rounded-pill">{{ $openFollowUpsCount }}</span>
                        </a>
                    </li>
                @endif
                <li class="nav-item dropdown">
                    <a class="nav-link dropdown-toggle {{ request()->routeIs('settings.*', 'situation.*') ? 'active' : '' }}"
                       href="#" data-bs-toggle="dropdown" aria-expanded="false">{{ auth()->user()->name }}</a>
                    <ul class="dropdown-menu dropdown-menu-end">
                        {{-- Invitations, System status and People are sibling pages rather than
                             Settings tabs, so Settings must not light up on any of them — hence
                             the three exclusions rather than a bare settings.*. --}}
                        <li><a class="dropdown-item {{ request()->routeIs('settings.*') && ! request()->routeIs('settings.invitations') && ! request()->routeIs('settings.status') && ! request()->routeIs('settings.users') ? 'active' : '' }}"
                               href="{{ route('settings.general') }}">Settings</a></li>
                        <li><a class="dropdown-item {{ request()->routeIs('situation.*') ? 'active' : '' }}"
                               href="{{ route('situation.index') }}">Your Situation</a></li>
                        {{-- Deliberately in here rather than the main nav: guidance
                             reaches a casual user through the banner and the Next
                             Steps widget, and this page is the deep dive for
                             someone who has gone looking for it. Labeled to match
                             that widget rather than the page's own "Suggestions"
                             title, since this is the link that stands in for it. --}}
                        <li><a class="dropdown-item {{ request()->routeIs('guidance.*') ? 'active' : '' }}"
                               href="{{ route('guidance.index') }}">Next Steps</a></li>
                        {{-- Beside Next Steps for its reason: both are places a
                             reader goes looking rather than destinations the main
                             nav should spend a slot on. Aimed at the page the reader
                             is on, so it opens on the topic about that page — the
                             help.for route resolves it on the click, and falls back
                             to the index when nothing claims the page. --}}
                        @php($helpPage = request()->route()?->getName())
                        <li><a class="dropdown-item {{ request()->routeIs('help.*') ? 'active' : '' }}"
                               href="{{ $helpPage && ! request()->routeIs('help.*') ? route('help.for', $helpPage) : route('help.index') }}">Help</a></li>
                        <li><a class="dropdown-item" href="#" data-bs-toggle="modal" data-bs-target="#feedbackModal">Feedback</a></li>
                        @can('view-system-status')
                            <li><a class="dropdown-item {{ request()->routeIs('settings.status') ? 'active' : '' }}"
                                   href="{{ route('settings.status') }}">System status</a></li>
                        @endcan
                        @can('manage-invitations')
                            <li><a class="dropdown-item {{ request()->routeIs('settings.invitations') ? 'active' : '' }}"
                                   href="{{ route('settings.invitations') }}">Invitations</a></li>
                        @endcan
                        @can('manage-users')
                            <li><a class="dropdown-item {{ request()->routeIs('settings.users') ? 'active' : '' }}"
                                   href="{{ route('settings.users') }}">People</a></li>
                        @endcan
                        {{-- A static demo page has nobody to sign out. --}}
                        @unless (config('finuoso.demo.snapshot'))
                            <li><hr class="dropdown-divider"></li>
                            <li>
                                <form method="post" action="{{ route('logout') }}">
                                    @csrf
                                    <button type="submit" class="dropdown-item">Sign out</button>
                                </form>
                            </li>
                        @endunless
                    </ul>
                </li>
            </ul>
        </div>
    </div>
</nav>
