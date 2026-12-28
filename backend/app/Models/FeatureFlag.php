<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FeatureFlag extends Model
{
    protected $fillable = ['key', 'name_en', 'name_bn', 'description', 'is_enabled', 'is_public'];

    protected function casts(): array
    {
        return [
            'is_enabled' => 'boolean',
            'is_public' => 'boolean',
        ];
    }
}
