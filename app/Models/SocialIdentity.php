<?php

namespace App\Models;

use App\Models\Concerns\BelongsToUser;
use Illuminate\Database\Eloquent\Model;

class SocialIdentity extends Model
{
    use BelongsToUser;

    protected $fillable = ['provider', 'provider_id', 'email', 'name', 'avatar_url'];
}
