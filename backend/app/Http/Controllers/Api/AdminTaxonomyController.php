<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Chapter;
use App\Models\Level;
use App\Models\Subject;
use App\Models\Track;
use App\Support\AuditLogger;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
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
            'data' => collect($page->items())->map(fn (Model $m) => array_merge(
                $m->attributesToArray(), ['counts' => $this->counts($resource, (int) $m->getKey())]))->all(),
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

        return response()->json(['data' => $model->refresh()->attributesToArray()], 201);
    }

    private function show(Request $request, string $resource, int $id): JsonResponse
    {
        $model = $this->findOrFail($resource, $id);

        return response()->json(['data' => array_merge(
            $model->attributesToArray(), ['counts' => $this->counts($resource, $id)])]);
    }

    /** POST /admin/{resource}/reorder {ids:[...]} */
    public function reorder(Request $request): JsonResponse
    {
        $resource = basename($request->path());
        // path is admin/{resource}/reorder
        $parts = explode('/', trim($request->path(), '/'));
        $resource = $parts[1] ?? '';
        if (! isset($this->resources[$resource])) {
            throw new \App\Exceptions\ApiException('not_found', 404, 'Not found.', 'পাওয়া যায়নি।');
        }
        $v = $request->validate(['ids' => ['required', 'array', 'min:1', 'max:500'], 'ids.*' => ['integer', 'min:1']]);
        $modelClass = $this->resources[$resource]['model'];
        \Illuminate\Support\Facades\DB::transaction(function () use ($modelClass, $v): void {
            foreach (array_values($v['ids']) as $i => $id) {
                $modelClass::query()->whereKey($id)->update(['sort_order' => $i + 1]);
            }
        });
        AuditLogger::log($request, "{$resource}.reordered", $modelClass, null, ['count' => count($v['ids'])]);

        return response()->json(['status' => 'ok', 'message_en' => 'Order saved.', 'message_bn' => 'ক্রম সংরক্ষিত হয়েছে।']);
    }

    /** @return array<string, int> */
    private function counts(string $resource, int $id): array
    {
        $db = \Illuminate\Support\Facades\DB::class;
        return match ($resource) {
            'tracks' => ['levels' => $db::table('levels')->where('track_id', $id)->count()],
            'levels' => [
                'subjects' => $db::table('subjects')->where('level_id', $id)->count(),
                'questions' => $db::table('questions')->join('subjects', 'subjects.id', '=', 'questions.subject_id')
                    ->where('subjects.level_id', $id)->count(),
            ],
            'subjects' => [
                'chapters' => $db::table('chapters')->where('subject_id', $id)->count(),
                'questions' => $db::table('questions')->where('subject_id', $id)->count(),
            ],
            'chapters' => ['questions' => $db::table('questions')->where('chapter_id', $id)->count()],
            default => [],
        };
    }

    private function update(Request $request, string $resource, int $id): JsonResponse
    {
        $model = $this->findOrFail($resource, $id);
        $data = $this->validated($request, $resource, creating: false, ignoreId: $id);

        $model->forceFill($this->writable($model, $data, $resource))->save();

        AuditLogger::log($request, "{$resource}.updated", $model::class, $model->getKey());

        return response()->json(['data' => $model->refresh()->attributesToArray()]);
    }

    private function destroy(Request $request, string $resource, int $id): JsonResponse
    {
        $model = $this->findOrFail($resource, $id);
        $counts = $this->counts($resource, $id);
        $inUse = array_sum($counts) > 0;
        if ($inUse) {
            // Never cascade-delete content: deactivate instead.
            $model->forceFill(['is_active' => false])->save();
            AuditLogger::log($request, "{$resource}.deactivated", $model::class, $id, ['counts' => $counts]);

            return response()->json(['status' => 'ok', 'archived' => true, 'deleted' => false,
                'message_en' => 'In use, so it was deactivated instead of deleted.',
                'message_bn' => 'ব্যবহৃত হওয়ায় মুছে না ফেলে নিষ্ক্রিয় করা হয়েছে।']);
        }
        $model->delete();

        AuditLogger::log($request, "{$resource}.deleted", $model::class, $id);

        return response()->json(['status' => 'ok', 'deleted' => true, 'message_en' => 'Deleted.', 'message_bn' => 'মুছে ফেলা হয়েছে।']);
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
