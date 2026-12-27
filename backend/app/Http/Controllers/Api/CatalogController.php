<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Announcement;
use App\Models\Chapter;
use App\Models\Level;
use App\Models\Subject;
use App\Models\SubscriptionPlan;
use App\Models\Track;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Public, read-only catalog. Only active/published rows, paginated with
 * per_page capped at 50 (200 for tracks/levels/subjects), cacheable 5 min. This controller never
 * touches questions, so answers can never leak through it.
 */
class CatalogController extends Controller
{
    public function tracks(Request $request): JsonResponse
    {
        return $this->listing($request, Track::query(), maxPerPage: 200);
    }

    /** GET /catalog/tree — active tracks>levels>subjects>chapters, one payload. */
    public function tree(): JsonResponse
    {
        $tracks = Track::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')
            ->with(['levels' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')->orderBy('id')
                ->with(['subjects' => fn ($q2) => $q2->where('is_active', true)->orderBy('sort_order')->orderBy('id')
                    ->with(['chapters' => fn ($q3) => $q3->where('is_active', true)->orderBy('sort_order')->orderBy('id')])])])
            ->get();
        $node = function ($m, ?string $childKey = null, $children = null): array {
            $data = ['id' => (int) $m->id, 'name_en' => $m->name_en, 'name_bn' => $m->name_bn,
                'slug' => $m->slug ?? null, 'sort_order' => (int) ($m->sort_order ?? 0)];
            foreach (['track_id','level_id','subject_id'] as $fk) {
                if (isset($m->$fk)) $data[$fk] = (int) $m->$fk;
            }
            if (isset($m->is_free)) $data['is_free'] = (bool) $m->is_free;
            if ($childKey !== null) $data[$childKey] = $children;
            return $data;
        };
        $data = $tracks->map(fn ($track) => $node($track, 'levels',
            $track->levels->map(fn ($level) => $node($level, 'subjects',
                $level->subjects->map(fn ($subject) => $node($subject, 'chapters',
                    $subject->chapters->map(fn ($chapter) => $node($chapter))->all()
                ))->all()
            ))->all()
        ))->all();
        return response()->json(['data' => $data])->header('Cache-Control', 'public, max-age=300');
    }

    public function levels(Request $request): JsonResponse
    {
        $query = Level::query();
        if ($request->filled('track_id')) {
            $request->validate(['track_id' => ['integer', 'min:1']]);
            $query->where('track_id', (int) $request->query('track_id'));
        }

        return $this->listing($request, $query, maxPerPage: 200);
    }

    public function subjects(Request $request): JsonResponse
    {
        $query = Subject::query();
        if ($request->filled('level_id')) {
            $request->validate(['level_id' => ['integer', 'min:1']]);
            $query->where('level_id', (int) $request->query('level_id'));
        }

        return $this->listing($request, $query, maxPerPage: 200);
    }

    public function chapters(Request $request): JsonResponse
    {
        $query = Chapter::query();
        if ($request->filled('subject_id')) {
            $request->validate(['subject_id' => ['integer', 'min:1']]);
            $query->where('subject_id', (int) $request->query('subject_id'));
        }

        return $this->listing($request, $query);
    }

    public function plans(Request $request): JsonResponse
    {
        return $this->listing($request, SubscriptionPlan::query());
    }

    public function announcements(Request $request): JsonResponse
    {
        $query = Announcement::query();

        // Respect a publication window when the schema has one.
        try {
            $table = (new Announcement)->getTable();
            if (Schema::hasColumn($table, 'starts_at')) {
                $query->where(fn (Builder $q) => $q->whereNull('starts_at')->orWhere('starts_at', '<=', now()));
            }
            if (Schema::hasColumn($table, 'ends_at')) {
                $query->where(fn (Builder $q) => $q->whereNull('ends_at')->orWhere('ends_at', '>=', now()));
            }
            if (Schema::hasColumn($table, 'published_at')) {
                $query->where(fn (Builder $q) => $q->whereNull('published_at')->orWhere('published_at', '<=', now()));
            }
        } catch (Throwable) {
            // Window columns absent: active/published filter below suffices.
        }

        return $this->listing($request, $query, newestFirst: true);
    }

    // ------------------------------------------------------------------

    private function listing(Request $request, Builder $query, bool $newestFirst = false, int $maxPerPage = 50): JsonResponse
    {
        $request->validate([
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);

        $this->onlyActive($query);

        $model = $query->getModel();
        try {
            if (! $newestFirst && Schema::hasColumn($model->getTable(), 'sort_order')) {
                $query->orderBy('sort_order');
            }
        } catch (Throwable) {
        }
        $query->orderBy($newestFirst ? 'created_at' : $model->getKeyName(), $newestFirst ? 'desc' : 'asc');

        $perPage = min($maxPerPage, max(1, (int) $request->query('per_page', 20)));
        $page = $query->paginate($perPage);

        return response()->json([
            'data' => collect($page->items())->map(fn (Model $m) => $this->serialize($m))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
            ],
        ])->header('Cache-Control', 'public, max-age=300');
    }

    /** Filter to active rows using whichever convention the schema uses. */
    private function onlyActive(Builder $query): void
    {
        try {
            $table = $query->getModel()->getTable();
            if (Schema::hasColumn($table, 'is_active')) {
                $query->where('is_active', true);
            } elseif (Schema::hasColumn($table, 'status')) {
                $query->whereIn('status', ['active', 'published']);
            }
        } catch (Throwable) {
        }
    }

    /** @return array<string, mixed> */
    private function serialize(Model $model): array
    {
        $attributes = $model->attributesToArray();
        // Defence in depth: nothing answer- or credential-shaped leaves here.
        foreach (['is_correct', 'password', 'remember_token', 'token'] as $key) {
            unset($attributes[$key]);
        }

        return $attributes;
    }
}
