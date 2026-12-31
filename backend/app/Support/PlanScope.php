<?php

namespace App\Support;

use App\Exceptions\ApiException;
use App\Models\Level;
use App\Models\SubscriptionPlan;
use App\Models\Track;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;

/**
 * Canonical plan/subscription/voucher scope:
 *   ['scope_type' => 'all'|'track'|'levels', 'track_id' => ?int,
 *    'level_ids' => list<int>, 'level_id' => ?int (legacy)]
 *
 * - all:    every level; track_id/level_id null, level_ids []
 * - track:  every level of track_id, dynamically (levels added to the
 *           track later are included); level_id null, level_ids []
 *           (canonical form — serializers expand current track levels)
 * - levels: exactly level_ids (pivot rows); legacy level_id is that
 *           level when exactly one, else null; track_id null
 *
 * A null scope_type in the DB (row written by pre-scope code, or a
 * direct model create that only set level_id) derives from legacy
 * level_id: null => all, non-null => levels [level_id]. That keeps
 * every legacy write path meaning exactly what it meant before.
 */
class PlanScope
{
    public const TYPES = ['all', 'track', 'levels'];

    /** Validation rules fragment for admin scope input. */
    public static function rules(): array
    {
        return [
            'scope_type' => ['sometimes', 'nullable', Rule::in(self::TYPES)],
            'track_id' => ['sometimes', 'nullable', 'integer', 'min:1', 'exists:tracks,id'],
            'level_ids' => ['sometimes', 'nullable', 'array', 'max:500'],
            'level_ids.*' => ['integer', 'min:1', 'exists:levels,id'],
        ];
    }

    /** @param list<int> $levelIds @return array{scope_type: string, track_id: ?int, level_ids: list<int>, level_id: ?int} */
    public static function make(string $type, ?int $trackId = null, array $levelIds = []): array
    {
        $levelIds = array_values(array_unique(array_filter(
            array_map('intval', $levelIds), fn (int $id): bool => $id > 0)));
        sort($levelIds);

        return match ($type) {
            'track' => ['scope_type' => 'track', 'track_id' => $trackId, 'level_ids' => [], 'level_id' => null],
            'levels' => ['scope_type' => 'levels', 'track_id' => null, 'level_ids' => $levelIds,
                'level_id' => count($levelIds) === 1 ? $levelIds[0] : null],
            default => ['scope_type' => 'all', 'track_id' => null, 'level_ids' => [], 'level_id' => null],
        };
    }

    public static function all(): array
    {
        return self::make('all');
    }

    /** Legacy derivation from a bare level_id. */
    public static function fromLevelId(?int $levelId): array
    {
        return $levelId === null ? self::all() : self::make('levels', null, [$levelId]);
    }

