<?php

declare(strict_types=1);

namespace App\Http\Controllers\Apps\Security;

use App\Domains\Applications\Models\Application;
use App\Domains\WordPressSecurity\Actions\StartScan;
use App\Domains\WordPressSecurity\Enums\ScanStatus;
use App\Domains\WordPressSecurity\Models\WpSecurityScan;
use App\Domains\WordPressSecurity\Presenters\SecurityPresenter;
use App\Domains\WordPressSecurity\Services\WordPressApps;
use App\Domains\WordPressSecurity\Services\WordPressReadiness;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Gate;

/** The Security tab's overview, readiness and vulnerability scans (WordPress apps only). */
class SecurityController extends Controller
{
    public function __construct(
        private readonly SecurityPresenter $presenter,
        private readonly WordPressReadiness $readiness,
    ) {}

    public function show(Request $request, Application $app): JsonResponse
    {
        Gate::authorize('view', $app);
        self::wordpressOnly($app);

        return response()->json($this->presenter->overview($app, $this->readiness->current($app), $request->user()?->can('update', $app) ?? false));
    }

    public function readiness(Application $app): JsonResponse
    {
        Gate::authorize('view', $app);
        self::wordpressOnly($app);

        return response()->json(['readiness' => $this->readiness->check($app, fresh: true)]);
    }

    public function scans(Application $app): JsonResponse
    {
        Gate::authorize('view', $app);
        self::wordpressOnly($app);

        return response()->json(
            WpSecurityScan::query()->where('application_id', $app->id)->latest('id')->paginate(20)
                ->through(fn (WpSecurityScan $scan) => $this->presenter->scan($scan)),
        );
    }

    public function store(Request $request, Application $app, StartScan $start): JsonResponse
    {
        Gate::authorize('update', $app);
        self::wordpressOnly($app);

        /** @var User $user */
        $user = $request->user();

        return response()->json(['scan' => $this->presenter->scan($start->handle($app, $user))], 201);
    }

    public function scan(Application $app, string $scan): JsonResponse
    {
        Gate::authorize('view', $app);
        self::wordpressOnly($app);

        return response()->json(['scan' => $this->presenter->scan($this->find($app, $scan))]);
    }

    public function cancel(Application $app, string $scan): JsonResponse
    {
        Gate::authorize('update', $app);
        self::wordpressOnly($app);

        $record = $this->find($app, $scan);
        if ($record->status === ScanStatus::Queued) {
            $record->forceFill(['status' => ScanStatus::Cancelled, 'stage' => 'cancelled', 'error' => 'Cancelled.', 'finished_at' => Date::now()])->save();
        } elseif ($record->status === ScanStatus::Running) {
            $record->forceFill(['cancel_requested' => true])->save();
        }

        return response()->json(['scan' => $this->presenter->scan($record->fresh() ?? $record)]);
    }

    /** Every security route 404s for apps that aren't WordPress. */
    public static function wordpressOnly(Application $app): void
    {
        abort_unless(app(WordPressApps::class)->isWordPress($app), 404);
    }

    private function find(Application $app, string $ulid): WpSecurityScan
    {
        return WpSecurityScan::query()->where('application_id', $app->id)->where('ulid', $ulid)->firstOrFail();
    }
}
