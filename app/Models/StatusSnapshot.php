<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One day's reading of the platform's stocks — see docs/status-reporting.md.
 *
 * Deliberately **not** a BelongsToUser model: it is the one domain table in this
 * app that is about the installation rather than about a person, which is also
 * why it carries no user_id and is reachable only behind the view-system-status
 * gate.
 */
class StatusSnapshot extends Model
{
    protected $fillable = [
        'captured_on',
        'users_total',
        'users_created',
        'sessions_active',
        'jobs_pending',
        'jobs_failed',
        'database_bytes',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'captured_on' => 'date',
            'users_total' => 'integer',
            'users_created' => 'integer',
            'sessions_active' => 'integer',
            'jobs_pending' => 'integer',
            'jobs_failed' => 'integer',
            // Not `integer`: a 4-byte PHP int is fine here, but the column is a
            // bigint and the cast is what keeps a JSON-encoded payload honest.
            'database_bytes' => 'integer',
            'payload' => 'array',
        ];
    }
}
