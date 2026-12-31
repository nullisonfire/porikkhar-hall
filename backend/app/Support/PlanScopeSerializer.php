<?php

namespace App\Support;

use App\Models\Level;
use App\Models\Track;
use Illuminate\Database\Eloquent\Model;

/**
 * Scope serialization for plans/subscriptions/vouchers: a scoped plan
 * must say WHICH track/levels it unlocks (localized names + parent
 * track), not just carry a bare level_id the client renders as
 * "One level".
 *
 * scopeFields() contract (frontend):
 *   scope_type: 'all'|'track'|'levels'
 *   track_id: ?int, track: {id,name_en,name_bn,slug}|null
 *   level_ids: int[] — levels scope: its levels; track scope: the
 *              track's current levels (dynamic); all: []
 *   levels: [{id,name_en,name_bn,slug,track_id,track{...}}]
 *   level_id / level: legacy single-level fields (null unless the
 *              scope is exactly one level)
 */
class PlanScopeSerializer
{
    /** @return array<string, mixed>|null */
    public static function level(?int $levelId): ?array
    {
        if ($levelId === null) {
            return null;
        }
        $level = Level::query()->with('track:id,name_en,name_bn,slug')->find($levelId);

        return $level === null ? null : self::fromLevel($level);
    }

    /** @return array<string, mixed> */
    public static function fromLevel(Level $level): array
    {
        $track = $level->relationLoaded('track') ? $level->track : $level->track()->first();

        return [
            'id' => (int) $level->id,
            'name_en' => $level->name_en,
            'name_bn' => $level->name_bn,
            'slug' => $level->slug,
            'track_id' => $level->track_id !== null ? (int) $level->track_id : null,
            'track' => $track === null ? null : self::fromTrack($track),
        ];
    }

    /** @return array<string, mixed>|null */
    public static function track(?int $trackId): ?array
    {
        if ($trackId === null) {
            return null;
        }
        $track = Track::query()->find($trackId);

        return $track === null ? null : self::fromTrack($track);
    }

    /** @return array<string, mixed> */
    public static function fromTrack(Track $track): array
    {
        return [
            'id' => (int) $track->id,
            'name_en' => $track->name_en,
            'name_bn' => $track->name_bn,
            'slug' => $track->slug,
        ];
    }

    /**
     * Full scope fields for a plan/subscription/voucher model.
     *
     * @return array{scope_type: string, track_id: ?int, track: ?array, level_ids: list<int>, levels: list<array>, level_id: ?int, level: ?array}
     */
    public static function scopeFields(Model $model): array
    {
        return self::scopeFieldsFromScope(PlanScope::fromModel($model));
    }

    /** @param array{scope_type: string, track_id: ?int, level_ids: list<int>, level_id: ?int} $scope */
    public static function scopeFieldsFromScope(array $scope): array
    {
        $levelIds = $scope['scope_type'] === 'track'
            ? PlanScope::trackLevelIds($scope['track_id'] ?? null)
            : array_values($scope['level_ids'] ?? []);
        $levels = $levelIds === [] ? [] : Level::query()
            ->with('track:id,name_en,name_bn,slug')
            ->whereIn('id', $levelIds)->orderBy('sort_order')->orderBy('id')->get()
            ->map(fn (Level $level): array => self::fromLevel($level))->all();
        // Keep level_ids aligned with levels that still exist.
        $levelIds = array_map(fn (array $l): int => $l['id'], $levels);
        $legacyLevelId = $scope['level_id'] ?? null;

        return [
            'scope_type' => $scope['scope_type'],
            'track_id' => $scope['track_id'] ?? null,
            'track' => self::track($scope['track_id'] ?? null),
            'level_ids' => $levelIds,
            'levels' => $levels,
            'level_id' => $legacyLevelId,
            'level' => $legacyLevelId !== null ? self::level((int) $legacyLevelId) : null,
        ];
    }
}
