<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Domains\Applications\Models\Application;
use App\Domains\Billing\Services\PlanLimitGuard;
use App\Domains\Marketplace\Actions\InstallTemplate;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Services\ServerMemory;
use App\Domains\Servers\Enums\ServerStatus;
use App\Domains\Servers\Models\Server;
use App\Domains\Teams\Models\Team;
use App\Domains\Teams\Tenancy\CurrentTeam;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/** Browse and install marketplace templates. Pages never include compose files or generated values. */
class MarketplaceController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('marketplace/index', [
            'templates' => Template::query()->active()->orderBy('name')->get()
                ->map(fn (Template $t) => $this->card($t))->values()->all(),
            'can' => ['install' => Gate::allows('create', Application::class)],
        ]);
    }

    public function show(string $slug, ServerMemory $memory, PlanLimitGuard $limits): Response
    {
        $template = $this->active($slug);
        /** @var Team $team */
        $team = app(CurrentTeam::class)->get();

        return Inertia::render('marketplace/show', [
            'template' => [
                ...$this->card($template),
                'inputs' => array_values(array_map(fn (array $v) => [
                    'key' => $v['key'], 'label' => $v['label'], 'default' => $v['default'], 'required' => $v['required'],
                ], array_filter($template->environment_variables, fn (array $v) => $v['generate'] === 'none'))),
                'generated' => array_values(array_map(fn (array $v) => $v['label'],
                    array_filter($template->environment_variables, fn (array $v) => $v['generate'] !== 'none'))),
            ],
            'servers' => Server::query()->where('status', ServerStatus::Ready)->with('latestMetric')->orderBy('name')->get()
                ->map(fn (Server $s) => [
                    'ulid' => $s->ulid,
                    'name' => $s->name,
                    'memoryMb' => $memory->megabytes($s),
                    'enoughMemory' => $memory->enough($s, $template->min_ram_mb),
                ])->values()->all(),
            'can' => ['install' => Gate::allows('create', Application::class)],
            'quota' => $limits->quota($team, 'apps'),
        ]);
    }

    public function install(Request $request, string $slug, InstallTemplate $installTemplate): RedirectResponse
    {
        $template = $this->active($slug);
        Gate::authorize('create', Application::class);

        /** @var array{server: string, name: string, values?: array<string, mixed>} $input */
        $input = $request->validate([
            'server' => ['required', 'string', 'size:26'],
            'name' => ['required', 'string', 'max:50', 'regex:/^[a-z0-9]([a-z0-9-]*[a-z0-9])?$/'],
            'values' => ['sometimes', 'array'],
        ], ['name.regex' => 'Use lowercase letters, numbers and dashes, like blog.']);

        /** @var User $user */
        $user = $request->user();
        /** @var Team $team */
        $team = app(CurrentTeam::class)->get();
        $app = $installTemplate->handle($team, $user, $template, $input);

        Inertia::flash('toast', ['type' => 'success', 'message' => "Installing {$template->name}."]);

        return to_route('apps.show', $app);
    }

    private function active(string $slug): Template
    {
        return Template::query()->active()->where('slug', $slug)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function card(Template $template): array
    {
        return [
            'slug' => $template->slug,
            'name' => $template->name,
            'icon' => $template->icon,
            'category' => $template->category->value,
            'categoryLabel' => $template->category->label(),
            'description' => $template->description,
            'version' => $template->version,
            'minRamMb' => $template->min_ram_mb,
        ];
    }
}
