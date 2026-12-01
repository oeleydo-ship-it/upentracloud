<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Notifications\Models\InboxNotice;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** The signed-in member's in-app notices for the current project. */
class InboxController extends Controller
{
    public const PER_PAGE = 30;

    public function index(Request $request): Response
    {
        $filters = $request->validate([
            'show' => ['nullable', Rule::in(['unread', 'all'])],
            'severity' => ['nullable', Rule::in(['critical', 'warning', 'info'])],
        ]);
        $show = $filters['show'] ?? 'all';

        $page = $this->mine($request)
            ->when($show === 'unread', fn (Builder $q) => $q->whereNull('read_at'))
            ->when(($filters['severity'] ?? null) !== null, fn (Builder $q) => $q->where('severity', $filters['severity']))
            ->latest('id')->paginate(self::PER_PAGE)->withQueryString();

        return Inertia::render('notifications/index', [
            'notices' => [
                'data' => collect($page->items())->map(fn (InboxNotice $n) => self::present($n))->values()->all(),
                'meta' => ['page' => $page->currentPage(), 'lastPage' => $page->lastPage(), 'total' => $page->total()],
            ],
            'filters' => ['show' => $show, 'severity' => $filters['severity'] ?? null],
            'unread' => $this->mine($request)->whereNull('read_at')->count(),
        ]);
    }

    public function summary(Request $request): JsonResponse
    {
        return response()->json([
            'unread' => $this->mine($request)->whereNull('read_at')->count(),
            'items' => $this->mine($request)->latest('id')->limit(8)->get()->map(fn (InboxNotice $n) => self::present($n))->values()->all(),
        ]);
    }

    public function markRead(Request $request): RedirectResponse|JsonResponse
    {
        $data = $request->validate([
            'all' => ['sometimes', 'boolean'],
            'ids' => ['required_without:all', 'array', 'max:100'],
            'ids.*' => ['string', 'size:26'],
        ]);

        $this->mine($request)->whereNull('read_at')
            ->when(! ($data['all'] ?? false), fn (Builder $q) => $q->whereIn('ulid', $data['ids'] ?? []))
            ->update(['read_at' => Date::now()]);

        return $request->expectsJson() ? response()->json(['ok' => true]) : back();
    }

    /** @return Builder<InboxNotice> */
    private function mine(Request $request): Builder
    {
        /** @var User $user */
        $user = $request->user();
        $team = app(CurrentTeam::class)->get();

        return InboxNotice::withoutTeamScope()->where('user_id', $user->id)->where('team_id', $team?->id ?? 0);
    }

    /** @return array<string, mixed> */
    public static function present(InboxNotice $n): array
    {
        return [
            'ulid' => $n->ulid,
            'event' => $n->event,
            'severity' => $n->severity,
            'title' => $n->title,
            'body' => $n->body,
            'url' => $n->url,
            'read' => $n->read_at !== null,
            'createdAt' => $n->created_at->toIso8601String(),
        ];
    }
}
