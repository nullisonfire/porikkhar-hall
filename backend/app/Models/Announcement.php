<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

class Announcement extends Model
{
    protected $fillable = ['title_en', 'title_bn', 'body_en', 'body_bn', 'is_active', 'published_at', 'ends_at', 'target_type', 'target_role', 'target_level_id', 'display_type', 'is_important'];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'published_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_important' => 'boolean',
        ];
    }

    /** Display type (banner|modal|ticker); `type` mirrors this in payloads. */
    public function displayType(): string
    {
        return in_array($this->display_type, ['banner', 'modal', 'ticker'], true)
            ? $this->display_type
            : 'banner';
    }

    /** Live now: active, publish time reached, not yet ended. */
    public function scopePublished(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where(function (Builder $q) {
                $q->whereNull('published_at')->orWhere('published_at', '<=', now());
            })
            ->where(function (Builder $q) {
                $q->whereNull('ends_at')->orWhere('ends_at', '>=', now());
            })
            ->orderByDesc('is_important')
            ->orderByDesc('published_at')
            ->orderByDesc('id');
    }

    /**
     * Audience filter for a signed-in user: untargeted (all/null), their
     * role, or a level they actively subscribe to (level-targeted with
     * no level = any subscriber). Single source for student list +
     * dashboard so surfaces never disagree.
     *
     * @param  list<int>  $levelIds
     */
    public function scopeVisibleTo(Builder $query, User $user, array $levelIds, bool $hasAnySubscription): Builder
    {
        return $query->where(function (Builder $q) use ($user, $levelIds, $hasAnySubscription) {
            $q->where('target_type', 'all')->orWhereNull('target_type')
                ->orWhere(fn (Builder $q2) => $q2->where('target_type', 'role')->where('target_role', $user->role))
                ->orWhere(fn (Builder $q2) => $q2->where('target_type', 'level')
                    ->where(fn (Builder $q3) => $q3->whereIn('target_level_id', $levelIds ?: [0])
                        ->when($hasAnySubscription, fn (Builder $q4) => $q4->orWhereNull('target_level_id'))));
        });
    }
}
