<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\V1;

use App\Domains\Applications\Models\Application;
use App\Domains\Databases\Models\DatabaseInstance;
use App\Domains\Domains\Models\Domain;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Servers\Models\Server;
use App\Domains\Servers\Presenters\OperatePresenter;
use App\Http\Controllers\Api\V1\Concerns\PaginatesResponses;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class ResourceController extends Controller
{
    use PaginatesResponses;

    public function databases(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Server::class);

        return $this->paginated(
            $request,
            // Databases left behind on a deleted server aren't listed (their server is gone).
            DatabaseInstance::query()->whereIn('server_id', Server::query()->select('id'))->with(['users', 'server'])->orderBy('name')->orderBy('id'),
            fn (DatabaseInstance $db) => [
                ...OperatePresenter::database($db),
                'serverUlid' => $db->server->ulid,
                'serverName' => $db->server->name,
            ],
        );
    }

    public function domains(Request $request): JsonResponse
    {
        Gate::authorize('viewAny', Application::class);

        return $this->paginated(
            $request,
            Domain::query()->with('application')->orderBy('hostname')->orderBy('id'),
            fn (Domain $domain) => [
                'ulid' => $domain->ulid,
                'hostname' => $domain->hostname,
                'kind' => $domain->kind,
                'verified' => $domain->verified_at !== null,
                'certificateStatus' => $domain->certificate_status,
                'certificateExpiresAt' => $domain->certificate_expires_at?->toIso8601String(),
                'applicationUlid' => $domain->application->ulid,
                'applicationName' => $domain->application->name,
            ],
        );
    }

    /** The template catalog is global and read-only, so any valid read token may list it. */
    public function templates(Request $request): JsonResponse
    {
        return $this->paginated(
            $request,
            Template::query()->where('is_active', true)->orderBy('name')->orderBy('id'),
            fn (Template $template) => [
                'slug' => $template->slug,
                'name' => $template->name,
                'category' => $template->category,
                'description' => $template->description,
                'version' => $template->version,
                'minRamMb' => $template->min_ram_mb,
            ],
        );
    }
}
