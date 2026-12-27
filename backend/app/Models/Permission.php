<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Permission extends Model
{
    protected $fillable = ['key', 'name_en', 'name_bn'];

    protected function casts(): array
    {
        return [

        ];
    }

    public function grants(): HasMany
    {
        return $this->hasMany(AdminPermissionGrant::class);
    }

    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'admin_permission_grants')->withTimestamps();
    }
}
