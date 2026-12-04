<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Domains\Marketplace\Actions\ApplyTemplateFile;
use App\Domains\Marketplace\Actions\SaveTemplate;
use App\Domains\Marketplace\Enums\TemplateCategory;
use App\Domains\Marketplace\Models\Template;
use App\Domains\Marketplace\Models\TemplateSmokeRun;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

/** Marketplace templates (super admins; routes sit behind the super-admin middleware). */
class TemplateController extends Controller
{
    public function index(): Response
    {
        // Each template's latest finished smoke run, in one query.
        $smoke = TemplateSmokeRun::query()
            ->whereIn('id', TemplateSmokeRun::query()->whereNotNull('finished_at')->groupBy('template_id')->selectRaw('max(id)'))
            ->get()->keyBy('template_id');

        return Inertia::render('admin/templates/index', [
            'templates' => Template::query()->withCount(['installs' => fn ($q) => $q->withoutGlobalScopes()])->orderBy('name')->get()
                ->map(fn (Template $t) => [
                    'id' => $t->id,
                    'name' => $t->name,
                    'slug' => $t->slug,
                    'categoryLabel' => $t->category->label(),
                    'version' => $t->version,
                    'isActive' => $t->is_active,
                    'installs' => (int) $t->getAttribute('installs_count'),
                    'updateAvailable' => $t->update_available,
                    'smoke' => ($run = $smoke->get($t->id)) === null ? null : [
                        'status' => $run->status,
                        'message' => $run->message,
                        'finishedAt' => $run->finished_at?->toIso8601String(),
                    ],
                ])->values()->all(),
        ]);
    }

    public function create(): Response
    {
        return $this->form(null);
    }

    public function edit(Template $template): Response
    {
        return $this->form($template);
    }

    public function store(Request $request, SaveTemplate $save): RedirectResponse
    {
        $save->handle(null, $this->validated($request, null));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Template added.']);

        return to_route('admin.templates.index');
    }

    public function update(Request $request, Template $template, SaveTemplate $save): RedirectResponse
    {
        $save->handle($template, $this->validated($request, $template));
        Inertia::flash('toast', ['type' => 'success', 'message' => 'Template saved. New installs use it; existing ones keep their version.']);

        return to_route('admin.templates.index');
    }

    public function toggle(Template $template, SaveTemplate $save): RedirectResponse
    {
        $save->toggle($template);
        Inertia::flash('toast', ['type' => 'success', 'message' => $template->is_active ? "{$template->name} is back in the marketplace." : "{$template->name} retired. Existing installs keep running."]);

        return back();
    }

    public function applyFile(Template $template, ApplyTemplateFile $apply): RedirectResponse
    {
        $apply->handle($template);
        Inertia::flash('toast', ['type' => 'success', 'message' => "Updated {$template->name} from its template file."]);

        return back();
    }

    private function form(?Template $template): Response
    {
        return Inertia::render('admin/templates/edit', [
            'template' => $template === null ? null : [
                'id' => $template->id,
                'name' => $template->name,
                'slug' => $template->slug,
                'icon' => $template->icon,
                'category' => $template->category->value,
                'description' => $template->description,
                'version' => $template->version,
                'web_port' => $template->web_port,
                'min_ram_mb' => $template->min_ram_mb,
                'ready_path' => $template->ready_path,
                'ready_timeout' => $template->ready_timeout,
                'is_active' => $template->is_active,
                'environment_variables' => $template->environment_variables,
                'docker_template' => $template->docker_template,
                'installed' => $template->installs()->exists(),
                'updateAvailable' => $template->update_available,
            ],
            'categories' => array_map(fn (TemplateCategory $c) => ['value' => $c->value, 'label' => $c->label()], TemplateCategory::cases()),
        ]);
    }

    /**
     * @return array{name: string, slug: string, icon: string|null, category: string, description: string, version: string, web_port: int, min_ram_mb: int, ready_path: string, ready_timeout: int, is_active: bool, environment_variables: list<array{key: string, label: string, default: string|null, required: bool, generate: string}>, docker_template: string}
     */
    private function validated(Request $request, ?Template $template): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:80'],
            'slug' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9]+(-[a-z0-9]+)*$/', Rule::unique('templates', 'slug')->ignore($template?->id)],
            'icon' => ['nullable', 'string', 'max:300'],
            'category' => ['required', Rule::enum(TemplateCategory::class)],
            'description' => ['required', 'string', 'max:300'],
            'version' => ['required', 'string', 'max:40'],
            'web_port' => ['required', 'integer', 'between:1,65535'],
            'min_ram_mb' => ['required', 'integer', 'between:64,262144'],
            'ready_path' => ['required', 'string', 'max:200', 'regex:/^\/[A-Za-z0-9._~\/?=&%-]*$/'],
            'ready_timeout' => ['required', 'integer', 'between:60,1200'],
            'is_active' => ['required', 'boolean'],
            'environment_variables' => ['present', 'array', 'max:50'],
            'environment_variables.*.key' => ['required', 'string', 'max:60'],
            'environment_variables.*.label' => ['required', 'string', 'max:80'],
            'environment_variables.*.default' => ['nullable', 'string', 'max:500'],
            'environment_variables.*.required' => ['required', 'boolean'],
            'environment_variables.*.generate' => ['required', Rule::in(['password', 'secret', 'none'])],
            'docker_template' => ['required', 'string', 'max:100000'],
        ], [
            'slug.regex' => 'Use lowercase letters, numbers and dashes, like uptime-kuma.',
            'ready_path.regex' => 'Use a path that starts with /, like /health.',
        ]);

        $data['environment_variables'] = array_values(array_map(fn (array $v) => [
            'key' => (string) $v['key'],
            'label' => (string) $v['label'],
            'default' => isset($v['default']) && $v['default'] !== '' ? (string) $v['default'] : null,
            'required' => (bool) $v['required'],
            'generate' => (string) $v['generate'],
        ], $data['environment_variables']));
        $data['icon'] ??= null;

        /** @var array{name: string, slug: string, icon: string|null, category: string, description: string, version: string, web_port: int, min_ram_mb: int, ready_path: string, ready_timeout: int, is_active: bool, environment_variables: list<array{key: string, label: string, default: string|null, required: bool, generate: string}>, docker_template: string} $data */
        return $data;
    }
}
