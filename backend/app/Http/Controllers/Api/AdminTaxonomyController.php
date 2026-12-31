<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Chapter;
use App\Models\Level;
use App\Models\Subject;
use App\Models\Track;
use App\Support\AuditLogger;
use App\Support\ConfirmPassword;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Admin CRUD for the catalog taxonomy: tracks -> levels -> subjects ->
 * chapters. Route-level `permission:manage_*` middleware gates each
 * resource; every mutation is audit-logged (when AuditLog exists).
 *
 * Writes are filtered to columns that actually exist, so this controller
 * stays correct against the final schema (name_en/name_bn vs name, etc.).
 */
class AdminTaxonomyController extends Controller
{
    /** @var array<string, array{model: class-string<Model>, parent: ?string, parentTable: ?string}> */
    private array $resources = [
        'tracks' => ['model' => Track::class, 'parent' => null, 'parentTable' => null],
        'levels' => ['model' => Level::class, 'parent' => 'track_id', 'parentTable' => 'tracks'],
        'subjects' => ['model' => Subject::class, 'parent' => 'level_id', 'parentTable' => 'levels'],
        'chapters' => ['model' => Chapter::class, 'parent' => 'subject_id', 'parentTable' => 'subjects'],
    ];

    // Tracks -------------------------------------------------------------
    public function tracksIndex(Request $r): JsonResponse { return $this->index($r, 'tracks'); }
    public function tracksStore(Request $r): JsonResponse { return $this->store($r, 'tracks'); }
    public function tracksShow(Request $r, int $id): JsonResponse { return $this->show($r, 'tracks', $id); }
    public function tracksUpdate(Request $r, int $id): JsonResponse { return $this->update($r, 'tracks', $id); }
    public function tracksDestroy(Request $r, int $id): JsonResponse { return $this->destroy($r, 'tracks', $id); }

    // Levels -------------------------------------------------------------
    public function levelsIndex(Request $r): JsonResponse { return $this->index($r, 'levels'); }
    public function levelsStore(Request $r): JsonResponse { return $this->store($r, 'levels'); }
    public function levelsShow(Request $r, int $id): JsonResponse { return $this->show($r, 'levels', $id); }
    public function levelsUpdate(Request $r, int $id): JsonResponse { return $this->update($r, 'levels', $id); }
    public function levelsDestroy(Request $r, int $id): JsonResponse { return $this->destroy($r, 'levels', $id); }

    // Subjects -----------------------------------------------------------
    public function subjectsIndex(Request $r): JsonResponse { return $this->index($r, 'subjects'); }
    public function subjectsStore(Request $r): JsonResponse { return $this->store($r, 'subjects'); }
    public function subjectsShow(Request $r, int $id): JsonResponse { return $this->show($r, 'subjects', $id); }
    public function subjectsUpdate(Request $r, int $id): JsonResponse { return $this->update($r, 'subjects', $id); }
    public function subjectsDestroy(Request $r, int $id): JsonResponse { return $this->destroy($r, 'subjects', $id); }

    // Chapters -----------------------------------------------------------
    public function chaptersIndex(Request $r): JsonResponse { return $this->index($r, 'chapters'); }
    public function chaptersStore(Request $r): JsonResponse { return $this->store($r, 'chapters'); }
    public function chaptersShow(Request $r, int $id): JsonResponse { return $this->show($r, 'chapters', $id); }
    public function chaptersUpdate(Request $r, int $id): JsonResponse { return $this->update($r, 'chapters', $id); }
    public function chaptersDestroy(Request $r, int $id): JsonResponse { return $this->destroy($r, 'chapters', $id); }

    // Generic implementation --------------------------------------------

