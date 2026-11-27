<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * The two halves of the upload ceiling in StagesCsvUploads: a per-minute count
 * of files actually uploaded, and a cap on how many one user has parked.
 */
class CsvUploadCeilingTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Account $account;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->user = $this->signIn();
        $this->account = Account::factory()->for($this->user)->create();
    }

    private function upload(): TestResponse
    {
        return $this->post("/accounts/{$this->account->id}/import/preview", [
            'file' => UploadedFile::fake()->createWithContent('bank.csv', "Date,Description,Amount\n2026-03-01,Coffee,-4.50\n"),
        ]);
    }

    public function test_uploads_past_the_ceiling_are_refused_with_a_429(): void
    {
        config()->set('finuoso.limits.csv_uploads_per_minute', 2);

        $this->upload()->assertOk();
        $this->upload()->assertOk();
        $this->upload()->assertStatus(429);
    }

    public function test_re_previewing_a_parked_file_does_not_spend_the_allowance(): void
    {
        // Remapping a column or flipping signs re-posts the token without a file.
        config()->set('finuoso.limits.csv_uploads_per_minute', 1);

        $this->upload()->assertOk();
        $token = basename(Storage::files('imports/'.$this->user->id)[0], '.csv');

        for ($i = 0; $i < 5; $i++) {
            $this->post("/accounts/{$this->account->id}/import/preview", ['token' => $token])->assertOk();
        }
    }

    public function test_the_parked_directory_never_grows_past_its_cap(): void
    {
        config()->set('finuoso.limits.parked_uploads', 2);

        // Ages set on the file itself: lastModified() reads the real mtime,
        // which travel() does not move, and three uploads in one second would
        // tie and leave the eviction order to chance.
        $this->upload()->assertOk();
        $first = Storage::files('imports/'.$this->user->id)[0];
        touch(Storage::path($first), time() - 120);

        $this->upload()->assertOk();
        $second = collect(Storage::files('imports/'.$this->user->id))->reject(fn ($f) => $f === $first)->first();
        touch(Storage::path($second), time() - 60);

        $this->upload()->assertOk();

        $files = Storage::files('imports/'.$this->user->id);
        $this->assertCount(2, $files);
        $this->assertNotContains($first, $files);
    }
}
