<?php

namespace App\Console\Commands;

use App\Mail\TestMail;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Mail;
use Throwable;

class SendTestMail extends Command
{
    protected $signature = 'finuoso:mail-test {email : Address to send the test message to}';

    protected $description = 'Send a test email through the configured mailer to verify delivery';

    public function handle(): int
    {
        $email = $this->argument('email');

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("{$email} is not a valid email address.");

            return self::FAILURE;
        }

        $mailer = config('mail.default');
        $from = config('mail.from.address');

        if (blank($from)) {
            $this->error('MAIL_FROM_ADDRESS is not set — every send will fail until it is.');

            return self::FAILURE;
        }

        $this->line("Mailer:  {$mailer}");
        $this->line("From:    {$from}");
        $this->line("To:      {$email}");

        if ($mailer === 'resend' && blank(config('services.resend.key'))) {
            $this->error('RESEND_API_KEY is not set.');

            return self::FAILURE;
        }

        try {
            Mail::to($email)->send(new TestMail($mailer, now()->toDayDateTimeString()));
        } catch (Throwable $e) {
            $this->newLine();
            $this->error('Send failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();

        if ($mailer === 'log') {
            $this->info('Handed to the log mailer — check storage/logs/laravel.log.');
        } else {
            $this->info('Accepted by the mail provider. Check the inbox (and spam) for delivery.');
        }

        return self::SUCCESS;
    }
}
