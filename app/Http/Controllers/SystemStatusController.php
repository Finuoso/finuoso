<?php

namespace App\Http\Controllers;

use App\Services\StatusReporter;
use Illuminate\View\View;

/**
 * The operator's status page — how the platform itself is doing, as opposed to
 * how anybody's money is doing. See docs/status-reporting.md.
 *
 * Gated by `view-system-status` on the route, so there is no authorize() call
 * here — the InvitationController shape. A router and nothing else: every
 * figure comes from StatusReporter, which the console command and the emailed
 * digest read too, so the three can never quote different numbers.
 */
class SystemStatusController extends Controller
{
    public function index(StatusReporter $reporter): View
    {
        return view('settings.status', ['report' => $reporter->cached()]);
    }
}
