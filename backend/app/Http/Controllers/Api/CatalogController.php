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

    /**
     * GET /catalog/tree — active tracks>levels>subjects>chapters, one payload.
     * Level nodes carry per-user `unlocked`: free level, staff, or an
     * active subscription covering the level (level_id null = all
     * levels) — the same entitlement LearningController applies to
     * subscription questions, so catalog gates can never disagree with
     * the exam pool. Signed-in responses are private/no-store: a
     * shared cache must never serve one user's unlocked flags to
     * another (or a guest's locked flags to a subscriber).
     */
    public function tree(Request $request): JsonResponse
    {
        $user = $request->user();
        $coveredAll = false;
        $coveredLevels = [];
        if ($user !== null) {
            if (in_array($user->role, ['admin', 'root'], true)) {
                $coveredAll = true;
            } else {
                $entitlement = \App\Support\Entitlement::covered((int) $user->id);
                $coveredAll = $entitlement['all'];
                $coveredLevels = $entitlement['level_ids'];
            }
        }
        $tracks = Track::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')
            ->with(['levels' => fn ($q) => $q->where('is_active', true)->orderBy('sort_order')->orderBy('id')
                ->with(['subjects' => fn ($q2) => $q2->where('is_active', true)->orderBy('sort_order')->orderBy('id')
                    ->with(['chapters' => fn ($q3) => $q3->where('is_active', true)->orderBy('sort_order')->orderBy('id')])])])
            ->get();
        // Live question counts per chapter (one grouped query), rolled
        // up to subject/level/track so clients can hide or mark empty
        // tracks/levels instead of offering e.g. an empty ICAB track
        // in exam setup (QA). Counts are published-question counts;
        // per-user eligible counts still come from eligible-count.
        $chapterCounts = [];
        try {
            // Counts are answerable questions: passage children count,
            // the parent group row does not.
            $chapterCounts = \Illuminate\Support\Facades\DB::table('questions')
                ->where('type', '!=', 'passage')
                ->whereIn('status', \App\Models\Question::LIVE_STATUSES)
                ->whereNotNull('chapter_id')
                ->groupBy('chapter_id')
                ->selectRaw('chapter_id, COUNT(*) as c')
                ->pluck('c', 'chapter_id')
                ->map(fn ($c) => (int) $c)->all();
            // Questions without a chapter still count for their subject.
            $subjectCounts = \Illuminate\Support\Facades\DB::table('questions')
                ->where('type', '!=', 'passage')
                ->whereIn('status', \App\Models\Question::LIVE_STATUSES)
                ->groupBy('subject_id')
                ->selectRaw('subject_id, COUNT(*) as c')
                ->pluck('c', 'subject_id')
                ->map(fn ($c) => (int) $c)->all();
        } catch (Throwable) {
            $subjectCounts = [];
        }
        $node = function ($m, ?string $childKey = null, $children = null, ?int $questionsCount = null) use ($chapterCounts, $coveredAll, $coveredLevels): array {
            $data = ['id' => (int) $m->id, 'name_en' => $m->name_en, 'name_bn' => $m->name_bn,
                'slug' => $m->slug ?? null, 'sort_order' => (int) ($m->sort_order ?? 0)];
            $data['questions_count'] = $questionsCount
                ?? (isset($m->subject_id) ? (int) ($chapterCounts[(int) $m->id] ?? 0) : 0);
            $data['question_count'] = $data['questions_count'];
            foreach (['track_id','level_id','subject_id'] as $fk) {
                if (isset($m->$fk)) $data[$fk] = (int) $m->$fk;
            }
            if (isset($m->is_free)) {
                $data['is_free'] = (bool) $m->is_free;
                $data['unlocked'] = $data['is_free'] || $coveredAll
                    || in_array((int) $m->id, $coveredLevels, true);
            }
            if ($childKey !== null) $data[$childKey] = $children;
            return $data;
        };
        $subjectCount = fn ($subject) => (int) ($subjectCounts[(int) $subject->id] ?? 0);
        $levelCount = fn ($level) => $level->subjects->sum($subjectCount);
        $data = $tracks->map(fn ($track) => $node($track, 'levels',
            $track->levels->map(fn ($level) => $node($level, 'subjects',
                $level->subjects->map(fn ($subject) => $node($subject, 'chapters',
                    $subject->chapters->map(fn ($chapter) => $node($chapter))->all(),
                    $subjectCount($subject),
                ))->all(),
                $levelCount($level),
            ))->all(),
            $track->levels->sum($levelCount),
        ))->all();
        return response()->json(['data' => $data])->header('Cache-Control',
            $user !== null ? 'private, no-store' : 'public, max-age=300');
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
        // Eager-load scope so level-specific plans name their level
        // (and track) instead of rendering as a generic "One level".
        return $this->listing($request,
            SubscriptionPlan::query()->with('level.track:id,name_en,name_bn,slug'));
    }

    public function announcements(Request $request): JsonResponse
    {
        $request->validate([
            'type' => ['nullable', 'in:banner,modal,ticker'],
            'display_type' => ['nullable', 'in:banner,modal,ticker'],
        ]);
        // Public catalog: only untargeted announcements, ever (S-19).
        // ?type=banner|modal|ticker fetches one surface's queue.
        $type = $request->query('type') ?: $request->query('display_type');
        $query = Announcement::query()
            ->when($type, fn (Builder $q) => $q->where('display_type', $type))
            ->where(fn (Builder $q) => $q->whereNull('target_type')->orWhere('target_type', 'all'));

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

    // ---- Detail with counts -------------------------------------------------

    public function trackDetail(int $id): JsonResponse
    {
        $track = Track::query()->where('is_active', true)->find($id);
        if ($track === null) {
            return $this->detailNotFound();
        }
        $levelIds = Level::query()->where('track_id', $id)->where('is_active', true)->pluck('id');

        return $this->detail($track, [
            'levels_count' => $levelIds->count(),
            'subjects_count' => Subject::query()->whereIn('level_id', $levelIds)->where('is_active', true)->count(),
            'questions_count' => $this->questionCount(fn ($q) => $q->whereIn('subjects.level_id', $levelIds)),
            'free_questions_count' => $this->questionCount(fn ($q) => $q->whereIn('subjects.level_id', $levelIds)->where('questions.access_scope', 'free')),
            'exams_count' => \Illuminate\Support\Facades\DB::table('exams')->where('track_id', $id)->where('status', 'active')->count(),
        ]);
    }

    public function levelDetail(int $id): JsonResponse
    {
        $level = Level::query()->where('is_active', true)->find($id);
        if ($level === null) {
            return $this->detailNotFound();
        }
        $subjectIds = Subject::query()->where('level_id', $id)->where('is_active', true)->pluck('id');

        return $this->detail($level, [
            'subjects_count' => $subjectIds->count(),
            'chapters_count' => Chapter::query()->whereIn('subject_id', $subjectIds)->where('is_active', true)->count(),
            'questions_count' => $this->questionCount(fn ($q) => $q->where('subjects.level_id', $id)),
            'free_questions_count' => $this->questionCount(fn ($q) => $q->where('subjects.level_id', $id)->where('questions.access_scope', 'free')),
            'exams_count' => \Illuminate\Support\Facades\DB::table('exams')->where('level_id', $id)->where('status', 'active')->count(),
        ]);
    }

    public function subjectDetail(int $id): JsonResponse
    {
        $subject = Subject::query()->where('is_active', true)->find($id);
        if ($subject === null) {
            return $this->detailNotFound();
        }

        return $this->detail($subject, [
            'chapters_count' => Chapter::query()->where('subject_id', $id)->where('is_active', true)->count(),
            'questions_count' => $this->questionCount(fn ($q) => $q->where('questions.subject_id', $id)),
            'free_questions_count' => $this->questionCount(fn ($q) => $q->where('questions.subject_id', $id)->where('questions.access_scope', 'free')),
            'subscription_questions_count' => $this->questionCount(fn ($q) => $q->where('questions.subject_id', $id)->where('questions.access_scope', 'subscription')),
        ]);
    }

    public function chapterDetail(int $id): JsonResponse
    {
        $chapter = Chapter::query()->where('is_active', true)->find($id);
        if ($chapter === null) {
            return $this->detailNotFound();
        }

        return $this->detail($chapter, [
            'questions_count' => $this->questionCount(fn ($q) => $q->where('questions.chapter_id', $id)),
            'free_questions_count' => $this->questionCount(fn ($q) => $q->where('questions.chapter_id', $id)->where('questions.access_scope', 'free')),
        ]);
    }

    private function questionCount(callable $scope): int
    {
        $q = \Illuminate\Support\Facades\DB::table('questions')
            ->join('subjects', 'subjects.id', '=', 'questions.subject_id')
            ->where('questions.type', '!=', 'passage')
            ->whereIn('questions.status', \App\Models\Question::LIVE_STATUSES)->where('subjects.is_active', true);
        $scope($q);

        return (int) $q->count();
    }

    private function detail(Model $model, array $counts): JsonResponse
    {
        return response()->json(['data' => array_merge($this->serialize($model), ['counts' => $counts])])
            ->header('Cache-Control', 'public, max-age=300');
    }

    private function detailNotFound(): JsonResponse
    {
        throw new \App\Exceptions\ApiException('not_found', 404, 'Not found.', 'পাওয়া যায়নি।');
    }

    /** @return array<string, mixed> */
    private function serialize(Model $model): array
    {
        // Allowlist serialization: only public catalog fields leave here.
        $allowed = ['id', 'name_en', 'name_bn', 'slug', 'sort_order', 'is_active', 'is_free',
            'track_id', 'level_id', 'subject_id', 'price', 'promo_price', 'duration_days', 'title_en', 'title_bn',
            'body_en', 'body_bn', 'published_at', 'ends_at', 'display_type', 'is_important',
            'description_en', 'description_bn', 'icon', 'color'];
        $attributes = array_intersect_key($model->attributesToArray(), array_flip($allowed));
        if ($model instanceof SubscriptionPlan) {
            $scope = \App\Support\PlanScopeSerializer::scopeFields($model);
            $attributes = array_merge($attributes, $scope);
            $level = $scope['level'];
            $attributes['level_name_en'] = $level['name_en'] ?? null;
            $attributes['level_name_bn'] = $level['name_bn'] ?? null;
            $attributes['track_name_en'] = $scope['track']['name_en'] ?? $level['track']['name_en'] ?? null;
            $attributes['track_name_bn'] = $scope['track']['name_bn'] ?? $level['track']['name_bn'] ?? null;
        }
        if ($model instanceof Announcement) {
            // `type` mirrors display_type (banner|modal|ticker).
            $attributes['display_type'] = $attributes['display_type'] ?? 'banner';
            $attributes['type'] = $attributes['display_type'];
        }

        return $attributes;
    }
}
