<?php

namespace App\Notifications;

use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;

/**
 * The framework's ResetPassword notification is not queued, so with a real
 * mail provider the /forgot-password request would block on Resend's API and
 * 500 on an outage — leaking provider state to an unauthenticated endpoint.
 * Queueing it keeps the response constant-time-ish and lets the worker retry.
 */
class ResetPasswordNotification extends ResetPassword implements ShouldQueue
{
    use Queueable;
}
