<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes parked import files nobody came back for.
 *
 * An uploaded CSV is parked under imports/<user id>/ between the upload and
 * the confirm (StagesCsvUploads), and is a full bank statement export. The
 * only clean-up ran on the *next* upload by the same user and only in that
 * user's own folder, so an abandoned upload by someone who never imported
 * again stayed on disk for good — after their account was deleted, too. Same
 * cutoff as that per-user sweep: a day is far longer than any import takes.
 */
class PruneUploads extends Command
{
    protected $signature = 'finuoso:prune-uploads {--hours=24 : Delete parked uploads older than this}';

    protected $description = 'Delete parked import uploads older than a day';

    public function handle(): int
    {
        $cutoff = now()->subHours(max(1, (int) $this->option('hours')))->getTimestamp();
        $deleted = 0;

        foreach (Storage::allFiles('imports') as $file) {
            if (Storage::lastModified($file) < $cutoff && Storage::delete($file)) {
                $deleted++;
            }
        }

        // Folders a deleted file leaves empty, so a gone user leaves nothing.
        foreach (array_reverse(Storage::allDirectories('imports')) as $dir) {
            if (Storage::allFiles($dir) === []) {
                Storage::deleteDirectory($dir);
            }
        }

        $this->info("Deleted {$deleted} parked upload(s).");

        return self::SUCCESS;
    }
}