    /**
     * Normalize admin input (scope_type/track_id/level_ids/legacy
     * level_id) into a canonical scope.
     *
     * Precedence: explicit scope_type > non-empty level_ids >
     * non-null track_id > legacy level_id > $existing > $fallback.
     * scope_type=track requires a track (input, or the existing track
     * scope's track on a partial update); scope_type=levels requires
     * >=1 level (level_ids, legacy level_id, or existing levels).
     * scope_type=all ignores track/level input.
     *
     * $legacyNullMeansAll: plans/grants treat an explicit level_id
     * null as "all levels" (legacy form); vouchers treat it as
     * unspecified so their scope can still follow their plan.
     *
     * @param  array<string, mixed>  $input  validated input (key presence matters)
     * @param  array|null  $existing  current scope on partial update
     * @param  array|null  $fallback  scope when nothing is supplied (create)
     */
    public static function normalize(array $input, ?array $existing = null, ?array $fallback = null, bool $legacyNullMeansAll = true): ?array
    {
        $has = fn (string $k): bool => array_key_exists($k, $input);
        $scopeType = $has('scope_type') && $input['scope_type'] !== null && $input['scope_type'] !== ''
            ? (string) $input['scope_type'] : null;
        $levelIds = $has('level_ids') && is_array($input['level_ids'])
            ? array_values(array_filter(array_map(
                fn ($v) => is_numeric($v) ? (int) $v : 0, $input['level_ids']), fn (int $id): bool => $id > 0))
            : [];
        $trackId = $has('track_id') && $input['track_id'] !== null && $input['track_id'] !== ''
            ? (int) $input['track_id'] : null;
        $legacyLevelId = $has('level_id') && $input['level_id'] !== null && $input['level_id'] !== ''
            ? (int) $input['level_id'] : null;

        if ($scopeType !== null) {
            if (! in_array($scopeType, self::TYPES, true)) {
                throw self::invalid('scope_type', 'Scope type must be all, track, or levels.');
            }
            $scope = match ($scopeType) {
                'all' => self::all(),
                'track' => self::make('track', $trackId
                    ?? (($existing['scope_type'] ?? null) === 'track' ? $existing['track_id'] : null)),
                'levels' => self::make('levels', null, $levelIds !== [] ? $levelIds
                    : ($legacyLevelId !== null ? [$legacyLevelId]
                        : (($existing['scope_type'] ?? null) === 'levels' ? $existing['level_ids'] : []))),
            };
        } elseif ($levelIds !== []) {
            $scope = self::make('levels', null, $levelIds);
        } elseif ($trackId !== null) {
            $scope = self::make('track', $trackId);
        } elseif ($legacyLevelId !== null) {
            $scope = self::make('levels', null, [$legacyLevelId]);
        } elseif ($has('level_id') && $legacyNullMeansAll) {
            $scope = self::all();
        } else {
            return $existing ?? $fallback;
        }

        self::assertExists($scope);

        return $scope;
    }

    /**
     * Scope to store on a newly minted voucher: an explicit scope
     * (scope_type/track_id/level_ids/level_id) wins, clamped to the
     * plan's scope when both are given (an explicit all-levels
     * voucher for a level plan grants only that plan's scope, as
     * before; a disjoint explicit scope is stored as-is and can
     * never redeem against that plan). Without an explicit scope
     * the voucher follows its plan (snapshot at mint), else all.
     *
     * @param  array<string, mixed>  $input
     */
    public static function resolveVoucherScope(array $input, ?SubscriptionPlan $plan): array
    {
        $explicit = self::normalize($input, null, null, legacyNullMeansAll: false);
        if ($explicit === null) {
            return $plan !== null ? self::fromModel($plan) : self::all();
        }
        if ($plan !== null) {
            return self::intersect($explicit, self::fromModel($plan)) ?? $explicit;
        }

        return $explicit;
    }

    /** Existence + completeness checks; throws validation_failed. */
    public static function assertExists(array $scope): void
    {
        if ($scope['scope_type'] === 'track') {
            if (($scope['track_id'] ?? null) === null) {
                throw self::invalid('track_id', 'A track scope requires track_id.');
            }
            if (! Track::query()->whereKey($scope['track_id'])->exists()) {
                throw self::invalid('track_id', 'The selected track does not exist.');
            }
        }
        if ($scope['scope_type'] === 'levels') {
            if (($scope['level_ids'] ?? []) === []) {
                throw self::invalid('level_ids', 'A levels scope requires at least one level.');
            }
            $found = Level::query()->whereIn('id', $scope['level_ids'])->count();
            if ($found !== count($scope['level_ids'])) {
                throw self::invalid('level_ids', 'One or more selected levels do not exist.');
            }
        }
    }

    private static function invalid(string $field, string $message): ApiException
    {
        return new ApiException('validation_failed', 422, $message,
            'পরিধি (scope) সঠিক নয়।', ['errors' => [$field => [$message]]]);
    }

