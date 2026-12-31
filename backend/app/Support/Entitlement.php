<?php

namespace App\Support;

use App\Models\Level;
use App\Models\Subscription;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Central entitlement: the union of a user's active subscriptions.
 * Every surface that gates subscription content (question bank,
 * catalog tree, exam pool, eligible/locked counts, announcements)
 * reads coverage from here so they can never disagree.
 *
 * Scope semantics (see PlanScope): 'all' covers everything, 'track'
 * covers every current level of the track (dynamic — levels added
 * later are included), 'levels' covers exactly its pivot levels
 * (plus the legacy level_id for pre-scope rows).
 */
class Entitlement
{
    /**
     * @return array{all: bool, level_ids: list<int>}
     *         level_ids is the union of covered levels (track scopes
     *         expanded); when all=true it may be partial — check all
     *         first.
     */
    public static function covered(int $userId): array
    {
        $all = false;
        $levelIds = [];
        $trackIds = [];
        foreach (self::activeScopes($userId) as $scope) {
            match ($scope['scope_type']) {
                'all' => $all = true,
                'track' => $trackIds[] = $scope['track_id'],
                default => $levelIds = array_merge($levelIds, $scope['level_ids']),
            };
        }
        $trackIds = array_values(array_filter(array_unique($trackIds)));
        if ($trackIds !== []) {
            $levelIds = array_merge($levelIds, Level::query()
                ->whereIn('track_id', $trackIds)->pluck('id')
                ->map(fn ($id) => (int) $id)->all());
        }
        $levelIds = array_values(array_unique(array_map('intval', $levelIds)));
        sort($levelIds);

        return ['all' => $all, 'level_ids' => $levelIds];
    }

    public static function coversLevel(int $userId, int $levelId): bool
    {
        $covered = self::covered($userId);

        return $covered['all'] || in_array($levelId, $covered['level_ids'], true);
    }

    /**
     * Canonical scopes of the user's active subscriptions.
     *
     * @return list<array{scope_type: string, track_id: ?int, level_ids: list<int>, level_id: ?int}>
     */
    public static function activeScopes(int $userId): array
    {
        $hasScopeColumns = Schema::hasColumn('subscriptions', 'scope_type');
        $columns = $hasScopeColumns
            ? ['id', 'scope_type', 'track_id', 'level_id']
            : ['id', 'level_id'];
        $subs = Subscription::query()->where('user_id', $userId)->active()->get($columns);

        $pivot = [];
        $levelsSubIds = $subs->filter(fn ($s) => ($s->scope_type ?? null) === 'levels')
            ->pluck('id')->all();
        if ($levelsSubIds !== [] && Schema::hasTable('subscription_levels')) {
            foreach (DB::table('subscription_levels')->whereIn('subscription_id', $levelsSubIds)
                ->get(['subscription_id', 'level_id']) as $row) {
                $pivot[(int) $row->subscription_id][] = (int) $row->level_id;
            }
        }

        return $subs->map(function ($sub) use ($pivot): array {
            $type = $sub->scope_type ?? null;
            if (! in_array($type, PlanScope::TYPES, true)) {
                return PlanScope::fromLevelId($sub->level_id !== null ? (int) $sub->level_id : null);
            }
            if ($type === 'levels') {
                $ids = $pivot[(int) $sub->id] ?? [];
                if ($ids === [] && $sub->level_id !== null) {
                    $ids = [(int) $sub->level_id];
                }

                return PlanScope::make('levels', null, $ids);
            }

            return PlanScope::make($type, $sub->track_id !== null ? (int) $sub->track_id : null);
        })->all();
    }

    /**
     * Latest expiry among active subscriptions whose scope overlaps
     * $scope — the base a new grant of that scope would extend from.
     * Horizon caps judge against this so stacking overlapping scopes
     * (e.g. two multi-level grants sharing a level, or a track grant
     * over a levels grant) cannot bypass them.
     */
    public static function overlappingExpiry(int $userId, array $scope): ?Carbon
    {
        $subs = Subscription::query()->where('user_id', $userId)
            ->where('status', 'active')->where('expires_at', '>', now())
            ->orderByDesc('expires_at')->get();
        foreach ($subs as $sub) {
            if (PlanScope::overlaps(PlanScope::fromModel($sub), $scope)) {
                return $sub->expires_at;
            }
        }

        return null;
    }
}