    private function index(Request $request, string $resource): JsonResponse
    {
        $config = $this->resources[$resource];
        $modelClass = $config['model'];

        $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'search' => ['sometimes', 'nullable', 'string', 'max:120'],
        ]);

        $query = $modelClass::query();

        if ($config['parent'] !== null && $request->filled($config['parent'])) {
            $query->where($config['parent'], (int) $request->query($config['parent']));
        }

        if ($request->filled('search')) {
            $term = '%'.str_replace(['%', '_'], ['\%', '\_'], (string) $request->query('search')).'%';
            $table = (new $modelClass)->getTable();
            $columns = array_values(array_filter(
                ['name_en', 'name_bn', 'name', 'slug'],
                fn ($c) => $this->hasColumn($table, $c),
            ));
            if ($columns !== []) {
                $query->where(function ($q) use ($columns, $term) {
                    foreach ($columns as $column) {
                        $q->orWhere($column, 'like', $term);
                    }
                });
            }
        }

        if ($this->hasColumn((new $modelClass)->getTable(), 'sort_order')) {
            $query->orderBy('sort_order');
        }
        $query->orderBy('id');

        $perPage = min(100, max(1, (int) $request->query('per_page', 50)));
        $page = $query->paginate($perPage);

        return response()->json([
            'data' => collect($page->items())->map(fn (Model $m) => $this->present($resource, $m))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ]);
    }

    private function store(Request $request, string $resource): JsonResponse
    {
        $config = $this->resources[$resource];
        $modelClass = $config['model'];
        $data = $this->validated($request, $resource, creating: true);

        $model = new $modelClass;
        $model->forceFill($this->writable($model, $data, $resource))->save();

        AuditLogger::log($request, "{$resource}.created", $modelClass, $model->getKey());

        return response()->json(['data' => $this->present($resource, $model->refresh())], 201);
    }

    private function show(Request $request, string $resource, int $id): JsonResponse
    {
        $model = $this->findOrFail($resource, $id);

        return response()->json(['data' => $this->present($resource, $model)]);
    }

    // Reorder (explicit per-resource entry points: parsing the resource
    // out of the URL path picked the wrong segment — "admin" — and
    // every reorder 404'd itself).
    public function tracksReorder(Request $r): JsonResponse { return $this->reorder($r, 'tracks'); }
    public function levelsReorder(Request $r): JsonResponse { return $this->reorder($r, 'levels'); }
    public function subjectsReorder(Request $r): JsonResponse { return $this->reorder($r, 'subjects'); }
    public function chaptersReorder(Request $r): JsonResponse { return $this->reorder($r, 'chapters'); }

    /**
     * POST|PUT /admin/{resource}/reorder
     * Accepts {ids:[...]} (array order = new order) or
     * {items:[{id, sort_order}]}. All rows must exist and share one
     * parent (levels in one track, subjects in one level, chapters in
     * one subject); an explicit parent id (track_id/level_id/
     * subject_id) must match. Atomic; audit-logged.
     */
    private function reorder(Request $request, string $resource): JsonResponse
    {
        $config = $this->resources[$resource];
        $modelClass = $config['model'];
        $parent = $config['parent'];

        $v = $request->validate([
            'ids' => ['sometimes', 'array', 'min:1', 'max:500'],
            'ids.*' => ['integer', 'min:1'],
            'items' => ['sometimes', 'array', 'min:1', 'max:500'],
            'items.*.id' => ['required_with:items', 'integer', 'min:1'],
            'items.*.sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            ...($parent !== null ? [$parent => ['sometimes', 'nullable', 'integer', 'min:1']] : []),
        ]);
        if (empty($v['ids']) && empty($v['items'])) {
            throw ValidationException::withMessages([
                'ids' => ['Send ids or items to reorder.'],
            ]);
        }
        // Normalize to [id => sort_order], preserving sent order.
        $order = [];
        if (! empty($v['items'])) {
            foreach (array_values($v['items']) as $i => $item) {
                $order[(int) $item['id']] = isset($item['sort_order']) ? (int) $item['sort_order'] : $i + 1;
            }
        } else {
            foreach (array_values($v['ids']) as $i => $id) {
                $order[(int) $id] = $i + 1;
            }
        }
        $ids = array_keys($order);
        $sentCount = ! empty($v['items']) ? count($v['items']) : count($v['ids']);
        if ($sentCount !== count($ids)) {
            throw ValidationException::withMessages(['ids' => ['Duplicate ids.']]);
        }

        $rows = $modelClass::query()->whereIn('id', $ids)->get()->keyBy('id');
        if ($rows->count() !== count($ids)) {
            throw ValidationException::withMessages([
                'ids' => ['Some ids do not exist.'],
            ]);
        }
        if ($parent !== null) {
            $parents = $rows->map(fn ($m) => $m->{$parent} !== null ? (int) $m->{$parent} : null)
                ->unique()->values();
            $expected = isset($v[$parent]) && $v[$parent] !== null ? (int) $v[$parent] : null;
            if ($parents->count() > 1 || ($expected !== null && $parents->first() !== $expected)) {
                throw ValidationException::withMessages([
                    $parent => ['All rows must belong to the same parent.'],
                ]);
            }
        }

        DB::transaction(function () use ($modelClass, $order): void {
            foreach ($order as $id => $sortOrder) {
                $modelClass::query()->whereKey($id)->update(['sort_order' => $sortOrder]);
            }
        });
        AuditLogger::log($request, "{$resource}.reordered", $modelClass, null,
            ['count' => count($ids), 'ids' => $ids]);

        $fresh = $modelClass::query()->whereIn('id', $ids)
            ->orderBy('sort_order')->orderBy('id')->get();

        return response()->json([
            'status' => 'ok',
            'message_en' => 'Order saved.',
            'message_bn' => 'ক্রম সংরক্ষিত হয়েছে।',
            'data' => $fresh->map(fn (Model $m) => $this->present($resource, $m))->all(),
        ]);
    }

    /**
     * Row attributes plus full usage counts. `counts` is kept as an alias
     * of `usage` for clients built against the older partial counts.
     *
     * @return array<string, mixed>
     */
    private function present(string $resource, Model $model, ?array $usage = null): array
    {
        $usage ??= $this->usage($resource, (int) $model->getKey());

        return array_merge($model->attributesToArray(), ['usage' => $usage, 'counts' => $usage]);
    }

    /**
     * Full, correctly scoped usage counts for one taxonomy row: every
     * descendant/referencing table, counted only through this row (rows
     * under other tracks/levels/subjects never leak in).
     *
     * `attempted_questions` = distinct questions of this row that appear
     * in attempt_questions (a student has actually faced them).
     * Level billing usage: subscription_plans and subscriptions carry
     * level_id; orders do not (they reference a plan), so orders are
     * not counted here.
     *
     * @return array<string, int>
     */
    private function usage(string $resource, int $id): array
    {
        return match ($resource) {
            'tracks' => [
                'levels' => DB::table('levels')->where('track_id', $id)->count(),
                'subjects' => DB::table('subjects')
                    ->join('levels', 'levels.id', '=', 'subjects.level_id')
                    ->where('levels.track_id', $id)->count(),
                'chapters' => DB::table('chapters')
                    ->join('subjects', 'subjects.id', '=', 'chapters.subject_id')
                    ->join('levels', 'levels.id', '=', 'subjects.level_id')
                    ->where('levels.track_id', $id)->count(),
                'questions' => $this->questionQuery($resource, $id)->count(),
                'exams' => DB::table('exams')->where('track_id', $id)->count(),
                // Track-scope billing rows reference the track directly.
                'subscription_plans' => DB::table('subscription_plans')->where('track_id', $id)->count(),
                'subscriptions' => DB::table('subscriptions')->where('track_id', $id)->count(),
                'vouchers' => DB::table('vouchers')->where('track_id', $id)->count(),
                'attempted_questions' => $this->attemptedCount($resource, $id),
            ],
            'levels' => [
                'subjects' => DB::table('subjects')->where('level_id', $id)->count(),
                'chapters' => DB::table('chapters')
                    ->join('subjects', 'subjects.id', '=', 'chapters.subject_id')
                    ->where('subjects.level_id', $id)->count(),
                'questions' => $this->questionQuery($resource, $id)->count(),
                'exams' => DB::table('exams')->where('level_id', $id)->count(),
                // Legacy level_id or levels-scope pivot membership.
                'subscription_plans' => DB::table('subscription_plans')
                    ->where(fn ($q) => $q->where('level_id', $id)
                        ->orWhereIn('id', DB::table('plan_levels')->where('level_id', $id)->select('plan_id')))
                    ->count(),
                'subscriptions' => DB::table('subscriptions')
                    ->where(fn ($q) => $q->where('level_id', $id)
                        ->orWhereIn('id', DB::table('subscription_levels')->where('level_id', $id)->select('subscription_id')))
                    ->count(),
                'attempted_questions' => $this->attemptedCount($resource, $id),
            ],
            'subjects' => [
                'chapters' => DB::table('chapters')->where('subject_id', $id)->count(),
                'questions' => $this->questionQuery($resource, $id)->count(),
                'attempted_questions' => $this->attemptedCount($resource, $id),
            ],
            'chapters' => [
                'questions' => $this->questionQuery($resource, $id)->count(),
                'attempted_questions' => $this->attemptedCount($resource, $id),
            ],
            default => [],
        };
    }

    /** Questions belonging to this taxonomy row (builder over `questions`). */
    private function questionQuery(string $resource, int $id): Builder
    {
        $query = DB::table('questions');

        return match ($resource) {
            'tracks' => $query
                ->join('subjects', 'subjects.id', '=', 'questions.subject_id')
                ->join('levels', 'levels.id', '=', 'subjects.level_id')
                ->where('levels.track_id', $id),
            'levels' => $query
                ->join('subjects', 'subjects.id', '=', 'questions.subject_id')
                ->where('subjects.level_id', $id),
            'subjects' => $query->where('questions.subject_id', $id),
            'chapters' => $query->where('questions.chapter_id', $id),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /** Distinct questions of this row present in attempt_questions. */
    private function attemptedCount(string $resource, int $id): int
    {
        return (int) DB::table('attempt_questions')
            ->whereIn('attempt_questions.question_id', $this->questionQuery($resource, $id)->select('questions.id'))
            ->selectRaw('count(distinct attempt_questions.question_id) as c')
            ->value('c');
    }

    private function update(Request $request, string $resource, int $id): JsonResponse
    {
        $model = $this->findOrFail($resource, $id);
        $data = $this->validated($request, $resource, creating: false, ignoreId: $id);

        $model->forceFill($this->writable($model, $data, $resource))->save();

        AuditLogger::log($request, "{$resource}.updated", $model::class, $model->getKey());

        // Reactivation is just PUT/PATCH {is_active: true} through here.
        return response()->json(['data' => $this->present($resource, $model->refresh())]);
    }

    /**
     * DELETE /admin/{resource}/{id}
     *
     * Default: in-use rows are deactivated (archived), unused rows deleted.
     * Force (`force=true` in body or query, with current_password): root
     * only, step-up confirmed, transactional cascade — except when any
     * descendant question was attempted, which blocks even force (below).
     */
    private function destroy(Request $request, string $resource, int $id): JsonResponse
    {
        $model = $this->findOrFail($resource, $id);
        $usage = $this->usage($resource, $id);

        if ($request->boolean('force')) {
            return $this->forceDestroy($request, $resource, $model, $usage);
        }

        if (array_sum($usage) > 0) {
            // Never cascade-delete content on a plain delete: deactivate
            // instead (reactivate later via PUT {is_active: true}).
            $model->forceFill(['is_active' => false])->save();
            AuditLogger::log($request, "{$resource}.deactivated", $model::class, $id,
                ['usage' => $usage, 'counts' => $usage]);

            return response()->json([
                'status' => 'ok', 'archived' => true, 'deleted' => false, 'forced' => false,
                'is_active' => false,
                'usage' => $usage, 'counts' => $usage,
                'data' => $this->present($resource, $model->refresh(), $usage),
                'message_en' => 'In use, so it was deactivated instead of deleted.',
                'message_bn' => 'ব্যবহৃত হওয়ায় মুছে না ফেলে নিষ্ক্রিয় করা হয়েছে।',
            ]);
        }

        $snapshot = $model->attributesToArray();
        $model->delete();
        AuditLogger::log($request, "{$resource}.deleted", $model::class, $id,
            ['usage' => $usage, 'counts' => $usage]);

        return response()->json([
            'status' => 'ok', 'archived' => false, 'deleted' => true, 'forced' => false,
            'usage' => $usage, 'counts' => $usage,
            'data' => array_merge($snapshot, ['usage' => $usage, 'counts' => $usage]),
            'message_en' => 'Deleted.', 'message_bn' => 'মুছে ফেলা হয়েছে।',
        ]);
    }

    /**
     * Root-only force delete with cascade.
     *
     * Attempted questions block even force: attempt_questions rows are
     * students' results history (restrictOnDelete FK), and deleting the
     * questions would destroy/orphan scores and leaderboards. Such rows
     * can only be deactivated, never force-deleted. Everything else
     * cascades: question options/favourites/reports via their FKs;
     * exams (track_id/level_id), subscription plans, subscriptions and
     * vouchers (level_id) are nullOnDelete, so they survive unlinked.
     *
     * @param  array<string, int>  $usage  pre-delete usage
     */
    private function forceDestroy(Request $request, string $resource, Model $model, array $usage): JsonResponse
    {
        $id = (int) $model->getKey();

        if (! ($request->user()?->isRoot() ?? false)) {
            throw new ApiException(
                'force_delete_forbidden', 403,
                'Only the root account can force-delete.',
                'শুধুমাত্র রুট অ্যাকাউন্ট জোরপূর্বক মুছতে পারে।',
                ['usage' => $usage, 'counts' => $usage],
            );
        }
        ConfirmPassword::assert($request);

        if (($usage['attempted_questions'] ?? 0) > 0) {
            throw $this->forceBlocked($usage);
        }

        $snapshot = $model->attributesToArray();
        $name = $model->getAttribute('name_en') ?? $model->getAttribute('name_bn') ?? $model->getAttribute('name');

        DB::transaction(function () use ($request, $resource, $model, $id, $usage, $name): void {
            // Re-check inside the transaction: an attempt may have landed
            // between the usage count above and now.
            if ($this->attemptedCount($resource, $id) > 0) {
                throw $this->forceBlocked($this->usage($resource, $id));
            }

            [$levelIds, $subjectIds, $chapterIds, $questionIds] = $this->descendantIds($resource, $id);

            // Questions first (subject_id is restrictOnDelete); their
            // options/favourites/reports cascade via FK.
            if ($questionIds !== []) {
                DB::table('questions')->whereIn('id', $questionIds)->delete();
            }
            if ($chapterIds !== []) {
                DB::table('chapters')->whereIn('id', $chapterIds)->delete();
            }
            if ($subjectIds !== []) {
                DB::table('subjects')->whereIn('id', $subjectIds)->delete();
            }
            if ($levelIds !== []) {
                DB::table('levels')->whereIn('id', $levelIds)->delete();
            }
            $model->delete();

            AuditLogger::logStrict($request, 'taxonomy.force_deleted', $model::class, $id, [
                'resource' => $resource,
                'name_en' => $model->getAttribute('name_en'),
                'name_bn' => $model->getAttribute('name_bn'),
                'name' => $name,
                'usage' => $usage,
                'counts' => $usage,
            ]);
        });

        return response()->json([
            'status' => 'ok', 'archived' => false, 'deleted' => true, 'forced' => true,
            'usage' => $usage, 'counts' => $usage,
            'data' => array_merge($snapshot, ['usage' => $usage, 'counts' => $usage]),
            'message_en' => 'Force-deleted with all its contents.',
            'message_bn' => 'সব বিষয়বস্তুসহ জোরপূর্বক মুছে ফেলা হয়েছে।',
        ]);
    }

    /** @param array<string, int> $usage */
    private function forceBlocked(array $usage): ApiException
    {
        return new ApiException(
            'force_delete_blocked_attempted', 409,
            'Cannot force-delete: students have already attempted questions here. Deactivate it instead.',
            'জোরপূর্বক মোছা যাবে না: শিক্ষার্থীরা ইতিমধ্যে এখানকার প্রশ্নে পরীক্ষা দিয়েছে। পরিবর্তে নিষ্ক্রিয় করুন।',
            ['usage' => $usage, 'counts' => $usage],
        );
    }

    /**
     * Descendant ids to cascade-delete for a force delete, deepest last
     * in deletion order handled by the caller.
     *
     * @return array{0: list<int>, 1: list<int>, 2: list<int>, 3: list<int>}
     *         [levelIds, subjectIds, chapterIds, questionIds]
     */
    private function descendantIds(string $resource, int $id): array
    {
        $levelIds = $subjectIds = $chapterIds = [];

        if ($resource === 'tracks') {
            $levelIds = DB::table('levels')->where('track_id', $id)->pluck('id')->all();
            $subjectIds = $levelIds === [] ? []
                : DB::table('subjects')->whereIn('level_id', $levelIds)->pluck('id')->all();
        } elseif ($resource === 'levels') {
            $levelIds = [$id];
            $subjectIds = DB::table('subjects')->where('level_id', $id)->pluck('id')->all();
        } elseif ($resource === 'subjects') {
            $subjectIds = [$id];
        }

        if ($resource === 'chapters') {
            $chapterIds = [$id];
        } elseif ($subjectIds !== []) {
            $chapterIds = DB::table('chapters')->whereIn('subject_id', $subjectIds)->pluck('id')->all();
        }

        $questionIds = $this->questionQuery($resource, $id)->pluck('questions.id')->all();

        $ints = fn (array $ids): array => array_values(array_map('intval', $ids));

        return [$ints($levelIds), $ints($subjectIds), $ints($chapterIds), $ints($questionIds)];
    }

    // ------------------------------------------------------------------

    private function findOrFail(string $resource, int $id): Model
    {
        $modelClass = $this->resources[$resource]['model'];

        return $modelClass::query()->findOrFail($id);
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, string $resource, bool $creating, ?int $ignoreId = null): array
    {
        $config = $this->resources[$resource];
        $table = (new $config['model'])->getTable();
        $required = $creating ? 'required' : 'sometimes';

        $rules = [
            'name_en' => [$required === 'required' ? 'sometimes' : 'sometimes', 'nullable', 'string', 'max:190'],
            'name_bn' => ['sometimes', 'nullable', 'string', 'max:190'],
            'name' => ['sometimes', 'nullable', 'string', 'max:190'],
            'slug' => [
                'sometimes', 'nullable', 'string', 'max:190',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique($table, 'slug')->ignore($ignoreId),
            ],
            'description_en' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'description_bn' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'description' => ['sometimes', 'nullable', 'string', 'max:5000'],
            'sort_order' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'is_active' => ['sometimes', 'boolean'],
            'is_free' => ['sometimes', 'boolean'],
            'status' => ['sometimes', Rule::in(['active', 'inactive', 'draft', 'published', 'archived'])],
            'icon' => ['sometimes', 'nullable', 'string', 'max:190'],
            'color' => ['sometimes', 'nullable', 'string', 'max:32'],
        ];

        if ($config['parent'] !== null) {
            $rules[$config['parent']] = [
                $creating ? 'required' : 'sometimes',
                'integer', 'min:1',
                Rule::exists($config['parentTable'], 'id'),
            ];
        }

        // Only validate slug uniqueness when the column exists.
        if (! $this->hasColumn($table, 'slug')) {
            unset($rules['slug']);
        }

        $data = $request->validate($rules);

        if ($creating) {
            $hasName = collect(['name_en', 'name_bn', 'name'])
                ->contains(fn ($key) => isset($data[$key]) && trim((string) $data[$key]) !== '');
            if (! $hasName) {
                throw ValidationException::withMessages([
                    'name_en' => ['A name (English or Bangla) is required.'],
                ]);
            }
        }

        return $data;
    }

    /**
     * Map validated input onto columns that exist, deriving slug/name
     * aliases where the schema uses the other convention.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function writable(Model $model, array $data, string $resource): array
    {
        $table = $model->getTable();

        // name <-> name_en aliasing
        if (! isset($data['name']) && isset($data['name_en'])) {
            $data['name'] = $data['name_en'];
        }
        if (! isset($data['name_en']) && isset($data['name'])) {
            $data['name_en'] = $data['name'];
        }
        if (! isset($data['description']) && isset($data['description_en'])) {
            $data['description'] = $data['description_en'];
        }

        // Auto-slug from the English (or any) name when not supplied.
        if ($this->hasColumn($table, 'slug') && empty($data['slug']) && empty($model->getAttribute('slug'))) {
            $base = Str::slug((string) ($data['name_en'] ?? $data['name'] ?? $resource));
            if ($base !== '') {
                $slug = $base;
                $suffix = 2;
                $modelClass = $model::class;
                while ($modelClass::query()->where('slug', $slug)
                    ->when($model->exists, fn ($q) => $q->whereKeyNot($model->getKey()))
                    ->exists()) {
                    $slug = $base.'-'.$suffix++;
                }
                $data['slug'] = $slug;
            }
        }

        return array_filter(
            $data,
            fn ($key) => $this->hasColumn($table, $key),
            ARRAY_FILTER_USE_KEY,
        );
    }

    private function hasColumn(string $table, string $column): bool
    {
        try {
            return Schema::hasColumn($table, $column);
        } catch (Throwable) {
            return false;
        }
    }
}
