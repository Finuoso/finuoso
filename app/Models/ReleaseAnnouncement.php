<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per version whose release notes have been mailed out.
 *
 * Deliberately *not* a BelongsToUser model, which every other table in this app is:
 * this records a fact about the deployment — "0.1.4 has been announced" — not about
 * a person, and finuoso:announce-release runs from the console with no authenticated
 * user at all. The missing user_id is the design, not an oversight.
 *
 * `version` is unique, and that index is the whole safety story: a redeploy of the
 * same tag, a rollback to an older one, and a second deploy.sh run after a partial
 * failure are all just "there is already a row for this version".
 *
 * A null `announced_at` means the version was recorded as already-shipped without
 * anyone being emailed — the create migration's backfill of the releases that
 * predate this feature.
 */
class ReleaseAnnouncement extends Model
{
    protected $fillable = ['version', 'notes_count', 'recipients', 'announced_at'];

    protected function casts(): array
    {
        return [
            'announced_at' => 'datetime',
        ];
    }
}
