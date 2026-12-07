<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class PruneUploadsTest extends TestCase
{
    public function test_parked_uploads_older_than_a_day_are_deleted_and_newer_ones_kept(): void
    {
        $disk = Storage::fake();
        $disk->put('imports/7/old.csv', 'date,amount');
        $disk->put('imports/7/tracking/old.csv', 'date,amount');
        $disk->put('imports/9/new.csv', 'date,amount');
        $disk->put('exports/keep.csv', 'not an upload');
        $old = now()->subHours(25)->getTimestamp();
        touch($disk->path('imports/7/old.csv'), $old);
        touch($disk->path('imports/7/tracking/old.csv'), $old);
        touch($disk->path('exports/keep.csv'), $old);

        $this->artisan('finuoso:prune-uploads')->assertSuccessful();

        $disk->assertMissing('imports/7/old.csv');
        $disk->assertMissing('imports/7/tracking/old.csv');
        $this->assertFalse($disk->directoryExists('imports/7'), 'an emptied user folder goes too');
        $disk->assertExists('imports/9/new.csv');
        $disk->assertExists('exports/keep.csv');
    }

    public function test_it_is_scheduled(): void
    {
        $this->artisan('schedule:list')->expectsOutputToContain('finuoso:prune-uploads');
    }
}
