<?php

declare(strict_types=1);

namespace App\Domains\Platform\Directory;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * One page of an admin list, as plain arrays: rows built field by field (never a model's
 * toArray(), which could carry secrets) and the paging numbers the Pager needs.
 */
final class Page
{
    public const PER_PAGE = 50;

    /**
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @param  callable(TModel): array<string, mixed>  $row
     * @return array{data: list<array<string, mixed>>, meta: array{page: int, lastPage: int, total: int}}
     */
    public static function paginate(Builder $query, callable $row, int $perPage = self::PER_PAGE): array
    {
        $page = $query->paginate($perPage)->withQueryString();

        return [
            'data' => array_values(array_map($row, $page->items())),
            'meta' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
        ];
    }

    /** The search term from `?q=`: trimmed, at most 100 characters, null when empty. */
    public static function search(Request $request): ?string
    {
        $raw = $request->query('q', '');
        $q = is_string($raw) ? Str::limit(trim($raw), 100, '') : '';

        return $q === '' ? null : $q;
    }

    /** A LIKE pattern matching `$q` literally anywhere: `%`, `_` and `\` are escaped. */
    public static function like(string $q): string
    {
        return '%'.addcslashes($q, '%_\\').'%';
    }

    /** A LIKE pattern matching values that start with `$q` literally. */
    public static function prefix(string $q): string
    {
        return addcslashes($q, '%_\\').'%';
    }
}
