<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * One list shape for every v1 endpoint:
 * {"data": [...], "meta": {"currentPage", "lastPage", "perPage", "total"}}.
 */
trait PaginatesResponses
{
    private const DEFAULT_PER_PAGE = 25;

    private const MAX_PER_PAGE = 100;

    /**
     * @template TModel of Model
     *
     * @param  Builder<TModel>|Relation<TModel, *, *>  $query
     * @param  callable(TModel): array<string, mixed>  $present
     */
    protected function paginated(Request $request, Builder|Relation $query, callable $present): JsonResponse
    {
        $page = $query->paginate(
            perPage: $this->perPage($request),
            page: $this->positiveInt($request->query('page')) ?? 1,
        );

        return response()->json([
            'data' => $page->getCollection()->map($present)->values()->all(),
            'meta' => [
                'currentPage' => $page->currentPage(),
                'lastPage' => $page->lastPage(),
                'perPage' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    private function perPage(Request $request): int
    {
        $raw = $request->query('per_page');

        if (! is_string($raw) || preg_match('/^-?\d+$/', $raw) !== 1) {
            return self::DEFAULT_PER_PAGE;
        }

        return max(1, min(self::MAX_PER_PAGE, (int) $raw));
    }

    private function positiveInt(mixed $raw): ?int
    {
        if (! is_string($raw) || preg_match('/^\d+$/', $raw) !== 1) {
            return null;
        }

        // Capped so (page - 1) * perPage can never overflow into a broken OFFSET.
        return max(1, min(1_000_000, (int) $raw));
    }
}
