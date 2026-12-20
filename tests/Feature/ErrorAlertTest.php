<?php

namespace Tests\Feature;

use App\Listeners\AlertOnError;
use App\Mail\ErrorAlertMail;
use App\Models\User;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Validation\ValidationException;
use PDOException;
use RuntimeException;
use Tests\TestCase;

class ErrorAlertTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['finuoso.alerts.email' => 'ops@example.com']);

        Route::middleware('web')->group(function () {
            Route::get('/_test/boom/{token}', fn () => throw new RuntimeException('the ledger exploded'));
            Route::get('/_test/other', fn () => throw new RuntimeException('a different bug'));
            Route::get('/_test/invalid', fn () => throw ValidationException::withMessages(['amount' => 'Required.']));
        });
    }

    public function test_a_page_that_breaks_mails_the_operator(): void
    {
        Mail::fake();

        $this->get('/_test/boom/secret-token-value')->assertStatus(500);

        Mail::assertSent(ErrorAlertMail::class, function (ErrorAlertMail $mail) {
            return $mail->hasTo('ops@example.com')
                && $mail->exceptionClass === RuntimeException::class
                && $mail->message === 'the ledger exploded'
                && str_starts_with($mail->where, 'tests/Feature/ErrorAlertTest.php:');
        });
    }

    public function test_the_mail_names_the_route_pattern_never_the_path(): void
    {
        // /invite/{token} and /reset-password/{token} carry a secret in the path.
        Mail::fake();

        $this->get('/_test/boom/secret-token-value');

        Mail::assertSent(ErrorAlertMail::class, function (ErrorAlertMail $mail) {
            return $mail->request === 'GET /_test/boom/{token}'
                && ! str_contains($mail->render(), 'secret-token-value');
        });
    }

    public function test_it_names_the_signed_in_user_by_id(): void
    {
        Mail::fake();
        $user = User::factory()->create();

        $this->actingAs($user)->get('/_test/other');

        Mail::assertSent(ErrorAlertMail::class, fn (ErrorAlertMail $mail) => $mail->userId === $user->id
            && ! str_contains($mail->render(), $user->email));
    }

    public function test_one_spot_mails_once_per_cooldown(): void
    {
        // A page that breaks breaks for everyone who opens it.
        Mail::fake();

        $this->get('/_test/boom/a');
        $this->get('/_test/boom/b');
        $this->get('/_test/boom/c');

        Mail::assertSentCount(1);
    }

    public function test_a_second_spot_is_still_heard(): void
    {
        Mail::fake();

        $this->get('/_test/boom/a');
        $this->get('/_test/other');

        Mail::assertSentCount(2);
    }

    public function test_the_hourly_cap_holds_across_spots(): void
    {
        Mail::fake();
        config(['finuoso.alerts.errors.max_mails_per_hour' => 2]);
        $alert = app(AlertOnError::class);

        // Three exceptions, each made on its own line, so three spots.
        $alert->report(new RuntimeException('one'));
        $alert->report(new RuntimeException('two'));
        $alert->report(new RuntimeException('three'));

        Mail::assertSentCount(2);
    }

    public function test_what_the_handler_does_not_report_is_not_mailed(): void
    {
        Mail::fake();

        $this->get('/_test/invalid');
        $this->get('/no-such-page');

        Mail::assertNothingSent();
    }

    public function test_no_alert_address_sends_nothing(): void
    {
        Mail::fake();
        config(['finuoso.alerts.email' => '']);

        $this->get('/_test/boom/a')->assertStatus(500);

        Mail::assertNothingSent();
    }

    public function test_a_failing_mailer_never_replaces_the_error(): void
    {
        // Nothing guards a report callback: a throw here would be reported in
        // place of the original, or worse.
        Mail::shouldReceive('to')->andThrow(new RuntimeException('Resend is down'));
        Log::shouldReceive('error')->once()->withArgs(fn ($message) => $message === 'Could not send the error alert');

        app(AlertOnError::class)->report(new RuntimeException('the real error'));
    }

    public function test_a_query_error_is_named_without_its_values(): void
    {
        $previous = new PDOException("SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry 'someone@example.com'");
        $previous->errorInfo = ['23000', 1062, "Duplicate entry 'someone@example.com' for key 'users_email_unique'"];

        $e = new QueryException('mysql', 'insert into users (email) values (?)', ['someone@example.com'], $previous);

        $message = AlertOnError::message($e);

        $this->assertSame('SQLSTATE[23000] (1062) in: insert into users (email) values (?)', $message);
        $this->assertStringNotContainsString('someone@example.com', $message);
    }

    public function test_the_spot_is_the_first_frame_in_the_apps_own_code(): void
    {
        // Thrown from inside the framework, so its own file is under vendor/.
        try {
            collect([1])->sole(fn () => false);
        } catch (\Throwable $e) {
            $this->assertStringContainsString('/vendor/', $e->getFile());
            $this->assertStringStartsWith('tests/Feature/ErrorAlertTest.php:', AlertOnError::where($e));

            return;
        }

        $this->fail('sole() should have thrown');
    }

    public function test_the_alert_is_not_queued(): void
    {
        // The error being reported may be the queue's.
        $this->assertNotInstanceOf(ShouldQueue::class, new ErrorAlertMail(
            'Finuoso', 'https://example.test', '0.4.3', 'RuntimeException', 'boom', 'app/Foo.php:1', null, null, 60, 'now'
        ));
    }

    public function test_the_mail_reads(): void
    {
        $mail = new ErrorAlertMail(
            appName: 'Finuoso',
            appUrl: 'https://example.test',
            version: '0.4.3',
            exceptionClass: 'Illuminate\View\ViewException',
            message: 'Undefined variable $year',
            where: 'resources/views/budget/index.blade.php:12',
            request: 'GET /budget/{year?}',
            userId: 7,
            cooldownMinutes: 60,
            occurredAt: 'Sat, Dec 19, 2026 9:00 AM',
        );

        $mail->assertHasSubject('[Finuoso] Error: ViewException at resources/views/budget/index.blade.php:12');
        $mail->assertSeeInHtml('GET /budget/{year?}');
        $mail->assertSeeInHtml('#7');
        $mail->assertSeeInHtml('not mailed for 60 minutes');
    }
}