    /**
     * Canonical scope of a plan/subscription/voucher model. Reads the
     * pivot for levels scope (eager-loaded `levels` relation when
     * present), derives from legacy level_id when scope_type is null
     * or the columns do not exist yet (pre-migration deploy window).
     */
    public static function fromModel(Model $model): array
    {
        $type = $model->getAttribute('scope_type');
        if (! in_array($type, self::TYPES, true)) {
            return self::fromLevelId(
                $model->getAttribute('level_id') !== null ? (int) $model->getAttribute('level_id') : null);
        }
        if ($type === 'track') {
            $trackId = $model->getAttribute('track_id');

            return self::make('track', $trackId !== null ? (int) $trackId : null);
        }
        if ($type === 'levels') {
            $ids = [];
            if ($model->relationLoaded('levels')) {
                $ids = $model->getRelation('levels')->pluck('id')->map(fn ($id) => (int) $id)->all();
            } elseif ($model->exists && Schema::hasTable(self::pivotTable($model))) {
                $ids = DB::table(self::pivotTable($model))
                    ->where(self::pivotKey($model), $model->getKey())
                    ->pluck('level_id')->map(fn ($id) => (int) $id)->all();
            }
            if ($ids === [] && $model->getAttribute('level_id') !== null) {
                $ids = [(int) $model->getAttribute('level_id')];
            }

            return self::make('levels', null, $ids);
        }

        return self::all();
    }

    /** Column values for a scope (scope_type/track_id/legacy level_id). */
    public static function columns(array $scope): array
    {
        return [
            'scope_type' => $scope['scope_type'],
            'track_id' => $scope['track_id'] ?? null,
            'level_id' => $scope['level_id'] ?? null,
        ];
    }

    /** Write scope columns + pivot onto a saved model. */
    public static function apply(Model $model, array $scope): Model
    {
        $model->forceFill(self::columns($scope))->save();
        self::syncPivot($model, $scope);
        $model->unsetRelation('levels');

        return $model;
    }

    /** Sync the levels pivot (empty unless levels scope). */
    public static function syncPivot(Model $model, array $scope): void
    {
        if (! Schema::hasTable(self::pivotTable($model))) {
            return;
        }
        // Drop ids whose level was deleted since the scope was
        // snapshotted (order snapshot approval) instead of FK-failing.
        $ids = ($scope['scope_type'] ?? null) === 'levels'
            ? Level::query()->whereIn('id', $scope['level_ids'] ?? [])->pluck('id')
                ->map(fn ($id) => (int) $id)->all()
            : [];
        if (method_exists($model, 'levels')) {
            $model->levels()->sync($ids);
        } else {
            DB::table(self::pivotTable($model))->where(self::pivotKey($model), $model->getKey())->delete();
            foreach ($ids as $id) {
                DB::table(self::pivotTable($model))->insert([
                    self::pivotKey($model) => $model->getKey(), 'level_id' => $id,
                    'created_at' => now(), 'updated_at' => now(),
                ]);
            }
        }
        $model->unsetRelation('levels');
    }

    private static function pivotTable(Model $model): string
    {
        return match (class_basename($model)) {
            'SubscriptionPlan' => 'plan_levels',
            'Subscription' => 'subscription_levels',
            default => 'voucher_levels',
        };
    }

    private static function pivotKey(Model $model): string
    {
        return match (class_basename($model)) {
            'SubscriptionPlan' => 'plan_id',
            'Subscription' => 'subscription_id',
            default => 'voucher_id',
        };
    }

    /** Stable identity for extension matching / change detection. */
    public static function signature(array $scope): string
    {
        return match ($scope['scope_type'] ?? 'all') {
            'track' => 'track:'.($scope['track_id'] ?? ''),
            'levels' => 'levels:'.implode(',', self::make('levels', null, $scope['level_ids'] ?? [])['level_ids']),
            default => 'all',
        };
    }

    /** Scope as stored inside an order's plan_snapshot. */
    public static function snapshot(array $scope): array
    {
        return [
            'scope_type' => $scope['scope_type'],
            'track_id' => $scope['track_id'] ?? null,
            'level_ids' => array_values($scope['level_ids'] ?? []),
            'level_id' => $scope['level_id'] ?? null,
        ];
    }

