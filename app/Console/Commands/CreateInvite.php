<?php

namespace App\Console\Commands;

use App\Mail\InvitationMail;
use App\Models\Invitation;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class CreateInvite extends Command
{
    protected $signature = 'finuoso:invite {email : Address to invite} {--send : Also email the invitation}';

    protected $description = 'Create an invitation and print its accept URL (add --send to email it too)';

    public function handle(): int
    {
        $email = Str::lower($this->argument('email'));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("{$email} is not a valid email address.");

            return self::FAILURE;
        }

        if (User::query()->where('email', $email)->exists()) {
            $this->error("{$email} already has an account.");

            return self::FAILURE;
        }

        if (Invitation::query()->valid()->where('email', $email)->exists()) {
            $this->error("{$email} already has a pending invitation.");

            return self::FAILURE;
        }

        [$invitation, $plainToken] = Invitation::issue($email);
        $acceptUrl = route('invite.show', $plainToken);

        $this->info("Invitation created for {$email} (expires {$invitation->expires_at->toFormattedDateString()}).");
        $this->line('Accept URL: '.$acceptUrl);

        if ($this->option('send')) {
            Mail::to($email)->send(new InvitationMail($invitation, $acceptUrl));
            $this->line('Queued the invitation email — the queue worker delivers it.');
        }

        return self::SUCCESS;
    }
}
