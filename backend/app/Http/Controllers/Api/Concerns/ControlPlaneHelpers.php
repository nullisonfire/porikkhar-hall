<?php

namespace App\Http\Controllers\Api\Concerns;

use App\Exceptions\ApiException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Shared response/pagination/sort helpers for Slice D controllers. */
trait ControlPlaneHelpers
{
    private function ok(string $en, string $bn, array $extra = [], int $status = 200): JsonResponse
    {
        return response()->json(array_merge(
            ['status' => 'ok', 'message_en' => $en, 'message_bn' => $bn],
            $extra,
        ), $status);
    }

    private function perPage(Request $request, int $max = 50): int
    {
        return max(1, min((int) $request->query('per_page', 20), $max));
    }

    /** @return array<string, int> */
    private function meta($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    private function notFound(string $en, string $bn): never
    {
        throw new ApiException('not_found', 404, $en, $bn);
    }

    /**
     * Whitelisted sort: ?sort=created_at&direction=asc|desc.
     *
     * @param  list<string>  $allowed
     */
    private function applySort(Builder $query, Request $request, array $allowed, string $default = 'created_at'): Builder
    {
        $sort = (string) $request->query('sort', $default);
        if (! in_array($sort, $allowed, true)) {
            $sort = $default;
        }
        $direction = strtolower((string) $request->query('direction', 'desc')) === 'asc' ? 'asc' : 'desc';

        return $query->orderBy($sort, $direction)->orderBy('id', $direction);
    }

    /** ?from=&to= date-range filter on a datetime column. */
    private function applyDateRange(Builder $query, Request $request, string $column = 'created_at'): Builder
    {
        $request->validate([
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
        ]);
        if ($request->filled('from')) {
            $query->where($column, '>=', $request->query('from'));
        }
        if ($request->filled('to')) {
            $query->where($column, '<=', $request->query('to'));
        }

        return $query;
    }

    /** LIKE term with wildcards escaped. */
    private function likeTerm(string $term): string
    {
        // '!' is the LIKE escape char (declared via ESCAPE '!' at call
        // sites): portable across MySQL/SQLite, unlike backslash (S-48).
        return '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $term).'%';
    }
}
