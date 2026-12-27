<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Linked external identity (e.g. Google) for a user.
 */
class OauthAccount extends Model
{
    protected $fillable = ['user_id', 'provider', 'provider_user_id', 'email'];

    protected function casts(): array
    {
        return [

        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
