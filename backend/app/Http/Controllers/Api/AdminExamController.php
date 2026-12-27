<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Exam;
use App\Support\ExamSerializer;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Admin CRUD for scheduled / model-test exams (permission:manage_exams,
 * enforced in routes). Students start attempts from exam_id through the
 * normal attempt endpoint, which enforces window + attempt_limit.
 */
class AdminExamController extends Controller
{
    /** GET /admin/exams */
    public function index(Request $request): JsonResponse
    {
        $request->validate([
            'mode' => ['nullable', Rule::in(['practice', 'adhoc', 'scheduled', 'model_test'])],
            'status' => ['nullable', Rule::in(['draft', 'active', 'archived'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:1000'],
            'page' => ['sometimes', 'integer', 'min:1'],
        ]);
        $perPage = max(1, min((int) $request->query('per_page', 20), 50));

        $paginator = Exam::query()
            ->when($request->filled('mode'), fn ($q) => $q->where('mode', $request->query('mode')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->query('status')))
            ->orderByRaw('starts_at IS NULL, starts_at DESC')
            ->orderByDesc('id')
            ->paginate($perPage);

        return response()->json([
            'data' => collect($paginator->items())->map(fn (Exam $e) => ExamSerializer::make($e))->all(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    /** POST /admin/exams */
    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request, creating: true);
        $exam = Exam::create(array_merge($data, ['created_by' => $request->user()->id]));

        return response()->json(['exam' => ExamSerializer::make($exam)], 201);
    }

    /** GET /admin/exams/{id} */
    public function show(int $id): JsonResponse
    {
        return response()->json(['exam' => ExamSerializer::make($this->find($id))]);
    }

    /** PUT|PATCH /admin/exams/{id} */
    public function update(Request $request, int $id): JsonResponse
    {
        $exam = $this->find($id);
        $exam->fill($this->validated($request, creating: false, existing: $exam))->save();

        return response()->json(['exam' => ExamSerializer::make($exam->refresh())]);
    }

    /** DELETE /admin/exams/{id} — archive instead of hard-delete once attempts exist. */
    public function destroy(int $id): JsonResponse
    {
        $exam = $this->find($id);
        if ($exam->attempts()->exists()) {
            $exam->forceFill(['status' => 'archived'])->save();

            return response()->json(['status' => 'ok', 'archived' => true, 'message_en' => 'Exam archived.', 'message_bn' => 'পরীক্ষা আর্কাইভ করা হয়েছে।']);
        }
        $exam->delete();

        return response()->json(['status' => 'ok', 'deleted' => true, 'message_en' => 'Exam deleted.', 'message_bn' => 'পরীক্ষা মুছে ফেলা হয়েছে।']);
    }

    private function find(int $id): Exam
    {
        $exam = Exam::query()->find($id);
        if ($exam === null) {
            throw new ApiException('exam_not_found', 404, 'Exam not found.', 'পরীক্ষাটি পাওয়া যায়নি।');
        }

        return $exam;
    }

    /** @return array<string, mixed> */
    private function validated(Request $request, bool $creating, ?Exam $existing = null): array
    {
        $required = $creating ? 'required' : 'sometimes';
        $data = $request->validate([
            'title_en' => [$required, 'string', 'min:2', 'max:255'],
            'title_bn' => ['nullable', 'string', 'max:255'],
            'mode' => [$required, Rule::in(['practice', 'adhoc', 'scheduled', 'model_test'])],
            'track_id' => ['nullable', 'integer', 'min:1', 'exists:tracks,id'],
            'level_id' => ['nullable', 'integer', 'min:1', 'exists:levels,id'],
            'starts_at' => ['nullable', 'date'],
            'ends_at' => ['nullable', 'date'],
            'duration_minutes' => ['sometimes', 'integer', 'min:1', 'max:600'],
            'question_count' => ['sometimes', 'integer', 'min:1', 'max:200'],
            'negative_marking' => ['sometimes', 'boolean'],
            'leaderboard_enabled' => ['sometimes', 'boolean'],
            'attempt_limit' => ['sometimes', 'integer', 'min:0', 'max:100'],
            'status' => ['sometimes', Rule::in(['draft', 'active', 'archived'])],
        ]);

        // Window coherence on the merged (existing + incoming) values.
        $mode = $data['mode'] ?? $existing?->mode;
        $startsAt = array_key_exists('starts_at', $data) ? $data['starts_at'] : $existing?->starts_at;
        $endsAt = array_key_exists('ends_at', $data) ? $data['ends_at'] : $existing?->ends_at;
        if (in_array($mode, ['scheduled', 'model_test'], true) && ($startsAt === null || $endsAt === null)) {
            throw ValidationException::withMessages([
                'starts_at' => 'Scheduled and model-test exams need both starts_at and ends_at.',
            ]);
        }
        if ($startsAt !== null && $endsAt !== null && strtotime((string) $endsAt) <= strtotime((string) $startsAt)) {
            throw ValidationException::withMessages([
                'ends_at' => 'ends_at must be after starts_at.',
            ]);
        }

        return $data;
    }
}