    /**
     * Scope from an order snapshot; legacy snapshots (level_id only)
     * derive, missing snapshot falls back to the plan's current scope.
     */
    public static function fromSnapshot(array $snapshot, ?SubscriptionPlan $plan = null): array
    {
        if (in_array($snapshot['scope_type'] ?? null, self::TYPES, true)) {
            return self::make($snapshot['scope_type'],
                isset($snapshot['track_id']) && $snapshot['track_id'] !== null ? (int) $snapshot['track_id'] : null,
                is_array($snapshot['level_ids'] ?? null) ? $snapshot['level_ids'] : []);
        }
        if (array_key_exists('level_id', $snapshot)) {
            return self::fromLevelId($snapshot['level_id'] !== null ? (int) $snapshot['level_id'] : null);
        }

        return $plan !== null ? self::fromModel($plan) : self::all();
    }

    /** @return list<int> current level ids of a track (dynamic scope) */
    public static function trackLevelIds(?int $trackId): array
    {
        if ($trackId === null) {
            return [];
        }

        return Level::query()->where('track_id', $trackId)->orderBy('sort_order')->orderBy('id')
            ->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Level ids a scope covers right now (track expanded). */
    public static function coveredLevelIds(array $scope): array
    {
        return match ($scope['scope_type'] ?? 'all') {
            'track' => self::trackLevelIds($scope['track_id'] ?? null),
            'levels' => array_values($scope['level_ids'] ?? []),
            default => [],
        };
    }

    public static function coversLevel(array $scope, int $levelId, ?int $levelTrackId = null): bool
    {
        return match ($scope['scope_type'] ?? 'all') {
            'all' => true,
            'track' => ($scope['track_id'] ?? null) !== null
                && ($levelTrackId !== null
                    ? (int) $levelTrackId === (int) $scope['track_id']
                    : in_array($levelId, self::trackLevelIds((int) $scope['track_id']), true)),
            default => in_array($levelId, $scope['level_ids'] ?? [], true),
        };
    }

    /** True when the two scopes share at least one covered level. */
    public static function overlaps(array $a, array $b): bool
    {
        if (($a['scope_type'] ?? 'all') === 'all' || ($b['scope_type'] ?? 'all') === 'all') {
            return true;
        }
        if ($a['scope_type'] === 'track' && $b['scope_type'] === 'track') {
            return ($a['track_id'] ?? null) !== null && (int) $a['track_id'] === (int) ($b['track_id'] ?? 0);
        }

        return array_intersect(self::coveredLevelIds($a), self::coveredLevelIds($b)) !== [];
    }

    /**
     * Intersection scope, or null when disjoint. Track ∩ levels keeps
     * the levels inside the track; track ∩ same track stays track
     * (dynamic). Used to clamp a voucher's explicit scope to its plan.
     */
    public static function intersect(array $a, array $b): ?array
    {
        if (($a['scope_type'] ?? 'all') === 'all') {
            return $b;
        }
        if (($b['scope_type'] ?? 'all') === 'all') {
            return $a;
        }
        if ($a['scope_type'] === 'track' && $b['scope_type'] === 'track') {
            return (int) ($a['track_id'] ?? 0) === (int) ($b['track_id'] ?? -1) ? $a : null;
        }
        $ids = array_values(array_intersect(self::coveredLevelIds($a), self::coveredLevelIds($b)));

        return $ids === [] ? null : self::make('levels', null, $ids);
    }

    /**
     * Discount-voucher scope vs the ordered plan's scope: the voucher
     * must cover the whole plan scope (a level voucher never discounts
     * an all-levels or wider plan — the legacy rule, generalized).
     */
    public static function coversScope(array $voucherScope, array $planScope): bool
    {
        if (($voucherScope['scope_type'] ?? 'all') === 'all') {
            return true;
        }
        if (($planScope['scope_type'] ?? 'all') === 'all') {
            return false;
        }
        if ($voucherScope['scope_type'] === 'track' && $planScope['scope_type'] === 'track') {
            return (int) ($voucherScope['track_id'] ?? 0) === (int) ($planScope['track_id'] ?? -1);
        }
        if ($planScope['scope_type'] === 'track') {
            // A levels voucher cannot cover a dynamic track plan:
            // future levels would escape the voucher's scope.
            return false;
        }
        $covered = self::coveredLevelIds($voucherScope);

        return array_diff($planScope['level_ids'] ?? [], $covered) === [];
    }
}
