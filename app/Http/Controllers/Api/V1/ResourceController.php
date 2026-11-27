<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Domains\Models\Domain;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Presenters\OperatePresenter;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ResourceController extends Controller
{
    public function databases(Request $request): JsonResponse
    {
        abort_unless($request->user()?->tokenCan('read') ?? false, 403, 'Token lacks read ability.');
        Gate::authorize('viewAny', Server::class);

        $databases = DatabaseInstance::query()
            ->with(['users', 'server'])
            ->orderBy('name')
            ->get()
            ->map(fn (DatabaseInstance $db) => [
                ...OperatePresenter::database($db),
                'serverUlid' => $db->server->ulid,
                'serverName' => $db->server->name,
            ])
            ->values()
            ->all();

        return response()->json(['data' => $databases]);
    }

    public function domains(Request $request): JsonResponse
    {
        abort_unless($request->user()?->tokenCan('read') ?? false, 403, 'Token lacks read ability.');
        Gate::authorize('viewAny', Application::class);

        $domains = Domain::query()
            ->with('application')
            ->orderBy('hostname')
            ->get()
            ->map(fn (Domain $domain) => [
                'ulid' => $domain->ulid,
                'hostname' => $domain->hostname,
                'kind' => $domain->kind,
                'verified' => $domain->verified_at !== null,
                'certificateStatus' => $domain->certificate_status,
                'certificateExpiresAt' => $domain->certificate_expires_at?->toIso8601String(),
                'applicationUlid' => $domain->application->ulid,
                'applicationName' => $domain->application->name,
            ])
            ->values()
            ->all();

        return response()->json(['data' => $domains]);
    }

    public function templates(Request $request): JsonResponse
    {
        abort_unless($request->user()?->tokenCan('read') ?? false, 403, 'Token lacks read ability.');

        $templates = Template::query()
            ->where('is_active', true)
            ->orderBy('name')
            ->get()
            ->map(fn (Template $template) => [
                'slug' => $template->slug,
                'name' => $template->name,
                'category' => $template->category,
                'description' => $template->description,
                'version' => $template->version,
                'minRamMb' => $template->min_ram_mb,
            ])
            ->values()
            ->all();

        return response()->json(['data' => $templates]);
    }
}
